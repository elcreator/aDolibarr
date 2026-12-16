<?php

namespace Elcreator\aDolibarr\Mcp\Tools;

use Elcreator\aDolibarr\Mcp\ADolibarrTool;
use Elcreator\aDolibarr\Mcp\Operations;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('adolibarr.status')]
#[Description('Read-only. The Dolibarr connection at a glance: environment and status, whether a key is set (never the key), a live check of Dolibarr (reachable, version, features, API access per domain with error codes such as PERMISSION_DENIED or MODULE_DISABLED), the order export consumer with its pause (paused while Dolibarr is down, reason, next probe) and deliveries by status, and the export settings (paid statuses, auto-validate, tax mode). Start here.')]
#[IsReadOnly]
class StatusTool extends ADolibarrTool
{
    protected function run(Operations $operations, array $args): array
    {
        return $operations->status($args);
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
