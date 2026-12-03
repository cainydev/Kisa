<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\DescribesBottlings;
use App\Models\Bottle;
use App\Models\User;
use App\Models\Variant;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[IsDestructive(false)]
#[IsIdempotent]
#[Description('Create a KISA bottling (Abfüllung) and all its positions in one transaction. Each position uses an exact SKU or a variant id. Reuse the same request UUID and inputs on retries. Positions start without raw-material bag assignments or uploaded stock.')]
class CreateBottlingTool extends Tool
{
    use DescribesBottlings;

    public function handle(Request $request): Response|ResponseFactory
    {
        $input = $request->validate([
            'request_id' => 'required|uuid',
            'date' => 'required|date_format:Y-m-d',
            'user_id' => 'sometimes|integer|min:1|exists:users,id',
            'positions' => 'required|array|list|min:1|max:100',
            'positions.*' => 'required|array:sku,variant_id,count',
            'positions.*.sku' => 'sometimes|required|string|max:255',
            'positions.*.variant_id' => 'sometimes|required|integer|min:1',
            'positions.*.count' => 'required|integer|between:1,2147483647',
        ]);
        $userId = isset($input['user_id']) ? (int) $input['user_id'] : auth()->id();
        if ($userId === null || ! User::whereKey($userId)->exists()) {
            return Response::error('Provide an existing operator user_id when running without an authenticated user.');
        }

        $positions = [];
        foreach ($input['positions'] as $index => $line) {
            if (isset($line['sku']) === isset($line['variant_id'])) {
                return Response::error('Provide exactly one SKU or variant_id for position '.($index + 1).'.');
            }
            if (isset($line['variant_id'])) {
                $variant = Variant::find($line['variant_id']);
            } else {
                $matches = Variant::whereRaw('LOWER(sku) = ?', [mb_strtolower(trim($line['sku']))])->limit(2)->get();
                if ($matches->count() > 1) {
                    return Response::error('Ambiguous SKU at position '.($index + 1).'. Use the numeric variant_id.');
                }
                $variant = $matches->first();
            }
            if (! $variant) {
                return Response::error('Variant not found for position '.($index + 1).'. No bottling was created.');
            }
            $positions[] = ['variant_id' => $variant->id, 'count' => (int) $line['count']];
        }

        $fingerprint = hash('sha256', json_encode([(int) $userId, $input['date'], $positions], JSON_THROW_ON_ERROR));
        $bottle = DB::transaction(function () use ($input, $userId, $positions, $fingerprint) {
            $bottle = Bottle::query()->createOrFirst(
                ['mcp_request_id' => strtolower($input['request_id'])],
                ['date' => $input['date'], 'user_id' => $userId, 'mcp_request_hash' => $fingerprint],
            );
            if ($bottle->mcp_request_hash !== $fingerprint) {
                return null;
            }
            if ($bottle->wasRecentlyCreated) {
                $bottle->positions()->createMany($positions);
                $bottle->update(['description' => $bottle->generateDescription()]);
            }

            return $bottle;
        });

        return $bottle
            ? Response::structured($this->bottlingData($bottle) + ['created' => $bottle->wasRecentlyCreated])
            : Response::error('This request_id already belongs to a different bottling request.');
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'request_id' => $schema->string()->description('Request UUID. Reuse it for retries with the same inputs.')->required(),
            'date' => $schema->string()->description('Bottling date (YYYY-MM-DD).')->required(),
            'user_id' => $schema->integer()->description('Operator id. Defaults to the authenticated user.'),
            'positions' => $schema->array()->items($schema->object([
                'sku' => $schema->string()->description('Exact KISA SKU.'),
                'variant_id' => $schema->integer()->description('Numeric variant id as an alternative to SKU.'),
                'count' => $schema->integer()->description('Number of packs (positive integer).')->required(),
            ]))->required(),
        ];
    }
}
