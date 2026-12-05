<?php

namespace App\Policies;

/**
 * Stock documents are the accounting ledger: posted once, corrected only by
 * a reversal document, never edited or deleted.
 */
class StockDocumentPolicy extends AppendOnlyPolicy {}
