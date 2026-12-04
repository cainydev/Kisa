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

#[Description('Create a delivery of herb charges from a supplier in one call: the delivery plus all its bags (each herb resolved by name), then automatically resolve and freeze the supplier\'s organic certificate valid on the delivery date. The goods are received into quarantine until the inbound inspection is released. Reports which certificate was attached, or warns if none covers the date. Every herb must already exist.')]
class CreateDeliveryTool extends Tool
{
    use ResolvesEntities;

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'supplier' => 'required|string',
            'delivered_date' => 'required|date',
            'bags' => 'required|array|min:1',
            'bags.*.herb' => 'required|string',
            'bags.*.charge' => 'required|string|max:255',
            'bags.*.size_grams' => 'required|numeric|min:1',
            'bags.*.bio' => 'nullable|boolean',
            'bags.*.specification' => 'nullable|string|max:255',
            'bags.*.best_before' => 'nullable|date',
        ], [
            'supplier.required' => 'Provide the supplier (shortname, company, or id).',
            'delivered_date.required' => 'Provide the delivery date (YYYY-MM-DD).',
            'bags.required' => 'Provide at least one bag with herb, charge and size_grams.',
            'bags.*.herb.required' => 'Each bag needs a herb name.',
            'bags.*.charge.required' => 'Each bag needs a charge number.',
            'bags.*.size_grams.required' => 'Each bag needs a size in grams.',
        ]);

        $supplier = $this->resolveSupplier($validated['supplier']);
        if ($supplier === null) {
            return Response::error("No supplier found matching \"{$validated['supplier']}\". Use list-suppliers or create-supplier first.");
        }

        // Resolve every herb up-front so we fail before writing anything.
        $resolved = [];
        foreach ($validated['bags'] as $i => $bag) {
            $herb = $this->resolveHerb($bag['herb']);
            if ($herb === null) {
                return Response::error('Bag '.($i + 1).": no herb found matching \"{$bag['herb']}\". Create it with create-herb or check the name.");
            }
            $resolved[$i] = $herb;
        }

        $actor = $request->user() instanceof User ? $request->user() : null;

        try {
            $delivery = app(ReceiveDelivery::class)->execute(
                supplierId: $supplier->id,
                deliveredDate: Carbon::parse($validated['delivered_date']),
                bioInspection: ['approved' => false],
                bags: collect($validated['bags'])
                    ->map(fn (array $bag, int $i): ReceivedContainerInput => new ReceivedContainerInput(
                        itemId: $resolved[$i]->item_id,
                        charge: $bag['charge'],
                        quantity: $bag['size_grams'],
                        bio: $bag['bio'] ?? true,
                        specification: $bag['specification'] ?? '',
                        bestBefore: isset($bag['best_before']) ? Carbon::parse($bag['best_before']) : null,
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

        $bagList = collect($validated['bags'])
            ->map(fn (array $b, int $i): string => "  • {$resolved[$i]->name} — Charge {$b['charge']}, ".Number::kilos($b['size_grams']))
            ->implode("\n");

        $certLine = $certificate !== null
            ? "✓ Zertifikat {$certificate['certificate_number']} ({$certificate['control_body_code']}) automatisch eingefroren."
            : "⚠ Kein gültiges Zertifikat für {$supplier->shortname} zum {$delivery->delivered_date->format('d.m.Y')}. "
                .'Die Lieferung wurde ohne Zertifikat angelegt; es kann später nachgetragen werden.';

        return Response::text(
            "Created delivery #{$delivery->id} from {$supplier->shortname} on {$delivery->delivered_date->format('d.m.Y')} "
            .'with '.count($validated['bags'])." Gebinde:\n{$bagList}\n\n{$certLine}"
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
            'bags' => $schema->array()
                ->description('The herb charges delivered. Each item: {herb (name/id), charge (string), size_grams (number), bio (bool, default true), specification (optional), best_before (YYYY-MM-DD, optional)}.')
                ->required(),
        ];
    }
}
