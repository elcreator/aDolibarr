<?php

namespace Elcreator\aDolibarr\Mcp\Tools;

use Elcreator\aDolibarr\Mcp\ADolibarrTool;
use Elcreator\aDolibarr\Mcp\Operations;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('adolibarr.unmapped')]
#[Description('Read-only. Mappings the order export is waiting for: product SKUs, gift card products, the use of gift cards (voucher_use), decisions about gift card payments (voucher_treatment), payment methods, shipping methods, tax rates and codes, the warehouse. Each with the error code, how many dead and retrying deliveries wait, sample shop order ids, whether it is mapped now, and which adolibarr.lookup type finds the Dolibarr value (none for tax rates, tax codes and voucher_treatment).')]
#[IsReadOnly]
class UnmappedTool extends ADolibarrTool
{
    protected function run(Operations $operations, array $args): array
    {
        return $operations->unmapped($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'connection' => $schema->string()->description('Dolibarr connection id from afina.connection.list; optional when there is only one'),
        ];
    }
}
