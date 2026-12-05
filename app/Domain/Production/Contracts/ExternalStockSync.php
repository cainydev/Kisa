<?php

namespace App\Domain\Production\Contracts;

use App\Domain\Production\Models\ProductionBatch;

/**
 * What production needs to know about pushing finished units to an external
 * sales system, without depending on how that push works.
 */
interface ExternalStockSync
{
    /**
     * Why the batch's units may already be in the external system and the
     * batch must therefore not be reversed; null when nothing was sent.
     */
    public function reversalBlocker(ProductionBatch $batch): ?string;
}
