<?php

namespace App\Mcp\Tools;

use App\Models\Bottle;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('List recent KISA bottlings (Abfüllungen), optionally for a specific date. Use get-bottling-tool for position, charge and bag details.')]
class ListBottlingsTool extends Tool
{
    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'date' => 'sometimes|date_format:Y-m-d',
            'limit' => 'sometimes|integer|between:1,100',
            'before_id' => 'sometimes|integer|min:1',
        ]);
        $limit = $input['limit'] ?? 25;

        $records = Bottle::query()
            ->with('user')
            ->withCount(['positions', 'positions as uploaded_count' => fn ($query) => $query->where('uploaded', true)])
            ->when(isset($input['date']), fn ($query) => $query->whereDate('date', $input['date']))
            ->when(isset($input['before_id']), fn ($query) => $query->where('id', '<', $input['before_id']))
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get();
        $page = $records->take($limit);

        return Response::structured([
            'bottlings' => $page->map(fn (Bottle $bottle) => [
                'bottling_id' => $bottle->id,
                'date' => $bottle->date->toDateString(),
                'operator' => $bottle->user?->name,
                'position_count' => $bottle->positions_count,
                'finished' => $bottle->positions_count > 0 && $bottle->positions_count === $bottle->uploaded_count,
            ])->all(),
            'next_before_id' => $records->count() > $limit ? $page->last()->id : null,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'date' => $schema->string()->description('Filter by KISA bottling date (YYYY-MM-DD).'),
            'limit' => $schema->integer()->description('Maximum records (1–100, default 25).'),
            'before_id' => $schema->integer()->description('The next_before_id from the preceding response.'),
        ];
    }
}
