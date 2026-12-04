<?php

use App\Domain\Stock\Services\BackfillHistoricalLedger;
use App\Domain\Stock\Support\Thousandths;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Replays all legacy bags into the ledger. The backfill reconciles the whole
 * ledger before it commits and rolls back on any discrepancy.
 */
return new class extends Migration
{
    public function up(): void
    {
        $report = app(BackfillHistoricalLedger::class)->run();

        Log::info('Historical stock ledger backfill finished.', $report->toArray());
    }

    /**
     * Remove the migration's documents through the query builder (the models
     * refuse deletes), then rebuild the balances from whatever entries remain.
     */
    public function down(): void
    {
        DB::transaction(function (): void {
            $documents = DB::table('stock_documents')->where('actor_source', 'migration')->pluck('id');

            foreach ($documents->chunk(500) as $chunk) {
                DB::table('stock_ledger_entries')->whereIn('stock_document_id', $chunk->all())->delete();
            }

            foreach ($documents->chunk(500) as $chunk) {
                DB::table('stock_documents')->whereIn('id', $chunk->all())->delete();
            }

            DB::table('stock_balances')->delete();

            $now = now();
            DB::table('stock_ledger_entries')
                ->join('stock_locations', 'stock_locations.id', '=', 'stock_ledger_entries.location_id')
                ->where('stock_locations.type', 'internal')
                ->groupBy('location_id', 'item_id', 'lot_id', 'bag_id')
                ->select('location_id', 'item_id', 'lot_id', 'bag_id')
                ->selectRaw('SUM(quantity) as total')
                ->get()
                ->each(fn (object $row) => DB::table('stock_balances')->insert([
                    'balance_key' => "{$row->location_id}:{$row->item_id}:".($row->lot_id ?? 0).':'.($row->bag_id ?? 0),
                    'location_id' => $row->location_id,
                    'item_id' => $row->item_id,
                    'lot_id' => $row->lot_id,
                    'bag_id' => $row->bag_id,
                    'quantity_on_hand' => Thousandths::format(Thousandths::parse($row->total ?? 0)),
                    'updated_at' => $now,
                ]));

            if (! DB::table('stock_documents')->exists()) {
                DB::table('number_sequences')->where('key', 'like', 'stock_doc:%')->delete();
            }
        });
    }
};
