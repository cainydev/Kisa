<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\DescribesBottlings;
use App\Models\Bag;
use App\Models\BottlePosition;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[IsIdempotent]
#[Description('Update the pack count and/or replace the complete list of assigned raw-material bag ids on a KISA bottling position. Omit bag_ids to preserve assignments. An empty list clears assignments. Each recipe herb can have one bag. Uploaded positions cannot be changed through this tool.')]
class UpdateBottlingPositionTool extends Tool
{
    use DescribesBottlings;

    public function handle(Request $request): Response|ResponseFactory
    {
        $input = $request->validate([
            'position_id' => 'required|integer|min:1',
            'count' => 'sometimes|required|integer|between:1,2147483647',
            'bag_ids' => 'sometimes|array|list|max:100',
            'bag_ids.*' => 'required|integer|min:1|distinct',
        ]);
        if (! isset($input['count']) && ! array_key_exists('bag_ids', $input)) {
            return Response::error('Provide count, bag_ids, or both.');
        }

        return DB::transaction(function () use ($input): Response|ResponseFactory {
            $position = BottlePosition::query()->lockForUpdate()->find($input['position_id']);
            if (! $position) {
                return Response::error('Bottling position not found.');
            }
            if ($position->uploaded) {
                return Response::error('This position has already been uploaded to stock.');
            }

            $count = (int) ($input['count'] ?? $position->count);
            $bagIds = array_key_exists('bag_ids', $input)
                ? $input['bag_ids']
                : $position->ingredients()->pluck('bag_id')->all();
            $bags = Bag::query()->whereKey($bagIds)->orderBy('id')->lockForUpdate()->get();
            if ($bags->count() !== count($bagIds)) {
                return Response::error('A selected bag is unknown or has been discarded.');
            }
            if ($bags->pluck('herb_id')->unique()->count() !== $bags->count()) {
                return Response::error('Select at most one bag per recipe herb.');
            }

            $recipe = $position->variant->product->recipeIngredients->keyBy('herb_id');
            $amounts = [];
            foreach ($bags as $bag) {
                $ingredient = $recipe->get($bag->herb_id);
                if (! $ingredient) {
                    return Response::error("Bag #{$bag->id} does not contain a herb in the recipe.");
                }
                $amount = round($position->variant->size * $count * ($ingredient->percentage / 100), 2);
                $usedElsewhere = $bag->ingredients()
                    ->where('bottle_position_id', '<>', $position->id)
                    ->lockForUpdate()
                    ->pluck('amount')
                    ->sum();
                $remaining = round($bag->size - $usedElsewhere, 2);
                if ($remaining < $amount) {
                    return Response::error("Bag #{$bag->id} has {$remaining} g left for this position, which needs {$amount} g.");
                }
                $amounts[$bag->id] = $amount;
            }

            $position->ingredients()->whereNotIn('herb_id', $bags->pluck('herb_id'))->delete();
            $position->update(['count' => $count]);
            foreach ($bags as $bag) {
                $position->ingredients()->updateOrCreate(
                    ['herb_id' => $bag->herb_id],
                    ['bag_id' => $bag->id, 'amount' => $amounts[$bag->id]],
                );
            }
            $position->refresh();
            if ($recipe->count() === 1) {
                $position->update(['charge' => $position->getCharge()]);
            }

            return Response::structured($this->positionData($position));
        }, attempts: 3);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'position_id' => $schema->integer()->description('KISA bottling position id.')->required(),
            'count' => $schema->integer()->description('Number of packs (positive integer).'),
            'bag_ids' => $schema->array()
                ->items($schema->integer())
                ->description('Complete replacement list of bag ids. Omit to keep existing choices, or pass [] to clear assignments.'),
        ];
    }
}
