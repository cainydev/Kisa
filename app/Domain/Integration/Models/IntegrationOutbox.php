<?php

namespace App\Domain\Integration\Models;

use App\Domain\Integration\Enums\OutboxStatus;
use Illuminate\Database\Eloquent\Model;

/**
 * One message to an external system, written in the same transaction as the
 * change it reports and delivered afterwards by a queued worker. The
 * idempotency key makes sure one change is never queued twice.
 */
class IntegrationOutbox extends Model
{
    public const TYPE_BILLBEE_STOCK_PUSH = 'billbee_stock_push';

    protected $table = 'integration_outbox';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => OutboxStatus::class,
            'payload' => 'array',
            'attempts' => 'integer',
            'available_at' => 'immutable_datetime',
            'processed_at' => 'immutable_datetime',
        ];
    }

    public static function stockPushKey(int $batchOutputId): string
    {
        return "billbee:stock-push:output:{$batchOutputId}";
    }

    public static function forBatchOutput(int $batchOutputId): ?self
    {
        return self::query()->where('idempotency_key', self::stockPushKey($batchOutputId))->first();
    }
}
