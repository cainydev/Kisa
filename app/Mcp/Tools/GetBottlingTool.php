<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\DescribesBottlings;
use App\Models\Bottle;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Read a KISA bottling (Abfüllung) by id. Returns positions with quantities, the stored product charge, bottling and upload status, and assigned raw-material bag details. The bag best-before date is a raw-material date.')]
class GetBottlingTool extends Tool
{
    use DescribesBottlings;

    public function handle(Request $request): Response|ResponseFactory
    {
        $input = $request->validate(['bottling_id' => 'required|integer|min:1']);
        $bottle = Bottle::find($input['bottling_id']);

        return $bottle
            ? Response::structured($this->bottlingData($bottle))
            : Response::error('Bottling not found.');
    }

    public function schema(JsonSchema $schema): array
    {
        return ['bottling_id' => $schema->integer()->description('KISA bottling id.')->required()];
    }
}
