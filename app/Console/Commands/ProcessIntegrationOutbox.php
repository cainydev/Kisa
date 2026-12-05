<?php

namespace App\Console\Commands;

use App\Domain\Integration\Enums\OutboxStatus;
use App\Domain\Integration\Models\IntegrationOutbox;
use App\Jobs\ProcessBillbeeOutboxEntry;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;

/**
 * Safety net for the outbox: dispatches pending entries that are due (e.g.
 * after a lost job or a rate-limit pause) and flags entries stuck in sending,
 * which may or may not have reached Billbee, for review instead of resending.
 */
class ProcessIntegrationOutbox extends Command implements Isolatable
{
    protected $signature = 'outbox:process {--stale-minutes=15 : Minutes after which a sending entry counts as stuck}';

    protected $description = 'Dispatches due outbox entries and flags stuck ones for review';

    public function handle(): int
    {
        $stuck = IntegrationOutbox::query()
            ->where('status', OutboxStatus::Processing->value)
            ->where('updated_at', '<', now()->subMinutes((int) $this->option('stale-minutes')))
            ->update([
                'status' => OutboxStatus::NeedsReview->value,
                'last_error' => 'Die Übertragung blieb hängen; unklar, ob Billbee sie erhalten hat.',
                'updated_at' => now(),
            ]);

        $due = IntegrationOutbox::query()
            ->where('status', OutboxStatus::Pending->value)
            ->where('type', IntegrationOutbox::TYPE_BILLBEE_STOCK_PUSH)
            ->where(fn ($query) => $query->whereNull('available_at')->orWhere('available_at', '<=', now()))
            ->orderBy('id')
            ->pluck('id');

        $due->each(fn (int $id) => ProcessBillbeeOutboxEntry::dispatch($id));

        $this->components->info("Dispatched {$due->count()} due entries, flagged {$stuck} stuck entries for review.");

        return self::SUCCESS;
    }
}
