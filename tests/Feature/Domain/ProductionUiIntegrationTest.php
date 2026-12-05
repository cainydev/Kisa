<?php

use App\Domain\Production\Actions\AllocateContainersToBatch;
use App\Domain\Production\Actions\ConfirmBatch;
use App\Domain\Production\Actions\CreateProductionBatch;
use App\Domain\Production\Actions\PostProductionBatch;
use App\Domain\Production\DTOs\AllocationInput;
use App\Domain\Production\DTOs\BatchOutputInput;
use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Stock\Actions\BlockLot;
use App\Domain\Stock\Enums\LotStatus;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Models\StockDocument;
use App\Filament\Resources\Bottles\BottleResource;
use App\Filament\Resources\Bottles\Pages\CreateBottle;
use App\Filament\Resources\Bottles\Pages\EditBottle;
use App\Filament\Resources\Bottles\Pages\Recipes;
use App\Filament\Resources\Bottles\RelationManagers\BatchesRelationManager;
use App\Livewire\BatchMaterialPicker;
use App\Models\Bottle;
use App\Services\Production\ProductionPlanner;
use Filament\Actions\Testing\TestAction;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(operatorUser());

    $this->materialA = materialNamed('Material A');
    $this->materialB = materialNamed('Material B');
    $this->blend = publishedProduct('Blend A', [$this->materialA->id => 60, $this->materialB->id => 40], [100, 250]);
    $this->single = publishedProduct('Product A', [$this->materialA->id => 100]);

    $this->containerA1 = stockedContainer($this->materialA, 'A-1', 1000);
    $this->containerA2 = stockedContainer($this->materialA, 'A-2', 1000);
    $this->containerB1 = stockedContainer($this->materialB, 'B-1', 1000);

    $this->run = productionRun('2026-12-04');
});

afterEach(function () {
    expectLedgerReconciles();
});

function productionPage(Bottle $run, ?ProductionBatch $batch = null): Testable
{
    return Livewire::withQueryParams(array_filter(['batch' => $batch?->id]))->test(Recipes::class, ['record' => $run->id]);
}

function picker(ProductionBatch $batch): Testable
{
    return Livewire::test(BatchMaterialPicker::class, ['batchId' => $batch->id]);
}

/**
 * A draft blend batch of 2 × 100 g: 120 g of A and 80 g of B.
 */
function draftBlendBatch(int $units = 2): ProductionBatch
{
    $small = test()->blend->variants->sortBy('size')->first();

    return app(CreateProductionBatch::class)->execute(test()->run, test()->blend, [new BatchOutputInput($small->id, $units)]);
}

/**
 * @return array<int, string> container id => actual grams of a material
 */
function drawnFrom(ProductionBatch $batch, int $itemId): array
{
    return $batch->fresh('allocations')->allocations->where('item_id', $itemId)->pluck('actual_quantity', 'container_id')->all();
}

describe('planning a run', function () {
    it('creates one draft batch per product with one output per planned row', function () {
        [$blend100, $blend250] = $this->blend->variants->sortBy('size')->values()->all();

        $run = app(ProductionPlanner::class)->createBottle(collect([
            ['variant_id' => $blend100->id, 'min_needed_quantity' => 6],
            ['variant_id' => $blend250->id, 'min_needed_quantity' => 2],
            ['variant_id' => $this->single->variants->first()->id, 'min_needed_quantity' => 3],
        ]), operatorUser());

        $batches = $run->batches()->with('outputs')->get();

        expect($batches)->toHaveCount(2)
            ->and($batches->every(fn (ProductionBatch $batch): bool => $batch->status === BatchStatus::Draft))->toBeTrue()
            ->and($batches->firstWhere('product_id', $this->blend->id)->outputs->pluck('quantity')->sort()->values()->all())->toBe([2, 6])
            ->and($batches->flatMap->outputs->pluck('quantity', 'variant_id')->all())->toEqual([
                $blend100->id => 6,
                $blend250->id => 2,
                $this->single->variants->first()->id => 3,
            ]);
    });
});

describe('production tabs', function () {
    it('shows one tab per mix and focuses the first', function () {
        $blend = draftBlendBatch();
        $single = app(CreateProductionBatch::class)->execute($this->run, $this->single, [new BatchOutputInput($this->single->variants->first()->id, 3)]);

        productionPage($this->run)
            ->assertOk()
            ->assertSee('Blend A')
            ->assertSee('Product A')
            ->assertSet('activeBatchId', $blend->id)
            ->assertSeeLivewire(BatchMaterialPicker::class)
            ->call('selectBatch', $single->id)
            ->assertSet('activeBatchId', $single->id)
            ->assertCanSeeTableRecords($single->outputs)
            ->assertCanNotSeeTableRecords($blend->outputs);
    });

    it('keeps the bookkeeping steps out of sight', function () {
        $batch = draftBlendBatch();

        productionPage($this->run)
            ->assertDontSee('Bestätigen')
            ->assertActionVisible('complete')
            ->assertActionDisabled('complete')
            ->assertActionHidden('merge')
            ->assertActionHidden('reverse')
            ->assertActionVisible('cancel')
            ->assertActionHidden(TestAction::make('mixSeparately')->table($batch->outputs->first()))
            ->assertActionHidden(TestAction::make('upload')->table($batch->outputs->first()));
    });

    it('flags an unverified historical number with a badge', function () {
        $batch = draftBlendBatch();
        DB::table('production_batches')->where('id', $batch->id)->update(['printed_number_unverified' => true]);

        productionPage($this->run)->assertSee('Historische Charge unvollständig');
    });
});

describe('picking containers', function () {
    it('takes the whole required amount from one container in one click', function () {
        $batch = draftBlendBatch();

        picker($batch)
            ->assertSet('itemId', $this->materialA->id)
            ->assertSee('120 g')
            ->call('toggle', $this->containerA1->id);

        expect(drawnFrom($batch, $this->materialA->id))->toBe([$this->containerA1->id => '120.000']);
    });

    it('splits a material over two containers in two clicks', function () {
        $nearlyEmpty = stockedContainer($this->materialA, 'A-3', 30);
        $batch = draftBlendBatch();

        $picker = picker($batch)->call('toggle', $nearlyEmpty->id);
        expect(collect($picker->instance()->steps)->firstWhere('key', $this->materialA->id)['badge'])->toBe('Noch 90 g offen');

        $picker->call('toggle', $this->containerA1->id);
        expect(collect($picker->instance()->steps)->pluck('badge')->filter()->all())->toBe([]);

        expect(drawnFrom($batch, $this->materialA->id))->toEqual([
            $nearlyEmpty->id => '30.000',
            $this->containerA1->id => '90.000',
        ]);
    });

    it('flips picks in the browser before the server answers', function () {
        $batch = draftBlendBatch();

        picker($batch)
            ->assertSeeHtml("x-on:click=\"pick({$this->containerA1->id})\"")
            ->assertSet('pickedIds', [])
            ->assertSet('pickerSnapshot.required', 120_000)
            ->assertSet('pickerSnapshot.draws', [])
            ->call('toggle', $this->containerA1->id)
            ->assertSet('pickedIds', [$this->containerA1->id])
            ->assertSet('pickerSnapshot.draws', [(string) $this->containerA1->id => 120_000]);
    });

    it('keeps a disabled weight field on every row until it is picked', function () {
        $batch = draftBlendBatch();

        $disabledFields = '/<input[^>]*placeholder="0"[^>]*\sdisabled[\s=>]/s';

        $before = picker($batch)->html();
        expect(substr_count($before, 'placeholder="0"'))->toBe(2)
            ->and(preg_match_all($disabledFields, $before))->toBe(2);

        $after = picker($batch)->call('toggle', $this->containerA1->id)->html();
        expect(substr_count($after, 'placeholder="0"'))->toBe(2)
            ->and(preg_match_all($disabledFields, $after))->toBe(1)
            ->and($after)->toContain('value="120"');
    });

    it('refreshes the page only when a material becomes covered or uncovered', function () {
        $nearlyEmpty = stockedContainer($this->materialA, 'A-3', 30);
        $batch = draftBlendBatch();

        picker($batch)
            ->call('toggle', $nearlyEmpty->id)
            ->assertNotDispatched('batch-allocations-updated')
            ->call('toggle', $this->containerA1->id)
            ->assertDispatched('batch-allocations-updated');
    });

    it('drops a picked container on a second click', function () {
        $batch = draftBlendBatch();

        picker($batch)->call('toggle', $this->containerA1->id)->call('toggle', $this->containerA1->id);

        expect(drawnFrom($batch, $this->materialA->id))->toBe([]);
    });

    it('switches to another container when the material is already covered', function () {
        $batch = draftBlendBatch();

        picker($batch)->call('toggle', $this->containerA1->id)->call('toggle', $this->containerA2->id);

        expect(drawnFrom($batch, $this->materialA->id))->toBe([$this->containerA2->id => '120.000']);
    });

    it('records a weighed quantity typed into a picked container', function () {
        $batch = draftBlendBatch();

        picker($batch)->call('toggle', $this->containerA1->id)->call('weigh', $this->containerA1->id, '121,5');

        $allocation = $batch->fresh('allocations')->allocations->sole();

        expect($allocation->planned_quantity)->toBe('120.000')
            ->and($allocation->actual_quantity)->toBe('121.500');
    });

    it('moves between materials and marks covered ones complete', function () {
        $batch = draftBlendBatch();

        picker($batch)
            ->call('toggle', $this->containerA1->id)
            ->assertSet('completedSteps', [$this->materialA->id])
            ->call('nextMaterial')
            ->assertSet('itemId', $this->materialB->id)
            ->assertSee('B-1')
            ->assertDontSee('A-1')
            ->call('previousMaterial')
            ->assertSet('itemId', $this->materialA->id);
    });

    it('offers only released containers with stock', function () {
        $this->containerA2->lot->update(['status' => LotStatus::Blocked]);
        $batch = draftBlendBatch();

        picker($batch)->assertSee('A-1')->assertDontSee('A-2');
    });

    it('shows a posted batch read-only with the drawn grams', function () {
        $batch = draftBlendBatch();
        picker($batch)->call('toggle', $this->containerA1->id)->call('nextMaterial')->call('toggle', $this->containerB1->id);
        app(PostProductionBatch::class)->execute(app(ConfirmBatch::class)->execute($batch));

        picker($batch)
            ->assertSee('120 g')
            ->assertDontSee('A-2')
            ->assertDontSeeHtml('x-on:click="pick(')
            ->call('toggle', $this->containerA1->id);

        expect(drawnFrom($batch, $this->materialA->id))->toBe([$this->containerA1->id => '120.000']);
    });
});

describe('finishing a mix', function () {
    beforeEach(function () {
        $this->batch = draftBlendBatch();
    });

    function pickAll(ProductionBatch $batch, string|int $gramsA = 120): void
    {
        app(AllocateContainersToBatch::class)->execute($batch, test()->materialA->id, [new AllocationInput(test()->containerA1->id, 120, $gramsA)]);
        app(AllocateContainersToBatch::class)->execute($batch, test()->materialB->id, [new AllocationInput(test()->containerB1->id, 80)]);
    }

    it('confirms and posts a draft in one click without opening a variance modal', function () {
        pickAll($this->batch);

        $page = productionPage($this->run)
            ->assertActionEnabled('complete');

        expect($page->instance()->getAction('complete')->shouldOpenModal())->toBeFalse();

        $page
            ->callAction('complete')
            ->assertNotified('Abgeschlossen')
            ->assertSee('2612041');

        $batch = $this->batch->fresh();
        expect($batch->status)->toBe(BatchStatus::Posted)
            ->and($batch->printed_lot_number)->toBe('2612041')
            ->and($batch->consumptionDocument->actor_id)->toBe(operatorUser()->id)
            ->and(containerOnHand($this->containerA1))->toBe('880.000')
            ->and(containerOnHand($this->containerB1))->toBe('920.000');

        productionPage($this->run)
            ->assertActionHidden('complete')
            ->assertActionVisible(TestAction::make('upload')->table($batch->outputs->first()));
    });

    it('opens the variance modal only when weighed grams differ beyond tolerance', function () {
        pickAll($this->batch, gramsA: 125);

        $page = productionPage($this->run);

        expect($page->instance()->getAction('complete')->shouldOpenModal())->toBeTrue();

        $page
            ->callAction('complete', ['allow_variance' => false])
            ->assertHasFormErrors(['allow_variance']);

        expect($this->batch->fresh()->status)->toBe(BatchStatus::Draft);

        productionPage($this->run)
            ->callAction('complete', ['allow_variance' => true])
            ->assertNotified('Abgeschlossen');

        expect(containerOnHand($this->containerA1))->toBe('875.000');
    });

    it('reports a refused posting instead of failing', function () {
        pickAll($this->batch);
        app(BlockLot::class)->execute($this->containerB1->lot, 'Befund');

        productionPage($this->run)
            ->callAction('complete')
            ->assertNotified('Nicht möglich');

        expect($this->batch->fresh()->status)->not->toBe(BatchStatus::Posted);
    });

    it('reverses a posted mix from the menu', function () {
        pickAll($this->batch);
        productionPage($this->run)->callAction('complete');

        productionPage($this->run)
            ->assertActionVisible('reverse')
            ->assertActionHidden('cancel')
            ->callAction('reverse')
            ->assertNotified('Ansatz storniert');

        expect($this->batch->fresh()->status)->toBe(BatchStatus::Reversed)
            ->and(containerOnHand($this->containerA1))->toBe('1000.000')
            ->and(StockDocument::where('type', StockDocumentType::Reversal->value)->count())->toBe(1);
    });

    it('cancels a mix from the menu', function () {
        productionPage($this->run)
            ->callAction('cancel')
            ->assertNotified('Ansatz abgebrochen')
            ->assertSee('Keine Positionen hinzugefügt');

        expect($this->batch->fresh()->status)->toBe(BatchStatus::Cancelled);
    });
});

describe('separate and joint mixing', function () {
    it('mixes one output separately', function () {
        [$blend100, $blend250] = $this->blend->variants->sortBy('size')->values()->all();
        $batch = app(CreateProductionBatch::class)->execute($this->run, $this->blend, [
            new BatchOutputInput($blend100->id, 2),
            new BatchOutputInput($blend250->id, 1),
        ]);
        $large = $batch->outputs->firstWhere('variant_id', $blend250->id);

        productionPage($this->run)
            ->assertActionVisible(TestAction::make('mixSeparately')->table($large))
            ->callAction(TestAction::make('mixSeparately')->table($large))
            ->assertNotified('Position wird einzeln gemischt');

        $split = ProductionBatch::where('id', '!=', $batch->id)->sole();

        expect($split->outputs->pluck('id')->all())->toBe([$large->id])
            ->and($batch->fresh()->outputs)->toHaveCount(1);
    });

    it('offers joint mixing only with another draft of the same product', function () {
        $first = draftBlendBatch();
        $second = draftBlendBatch(units: 3);

        productionPage($this->run, $first)
            ->assertActionVisible('merge')
            ->callAction('merge', ['source' => $second->id])
            ->assertNotified('Ansätze zusammengeführt');

        expect(ProductionBatch::count())->toBe(1)
            ->and($first->fresh()->outputs->sole()->quantity)->toBe(5);
    });
});

describe('run page', function () {
    it('hides delete once a batch of the run is posted', function () {
        $batch = app(ConfirmBatch::class)->execute(draftBlendBatch());
        app(AllocateContainersToBatch::class)->execute($batch, $this->materialA->id, [new AllocationInput($this->containerA1->id, 120)]);
        app(AllocateContainersToBatch::class)->execute($batch, $this->materialB->id, [new AllocationInput($this->containerB1->id, 80)]);
        app(PostProductionBatch::class)->execute($batch);

        Livewire::test(EditBottle::class, ['record' => $this->run->id])->assertActionHidden('delete');
    });

    it('deletes a run with only draft batches', function () {
        draftBlendBatch();

        Livewire::test(EditBottle::class, ['record' => $this->run->id])->callAction('delete');

        expect(Bottle::find($this->run->id))->toBeNull()
            ->and(ProductionBatch::count())->toBe(0);
    });

    it('edits draft positions inline without duplicating them in the non-draft table', function () {
        [$small, $large] = $this->blend->variants->sortBy('size')->values()->all();
        $singleVariant = $this->single->variants->first();

        // While the run has only drafts (or none), the non-draft table stays hidden.
        expect(BatchesRelationManager::canViewForRecord($this->run, EditBottle::class))->toBeFalse();

        // Add two variants of the same product inline in one save -> merged into one draft batch.
        Livewire::test(EditBottle::class, ['record' => $this->run->id])
            ->fillForm([
                'positions' => [
                    ['variant_id' => $small->id, 'quantity' => 2],
                    ['variant_id' => $large->id, 'quantity' => 1],
                ],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $blendBatch = ProductionBatch::sole();
        expect($blendBatch->status)->toBe(BatchStatus::Draft)
            ->and($blendBatch->outputs()->pluck('quantity', 'variant_id')->all())->toBe([$small->id => 2, $large->id => 1])
            ->and($this->run->fresh()->description)->toBe('Blend A')
            ->and(BatchesRelationManager::canViewForRecord($this->run->fresh(), EditBottle::class))->toBeFalse();

        // Adjust quantities inline and add a second product; still zero duplication below.
        Livewire::test(EditBottle::class, ['record' => $this->run->id])
            ->fillForm([
                'positions' => [
                    ['variant_id' => $small->id, 'quantity' => 4],
                    ['variant_id' => $large->id, 'quantity' => 2],
                    ['variant_id' => $singleVariant->id, 'quantity' => 3],
                ],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($blendBatch->outputs()->pluck('quantity', 'variant_id')->all())->toBe([$small->id => 4, $large->id => 2])
            ->and(ProductionBatch::where('product_id', $this->single->id)->sole()->status)->toBe(BatchStatus::Draft);

        // Once the blend batch is posted, it moves out of the draft repeater into the table below.
        app(ConfirmBatch::class)->execute($blendBatch);
        app(AllocateContainersToBatch::class)->execute($blendBatch, $this->materialA->id, [new AllocationInput($this->containerA1->id, 540)]);
        app(AllocateContainersToBatch::class)->execute($blendBatch, $this->materialB->id, [new AllocationInput($this->containerB1->id, 360)]);
        app(PostProductionBatch::class)->execute($blendBatch);

        $singleBatch = ProductionBatch::where('product_id', $this->single->id)->sole();

        expect(BottleResource::positionsFormState($this->run->fresh()))
            ->toBe([['variant_id' => $singleVariant->id, 'quantity' => 3]])
            ->and(BatchesRelationManager::canViewForRecord($this->run->fresh(), EditBottle::class))->toBeTrue();

        Livewire::test(BatchesRelationManager::class, [
            'ownerRecord' => $this->run->fresh(),
            'pageClass' => EditBottle::class,
        ])
            ->assertCanSeeTableRecords([$blendBatch])
            ->assertCanNotSeeTableRecords([$singleBatch])
            ->assertActionHidden(TestAction::make('cancel')->table($blendBatch))
            ->assertActionVisible(TestAction::make('recipes')->table($blendBatch));
    });

    it('clears a draft position when removed from the inline repeater', function () {
        draftBlendBatch();

        Livewire::test(EditBottle::class, ['record' => $this->run->id])
            ->fillForm(['positions' => []])
            ->call('save')
            ->assertHasNoFormErrors();

        expect(ProductionBatch::count())->toBe(0)
            ->and($this->run->fresh()->description)->toBe('');
    });

    it('creates a run with its positions in one save', function () {
        [$small, $large] = $this->blend->variants->sortBy('size')->values()->all();

        Livewire::test(CreateBottle::class)
            ->fillForm([
                'user_id' => operatorUser()->id,
                'date' => '2026-12-06',
                'positions' => [
                    ['variant_id' => $small->id, 'quantity' => 2],
                    ['variant_id' => $large->id, 'quantity' => 1],
                    ['variant_id' => $this->single->variants->first()->id, 'quantity' => 3],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $run = Bottle::query()->whereDate('date', '2026-12-06')->sole();

        expect($run->batches()->count())->toBe(2)
            ->and($run->batches()->where('product_id', $this->blend->id)->sole()->outputs()->pluck('quantity', 'variant_id')->all())->toBe([$small->id => 2, $large->id => 1])
            ->and($run->description)->toBe('Blend A, Product A');
    });

    it('refuses an empty position without creating the run', function () {
        Livewire::test(CreateBottle::class)
            ->fillForm([
                'user_id' => operatorUser()->id,
                'date' => '2026-12-06',
                'positions' => [['variant_id' => null, 'quantity' => 1]],
            ])
            ->call('create')
            ->assertHasFormErrors(['positions.0.variant_id' => 'required']);

        expect(Bottle::query()->whereDate('date', '2026-12-06')->exists())->toBeFalse();
    });
});
