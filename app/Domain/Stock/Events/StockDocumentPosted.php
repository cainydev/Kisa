<?php

namespace App\Domain\Stock\Events;

use App\Domain\Stock\Models\StockDocument;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Raised whenever the inventory ledger posts a stock document (including
 * reversals). Listeners that react asynchronously should schedule work with
 * ->afterCommit() so rolled-back outer transactions never trigger side effects.
 */
class StockDocumentPosted
{
    use Dispatchable;

    public function __construct(public StockDocument $document) {}
}
