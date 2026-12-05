<?php

namespace App\Services\Stats;

use App\Domain\Catalog\Models\RecipeLine;
use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\BatchOutput;
use App\Models\RecipeIngredient;
use App\Models\Variant;
use App\Support\Stats\HerbReservation;
use Illuminate\Support\Collection;

/**
 * Raw materials already promised to open orders that haven't been produced yet.
 *
 * Billbee lowers a variant's stock as soon as an order comes in, and the
 * 15-minute order sync copies that stock over, so a negative variant stock is
 * the number of units sold but not yet in stock there. Two kinds of batches
 * sit in between:
 *
 *  - Posted batches whose units are not in Billbee yet have already drawn
 *    their materials from the warehouse, so those units no longer need any.
 *  - Draft, confirmed and in-progress batches have not drawn anything yet,
 *    so their units still need their materials and stay reserved.
 *
 * Orders served from stock are deliberately not counted: their materials were
 * used up when that stock was produced. Calculated live, not in the nightly
 * stats run, so a big order shows up in the reorder table within minutes.
 */
class OpenOrderReservations
{
    /**
     * Reservations keyed by herb id. Herbs with nothing reserved are absent.
     *
     * @return Collection<int, HerbReservation>
     */
    public function perHerb(): Collection
    {
        /** @var array<int, array{grams: float, lines: list<array{variant: string, missing: int, grams: float}>}> $perHerb */
        $perHerb = [];

        $postedNotUploaded = $this->postedNotUploadedUnits();

        $shortVariants = Variant::query()
            ->where('stock', '<', 0)
            ->with(['product.recipeIngredients', 'product.activeRecipeVersion.lines.item.herb'])
            ->get();

        foreach ($shortVariants as $variant) {
            $missing = (int) -$variant->stock - $postedNotUploaded->get($variant->id, 0);

            if ($missing <= 0) {
                continue;
            }

            foreach ($this->recipeShares($variant) as $herbId => $percentage) {
                $grams = $variant->size * ($percentage / 100) * $missing;

                if ($grams <= 0) {
                    continue;
                }

                $perHerb[$herbId]['grams'] = ($perHerb[$herbId]['grams'] ?? 0) + $grams;
                $perHerb[$herbId]['lines'][] = [
                    'variant' => $variant->name,
                    'missing' => $missing,
                    'grams' => round($grams, 1),
                ];
            }
        }

        return collect($perHerb)->map(fn (array $reservation) => new HerbReservation(
            grams: round($reservation['grams'], 1),
            lines: collect($reservation['lines'])->sortByDesc('grams')->values()->all(),
        ));
    }

    /**
     * Units per variant that are produced but not yet in Billbee.
     *
     * @return Collection<int, int> variant id => units
     */
    private function postedNotUploadedUnits(): Collection
    {
        return BatchOutput::query()
            ->join('production_batches', 'production_batches.id', '=', 'batch_outputs.production_batch_id')
            ->where('production_batches.status', BatchStatus::Posted->value)
            ->where('batch_outputs.uploaded_to_external', false)
            ->whereNotNull('batch_outputs.variant_id')
            ->groupBy('batch_outputs.variant_id')
            ->selectRaw('batch_outputs.variant_id as variant_id, SUM(batch_outputs.quantity) as units')
            ->pluck('units', 'variant_id')
            ->map(fn ($units): int => (int) $units);
    }

    /**
     * The variant's recipe as herb id => percentage: the published recipe
     * version, or the legacy recipe for products never published.
     *
     * @return array<int, float>
     */
    private function recipeShares(Variant $variant): array
    {
        $version = $variant->product->activeRecipeVersion;

        if ($version !== null) {
            return $version->lines
                ->filter(fn (RecipeLine $line): bool => $line->item->herb !== null)
                ->mapWithKeys(fn (RecipeLine $line): array => [$line->item->herb->id => (float) $line->percentage])
                ->all();
        }

        return $variant->product->recipeIngredients
            ->mapWithKeys(fn (RecipeIngredient $ingredient): array => [$ingredient->herb_id => (float) $ingredient->percentage])
            ->all();
    }
}
