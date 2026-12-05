<?php

namespace App\Domain\Traceability\DTOs;

use Carbon\CarbonImmutable;

/**
 * What to trace: an anchor (a lot number, or one entity by id) and an
 * optional date window narrowing deliveries and production runs.
 */
readonly class TraceQuery
{
    public const TYPES = ['charge', 'item', 'product', 'variant', 'delivery', 'supplier', 'container', 'batch', 'run'];

    /** Anchor names of earlier links, still accepted. */
    public const ALIASES = ['bag' => 'container', 'filling' => 'batch'];

    public string $type;

    public ?CarbonImmutable $from;

    public ?CarbonImmutable $to;

    public function __construct(
        string $type,
        public ?string $charge = null,
        public ?int $entityId = null,
        ?string $from = null,
        ?string $to = null,
    ) {
        $this->type = self::normalizeType($type);
        $this->from = filled($from) ? CarbonImmutable::parse($from)->startOfDay() : null;
        $this->to = filled($to) ? CarbonImmutable::parse($to)->endOfDay() : null;
    }

    public static function normalizeType(string $type): string
    {
        $type = self::ALIASES[$type] ?? $type;

        return in_array($type, self::TYPES, true) ? $type : 'charge';
    }

    public function hasSubject(): bool
    {
        return $this->type === 'charge' ? filled($this->charge) : $this->entityId !== null;
    }

    public function hasWindow(): bool
    {
        return $this->from !== null || $this->to !== null;
    }
}
