<?php

namespace Elcreator\aDolibarr\Mcp\Tools;

use Elcreator\aDolibarr\Mcp\ADolibarrTool;
use Elcreator\aDolibarr\Mcp\Operations;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('adolibarr.order')]
#[Description('Read-only. Where a shop order stands in Dolibarr: state (exported, cancelled, conflict, failed, paused, retrying, pending, awaiting_full_payment, awaiting_payment_record, parked, not_seen; paused: Dolibarr is down and pause.next_probe_at says when aFina tries again; awaiting_payment_record: the shop has not recorded the payment yet, the delivery waits for free and wakes when the shop order is updated; parked: another wait for a known condition, see the delivery park), the Dolibarr order id, ref and export state, the live Dolibarr status and totals, line_check (its lines now against what was sent: matches, conflicts by line and field, and the fields that could not be verified; null when not compared), and its deliveries, newest first (kind export: its payments; kind cancel: its cancelled-and-refunded order events, e.g. ORDER_CANCEL_BLOCKED), with error code, the mapping they wait for, the translated remedy and, while parked, the aFina park (code, reason, waits_for, since, until) and next_at, its next check. Use first when the owner says an order is not in Dolibarr.')]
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
            'connection' => $schema->string()->description('Dolibarr connection id from afina.connection.list; optional when there is only one'),
        ];
    }
}
