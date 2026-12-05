<?php

use App\Domain\Integration\Actions\QueueBillbeeStockPush;
use App\Domain\Integration\Actions\ResolveBillbeeOutboxEntry;
use App\Domain\Integration\Enums\OutboxStatus;
use App\Domain\Integration\Models\IntegrationOutbox;
use App\Domain\Production\Actions\AllocateContainersToBatch;
use App\Domain\Production\Actions\ConfirmBatch;
use App\Domain\Production\Actions\CreateProductionBatch;
use App\Domain\Production\Actions\PostProductionBatch;
use App\Domain\Production\Actions\ReverseProductionBatch;
use App\Domain\Production\DTOs\AllocationInput;
use App\Domain\Production\DTOs\BatchOutputInput;
use App\Domain\Production\Models\BatchOutput;
use App\Filament\Resources\Bottles\Pages\Recipes;
use App\Jobs\ProcessBillbeeOutboxEntry;
use App\Models\BottlePosition;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Nyholm\Psr7\Response;
use Psr\Http\Message\RequestInterface;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-05 10:00:00');

    $this->material = materialNamed('Material A');
    $this->product = publishedProduct('Product A', [$this->material->id => 100]);
    $this->variant = $this->product->variants->first();
    $this->container = stockedContainer($this->material, 'A-1', 1000);
    $this->run = productionRun('2026-12-05');
});

/**
 * A posted batch output of three 100 g units, printed with lot number A-1.
 */
function postedOutput(): BatchOutput
{
    $batch = app(CreateProductionBatch::class)->execute(test()->run, test()->product, [new BatchOutputInput(test()->variant->id, 3)]);
    app(ConfirmBatch::class)->execute($batch);
    app(AllocateContainersToBatch::class)->execute($batch, test()->material->item_id, [new AllocationInput(test()->container->id, 300)]);

    return app(PostProductionBatch::class)->execute($batch)->outputs->sole();
}

/**
 * Billbee knows the variant with a stock of -3 and accepts stock updates.
 *
 * @param  array<string, mixed>  $overrides
 * @return ArrayObject<int, RequestInterface>
 */
function billbeeWithStock(array $overrides = []): ArrayObject
{
    return fakeBillbee([
        'GET products/' => billbeeProduct(7001, test()->variant->sku, -3, '4000000000017'),
        'POST products/updatestock' => ['ErrorCode' => 0, 'Data' => ['SKU' => test()->variant->sku, 'OldStock' => -3, 'CurrentStock' => 0]],
        ...$overrides,
    ]);
}

function runOutbox(IntegrationOutbox $entry): ProcessBillbeeOutboxEntry
{
    $job = (new ProcessBillbeeOutboxEntry($entry->id))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    return $job;
}

describe('queueing a stock push', function () {
    it('writes a pending entry and sends nothing yet', function () {
        $sent = billbeeWithStock();
        $output = postedOutput();

        $request = app(QueueBillbeeStockPush::class)->execute($output, operatorUser());

        expect($request->alreadyUploaded)->toBeFalse()
            ->and($request->entry->idempotency_key)->toBe("billbee:stock-push:output:{$output->id}")
            ->and($request->entry->status)->toBe(OutboxStatus::Pending)
            ->and($request->entry->payload)->toMatchArray([
                'batch_output_id' => $output->id,
                'variant_id' => $this->variant->id,
                'quantity' => 3,
                'lot_number' => 'A-1',
            ])
            ->and($sent)->toHaveCount(0);

        Queue::assertPushed(ProcessBillbeeOutboxEntry::class, fn (ProcessBillbeeOutboxEntry $job): bool => $job->entryId === $request->entry->id);
    });

    it('never queues the same output twice', function () {
        $output = postedOutput();

        $first = app(QueueBillbeeStockPush::class)->execute($output);
        $second = app(QueueBillbeeStockPush::class)->execute($output);

        expect($second->entry->is($first->entry))->toBeTrue()
            ->and(IntegrationOutbox::count())->toBe(1);
    });

    it('refuses outputs of a batch that is not posted', function () {
        $draft = app(CreateProductionBatch::class)->execute($this->run, $this->product, [new BatchOutputInput($this->variant->id, 1)]);

        expect(fn () => app(QueueBillbeeStockPush::class)->execute($draft->outputs->sole()))
            ->toThrow(DomainException::class, 'Nur gebuchte Ansätze');
    });

    it('refuses to send again while a previous push is unclear', function () {
        $output = postedOutput();
        app(QueueBillbeeStockPush::class)->execute($output)->entry->update(['status' => OutboxStatus::NeedsReview]);

        expect(fn () => app(QueueBillbeeStockPush::class)->execute($output))
            ->toThrow(DomainException::class, 'muss erst geprüft werden');
    });

    it('requeues a failed push', function () {
        $output = postedOutput();
        $entry = app(QueueBillbeeStockPush::class)->execute($output)->entry;
        $entry->update(['status' => OutboxStatus::Failed, 'last_error' => 'nicht gefunden']);

        $again = app(QueueBillbeeStockPush::class)->execute($output);

        expect($again->entry->status)->toBe(OutboxStatus::Pending)
            ->and($again->entry->last_error)->toBeNull();
    });

    it('reports an output that is already uploaded', function () {
        $output = postedOutput();
        $output->update(['uploaded_to_external' => true]);

        expect(app(QueueBillbeeStockPush::class)->execute($output)->alreadyUploaded)->toBeTrue()
            ->and(IntegrationOutbox::count())->toBe(0);
    });
});

describe('delivering a stock push', function () {
    it('adds the units in Billbee and records the new stock', function () {
        $sent = billbeeWithStock();
        $output = postedOutput();
        $entry = app(QueueBillbeeStockPush::class)->execute($output)->entry;

        runOutbox($entry);

        $push = collect($sent)->first(fn ($request): bool => $request->getMethod() === 'POST');
        $body = json_decode((string) $push->getBody(), true);
        $variant = $this->variant->fresh();

        expect($body)->toMatchArray(['Sku' => $this->variant->sku, 'DeltaQuantity' => 3.0, 'NewQuantity' => 0.0, 'Reason' => 'Einlagerung A-1'])
            ->and($variant->stock)->toBe(0)
            ->and($variant->billbee_id)->toEqual(7001)
            ->and($variant->stock_synced_at->toDateTimeString())->toBe('2026-12-05 10:00:00')
            ->and($output->fresh()->uploaded_to_external)->toBeTrue()
            ->and((bool) BottlePosition::find($output->legacy_bottle_position_id)->uploaded)->toBeTrue()
            ->and($entry->fresh()->status)->toBe(OutboxStatus::Succeeded)
            ->and($entry->fresh()->attempts)->toBe(1)
            ->and($entry->fresh()->processed_at)->not->toBeNull();
    });

    it('waits for a rate limit by releasing the job instead of sleeping', function () {
        billbeeWithStock(['POST products/updatestock' => new Response(429, ['Retry-After' => '7'])]);
        $entry = app(QueueBillbeeStockPush::class)->execute(postedOutput())->entry;

        $started = microtime(true);
        $job = runOutbox($entry);

        $job->assertReleased(delay: 7);
        expect(microtime(true) - $started)->toBeLessThan(2.0)
            ->and($entry->fresh()->status)->toBe(OutboxStatus::Pending)
            ->and($entry->fresh()->available_at->toDateTimeString())->toBe('2026-12-05 10:00:07');
    });

    it('does not pick up an entry before it is due', function () {
        $sent = billbeeWithStock();
        $entry = app(QueueBillbeeStockPush::class)->execute(postedOutput())->entry;
        $entry->update(['available_at' => now()->addMinute()]);

        runOutbox($entry);

        expect($sent)->toHaveCount(0)
            ->and($entry->fresh()->status)->toBe(OutboxStatus::Pending);
    });

    it('flags a push lost on the way for review and blocks reversing the batch', function () {
        billbeeWithStock(['POST products/updatestock' => 'network-error']);
        $output = postedOutput();
        $entry = app(QueueBillbeeStockPush::class)->execute($output)->entry;

        runOutbox($entry);

        expect($entry->fresh()->status)->toBe(OutboxStatus::NeedsReview)
            ->and($entry->fresh()->last_error)->toContain('Unklar, ob Billbee')
            ->and($output->fresh()->uploaded_to_external)->toBeFalse()
            ->and(fn () => app(ReverseProductionBatch::class)->execute($output->batch))->toThrow(DomainException::class, 'ungeklärt');
    });

    it('can be confirmed as arrived after review', function () {
        billbeeWithStock(['POST products/updatestock' => 'network-error']);
        $output = postedOutput();
        $entry = app(QueueBillbeeStockPush::class)->execute($output)->entry;
        runOutbox($entry);

        app(ResolveBillbeeOutboxEntry::class)->markSucceeded($entry);

        expect($entry->fresh()->status)->toBe(OutboxStatus::Succeeded)
            ->and($output->fresh()->uploaded_to_external)->toBeTrue()
            ->and((bool) BottlePosition::find($output->legacy_bottle_position_id)->uploaded)->toBeTrue();
    });

    it('can be sent again after review', function () {
        billbeeWithStock(['POST products/updatestock' => 'network-error']);
        $entry = app(QueueBillbeeStockPush::class)->execute(postedOutput())->entry;
        runOutbox($entry);

        $retried = app(ResolveBillbeeOutboxEntry::class)->retryPush($entry);

        expect($retried->status)->toBe(OutboxStatus::Pending)
            ->and($retried->last_error)->toBeNull();
        Queue::assertPushed(ProcessBillbeeOutboxEntry::class, 2);
    });

    it('fails cleanly when Billbee does not know the product, and can be retried', function () {
        $sent = fakeBillbee([]);
        $output = postedOutput();
        $entry = app(QueueBillbeeStockPush::class)->execute($output)->entry;

        runOutbox($entry);

        expect($entry->fresh()->status)->toBe(OutboxStatus::Failed)
            ->and($entry->fresh()->last_error)->toContain('Kein Billbee-Produkt')
            ->and(collect($sent)->contains(fn ($request): bool => $request->getMethod() === 'POST'))->toBeFalse();

        billbeeWithStock();
        app(QueueBillbeeStockPush::class)->execute($output);
        runOutbox($entry->fresh());

        expect($entry->fresh()->status)->toBe(OutboxStatus::Succeeded);
    });

    it('fails cleanly when Billbee rejects the update', function () {
        billbeeWithStock(['POST products/updatestock' => new Response(400, ['Content-Type' => 'application/json'], '{"Message":"Ungültig"}')]);
        $entry = app(QueueBillbeeStockPush::class)->execute(postedOutput())->entry;

        runOutbox($entry);

        expect($entry->fresh()->status)->toBe(OutboxStatus::Failed)
            ->and($entry->fresh()->last_error)->toContain('abgelehnt');
    });

    it('lets a batch be reversed when its push failed before sending', function () {
        fakeBillbee([]);
        $output = postedOutput();
        runOutbox(app(QueueBillbeeStockPush::class)->execute($output)->entry);

        expect(app(ReverseProductionBatch::class)->execute($output->batch)->status->value)->toBe('reversed');
    });
});

describe('outbox sweeper', function () {
    it('dispatches due pushes and flags stuck ones for review', function () {
        $due = IntegrationOutbox::create([
            'idempotency_key' => 'billbee:stock-push:output:901', 'type' => IntegrationOutbox::TYPE_BILLBEE_STOCK_PUSH,
            'status' => OutboxStatus::Pending, 'payload' => [], 'available_at' => now()->subMinute(),
        ]);
        IntegrationOutbox::create([
            'idempotency_key' => 'billbee:stock-push:output:902', 'type' => IntegrationOutbox::TYPE_BILLBEE_STOCK_PUSH,
            'status' => OutboxStatus::Pending, 'payload' => [], 'available_at' => now()->addMinute(),
        ]);
        $stuck = IntegrationOutbox::create([
            'idempotency_key' => 'billbee:stock-push:output:903', 'type' => IntegrationOutbox::TYPE_BILLBEE_STOCK_PUSH,
            'status' => OutboxStatus::Processing, 'payload' => [],
        ]);
        $stuck->forceFill(['updated_at' => now()->subMinutes(20)])->saveQuietly();

        $this->artisan('outbox:process')->assertSuccessful();

        Queue::assertPushed(ProcessBillbeeOutboxEntry::class, 1);
        Queue::assertPushed(ProcessBillbeeOutboxEntry::class, fn (ProcessBillbeeOutboxEntry $job): bool => $job->entryId === $due->id);
        expect($stuck->fresh()->status)->toBe(OutboxStatus::NeedsReview);
    });
});

describe('production screen', function () {
    beforeEach(function () {
        $this->actingAs(operatorUser());
        $this->output = postedOutput();
    });

    function uploadButton(BatchOutput $output): TestAction
    {
        return TestAction::make('upload')->table($output);
    }

    it('offers to store a posted output and starts the push', function () {
        Livewire::test(Recipes::class, ['record' => $this->run->id])
            ->assertActionHasLabel(uploadButton($this->output), 'Einlagern')
            ->assertActionEnabled(uploadButton($this->output))
            ->callAction(uploadButton($this->output))
            ->assertNotified('Einlagerung gestartet');

        expect(IntegrationOutbox::forBatchOutput($this->output->id)->status)->toBe(OutboxStatus::Pending);
    });

    it('shows a running push as in progress', function () {
        app(QueueBillbeeStockPush::class)->execute($this->output);

        Livewire::test(Recipes::class, ['record' => $this->run->id])
            ->assertActionHasLabel(uploadButton($this->output), 'Wird eingelagert…')
            ->assertActionDisabled(uploadButton($this->output));
    });

    it('shows a delivered push as stored', function () {
        app(QueueBillbeeStockPush::class)->execute($this->output)->entry->update(['status' => OutboxStatus::Succeeded]);

        Livewire::test(Recipes::class, ['record' => $this->run->id])
            ->assertActionHasLabel(uploadButton($this->output), 'Eingelagert')
            ->assertActionDisabled(uploadButton($this->output));
    });

    it('offers to retry a failed push', function () {
        app(QueueBillbeeStockPush::class)->execute($this->output)->entry->update(['status' => OutboxStatus::Failed, 'last_error' => 'nicht gefunden']);

        Livewire::test(Recipes::class, ['record' => $this->run->id])
            ->assertActionHasLabel(uploadButton($this->output), 'Erneut einlagern')
            ->assertActionEnabled(uploadButton($this->output));
    });

    it('asks a person to resolve an unclear push', function () {
        $entry = app(QueueBillbeeStockPush::class)->execute($this->output)->entry;
        $entry->update(['status' => OutboxStatus::NeedsReview, 'last_error' => 'Verbindung abgebrochen']);

        Livewire::test(Recipes::class, ['record' => $this->run->id])
            ->assertActionHidden(uploadButton($this->output))
            ->assertActionVisible(TestAction::make('reviewUpload')->table($this->output))
            ->callAction(TestAction::make('reviewUpload')->table($this->output), ['resolution' => 'succeeded'])
            ->assertNotified('Als eingelagert markiert');

        expect($entry->fresh()->status)->toBe(OutboxStatus::Succeeded)
            ->and($this->output->fresh()->uploaded_to_external)->toBeTrue();
    });
});
