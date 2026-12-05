<?php

namespace App\Mcp\Tools;

use App\Domain\Stock\Actions\ReceiveDelivery;
use App\Domain\Stock\DTOs\ReceivedContainerInput;
use App\Domain\Stock\Enums\ActorSource;
use App\Mcp\Concerns\ResolvesEntities;
use App\Models\User;
use DomainException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Number;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Create a delivery from a supplier in one call: the delivery plus all its containers (Gebinde; each material resolved by name), then automatically resolve and freeze the supplier\'s organic certificate valid on the delivery date. The goods are received into quarantine until the inbound inspection is released. Reports which certificate was attached, or warns if none covers the date. Every material must already exist.')]
class CreateDeliveryTool extends Tool
{
    use ResolvesEntities;

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'supplier' => 'required|string',
            'delivered_date' => 'required|date',
            'containers' => 'required|array|min:1',
            'containers.*.item' => 'required|string',
            'containers.*.charge' => 'required|string|max:255',
            'containers.*.size_grams' => 'required|numeric|min:1',
            'containers.*.bio' => 'nullable|boolean',
            'containers.*.specification' => 'nullable|string|max:255',
            'containers.*.best_before' => 'nullable|date',
        ], [
            'supplier.required' => 'Provide the supplier (shortname, company, or id).',
            'delivered_date.required' => 'Provide the delivery date (YYYY-MM-DD).',
            'containers.required' => 'Provide at least one container with item, charge and size_grams.',
            'containers.*.item.required' => 'Each container needs a material name.',
            'containers.*.charge.required' => 'Each container needs a lot number.',
            'containers.*.size_grams.required' => 'Each container needs a size in grams.',
        ]);

        $supplier = $this->resolveSupplier($validated['supplier']);
        if ($supplier === null) {
            return Response::error("No supplier found matching \"{$validated['supplier']}\". Use list-suppliers or create-supplier first.");
        }

        // Resolve every material up-front so we fail before writing anything.
        $resolved = [];
        foreach ($validated['containers'] as $i => $container) {
            $item = $this->resolveItem($container['item']);
            if ($item === null) {
                return Response::error('Container '.($i + 1).": no material found matching \"{$container['item']}\". Create it with create-item or check the name.");
            }
            $resolved[$i] = $item;
        }

        $actor = $request->user() instanceof User ? $request->user() : null;

        try {
            $delivery = app(ReceiveDelivery::class)->execute(
                supplierId: $supplier->id,
                deliveredDate: Carbon::parse($validated['delivered_date']),
                bioInspection: ['approved' => false],
                containers: collect($validated['containers'])
                    ->map(fn (array $container, int $i): ReceivedContainerInput => new ReceivedContainerInput(
                        itemId: $resolved[$i]->id,
                        charge: $container['charge'],
                        quantity: $container['size_grams'],
                        bio: $container['bio'] ?? true,
                        specification: $container['specification'] ?? '',
                        bestBefore: isset($container['best_before']) ? Carbon::parse($container['best_before']) : null,
                    ))
                    ->all(),
                recipientUserId: $actor?->id ?? User::query()->orderBy('id')->value('id'),
                actor: $actor,
                actorSource: ActorSource::Mcp,
            );
        } catch (DomainException $e) {
            return Response::error($e->getMessage());
        }

        $certificate = $delivery->certificateSummary();

        $containerList = collect($validated['containers'])
            ->map(fn (array $c, int $i): string => "  • {$resolved[$i]->name} — Charge {$c['charge']}, ".Number::kilos($c['size_grams']))
            ->implode("\n");

        $certLine = $certificate !== null
            ? "✓ Zertifikat {$certificate['certificate_number']} ({$certificate['control_body_code']}) automatisch eingefroren."
            : "⚠ Kein gültiges Zertifikat für {$supplier->shortname} zum {$delivery->delivered_date->format('d.m.Y')}. "
                .'Die Lieferung wurde ohne Zertifikat angelegt; es kann später nachgetragen werden.';

        return Response::text(
            "Created delivery #{$delivery->id} from {$supplier->shortname} on {$delivery->delivered_date->format('d.m.Y')} "
            .'with '.count($validated['containers'])." Gebinde:\n{$containerList}\n\n{$certLine}"
        );
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'supplier' => $schema->string()->description('Supplier shortname, company, or id.')->required(),
            'delivered_date' => $schema->string()->description('Delivery date (YYYY-MM-DD). The certificate valid on this date is frozen onto the delivery.')->required(),
            'containers' => $schema->array()
                ->description('The containers delivered. Each: {item (material name/id), charge (lot number), size_grams (number), bio (bool, default true), specification (optional), best_before (YYYY-MM-DD, optional)}.')
                ->required(),
        ];
    }
}
