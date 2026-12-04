<?php

namespace App\Domain\Stock\DTOs;

use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Models\User;
use Carbon\CarbonInterface;

/**
 * Everything needed to post one stock document.
 */
readonly class StockDocumentDraft
{
    /**
     * @param  list<StockTransferLine>  $lines
     */
    public function __construct(
        public StockDocumentType $type,
        public CarbonInterface $occurredAt,
        public array $lines,
        public ?StockMovementReason $reason = null,
        public ?User $actor = null,
        public ActorSource $actorSource = ActorSource::Ui,
        public ?string $referenceType = null,
        public ?int $referenceId = null,
        public ?string $note = null,
        public ?int $reversesDocumentId = null,
    ) {}
}
