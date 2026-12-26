<?php

require_once __DIR__ . '/../mcp.php';

use AfinaTests\Mcp\SchemaRecorder;
use Carbon\Carbon;
use Elcreator\aDolibarr\aDolibarrServiceProvider;
use Elcreator\aDolibarr\Mcp\ADolibarrTool;
use Elcreator\aDolibarr\Mcp\Operations;
use Elcreator\aDolibarr\Mcp\ToolProvider;
use Elcreator\aDolibarr\Mcp\Tools;
use Elcreator\aDolibarr\Orders\ADolibarrSubscriber;
use Elcreator\aDolibarr\Orders\DolibarrOrderDraft;
use Elcreator\aDolibarr\Orders\LineBaseline;
use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Mappings\MappingChange;
use Elcreator\aFina\Mappings\MappingQuery;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Mcp\Compat;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\DestructiveSite;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use EvolutionCMS\eMCP\Services\ToolRegistry;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Server\Attributes\Name;

const ADOLIBARR_MCP_READS = ['status', 'unmapped', 'lookup', 'order'];
const ADOLIBARR_MCP_WRITES = ['mappingSave', 'exportRetry', 'orderRecheck'];

function adolibarrMcpError(string $operation, array $args = []): AdminFailure
{
    try {
        ADolibarrTool::operations()->{$operation}($args);
    } catch (AdminFailure $e) {
        return $e;
    }

    throw new RuntimeException("{$operation} did not fail.");
}

beforeEach(function () {
    $this->app = adolibarrMcpBoot();
    $this->connection = adolibarrMcpConnection();
    $this->dolibarr = new AdolibarrMcpDolibarr();
    $this->registry = adolibarrMcpWire($this->app, $this->dolibarr->http);
    $this->consumer = ADolibarrSubscriber::consumerId($this->connection->id(), 'live');
    $this->args = ['connection' => $this->connection->id()];
    // Thirdparty 6 is a shop customer the customer sync adopted by e-mail.
    $this->app->make(ExternalReferenceRepository::class)->attach(new ReferenceBinding(SyncScope::forConnection($this->connection, [])->reference('customer', 'user', '77'), '6',
        ['ref_ext' => 'evo:default:user:4f2b', 'adopted' => true]));
    Compat::$missing = [];
});

afterEach(function () {
    Carbon::setTestNow();
    Compat::$missing = [];
    $_SESSION = [];
    AdolibarrTestCore::$loginUserId = 0;
    AdolibarrTestCore::$permissions = [];
});

/** Dead and retrying deliveries of this connection's consumer, as the order export leaves them. */
function adolibarrAdminFailures(string $consumer): array
{
    $m = ADOLIBARR_MCP_MARKER;

    return [
        'sku' => adolibarrMcpDelivery(adolibarrMcpPublish('1001'), $consumer, ['status' => DeliveryStatus::DEAD, 'error_code' => 'UNMAPPED_PRODUCT',
            'last_error' => "RetryableIntegrationException: UNMAPPED_PRODUCT: No Dolibarr product is linked to A-1 for Ann {$m}. [product_sku:A-1] Gave up after 5 attempts."]),
        'giftcard' => adolibarrMcpDelivery(adolibarrMcpPublish('1002', 'giftcard'), $consumer, ['status' => DeliveryStatus::RETRY, 'error_code' => 'UNMAPPED_PAYMENT_METHOD',
            'last_error' => 'RetryableIntegrationException: UNMAPPED_PAYMENT_METHOD: No payment_method mapping for giftcard. [payment_method:giftcard]', 'next_at' => Carbon::now()->addMinutes(5)]),
        'tax' => adolibarrMcpDelivery(adolibarrMcpPublish('1003'), $consumer, ['status' => DeliveryStatus::DEAD, 'error_code' => 'ORDER_TAX_MISMATCH',
            'remedy' => 'aDolibarr::global.error_order_tax_mismatch', 'last_error' => "PermanentIntegrationException: ORDER_TAX_MISMATCH: Line 0 ({$m}) differs."]),
        'other_sku' => adolibarrMcpDelivery(adolibarrMcpPublish('1004'), $consumer, ['status' => DeliveryStatus::DEAD, 'error_code' => 'UNMAPPED_PRODUCT',
            'last_error' => 'RetryableIntegrationException: UNMAPPED_PRODUCT: No Dolibarr product is linked to B-2. [product_sku:B-2] Gave up after 5 attempts.']),
        'retrying_sku' => adolibarrMcpDelivery(adolibarrMcpPublish('1005'), $consumer, ['status' => DeliveryStatus::RETRY, 'error_code' => 'UNMAPPED_PRODUCT',
            'last_error' => 'RetryableIntegrationException: UNMAPPED_PRODUCT: No Dolibarr product is linked to A-1. [product_sku:A-1]', 'next_at' => Carbon::now()->addMinutes(5)]),
    ];
}

it('refuses every tool without a manager identity, whatever the arguments say', function () {
    adolibarrMcpAs(0, [Permissions::VIEW, Permissions::MANAGE]);

    foreach ([...ADOLIBARR_MCP_READS, ...ADOLIBARR_MCP_WRITES] as $operation) {
        expect(adolibarrMcpError($operation, $this->args + ['user_id' => ADOLIBARR_MCP_MANAGER, 'reason' => 'x', 'type' => 'product', 'order' => '1001'])->error)
            ->toBe('forbidden', $operation);
    }

    expect(adolibarrMcpCall(Tools\StatusTool::class, ['user_id' => ADOLIBARR_MCP_MANAGER])['data'])->toMatchArray(['ok' => false, 'error' => 'forbidden', 'status' => 403])
        ->and($this->dolibarr->http->recorded()->all())->toBe([]);
});

it('needs afina_view to read and afina_manage to change anything; the Administrator role passes both', function () {
    adolibarrMcpAs(7, []);

    foreach (ADOLIBARR_MCP_READS as $operation) {
        expect(adolibarrMcpError($operation, $this->args + ['type' => 'product', 'order' => '1001'])->error)->toBe('forbidden', $operation);
    }

    adolibarrMcpAs(7, [Permissions::VIEW]);

    expect(ADolibarrTool::operations()->unmapped($this->args))->toBeArray()
        ->and(ADolibarrTool::operations()->order($this->args + ['order' => '1001']))->toBeArray();

    foreach (ADOLIBARR_MCP_WRITES as $operation) {
        expect(adolibarrMcpError($operation, $this->args + ['reason' => 'x', 'order' => '1001', 'domain' => 'product_sku', 'key' => 'A-1', 'value' => '17'])->error)
            ->toBe('forbidden', $operation);
    }

    adolibarrMcpAs(9, [], 1);
    expect(adolibarrMcpCall(Tools\UnmappedTool::class, $this->args)['ok'])->toBeTrue()
        ->and(adolibarrMcpCall(Tools\MappingSaveTool::class, $this->args + ['domain' => 'product_sku', 'key' => 'A-1', 'value' => '17', 'reason' => 'admin'])['ok'])->toBeTrue();
});

it('reports the connection, a live Dolibarr check with the access per domain, the consumer and the export settings', function () {
    adolibarrAdminFailures($this->consumer);
    $this->dolibarr->override['GET thirdparties'] = fn () => AdolibarrMcpDolibarr::json(['error' => ['code' => 403, 'message' => 'Forbidden ' . ADOLIBARR_MCP_MARKER]], 403);
    $this->app['config']->set('cms.settings.aDolibarr.currency.main', 'EUR');

    $status = adolibarrMcpCall(Tools\StatusTool::class, $this->args);

    expect($status['data']['connection'])->toBe(['id' => $this->connection->id(), 'environment' => 'live', 'account' => 'shop', 'status' => 'active',
        'has_credentials' => true, 'key_source' => 'stored', 'site' => 'default', 'time_zone' => null])
        ->and($status['data']['dolibarr'])->toMatchArray(['status' => 'error', 'reachable' => true, 'version' => '20.0.4'])
        ->and($status['data']['dolibarr']['api'])->toBe(['status' => 'ok', 'code' => null, 'remedy' => null])
        ->and($status['data']['dolibarr']['time_zone_missing'])->toMatchArray(['status' => 'warn', 'code' => 'TIME_ZONE_NOT_SET'])->remedy->toContain('Enter the time zone')
        ->and($status['data']['dolibarr']['access']['customer'])->toBe(['status' => 'fail', 'code' => 'PERMISSION_DENIED', 'remedy' => 'The API user has no right for this resource.'])
        ->and($status['data']['dolibarr']['access']['product']['status'])->toBe('ok')
        ->and($status['data']['consumer'])->toBe(['id' => $this->consumer, 'registered' => true,
            'pause' => ['paused' => false, 'reason' => null, 'paused_at' => null, 'next_probe_at' => null, 'waits' => 0],
            'deliveries' => ['queued' => 0, 'running' => 0, 'retry' => 2, 'parked' => 0, 'succeeded' => 0, 'dead' => 3, 'ignored' => 0, 'cancelled' => 0]])
        ->and($status['data']['export'])->toMatchArray(['paid_statuses' => [3], 'auto_validate' => true, 'tax_mode' => 'mapping', 'currency' => 'EUR'])
        ->and($status['data']['export']['cancel_on_refund'])->toBe(['enabled' => true, 'off_reason' => null, 'cancel_statuses' => [9], 'refunded_statuses' => [6]])
        ->and($status['json'])->not->toContain(ADOLIBARR_MCP_MARKER);
    $this->dolibarr->http->assertSent(fn (Request $r) => $r->header('DOLAPIKEY') === [ADOLIBARR_MCP_MARKER]);
});

it('says in the status that cancellation is off when the operator policy strips the order statuses', function () {
    $this->app['config']->set('cms.settings.aFina.minimisation.recipients', [$this->consumer => ['mode' => 'allowlist',
        'allow' => ['/allocations/*/commerce_source', '/allocations/*/order_local_id', '/ledger_kind', '/method_code', '/environment']]]);

    expect(ADolibarrTool::operations()->status($this->args)['export']['cancel_on_refund'])
        ->toMatchArray(['enabled' => false, 'off_reason' => 'cancellation off: minimisation policy lacks status fields']);
});

it('picks the only Dolibarr connection, and asks which one when there are several', function () {
    expect(ADolibarrTool::operations()->unmapped([])['connection_id'])->toBe($this->connection->id());

    adolibarrMcpConnection('other-shop');
    adolibarrMcpConnection('zoho', 'zoho');
    $e = adolibarrMcpError('unmapped');
    $missing = adolibarrMcpError('unmapped', ['connection' => 'nope']);

    expect($e->error)->toBe('ambiguous')
        ->and(array_column($e->extra['candidates'], 'title'))->toEqualCanonicalizing(['dolibarr live shop', 'dolibarr live other-shop'])
        ->and($missing->error)->toBe('not_found');
});

it('lists every mapping a gift card payment that does not fit names, without a lookup for the decision', function () {
    adolibarrMcpDelivery(adolibarrMcpPublish('1001'), $this->consumer, ['status' => DeliveryStatus::DEAD, 'error_code' => 'VOUCHER_USE_UNPLACED',
        'last_error' => 'RetryableIntegrationException: VOUCHER_USE_UNPLACED: x [voucher_use:single_purpose] [voucher_treatment:pay-1]']);

    $missing = collect(adolibarrMcpCall(Tools\UnmappedTool::class, $this->args)['data']['missing'])->keyBy('domain');

    expect($missing->keys()->sort()->values()->all())->toBe(['voucher_treatment', 'voucher_use'])
        ->and($missing['voucher_use'])->toMatchArray(['key' => 'single_purpose', 'lookup' => 'product'])
        ->and($missing['voucher_treatment'])->toMatchArray(['key' => 'pay-1', 'lookup' => null]);
});

it('lists the mappings the export waits for with error code, counts, sample orders and the lookup type', function () {
    $ids = adolibarrAdminFailures($this->consumer);
    $other = adolibarrMcpConnection('other-shop');
    $this->registry = adolibarrMcpWire($this->app, $this->dolibarr->http);
    adolibarrMcpDelivery(adolibarrMcpPublish('2001'), ADolibarrSubscriber::consumerId($other->id(), 'live'), ['status' => DeliveryStatus::DEAD,
        'last_error' => 'UNMAPPED_PRODUCT: x [product_sku:Z-9]']);

    $answer = adolibarrMcpCall(Tools\UnmappedTool::class, $this->args);
    $missing = collect($answer['data']['missing'])->keyBy(fn (array $m) => $m['domain'] . ':' . $m['key']);

    expect($missing->keys()->sort()->values()->all())->toBe(['payment_method:giftcard', 'product_sku:A-1', 'product_sku:B-2'])
        ->and($missing['product_sku:A-1'])->toMatchArray(['error_code' => 'UNMAPPED_PRODUCT', 'lookup' => 'product', 'mapped_now' => false,
            'deliveries' => ['dead' => 1, 'retry' => 1]])
        ->and($missing['product_sku:A-1']['orders'])->toEqualCanonicalizing(['1001', '1005'])
        ->and($missing['product_sku:A-1']['sample_deliveries'])->toContain($ids['sku'])
        ->and($missing['payment_method:giftcard'])->toMatchArray(['lookup' => 'payment_type', 'orders' => ['1002'], 'deliveries' => ['dead' => 0, 'retry' => 1]])
        ->and($answer['json'])->not->toContain(ADOLIBARR_MCP_MARKER);
});

it('looks up Dolibarr values: at most 10, id, ref and label only, no customer names, bank details or keys', function () {
    $products = ADolibarrTool::operations()->lookup($this->args + ['type' => 'product', 'query' => 'DEMO', 'limit' => 50]);
    $thirdparties = ADolibarrTool::operations()->lookup($this->args + ['type' => 'thirdparty']);
    $bank = ADolibarrTool::operations()->lookup($this->args + ['type' => 'bank_account', 'query' => 'Main']);
    $payment = ADolibarrTool::operations()->lookup($this->args + ['type' => 'payment_type', 'query' => 'card']);
    $shipping = ADolibarrTool::operations()->lookup($this->args + ['type' => 'shipping_method', 'query' => 'transport']);
    $warehouse = ADolibarrTool::operations()->lookup($this->args + ['type' => 'warehouse']);

    expect($products['items'])->toHaveCount(10)
        ->and($products['items'][0])->toBe(['id' => 1, 'ref' => 'DEMO-SKU-1', 'label' => 'Demo product 1'])
        ->and($thirdparties['items'])->toBe([
            ['id' => 1, 'ref' => 'CU2612-00001', 'label' => 'Demo Customer s.r.o.', 'private' => false],
            ['id' => 4, 'ref' => null, 'label' => null, 'private' => true],
            ['id' => 5, 'ref' => 'CU2612-00005', 'label' => null, 'private' => true],
            ['id' => 6, 'ref' => 'CU2612-00006', 'label' => null, 'private' => true],
        ])
        ->and($bank['items'])->toBe([['id' => 1, 'ref' => 'BANK1', 'label' => 'Main account']])
        ->and($payment['items'])->toBe([['id' => 6, 'ref' => 'CB', 'label' => 'Credit card']])
        ->and($shipping['items'][0])->toMatchArray(['id' => 2, 'ref' => 'TRANS'])
        ->and($warehouse['items'][0])->toBe(['id' => 1, 'ref' => 'Main warehouse', 'label' => 'Main warehouse'])
        ->and(json_encode([$products, $thirdparties, $bank, $payment, $shipping, $warehouse]))->not->toContain(ADOLIBARR_MCP_MARKER);
    $this->dolibarr->http->assertSent(fn (Request $r) => str_contains($r->url(), '/products?')
        && $r->data()['sqlfilters'] === "(t.ref:like:'%DEMO%') or (t.label:like:'%DEMO%')" && (int) $r->data()['limit'] === 10);
    $this->dolibarr->http->assertSent(fn (Request $r) => str_contains($r->url(), '/thirdparties?') && !isset($r->data()['sqlfilters']));
});

it('treats an empty Dolibarr list as no match and reports a Dolibarr refusal by its code only', function () {
    $this->dolibarr->override['GET products'] = fn () => adolibarrReplay('product-by-ref-not-found');
    $this->dolibarr->override['GET bankaccounts'] = fn () => AdolibarrMcpDolibarr::json(['error' => ['code' => 403, 'message' => 'Access denied ' . ADOLIBARR_MCP_MARKER]], 403);

    $refused = adolibarrMcpCall(Tools\LookupTool::class, $this->args + ['type' => 'bank_account']);

    expect(ADolibarrTool::operations()->lookup($this->args + ['type' => 'product', 'query' => 'none'])['items'])->toBe([])
        ->and($refused['data'])->toMatchArray(['ok' => false, 'error' => 'adolibarr.dolibarr_error', 'status' => 502, 'dolibarr_code' => 'PERMISSION_DENIED'])
        ->and($refused['json'])->not->toContain(ADOLIBARR_MCP_MARKER)
        ->and(adolibarrMcpError('lookup', $this->args + ['type' => 'invoice'])->error)->toBe('invalid')
        ->and(adolibarrMcpError('lookup', $this->args + ['type' => 'product', 'query' => "x' or 1=1"])->extra['errors'])->toHaveKey('query');
});

it('tells where an order stands: exported, awaiting full payment, retrying on a mapping, or not seen', function () {
    $ids = adolibarrAdminFailures($this->consumer);
    $scope = SyncScope::forConnection($this->connection, []);
    $this->app->make(ExternalReferenceRepository::class)->attach(new ReferenceBinding($scope->reference('sales_order', 'order', '1006'), '2',
        ['ref_ext' => 'evo:default:order:1006', 'socid' => 4, 'state' => 'validated', 'ref' => 'SO2612-0002', 'verified' => true, 'adopted' => false, 'lines_hash' => 'x']));
    adolibarrMcpDelivery(adolibarrMcpPublish('1006'), $this->consumer, ['status' => DeliveryStatus::SUCCEEDED, 'completed_at' => Carbon::now(),
        'remote_receipt' => json_encode(['exports' => [['order_id' => '1006', 'state' => 'validated', 'outcome' => 'exported', 'dolibarr_order_id' => 2, 'ref' => 'SO2612-0002',
            'note' => ADOLIBARR_MCP_MARKER]]])]);
    adolibarrMcpDelivery(adolibarrMcpPublish('1007', 'giftcard'), $this->consumer, ['status' => DeliveryStatus::SUCCEEDED, 'completed_at' => Carbon::now(),
        'remote_receipt' => json_encode(['exports' => [['order_id' => '1007', 'state' => 'skipped', 'skipped' => 'awaiting_full_payment']]])]);

    $exported = adolibarrMcpCall(Tools\OrderTool::class, $this->args + ['order' => '1006']);
    $awaiting = ADolibarrTool::operations()->order($this->args + ['order' => '1007']);
    $retrying = ADolibarrTool::operations()->order($this->args + ['order' => '1002']);
    $failed = ADolibarrTool::operations()->order($this->args + ['order' => '1003']);
    $unseen = ADolibarrTool::operations()->order($this->args + ['order' => '4242']);

    expect($exported['data'])->toMatchArray(['order' => '1006', 'state' => 'exported'])
        ->and($exported['data']['export'])->toBe(['dolibarr_order_id' => 2, 'ref' => 'SO2612-0002', 'state' => 'validated', 'conflict' => null, 'verified' => true, 'adopted' => false])
        ->and($exported['data']['dolibarr'])->toBe(['id' => 2, 'ref' => 'SO2612-0002', 'status' => 1, 'status_label' => 'validated',
            'total_ht' => '36.00000000', 'total_tva' => '7.20000000', 'total_ttc' => '43.20000000', 'lines' => 3])
        ->and($exported['data']['deliveries'][0]['outcome'])->toBe(['state' => 'validated', 'outcome' => 'exported', 'dolibarr_order_id' => 2, 'ref' => 'SO2612-0002'])
        ->and($exported['json'])->not->toContain(ADOLIBARR_MCP_MARKER)
        ->and($awaiting)->toMatchArray(['state' => 'awaiting_full_payment', 'export' => null, 'dolibarr' => null])
        ->and($retrying['state'])->toBe('retrying')
        ->and($retrying['deliveries'][0])->toMatchArray(['id' => $ids['giftcard'], 'status' => 'retry', 'error_code' => 'UNMAPPED_PAYMENT_METHOD',
            'mapping' => ['domain' => 'payment_method', 'key' => 'giftcard'],
            'remedy' => 'No Dolibarr payment type is mapped to this payment method. Add the mapping and retry.', 'next_at' => '2026-12-06T10:05:00.000Z'])
        ->and($failed['state'])->toBe('failed')
        ->and($failed['deliveries'][0]['remedy'])->toStartWith('The tax Dolibarr would compute')
        ->and(json_encode($failed))->not->toContain(ADOLIBARR_MCP_MARKER)
        ->and($unseen)->toMatchArray(['state' => 'not_seen', 'deliveries' => []])
        ->and(adolibarrMcpError('order', $this->args + ['order' => "1001' or 1"])->error)->toBe('invalid');
});

it('compares the lines of a completed export with what was sent, without changing its state', function () {
    $scope = SyncScope::forConnection($this->connection, []);
    $references = $this->app->make(ExternalReferenceRepository::class);
    $sent = adolibarrFixture('order-export-create')['request']['body']['lines'];
    $meta = ['ref_ext' => 'evo:default:order:1001', 'socid' => 4, 'state' => 'validated', 'ref' => 'SO2612-0002', 'verified' => true];
    $bind = fn (array $lines) => $references->attach(new ReferenceBinding($scope->reference('sales_order', 'order', '1001'), '2', $lines + $meta));
    $check = fn (array $args = []) => ADolibarrTool::operations()->order($this->args + ['order' => '1001'] + $args);

    $bind(['lines' => LineBaseline::ofDraft($sent)->toMetadata()]);
    expect($check()['line_check'])->toBe(['version' => 2, 'matches' => true, 'conflicts' => [], 'unverified' => [], 'unconfirmed' => []])
        ->and($check(['remote' => false])['line_check'])->toBeNull();

    $sent[0]['vat_src_code'] = 'EXPORT';
    $bind(['lines' => LineBaseline::ofDraft($sent)->toMetadata()]);
    $changed = $check();
    expect($changed['line_check'])->toMatchArray(['matches' => false, 'conflicts' => [['line' => 'evo:line:0:DEMO-SKU-1', 'field' => 'vat_code', 'expected' => 'EXPORT', 'actual' => '']]])
        ->and($changed['export']['state'])->toBe('validated');

    $bind(['lines_hash' => DolibarrOrderDraft::hashLines($sent)]);
    expect($check()['line_check'])->toBe(['version' => 1, 'matches' => true, 'conflicts' => [], 'unverified' => LineBaseline::UNVERIFIED_V1, 'unconfirmed' => []]);

    $bind([]);
    expect($check()['line_check'])->toBeNull();
});

it('shows an export parked until the shop records the payment, with the aFina park, and the remedy for a dead shop ledger delivery', function () {
    $event = adolibarrMcpPublish('1008');
    $parked = adolibarrMcpDelivery($event, $this->consumer, ['status' => DeliveryStatus::PARKED, 'attempts' => 0, 'error_code' => 'AWAITING_PAYMENT_RECORD',
        'last_error' => 'AWAITING_PAYMENT_RECORD: The shop has not recorded this payment of order 1008 yet.', 'park_code' => 'AWAITING_PAYMENT_RECORD',
        'park_reason' => 'The shop has not recorded this payment of order 1008 yet.', 'wake_on' => json_encode([['source' => 'scommerce', 'entity_type' => 'order', 'entity_id' => '1008']]),
        'parked_at' => Carbon::now()->subMinutes(3), 'parked_until' => Carbon::now()->addDays(90), 'park_checks' => 2, 'next_at' => Carbon::now()->addMinutes(4)]);

    $order = adolibarrMcpCall(Tools\OrderTool::class, $this->args + ['order' => '1008']);

    expect($order['data']['state'])->toBe('awaiting_payment_record')
        ->and($order['data']['deliveries'][0])->toMatchArray(['id' => $parked, 'status' => 'parked', 'attempts' => 0, 'error_code' => 'AWAITING_PAYMENT_RECORD',
            'remedy' => 'The shop has not recorded this payment yet, so the order does not look paid. The delivery waits without using up attempts and runs again when the shop order is updated.',
            'next_at' => '2026-12-06T10:04:00.000Z'])
        ->and($order['data']['deliveries'][0]['park'])->toBe(['code' => 'AWAITING_PAYMENT_RECORD', 'reason' => 'The shop has not recorded this payment of order 1008 yet.',
            'waits_for' => ['scommerce/order/1008'], 'since' => '2026-12-06T09:57:00.000Z', 'until' => '2027-03-06T10:00:00.000Z', 'rechecks' => 2])
        ->and($order['json'])->not->toContain(ADOLIBARR_MCP_MARKER);

    // The shop ledger delivery of the same capture is dead.
    $ledger = (array) DB::table('afina_deliveries')->where('id', $parked)->first();
    DB::table('afina_deliveries')->insert(['id' => '0192a4f0-7c1e-7d3a-9b1e-00000000d14d', 'consumer_id' => ADolibarrSubscriber::SHOP_LEDGER_CONSUMER, 'status' => DeliveryStatus::DEAD,
        'park_code' => null, 'park_reason' => null, 'wake_on' => null, 'parked_at' => null, 'parked_until' => null, 'park_checks' => 0, 'error_code' => 'LEDGER_REJECTED'] + $ledger);

    expect(ADolibarrTool::operations()->order($this->args + ['order' => '1008', 'remote' => false])['deliveries'][0]['remedy'])
        ->toStartWith('The shop ledger delivery of this payment is dead')->toContain('afina/scommerce/ledger.v1');

    // A newer order change that is no cancellation does not hide the parked export.
    $change = adolibarrMcpDelivery(adolibarrMcpOrderUpdated('1008', 1, 0), $this->consumer, ['status' => DeliveryStatus::SUCCEEDED, 'completed_at' => Carbon::now(),
        'updated_at' => Carbon::now()->addMinute(), 'remote_receipt' => json_encode(['skipped' => 'not_cancelled'])]);
    $order = ADolibarrTool::operations()->order($this->args + ['order' => '1008', 'remote' => false]);

    expect($order['deliveries'][0]['id'])->toBe($change)
        ->and($order['state'])->toBe('awaiting_payment_record');

    // Another park, such as a cancellation waiting for the export, is told as parked.
    DB::table('afina_deliveries')->where('id', $parked)->update(['park_code' => 'AWAITING_ORDER_EXPORT', 'error_code' => 'AWAITING_ORDER_EXPORT']);

    expect(ADolibarrTool::operations()->order($this->args + ['order' => '1008', 'remote' => false])['state'])->toBe('parked');
});

it('lists the cancel deliveries of an order next to its export ones, newest first, and retries only the export', function () {
    $scope = SyncScope::forConnection($this->connection, []);
    $this->app->make(ExternalReferenceRepository::class)->attach(new ReferenceBinding($scope->reference('sales_order', 'order', '1006'), '2',
        ['ref_ext' => 'evo:default:order:1006', 'socid' => 4, 'state' => 'validated', 'ref' => 'SO2612-0002', 'verified' => true, 'adopted' => false, 'lines_hash' => 'x']));
    $export = adolibarrMcpDelivery(adolibarrMcpPublish('1006'), $this->consumer, ['status' => DeliveryStatus::SUCCEEDED, 'completed_at' => Carbon::now(),
        'updated_at' => Carbon::now()->subMinutes(10),
        'remote_receipt' => json_encode(['exports' => [['order_id' => '1006', 'state' => 'validated', 'outcome' => 'exported', 'dolibarr_order_id' => 2, 'ref' => 'SO2612-0002']]])]);
    $skipped = adolibarrMcpDelivery(adolibarrMcpOrderUpdated('1006', 9, 3), $this->consumer, ['status' => DeliveryStatus::SUCCEEDED, 'completed_at' => Carbon::now(),
        'updated_at' => Carbon::now()->subMinutes(5), 'remote_receipt' => json_encode(['skipped' => 'not_cancelled'])]);
    $blocked = adolibarrMcpDelivery(adolibarrMcpOrderUpdated('1006', 9, 6), $this->consumer, ['status' => DeliveryStatus::DEAD, 'error_code' => 'ORDER_CANCEL_STOCK',
        'remedy' => 'aDolibarr::global.error_order_cancel_stock', 'completed_at' => Carbon::now(),
        'last_error' => 'PermanentIntegrationException: ORDER_CANCEL_STOCK: Validating Dolibarr order SO2612-0002 moved stock ' . ADOLIBARR_MCP_MARKER]);
    adolibarrMcpOrderUpdated('1007', 9, 6);

    $order = ADolibarrTool::operations()->order($this->args + ['order' => '1006', 'remote' => false]);
    $retry = adolibarrMcpError('exportRetry', $this->args + ['order' => '1006', 'reason' => 'x']);

    expect(array_column($order['deliveries'], 'id'))->toBe([$blocked, $skipped, $export])
        ->and(array_column($order['deliveries'], 'kind'))->toBe(['cancel', 'cancel', 'export'])
        ->and($order['deliveries'][0])->toMatchArray(['status' => 'dead', 'error_code' => 'ORDER_CANCEL_STOCK', 'outcome' => null,
            'remedy' => 'The shop order was cancelled and refunded, but validating its Dolibarr order moved stock. Use Cancel on the order in Dolibarr so the stock returns, then close this delivery.'])
        ->and($order['deliveries'][1]['outcome'])->toBe(['skipped' => 'not_cancelled'])
        ->and(json_encode($order))->not->toContain(ADOLIBARR_MCP_MARKER)
        // export.retry stays with the export: the latest export delivery succeeded.
        ->and($retry->error)->toBe('afina.conflict')
        ->and($retry->extra['delivery']['id'])->toBe($export);

    DB::table('afina_deliveries')->where('id', $blocked)->update(['status' => DeliveryStatus::SUCCEEDED, 'error_code' => null, 'remedy' => null, 'last_error' => null,
        'remote_receipt' => json_encode(['cancel' => ['order_id' => '1006', 'state' => 'cancelled', 'outcome' => 'cancelled', 'dolibarr_order_id' => 2, 'ref' => 'SO2612-0002']])]);

    expect(ADolibarrTool::operations()->order($this->args + ['order' => '1006', 'remote' => false])['deliveries'][0]['outcome'])
        ->toBe(['state' => 'cancelled', 'outcome' => 'cancelled', 'dolibarr_order_id' => 2, 'ref' => 'SO2612-0002']);
});

it('saves a mapping through aFina and requeues only the dead deliveries of this connection that failed on that key', function () {
    $ids = adolibarrAdminFailures($this->consumer);
    $other = adolibarrMcpConnection('other-shop');
    $this->registry = adolibarrMcpWire($this->app, $this->dolibarr->http);
    $otherDead = adolibarrMcpDelivery(adolibarrMcpPublish('2001'), ADolibarrSubscriber::consumerId($other->id(), 'live'), ['status' => DeliveryStatus::DEAD,
        'last_error' => 'UNMAPPED_PRODUCT: x [product_sku:A-1]']);

    $saved = adolibarrMcpCall(Tools\MappingSaveTool::class, $this->args + ['domain' => 'product_sku', 'key' => 'A-1', 'value' => '17', 'reason' => 'owner gave the Dolibarr id']);
    $status = DB::table('afina_deliveries')->pluck('status', 'id');

    expect($saved['data'])->toBe(['connection_id' => $this->connection->id(),
        'mapping' => ['domain' => 'product_sku', 'key' => 'A-1', 'source' => '', 'revision' => 1, 'normalized' => true], 'requeued' => 1, 'still_dead' => 0])
        ->and($status[$ids['sku']])->toBe(DeliveryStatus::QUEUED)
        ->and($status[$ids['other_sku']])->toBe(DeliveryStatus::DEAD)
        ->and($status[$ids['tax']])->toBe(DeliveryStatus::DEAD)
        ->and($status[$ids['retrying_sku']])->toBe(DeliveryStatus::RETRY)
        ->and($status[$otherDead])->toBe(DeliveryStatus::DEAD)
        ->and($this->app->make(MappingRepository::class)->getExact(new MappingQuery('product_sku', 'A-1', $this->connection->id(), 'live'))->value)->toBe(17)
        ->and(DB::table('afina_delivery_actions')->where('delivery_id', $ids['sku'])->value('action'))->toBe('redeliver');

    $replace = adolibarrMcpError('mappingSave', $this->args + ['domain' => 'product_sku', 'key' => 'A-1', 'value' => '18', 'reason' => 'x']);
    $voucher = ADolibarrTool::operations()->mappingSave($this->args + ['domain' => 'voucher_product', 'key' => '*', 'value' => '{"id": "12", "vat_src_code": "MPV"}',
        'json' => true, 'reason' => 'gift cards']);
    $tax = ADolibarrTool::operations()->mappingSave($this->args + ['domain' => 'tax_code', 'key' => 'SK-RED', 'value' => '{"rate": 10, "vat_src_code": "RED"}', 'json' => true, 'reason' => 'x']);

    expect($replace->error)->toBe('afina.conflict')
        ->and($voucher['mapping']['revision'])->toBe(1)
        ->and($this->app->make(MappingRepository::class)->getExact(new MappingQuery('voucher_product', '*', $this->connection->id(), 'live'))->value)
            ->toBe(['id' => 12, 'vat_src_code' => 'MPV'])
        ->and($tax['mapping']['key'])->toBe('SK-RED');
});

it('refuses mappings aDolibarr does not read and values that are not a Dolibarr id or a rate', function (array $args, string $field, string $error) {
    $e = adolibarrMcpError('mappingSave', $this->args + $args + ['key' => 'A-1', 'reason' => 'x']);

    expect($e->error)->toBe($error)
        ->and($e->extra['errors'])->toHaveKey($field)
        ->and(DB::table('afina_mappings')->count())->toBe(0);
})->with([
    'unknown domain' => [['domain' => 'account', 'value' => '701'], 'domain', 'invalid'],
    'a product name' => [['domain' => 'product_sku', 'value' => 'Demo mug'], 'value', 'afina.mapping_invalid'],
    'id zero' => [['domain' => 'warehouse', 'value' => '0'], 'value', 'afina.mapping_invalid'],
    'rate above 100' => [['domain' => 'tax_rate', 'value' => '120'], 'value', 'afina.mapping_invalid'],
    'tax code with other keys' => [['domain' => 'tax_code', 'value' => '{"rate": 10, "api_key": "x"}', 'json' => true], 'value', 'afina.mapping_invalid'],
    'broken JSON' => [['domain' => 'payment_method', 'value' => '{"id":', 'json' => true], 'value', 'invalid'],
]);

it('refuses a mapping for a connection that is not Dolibarr', function () {
    $zoho = adolibarrMcpConnection('books', 'zoho');

    expect(adolibarrMcpError('mappingSave', ['connection' => $zoho->id(), 'domain' => 'product_sku', 'key' => 'A-1', 'value' => '17', 'reason' => 'x'])->error)
        ->toBe('not_found');
});

it('retries the export of an order by redelivering its latest dead delivery, recorded for the manager', function () {
    $ids = adolibarrAdminFailures($this->consumer);

    $retried = adolibarrMcpCall(Tools\ExportRetryTool::class, $this->args + ['order' => '1001', 'reason' => 'product linked in Dolibarr']);
    $again = adolibarrMcpError('exportRetry', $this->args + ['order' => '1001', 'reason' => 'x']);
    $waiting = adolibarrMcpError('exportRetry', $this->args + ['order' => '1002', 'reason' => 'x']);
    $unknown = adolibarrMcpError('exportRetry', $this->args + ['order' => '4242', 'reason' => 'x']);
    $action = DB::table('afina_delivery_actions')->where('delivery_id', $ids['sku'])->first();

    expect($retried['data'])->toBe(['order' => '1001', 'connection_id' => $this->connection->id(), 'delivery' => $ids['sku'],
        'previous_error_code' => 'UNMAPPED_PRODUCT', 'status' => 'queued'])
        ->and(DB::table('afina_deliveries')->where('id', $ids['sku'])->value('status'))->toBe(DeliveryStatus::QUEUED)
        ->and($action->actor_id)->toBe('mcp:' . ADOLIBARR_MCP_MANAGER)
        ->and($action->reason)->toBe('product linked in Dolibarr')
        ->and($again->error)->toBe('afina.conflict')
        ->and($again->extra['delivery']['status'])->toBe('queued')
        ->and($waiting->error)->toBe('afina.conflict')
        ->and($waiting->getMessage())->toContain('retry')
        ->and($unknown->error)->toBe('not_found')
        ->and(adolibarrMcpError('exportRetry', $this->args + ['order' => '1003', 'reason' => '  '])->extra['errors'])->toHaveKey('reason');
});

it('refuses writes on an eMCP that cannot gate them', function () {
    $ids = adolibarrAdminFailures($this->consumer);
    Compat::$missing = ['WritesSite'];

    expect(adolibarrMcpError('exportRetry', $this->args + ['order' => '1001', 'reason' => 'x'])->error)->toBe('refused')
        ->and(adolibarrMcpError('mappingSave', $this->args + ['domain' => 'product_sku', 'key' => 'A-1', 'value' => '17', 'reason' => 'x'])->error)->toBe('refused')
        ->and(DB::table('afina_deliveries')->where('id', $ids['sku'])->value('status'))->toBe(DeliveryStatus::DEAD);
});

it('never puts the API key or customer data into any answer, errors included', function () {
    $ids = adolibarrAdminFailures($this->consumer);
    $scope = SyncScope::forConnection($this->connection, []);
    $this->app->make(ExternalReferenceRepository::class)->attach(new ReferenceBinding($scope->reference('sales_order', 'order', '1001'), '2',
        ['ref_ext' => 'evo:default:order:1001', 'state' => 'conflict', 'conflict' => 'lines', 'ref' => 'SO2612-0002', 'verified' => true]));

    $answers = [
        adolibarrMcpCall(Tools\StatusTool::class),
        adolibarrMcpCall(Tools\UnmappedTool::class),
        adolibarrMcpCall(Tools\LookupTool::class, ['type' => 'thirdparty']),
        adolibarrMcpCall(Tools\LookupTool::class, ['type' => 'bank_account']),
        adolibarrMcpCall(Tools\LookupTool::class, ['type' => 'product', 'query' => 'DEMO']),
        adolibarrMcpCall(Tools\OrderTool::class, ['order' => '1001']),
        adolibarrMcpCall(Tools\OrderTool::class, ['order' => '1003']),
        adolibarrMcpCall(Tools\MappingSaveTool::class, ['domain' => 'product_sku', 'key' => 'A-1', 'value' => '17', 'reason' => 'x']),
        adolibarrMcpCall(Tools\ExportRetryTool::class, ['order' => '1003', 'reason' => 'x']),
        adolibarrMcpCall(Tools\ExportRetryTool::class, ['order' => '1003', 'reason' => 'x']),
        adolibarrMcpCall(Tools\OrderTool::class, ['order' => '1001', 'connection' => ADOLIBARR_MCP_MARKER]),
    ];

    expect($answers[5]['data']['state'])->toBe('conflict')
        ->and($answers[5]['data']['dolibarr']['ref'])->toBe('SO2612-0002')
        ->and($answers[9]['ok'])->toBeFalse()
        ->and($answers[10]['data']['error'])->toBe('not_found');

    foreach ($answers as $i => $answer) {
        // One needle per call: toContain() is variadic, so a message argument would be a second needle.
        expect(str_contains($answer['json'], ADOLIBARR_MCP_MARKER))->toBeFalse("answer {$i}")
            ->and($answer['json'])->not->toContain('evo-web-user')
            ->and($answer['json'])->not->toContain('example.test')
            ->and($answer['json'])->not->toContain($this->connection->publicId());
    }
});

it('registers the tools with eMCP on boot, on aFina\'s server unless configured, and stays off when told', function () {
    $this->app->singleton(ToolRegistry::class);
    $provider = new aDolibarrServiceProvider($this->app);
    $provider->boot();

    expect($this->app->make(ToolRegistry::class)->toolsFor('content'))->toBe(ToolProvider::TOOLS)
        ->and($this->app->make(ToolRegistry::class)->rejected)->toBe([]);

    $this->app['config']->set('cms.settings.aFina.mcp.server', 'shop');
    expect((new ToolProvider())->server())->toBe('shop');
    $this->app['config']->set('cms.settings.aDolibarr.mcp.server', 'erp');
    expect((new ToolProvider())->server())->toBe('erp');

    $this->app->forgetInstance(ToolRegistry::class);
    $this->app['config']->set('cms.settings.aDolibarr.mcp.enabled', false);
    $provider->boot();
    expect($this->app->make(ToolRegistry::class)->tools)->toBe([]);
});

it('loads no MCP class on a site without eMCP', function () {
    $out = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(adolibarrPath('tests/Support/no-emcp.php')) . ' 2>&1', $out, $code);

    expect($code)->toBe(0)
        ->and(implode("\n", $out))->toBe('[]');
});

it('names every tool adolibarr.*, gates it by the aFina permission and marks the writes', function () {
    $writes = ['MappingSaveTool', 'ExportRetryTool', 'OrderRecheckTool'];
    $names = [];

    foreach (ToolProvider::TOOLS as $class) {
        $reflection = new ReflectionClass($class);
        $short = $reflection->getShortName();
        $tool = new $class();
        $names[] = $name = $reflection->getAttributes(Name::class)[0]->newInstance()->value;

        expect($name)->toMatch('/^adolibarr\.[a-z_]+(\.[a-z_]+)*$/')
            ->and($tool)->toBeInstanceOf(ADolibarrTool::class)
            ->and($class::permission())->toBe(in_array($short, $writes, true) ? Permissions::MANAGE : Permissions::VIEW, $short)
            ->and($tool instanceof WritesSite)->toBe(in_array($short, $writes, true), $short)
            ->and($tool instanceof DestructiveSite)->toBeFalse()
            ->and($tool->definitionRevision())->toBe(Operations::revision());

        match ($short) {
            'MappingSaveTool' => expect($tool->annotations())->not->toHaveKey('destructiveHint'),
            'ExportRetryTool', 'OrderRecheckTool' => expect($tool->annotations())->toBe(['destructiveHint' => false]),
            default => expect($tool->annotations())->toBe(['readOnlyHint' => true], $short),
        };

        foreach ($tool->schema(new SchemaRecorder()) as $field => $spec) {
            expect($spec->spec['description'] ?? '')->not->toBe('', "{$short}.{$field}")
                ->and($field)->not->toBeIn(['user', 'user_id', 'owner_id', 'actor', 'actor_id', 'api_key']);
        }
    }

    expect($names)->toBe(['adolibarr.status', 'adolibarr.unmapped', 'adolibarr.lookup', 'adolibarr.order', 'adolibarr.mapping.save', 'adolibarr.export.retry', 'adolibarr.order.recheck'])
        ->and(Operations::revision())->toBe('adolibarr-' . aDolibarrServiceProvider::VERSION);
});

it('answers a refusal as a ToolError result an agent can branch on', function () {
    adolibarrMcpAs(ADOLIBARR_MCP_MANAGER, [Permissions::VIEW]);

    $result = adolibarrMcpCall(Tools\ExportRetryTool::class, ['order' => '1001', 'reason' => 'x']);

    expect($result['data'])->toBe(['ok' => false, 'error' => 'forbidden', 'message' => 'The manager lacks the permission afina_manage.', 'status' => 403]);
});

it('shows the consumer paused while Dolibarr is down, in the status and as the order state with the next probe', function () {
    adolibarrMcpDelivery(adolibarrMcpPublish('1008'), $this->consumer, ['status' => DeliveryStatus::RETRY, 'attempts' => 0, 'error_code' => 'CONNECTION_UNREACHABLE',
        'last_error' => 'ServiceUnavailableException: CONNECTION_UNREACHABLE: Dolibarr cannot be reached.', 'next_at' => Carbon::now()->addMinutes(5)]);
    DB::table('afina_consumer_pauses')->insert(['consumer_id' => $this->consumer, 'waits' => 1, 'reason' => 'inactive',
        'paused_at' => Carbon::parse('2026-12-06 10:00:00'), 'probe_at' => Carbon::parse('2026-12-06 10:05:00'), 'updated_at' => Carbon::now()]);

    $status = ADolibarrTool::operations()->status($this->args);
    $order = adolibarrMcpCall(Tools\OrderTool::class, $this->args + ['order' => '1008']);

    expect($status['consumer']['pause'])->toBe(['paused' => true, 'reason' => 'inactive', 'paused_at' => '2026-12-06T10:00:00.000Z',
        'next_probe_at' => '2026-12-06T10:05:00.000Z', 'waits' => 1])
        ->and($order['data']['state'])->toBe('paused')
        ->and($order['data']['pause'])->toMatchArray(['paused' => true, 'next_probe_at' => '2026-12-06T10:05:00.000Z'])
        ->and($order['data']['deliveries'][0])->toMatchArray(['status' => 'retry', 'attempts' => 0, 'error_code' => 'CONNECTION_UNREACHABLE']);

    // Back up: the pause is lifted and the order reads as retrying on its own schedule again.
    DB::table('afina_consumer_pauses')->where('consumer_id', $this->consumer)->update(['paused_at' => null, 'probe_at' => null, 'waits' => 0]);

    expect(ADolibarrTool::operations()->order($this->args + ['order' => '1008']))->toMatchArray(['state' => 'retrying', 'pause' => null])
        ->and(ADolibarrTool::operations()->status($this->args)['consumer']['pause']['paused'])->toBeFalse();
});

it('shows the stored invoices of an order and why aDolibarr creates none, without a request', function () {
    $scope = SyncScope::forConnection($this->connection, []);
    $order = fn () => ADolibarrTool::operations()->order($this->args + ['order' => '1001', 'remote' => false]);

    expect($order()['invoices'])->toBeNull();

    Elcreator\aDolibarr\Invoices\InvoiceStore::seed($scope->connectionId, $scope->environment, '1001', '2', 'scommerce');
    $invoices = $order()['invoices'];

    expect($invoices)->toMatchArray(['state' => 'pending', 'invoices' => [], 'balance' => null, 'review' => null])
        ->and($invoices['creation_refused'])->toBe(['capability', 'configuration', 'issuer_unknown']);
});
