<?php

namespace Elcreator\aDolibarr\Mcp\Tools;

use Elcreator\aDolibarr\Mcp\ADolibarrTool;
use Elcreator\aDolibarr\Mcp\Operations;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('adolibarr.lookup')]
#[Description('Read-only. Searches Dolibarr for the value of a mapping: products, thirdparties, bank accounts, payment types, shipping methods or warehouses whose ref or label contains the query. At most 10, each with id, ref and label only; thirdparties made from shop customers or private persons come without a name. The id is what adolibarr.mapping.save takes.')]
#[IsReadOnly]
class LookupTool extends ADolibarrTool
{
    protected function run(Operations $operations, array $args): array
    {
        return $operations->lookup($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()->enum(Operations::LOOKUP_TYPES)->description('What to search: product, thirdparty, bank_account, payment_type, shipping_method or warehouse')->required(),
            'query' => $schema->string()->description('Part of the ref, code or label, such as the SKU; empty lists the first entries'),
            'limit' => $schema->integer()->min(1)->max(10)->description('At most this many, 1 to 10 (default 10)'),
            'connection' => $schema->string()->description('Dolibarr connection id from afina.connection.list; optional when there is only one'),
        ];
    }
}
