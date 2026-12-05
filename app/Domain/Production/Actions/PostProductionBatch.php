<?php

namespace App\Domain\Production\Actions;

use App\Domain\Catalog\Models\RecipeLine;
use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\BatchAllocation;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Production\Services\BatchLotNumberGenerator;
use App\Domain\Production\Services\LegacyBottlingBridge;
use App\Domain\Stock\DTOs\StockDocumentDraft;
use App\Domain\Stock\DTOs\StockTransferLine;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Models\StockLocation;
use App\Domain\Stock\Services\InventoryLedger;
use App\Domain\Stock\Support\Thousandths;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Finish a batch: book everything it drew in one consumption document and
 * give it its printed lot number. A single material drawn from a single lot
 * keeps the supplier's lot number; anything mixed gets a generated one.
 */
class PostProductionBatch
{
    /** Weighing tolerance per material, in thousandths (0.5 of the base unit). */
    public const TOLERANCE = 500;

    public function __construct(
        private InventoryLedger $ledger,
        private BatchLotNumberGenerator $lotNumbers,
        private LegacyBottlingBridge $bridge,
    ) {}

    /**
     * @throws DomainException when the batch cannot be posted or its materials do not match the recipe
     */
    public function execute(
        ProductionBatch $batch,
        ?User $actor = null,
        ActorSource $actorSource = ActorSource::Ui,
        bool $allowVariance = false,
        ?string $note = null,
    ): ProductionBatch {
        return DB::transaction(function () use ($batch, $actor, $actorSource, $allowVariance, $note): ProductionBatch {
            $batch = ProductionBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();

            if (! $batch->status->canPost()) {
                throw new DomainException("Ein Ansatz im Status „{$batch->status->getLabel()}“ kann nicht gebucht werden.");
            }

            $batch->load(['recipeVersion.lines', 'outputs', 'allocations.lot', 'allocations.bag', 'bottle']);
            $this->assertComplete($batch, $allowVariance);

            $warehouse = StockLocation::byCode(LocationCode::Warehouse)->id;
            $production = StockLocation::byCode(LocationCode::Production)->id;

            $document = $this->ledger->post(new StockDocumentDraft(
                type: StockDocumentType::ProductionIssue,
                occurredAt: $batch->bottle->date,
                lines: $batch->allocations
                    ->sortBy('allocation_key')
                    ->map(fn (BatchAllocation $allocation): StockTransferLine => new StockTransferLine(
                        itemId: $allocation->item_id,
                        quantity: $allocation->getRawOriginal('actual_quantity'),
                        fromLocationId: $warehouse,
                        toLocationId: $production,
                        lotId: $allocation->lot_id,
                        bagId: $allocation->bag_id,
                    ))
                    ->values()
                    ->all(),
                actor: $actor,
                actorSource: $actorSource,
                referenceType: $batch->getMorphClass(),
                referenceId: $batch->id,
                note: $note,
            ));

            $batch->fill([
                ...$this->lotNumberFor($batch),
                'status' => BatchStatus::Posted,
                'consumption_document_id' => $document->id,
                'posted_at' => now(),
                'posted_by' => $actor?->id,
            ])->save();

            $this->bridge->mirrorConsumption($batch);

            return $batch->fresh(['outputs', 'allocations', 'consumptionDocument']);
        });
    }

    private function assertComplete(ProductionBatch $batch, bool $allowVariance): void
    {
        if ($batch->recipeVersion === null) {
            throw new DomainException('Der Ansatz hat kein Rezept.');
        }

        $required = $batch->requiredMaterials();
        $allocated = $batch->allocatedMaterials();

        foreach ($batch->recipeVersion->lines as $line) {
            /** @var RecipeLine $line */
            $drawn = $allocated[$line->item_id] ?? 0;

            if ($drawn <= 0) {
                throw new DomainException("Für Rohstoff #{$line->item_id} ist kein Gebinde zugewiesen.");
            }

            if (! $allowVariance && abs($drawn - $required[$line->item_id]) > self::TOLERANCE) {
                throw new DomainException(
                    "Rohstoff #{$line->item_id}: benötigt ".Thousandths::format($required[$line->item_id])
                    .', zugewiesen '.Thousandths::format($drawn).'.'
                );
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function lotNumberFor(ProductionBatch $batch): array
    {
        $lots = $batch->allocations->pluck('lot')->unique('id')->values();

        if ($batch->recipeVersion->lines->count() === 1 && $lots->count() === 1) {
            return [
                'printed_lot_number' => $lots->first()->supplier_lot_number,
                'is_generated_lot_number' => false,
                'generated_lot_number' => null,
                'provenance_lot_id' => $lots->first()->id,
            ];
        }

        $generated = $this->lotNumbers->nextForDate($batch->bottle->date);

        return [
            'printed_lot_number' => $generated,
            'is_generated_lot_number' => true,
            'generated_lot_number' => $generated,
            'provenance_lot_id' => null,
        ];
    }
}
