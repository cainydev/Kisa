<?php

namespace App\Jobs;

use App\Domain\Integration\Enums\OutboxStatus;
use App\Domain\Integration\Models\IntegrationOutbox;
use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\BatchOutput;
use App\Facades\Billbee;
use App\Services\Billbee\BillbeeProductLookup;
use App\Services\Billbee\SyncVariantStock;
use BillbeeDe\BillbeeAPI\Exception\ApiException;
use BillbeeDe\BillbeeAPI\Exception\AuthenticationException;
use BillbeeDe\BillbeeAPI\Exception\NotFoundException;
use BillbeeDe\BillbeeAPI\Exception\RateLimitException;
use BillbeeDe\BillbeeAPI\Exception\ValidationException;
use BillbeeDe\BillbeeAPI\Model\Product;
use BillbeeDe\BillbeeAPI\Model\Stock;
use BillbeeDe\BillbeeAPI\Model\StockUpdateResult;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Delivers one Billbee stock push from the outbox. Claims the entry in a short
 * transaction, talks to Billbee outside of any transaction, then records the
 * outcome. A push Billbee may have applied is never resent automatically: it
 * waits for a person to review it.
 */
class ProcessBillbeeOutboxEntry implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $entryId) {}

    /**
     * Rate-limit releases may repeat for a while; give up after a day.
     */
    public function retryUntil(): CarbonInterface
    {
        return now()->addDay();
    }

    public function handle(BillbeeProductLookup $lookup, SyncVariantStock $syncStock): void
    {
        $entry = $this->claim();

        if ($entry === null) {
            return;
        }

        $output = BatchOutput::with(['variant', 'batch', 'legacyPosition'])->find($entry->payload['batch_output_id'] ?? null);
        $problem = $this->preconditionProblem($output);

        if ($problem !== null) {
            $this->settle($entry, OutboxStatus::Failed, $problem);

            return;
        }

        try {
            $product = $lookup->forVariant($output->variant);
        } catch (RateLimitException $e) {
            $this->retryLater($entry, $e);

            return;
        } catch (Throwable $e) {
            // Nothing was written to Billbee yet, so this is safe to retry.
            $this->settle($entry, OutboxStatus::Failed, 'Billbee-Produkt konnte nicht abgefragt werden: '.$e->getMessage());

            return;
        }

        if ($product === null || blank($product->sku)) {
            $this->settle($entry, OutboxStatus::Failed, "Kein Billbee-Produkt mit der SKU „{$output->variant->sku}“ gefunden.");

            return;
        }

        try {
            $result = Billbee::products()->updateStock($this->stockFor($product, $output));
        } catch (RateLimitException $e) {
            $this->retryLater($entry, $e);

            return;
        } catch (ValidationException|AuthenticationException|NotFoundException|ApiException $e) {
            // Billbee answered and refused the change.
            $this->settle($entry, OutboxStatus::Failed, 'Billbee hat die Einlagerung abgelehnt: '.$e->getMessage());

            return;
        } catch (Throwable $e) {
            // A lost connection, server error or unreadable answer: Billbee may
            // have applied the change, so it must not be sent again blindly.
            $this->settle($entry, OutboxStatus::NeedsReview, 'Unklar, ob Billbee die Einlagerung übernommen hat: '.$e->getMessage());

            return;
        }

        $this->recordSuccess($entry, $output, $product, $result, $syncStock);
    }

    /**
     * Take a due, pending entry and mark it as being sent.
     */
    private function claim(): ?IntegrationOutbox
    {
        return DB::transaction(function (): ?IntegrationOutbox {
            $entry = IntegrationOutbox::query()->whereKey($this->entryId)->lockForUpdate()->first();

            if ($entry === null || $entry->status !== OutboxStatus::Pending || $entry->available_at?->isFuture()) {
                return null;
            }

            $entry->update(['status' => OutboxStatus::Processing, 'attempts' => $entry->attempts + 1]);

            return $entry;
        });
    }

    private function preconditionProblem(?BatchOutput $output): ?string
    {
        return match (true) {
            $output === null => 'Die Position zur Einlagerung existiert nicht mehr.',
            $output->variant === null => 'Die Position hat keine Variante.',
            $output->batch->status !== BatchStatus::Posted => 'Der Ansatz ist nicht (mehr) gebucht.',
            blank($output->batch->printed_lot_number) => 'Der Ansatz hat keine Charge.',
            blank($output->variant->sku) && blank($output->variant->billbee_id) => 'Die Variante hat weder SKU noch Billbee-ID.',
            default => null,
        };
    }

    private function stockFor(Product $product, BatchOutput $output): Stock
    {
        $stock = Stock::fromProduct($product);
        $stock->deltaQuantity = $output->quantity;
        $stock->newQuantity = ($stock->oldQuantity ?? 0) + $output->quantity;
        $stock->reason = "Einlagerung {$output->batch->printed_lot_number}";

        return $stock;
    }

    private function recordSuccess(
        IntegrationOutbox $entry,
        BatchOutput $output,
        Product $product,
        StockUpdateResult $result,
        SyncVariantStock $syncStock,
    ): void {
        DB::transaction(function () use ($entry, $output, $product, $result, $syncStock): void {
            $syncStock->apply(
                $output->variant,
                $result->currentStock ?? (($product->stockCurrent ?? 0) + $output->quantity),
                $product->id,
                $product->ean,
            );

            $output->update(['uploaded_to_external' => true]);
            $output->legacyPosition?->updateQuietly(['uploaded' => true]);

            $entry->update([
                'status' => OutboxStatus::Succeeded,
                'processed_at' => now(),
                'last_error' => null,
            ]);
        });
    }

    /**
     * Billbee asked to slow down: requeue the entry for later without sleeping.
     */
    private function retryLater(IntegrationOutbox $entry, RateLimitException $e): void
    {
        $delay = max(1, (int) ($e->retryAfter ?? 5));

        $entry->update([
            'status' => OutboxStatus::Pending,
            'available_at' => now()->addSeconds($delay),
            'last_error' => 'Billbee-Anfragelimit erreicht, neuer Versuch folgt.',
        ]);

        $this->release($delay);
    }

    private function settle(IntegrationOutbox $entry, OutboxStatus $status, string $error): void
    {
        $entry->update(['status' => $status, 'last_error' => $error]);
    }
}
