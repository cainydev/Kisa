<?php

namespace App\Domain\Production\Actions;

use App\Domain\Production\Contracts\ExternalStockSync;
use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Production\Services\LegacyBottlingBridge;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Services\InventoryLedger;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Storno of a posted batch: its consumption document is reversed, putting
 * every gram back into the containers it came from.
 */
class ReverseProductionBatch
{
    public function __construct(
        private InventoryLedger $ledger,
        private LegacyBottlingBridge $bridge,
        private ExternalStockSync $externalStock,
    ) {}

    public function execute(
        ProductionBatch $batch,
        ?User $actor = null,
        ActorSource $actorSource = ActorSource::Ui,
        ?string $note = null,
        bool $allowSyncedOutputs = false,
    ): ProductionBatch {
        return DB::transaction(function () use ($batch, $actor, $actorSource, $note, $allowSyncedOutputs): ProductionBatch {
            $batch = ProductionBatch::query()->whereKey($batch->id)->lockForUpdate()->with('consumptionDocument')->firstOrFail();

            if ($batch->status !== BatchStatus::Posted || $batch->consumption_document_id === null) {
                throw new DomainException('Nur ein gebuchter Ansatz mit Verbrauchsbeleg kann storniert werden.');
            }

            // Units that were, or may have been, added to the external stock must
            // be taken back there first.
            $blocker = $allowSyncedOutputs ? null : $this->externalStock->reversalBlocker($batch);

            if ($blocker !== null) {
                throw new DomainException($blocker);
            }

            $reversal = $this->ledger->reverse($batch->consumptionDocument, $actor, $actorSource, $note);

            $batch->update(['status' => BatchStatus::Reversed, 'reversal_document_id' => $reversal->id]);

            $this->bridge->forgetConsumption($batch);

            return $batch->fresh(['reversalDocument']);
        });
    }
}
