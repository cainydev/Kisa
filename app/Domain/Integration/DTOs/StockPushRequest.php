<?php

namespace App\Domain\Integration\DTOs;

use App\Domain\Integration\Models\IntegrationOutbox;

/**
 * The outcome of asking to push a batch output's units to the sales system:
 * the outbox entry carrying it, or that it was already uploaded.
 */
readonly class StockPushRequest
{
    public function __construct(
        public ?IntegrationOutbox $entry,
        public bool $alreadyUploaded = false,
    ) {}
}
