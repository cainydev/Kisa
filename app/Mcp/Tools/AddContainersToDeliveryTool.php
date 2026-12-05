<?php

namespace App\Mcp\Tools;

use App\Domain\Stock\Actions\AddContainersToDelivery;
use App\Domain\Stock\DTOs\ReceivedContainerInput;
use App\Domain\Stock\Enums\ActorSource;
use App\Mcp\Concerns\ResolvesEntities;
use App\Models\Delivery;
use App\Models\User;
use DomainException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Append one or more containers (Gebinde) to an existing delivery. Each material is resolved by name and must already exist. The containers are received into the warehouse when the delivery is released, otherwise into quarantine.')]
class AddContainersToDeliveryTool extends Tool
{
    use ResolvesEntities;

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'delivery_id' => 'required|integer',
            'containers' => 'required|array|min:1',
            'containers.*.item' => 'required|string',
            'containers.*.charge' => 'required|string|max:255',
            'containers.*.size_grams' => 'required|numeric|min:1',
            'containers.*.bio' => 'nullable|boolean',
            'containers.*.specification' => 'nullable|string|max:255',
            'containers.*.best_before' => 'nullable|date',
        ], [
            'delivery_id.required' => 'Provide the numeric delivery id.',
            'containers.required' => 'Provide at least one container.',
        ]);

        $delivery = Delivery::find($validated['delivery_id']);

        if ($delivery === null) {
            return Response::error("No delivery found with id {$validated['delivery_id']}.");
        }

        $resolved = [];

        foreach ($validated['containers'] as $i => $container) {
            $item = $this->resolveItem($container['item']);

            if ($item === null) {
                return Response::error('Container '.($i + 1).": no material found matching \"{$container['item']}\".");
            }

            $resolved[$i] = $item;
        }

        try {
            app(AddContainersToDelivery::class)->execute(
                $delivery,
                collect($validated['containers'])
                    ->map(fn (array $container, int $i): ReceivedContainerInput => new ReceivedContainerInput(
                        itemId: $resolved[$i]->id,
                        charge: $container['charge'],
                        quantity: $container['size_grams'],
                        bio: $container['bio'] ?? true,
                        specification: $container['specification'] ?? '',
                        bestBefore: isset($container['best_before']) ? Carbon::parse($container['best_before']) : null,
                    ))
                    ->all(),
                $request->user() instanceof User ? $request->user() : null,
                ActorSource::Mcp,
            );
        } catch (DomainException $e) {
            return Response::error($e->getMessage());
        }

        $added = collect($validated['containers'])
            ->map(fn (array $c, int $i): string => "  • {$resolved[$i]->name} — Charge {$c['charge']}")
            ->implode("\n");

        return Response::text('Added '.count($validated['containers'])." Gebinde to delivery #{$delivery->id}:\n{$added}");
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'delivery_id' => $schema->integer()->description('Numeric delivery id.')->required(),
            'containers' => $schema->array()->description('Containers to add, same shape as create-delivery: {item, charge, size_grams, bio?, specification?, best_before?}.')->required(),
        ];
    }
}
