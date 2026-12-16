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

#[Name('adolibarr.export.retry')]
#[Description('Queue the export of one shop order to Dolibarr again: redelivers its latest dead delivery with a fresh attempt budget (the export never creates a second Dolibarr order). Fix the cause first (adolibarr.mapping.save, the connection, the Dolibarr order). A delivery that is still waiting, or an order already exported or not fully paid, is answered as it is. Recorded with the manager and reason.')]
#[IsDestructive(false)]
class ExportRetryTool extends ADolibarrTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->exportRetry($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'order' => $schema->string()->description('Shop order id, such as 1001')->required(),
            'reason' => $schema->string()->description('Why, in the owner\'s words; kept in the audit trail')->required(),
            'connection' => $schema->string()->description('Dolibarr connection id from afina.connection.list; optional when there is only one'),
        ];
    }
}
