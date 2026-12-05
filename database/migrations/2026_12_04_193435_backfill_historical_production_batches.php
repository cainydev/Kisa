<?php

use App\Domain\Production\Services\BackfillHistoricalBatches;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Groups the legacy bottle positions into production batches. The stock
 * ledger is untouched: historical consumption stays on the Phase 2 documents.
 */
return new class extends Migration
{
    public function up(): void
    {
        $report = app(BackfillHistoricalBatches::class)->run();

        Log::info('Historical production batch backfill finished.', $report->toArray());
    }

    /**
     * Remove the batches through the query builder (the models refuse to
     * delete posted batches). Legacy bottle positions are left as they are.
     */
    public function down(): void
    {
        DB::transaction(function (): void {
            DB::table('batch_allocations')->delete();
            DB::table('batch_outputs')->delete();
            DB::table('production_batches')->delete();

            DB::table('number_sequences')->where('key', 'like', 'batch_charge:%')->delete();
        });
    }
};
