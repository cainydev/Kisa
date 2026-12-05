<?php

namespace App\Domain\Reporting\DTOs;

/**
 * One material's Mengenflussrechnung over a period, in its base unit:
 *
 *     closing = opening + receipts − consumption − losses + adjustments
 *
 * shortfall is what left (consumption + losses) beyond what was justified
 * (opening + receipts); surplus is stock that appeared through positive
 * corrections without a receipt. Either beyond the tolerance is flagged.
 */
readonly class MassBalanceRow
{
    public const TOLERANCE = 0.5;

    public function __construct(
        public int $itemId,
        public string $name,
        public float $opening,
        public float $receipts,
        public float $consumption,
        public float $losses,
        public float $adjustments,
        public float $closing,
    ) {}

    public function shortfall(): float
    {
        return round(max($this->consumption + $this->losses - $this->opening - $this->receipts, 0.0), 3);
    }

    /**
     * Grams that appeared through corrections rather than receipts.
     */
    public function unexplainedSurplus(): float
    {
        return round(max($this->adjustments, 0.0), 3);
    }

    public function plausible(): bool
    {
        return $this->anomalies() === [];
    }

    /**
     * @return list<string>
     */
    public function anomalies(): array
    {
        $anomalies = [];

        if ($this->shortfall() > self::TOLERANCE) {
            $anomalies[] = 'Verbrauch und Verlust übersteigen Anfangsbestand und Eingang';
        }

        if ($this->unexplainedSurplus() > self::TOLERANCE) {
            $anomalies[] = 'Mehrmenge durch Korrektur ohne Wareneingang';
        }

        if ($this->closing < -0.0005) {
            $anomalies[] = 'Negativer Endbestand';
        }

        return $anomalies;
    }

    /**
     * @return array{item_id: int, item: string, opening: float, receipts: float, consumption: float, losses: float, adjustments: float, closing: float, shortfall: float, plausible: bool, anomalies: list<string>}
     */
    public function toArray(): array
    {
        return [
            'item_id' => $this->itemId,
            'item' => $this->name,
            'opening' => $this->opening,
            'receipts' => $this->receipts,
            'consumption' => $this->consumption,
            'losses' => $this->losses,
            'adjustments' => $this->adjustments,
            'closing' => $this->closing,
            'shortfall' => $this->shortfall(),
            'plausible' => $this->plausible(),
            'anomalies' => $this->anomalies(),
        ];
    }
}
