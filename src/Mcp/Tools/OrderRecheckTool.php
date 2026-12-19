<?php

namespace Elcreator\aDolibarr\Mcp\Tools;

use Elcreator\aDolibarr\Mcp\ADolibarrTool;
use Elcreator\aDolibarr\Mcp\Operations;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('adolibarr.order.recheck')]
#[Description('Read the Dolibarr order of one completed export now and compare it with what was exported: after somebody changed or repaired it in Dolibarr. Nothing is written to Dolibarr. A difference opens a review in aFina, where a person decides; one that is gone closes its review. missing means proven deleted; failure says why it could not be read, which is no statement about the order.')]
#[IsDestructive(false)]
class OrderRecheckTool extends ADolibarrTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->orderRecheck($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'order' => $schema->string()->description('Shop order id, such as 1001')->required(),
            'connection' => $schema->string()->description('Dolibarr connection id from afina.connection.list; optional when there is only one'),
        ];
    }
}
