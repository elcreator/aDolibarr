<?php

namespace Elcreator\aDolibarr\Mcp\Tools;

use Elcreator\aDolibarr\Mcp\ADolibarrTool;
use Elcreator\aDolibarr\Mcp\Operations;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('adolibarr.mapping.save')]
#[Description('Create or replace one mapping the order export reads, such as a product SKU to a Dolibarr product id (domains product_sku, voucher_product, voucher_use, payment_method, shipping_method, warehouse: a Dolibarr id from adolibarr.lookup; tax_rate: a percent; tax_code: a percent or {"rate", "vat_src_code"}; voucher_treatment: what a person decided about one gift card payment, the aFina payment id as the key and single_purpose, multi_purpose, promotional, customer_credit or returned as the value, only as the user or accountant decided it). Replacing needs expected_revision from afina.mapping.list. Dead deliveries that failed on this key are redelivered; the answer says how many.')]
class MappingSaveTool extends ADolibarrTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->mappingSave($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'domain' => $schema->string()->enum(array_keys(Operations::DOMAIN_LOOKUP))->description('Mapping domain, such as product_sku')->required(),
            'key' => $schema->string()->description('Source key: the SKU, payment method code, shipping method, country (ISO2) or *')->required(),
            'value' => $schema->string()->description('The Dolibarr id, the rate or the treatment; JSON text when json=true')->required(),
            'json' => $schema->boolean()->description('Treat value as JSON text, such as {"id": 12, "vat_src_code": "MPV"}'),
            'expected_revision' => $schema->integer()->description('Current revision when replacing an existing mapping'),
            'reason' => $schema->string()->description('Why, in the owner\'s words; kept in the audit trail')->required(),
            'connection' => $schema->string()->description('Dolibarr connection id from afina.connection.list; optional when there is only one'),
        ];
    }
}
