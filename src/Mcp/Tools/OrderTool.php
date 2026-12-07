<?php

namespace Elcreator\aDolibarr\Mcp\Tools;

use Elcreator\aDolibarr\Mcp\ADolibarrTool;
use Elcreator\aDolibarr\Mcp\Operations;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('adolibarr.order')]
#[Description('Read-only. Where a shop order stands in Dolibarr: state (exported, cancelled, conflict, failed, paused, retrying, pending, awaiting_full_payment, not_seen; paused: Dolibarr is down and pause.next_probe_at says when aFina tries again), the Dolibarr order id, ref and export state, the live Dolibarr status and totals, and its deliveries, newest first (kind export: its payments; kind cancel: its cancelled-and-refunded order events, e.g. ORDER_CANCEL_BLOCKED), with error code, the mapping they wait for and the translated remedy. Use first when the owner says an order is not in Dolibarr.')]
#[IsReadOnly]
class OrderTool extends ADolibarrTool
{
    protected function run(Operations $operations, array $args): array
    {
        return $operations->order($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'order' => $schema->string()->description('Shop order id, such as 1001')->required(),
            'remote' => $schema->boolean()->description('Also read the order from Dolibarr (default true)'),
            'connection' => $schema->string()->description('Dolibarr connection id from afina.connections; optional when there is only one'),
        ];
    }
}
