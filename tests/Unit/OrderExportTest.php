<?php

use Carbon\Carbon;
use Elcreator\aDolibarr\Orders\ADolibarrSubscriber;
use Elcreator\aDolibarr\Orders\DolibarrOrderDraft;
use Elcreator\aDolibarr\Orders\OrderExporter;
use Elcreator\aDolibarr\Orders\OrderExportSettings;
use Elcreator\aDolibarr\Orders\OrderLineBuilder;
use Elcreator\aDolibarr\Sync\CustomerSync;
use Elcreator\aDolibarr\Sync\ProductIdentity;
use Elcreator\aDolibarr\Sync\SyncFailure;
use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Commerce\ProductMatch;
use Elcreator\aFina\Commerce\ProductProviderInterface;
use Elcreator\aFina\Commerce\SkuQuery;
use Elcreator\aFina\Delivery\Backoff;
use Elcreator\aFina\Delivery\DeliveryOperations;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Delivery\PermanentIntegrationException;
use Elcreator\aFina\Delivery\RetryableIntegrationException;
use Elcreator\aFina\Events\EventRecord;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Events\PaymentCaptured;
use Elcreator\aFina\Mappings\MappingChange;
use Elcreator\aFina\Mappings\MappingQuery;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Operations\DatabaseOperationRunner;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationResult;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Illuminate\Config\Repository;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;

const ADOLIBARR_OCONN = '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e03';

/**
 * Dolibarr as the export sees it. Every answer is a recorded fixture; the fake only
 * remembers whether order 2 exists and is validated, and counts the writes.
 */
final class AdolibarrFakeDolibarr
{
    public bool $exists = false;
    public bool $validated = false;
    public bool $sku2Linked = true;
    public int $creates = 0;
    public int $validations = 0;
    /** @var list<string> */
    public array $unexpected = [];
    /** @var (Closure(array): array)|null changes the read-back, as an operator editing the order would */
    public ?Closure $tamper = null;
    public ?Closure $onCreate = null;
    public ?Closure $onLookup = null;
    public Factory $http;

    public function __construct()
    {
        $this->http = adolibarrHttp(['*' => fn (Request $r) => $this->answer($r)]);
    }

    private function answer(Request $r): mixed
    {
        $path = substr((string) parse_url($r->url(), PHP_URL_PATH), strlen('/api/index.php/'));
        $route = $r->method() . ' ' . $path;

        return match (true) {
            $route === 'GET products/ref/DEMO-SKU-1' => adolibarrReplay('product-by-ref'),
            $route === 'GET products/ref/DEMO-SKU-2' => adolibarrReplay($this->sku2Linked ? 'product-by-ref-demo-sku-2' : 'product-by-ref-not-found'),
            $route === 'GET products/ref/SHIPPING' => adolibarrReplay('product-by-ref-shipping'),
            str_starts_with($route, 'GET products/ref/') => adolibarrReplay('product-by-ref-not-found'),
            $route === 'POST thirdparties' => adolibarrReplay('thirdparty-create'),
            $route === 'GET setup/conf/MAIN_MONNAIE' => adolibarrReplay('setup-conf-main-currency'),
            $route === 'GET orders' && $this->onLookup !== null => ($this->onLookup)(),
            $route === 'GET orders' => $this->exists ? $this->order('orders-by-ref-ext-found') : adolibarrReplay('orders-by-ref-ext-absent'),
            $route === 'POST orders' => $this->create(),
            $route === 'POST orders/2/validate' => $this->validate(),
            $route === 'GET orders/2' => $this->order('order-export-readback'),
            default => $this->stray($route),
        };
    }

    private function create(): mixed
    {
        if ($this->onCreate !== null) {
            return ($this->onCreate)();
        }

        $this->creates++;
        $this->exists = true;

        return adolibarrReplay('order-export-create');
    }

    private function validate(): mixed
    {
        if ($this->validated) {
            return adolibarrReplay('order-export-validate-again');
        }

        $this->validations++;
        $this->validated = true;

        return adolibarrReplay('order-export-validate');
    }

    /** The recorded order, as a draft until the fake has validated it. */
    private function order(string $fixture): mixed
    {
        $body = adolibarrFixture($fixture)['body'];
        $patch = function (array $order): array {
            if (!$this->validated) {
                $order['statut'] = $order['status'] = '0';
                $order['ref'] = '(PROV2)';
            }

            return $this->tamper !== null ? ($this->tamper)($order) : $order;
        };
        $body = array_is_list($body) ? array_map($patch, $body) : $patch($body);

        return Factory::response(json_encode($body), 200, ['Content-Type' => 'application/json']);
    }

    private function stray(string $route): mixed
    {
        $this->unexpected[] = $route;

        return Factory::response('{"error":{"code":500,"message":"unexpected"}}', 500);
    }
}

/** The shop: the current order snapshot, changeable between deliveries. */
final class AdolibarrFakeShop implements OrderProviderInterface, ProductProviderInterface
{
    /** @var array<string, OrderSnapshot> */
    public array $orders = [];
    public int $loads = 0;

    public function get(string $localId): OrderSnapshot
    {
        $this->loads++;

        return $this->orders[$localId] ?? throw new NotFoundException("No order {$localId}.");
    }

    public function resolveSku(SkuQuery $query): ProductMatch
    {
        return match ($query->sku) {
            'DEMO-SKU-1' => new ProductMatch('DEMO-SKU-1', '501', ProductMatch::PRODUCT, 'DEMO-SKU-1'),
            'DEMO-SKU-2' => new ProductMatch('DEMO-SKU-2', '502', ProductMatch::PRODUCT, 'DEMO-SKU-2'),
            default => new ProductMatch($query->sku),
        };
    }
}

/** Lets the create POST happen, then dies before the runner records it, like a killed worker. */
final class AdolibarrKillingRunner implements OperationRunner
{
    public bool $armed = true;

    public function __construct(private DatabaseOperationRunner $inner)
    {
    }

    public function run(OperationRequest $request, callable $effect, ?callable $recover = null): OperationResult
    {
        if (!$this->armed || !str_contains($request->idempotencyKey, '/order/create/')) {
            return $this->inner->run($request, $effect, $recover);
        }

        $this->armed = false;
        $left = null;
        $this->inner->run($request, function ($context) use ($effect, $request, &$left) {
            $value = $effect($context);
            $left = (array) DB::table('afina_operations')->where('idempotency_key', $request->idempotencyKey)->first();

            return $value;
        }, $recover);

        // What the dead process leaves behind: the row still running under its lease, no result.
        DB::table('afina_operations')->where('id', $left['id'])->update(array_intersect_key($left, array_flip(
            ['state', 'lease_token', 'lease_until', 'attempts', 'result', 'last_error', 'finished_at', 'updated_at'],
        )));

        throw new AdolibarrKilled('worker killed between the POST and the local write');
    }
}

final class AdolibarrKilled extends RuntimeException
{
}

function adolibarrMoney(string $amount): Money
{
    return Money::fromDecimalString($amount, 'EUR');
}

/** Order 1001: the order the recorded `order-export-create` body was built from. */
function adolibarrOrder(array $shipping = [], array $lines = [], ?string $total = null, int $status = 1): OrderSnapshot
{
    $lines = $lines ?: [
        new OrderLine('501:0', 501, 0, 'DEMO-SKU-1', 'DEMO-SKU-1', 'Demo mug', '2', adolibarrMoney('15.00'), adolibarrMoney('30.00'), true, true),
        new OrderLine('502:0', 502, 0, 'DEMO-SKU-2', 'DEMO-SKU-2', 'Demo poster', '1', adolibarrMoney('8.40'), adolibarrMoney('8.40'), true, true),
    ];

    return new OrderSnapshot(
        'scommerce', '1001', null, 1, 'live', '77', null,
        ['name' => 'Web Customer', 'email' => 'web.demo@example.test', 'phone' => '+421900000000'],
        $shipping + ['method' => 'courier', 'title' => 'Courier', 'cost' => '4.80', 'address' => 'Demo street 1', 'zip' => '81101', 'city' => 'Bratislava', 'country' => 'SK'],
        $status, 2, '2026-12-06T10:00:00.000Z', '2026-12-06T10:00:00.000Z', 'EUR', adolibarrMoney($total ?? '43.20'), $lines, false,
    );
}

function adolibarrCapture(string $kind = 'final', string $environment = 'live', string $orderId = '1001', string $method = 'card'): IntegrationEvent
{
    $payment = (object) [
        'uuid' => '0192a4f0-7c1e-7d3a-9b1e-' . substr(hash('sha256', $kind . $orderId . $environment), 0, 12),
        'order_local_id' => $orderId,
        'commerce_source' => 'scommerce',
        'connection_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e99',
        'provider' => 'mock',
        'account_key' => 'acct_demo',
        'ledger_kind' => $kind,
    ];
    $transaction = (object) [
        'fact_id' => '0192a4f0-7c1e-7d3a-9b1e-' . substr(hash('sha256', 'fact' . $kind . $orderId), 0, 12),
        'uuid' => '0192a4f0-7c1e-7d3a-9b1e-' . substr(hash('sha256', 'tx' . $kind . $orderId), 0, 12),
        'provider_fact_id' => 'pi_demo_' . $kind,
        'amount_minor' => 4320,
        'currency' => 'EUR',
        'method_code' => $method,
    ];
    $context = new ExecutionContext($environment, $payment->connection_id, 'acct_demo', '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02', 'user-7');

    return PaymentCaptured::event($payment, $transaction, $context, IntegrationEvent::newId(), '2026-12-06T10:05:00.000Z', '2026-12-06T10:05:00.100Z');
}

/** The view the subscriber gets in production: the event through its installed minimisation policy. */
function adolibarrView(IntegrationEvent $event, string $consumerId): IntegrationEvent
{
    $minimiser = new Minimiser([$consumerId => ADolibarrSubscriber::MINIMISATION]);

    return $minimiser->project(EventRecord::forEvent($event, 1, 'eu', 1), $consumerId)->event;
}

/** Scope, mappings, runner and the subscriber wired as for one live connection. */
function adolibarrOrderStack(AdolibarrFakeDolibarr $dolibarr, array $config = [], ?OperationRunner $runner = null): object
{
    $scope = new SyncScope(ADOLIBARR_OCONN);
    $settings = OrderExportSettings::fromConfig($config);
    $mappings = new MappingRepository();
    $shop = new AdolibarrFakeShop();
    $shop->orders['1001'] = adolibarrOrder();
    $client = adolibarrClient($dolibarr->http);
    $references = new ExternalReferenceRepository();
    $runner ??= new DatabaseOperationRunner(60);

    foreach ([['payment_method', 'card', 6], ['shipping_method', 'courier', 2], ['tax_rate', 'SK', 20], ['warehouse', 'default', 1]] as [$domain, $key, $value]) {
        if ($mappings->getExact(new MappingQuery($domain, $key, ADOLIBARR_OCONN, 'live')) === null) {
            $mappings->put(new MappingChange($domain, $key, $value, ADOLIBARR_OCONN, 'live'));
        }
    }

    $products = new ProductIdentity($client, $references, $mappings, $shop, $scope);
    $builder = new OrderLineBuilder($products, $mappings, $scope, $settings);
    $exporter = new OrderExporter($client, $shop, new CustomerSync($client, $references, $runner, $scope, 'test-hmac-key'), $builder, $references, $runner, $scope, $settings);

    return (object) [
        'subscriber' => new ADolibarrSubscriber($exporter, $scope, $settings),
        'builder' => $builder,
        'mappings' => $mappings,
        'shop' => $shop,
        'scope' => $scope,
    ];
}

function adolibarrOrderBinding(): ?object
{
    return DB::table('afina_external_refs')->where('entity_type', 'sales_order')->where('local_id', '1001')->first();
}

function adolibarrRecordedCreate(): array
{
    return adolibarrFixture('order-export-create')['request']['body'];
}

function adolibarrDeliveryWorker(SubscriptionRegistry $registry, ?Minimiser $minimiser = null, int $attempts = 5): DeliveryWorker
{
    return new DeliveryWorker($registry, new EventStore(), new Backoff($attempts, 30, 3600, static fn (int $min, int $max) => $max), new Heartbeat(), 60, 10, null, $minimiser);
}

beforeEach(function () {
    adolibarrBoot();
    Carbon::setTestNow('2026-12-06 10:10:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

it('builds exactly the order body that was recorded against Dolibarr 20', function () {
    $stack = adolibarrOrderStack(new AdolibarrFakeDolibarr());

    $draft = $stack->builder->build(adolibarrOrder(), 4, 'card');

    expect($draft->body())->toEqual(adolibarrRecordedCreate())
        ->and($draft->refExt())->toBe('evo:default:order:1001')
        ->and($draft->warehouseId)->toBe(1);
});

it('exports the order on PaymentCaptured: create, validate and read back', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr);

    $outcome = $stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id()));

    expect($outcome->kind)->toBe('succeeded')
        ->and($outcome->receipt['exports'][0])->toMatchArray(['state' => 'validated', 'outcome' => 'exported', 'dolibarr_order_id' => 2, 'ref' => 'SO2612-0002'])
        ->and($dolibarr->creates)->toBe(1)
        ->and($dolibarr->validations)->toBe(1)
        ->and($dolibarr->unexpected)->toBe([]);

    $dolibarr->http->assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/orders') && $r->data() == adolibarrRecordedCreate());
    $dolibarr->http->assertSent(fn (Request $r) => str_ends_with($r->url(), '/orders/2/validate') && $r->data() === ['idwarehouse' => 1, 'notrigger' => 0]);

    $meta = json_decode(adolibarrOrderBinding()->metadata, true);
    expect(adolibarrOrderBinding()->external_id)->toBe('2')
        ->and($meta)->toMatchArray(['ref_ext' => 'evo:default:order:1001', 'state' => 'validated', 'ref' => 'SO2612-0002', 'verified' => true, 'adopted' => false])
        ->and(DB::table('afina_operations')->where('state', 'succeeded')->pluck('idempotency_key')->all())->toContain(
            'adolibarr/' . ADOLIBARR_OCONN . '/order/create/1001',
            'adolibarr/' . ADOLIBARR_OCONN . '/order/validate/1001',
        );
});

it('creates one Dolibarr order across 5 replays and later captures of the same order', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr);
    $event = adolibarrView(adolibarrCapture(), $stack->subscriber->id());

    foreach (range(1, 5) as $replay) {
        expect($stack->subscriber->handle($event)->kind)->toBe('succeeded');
    }

    $stack->subscriber->handle(adolibarrView(adolibarrCapture('deposit'), $stack->subscriber->id()));

    expect($dolibarr->creates)->toBe(1)
        ->and($dolibarr->validations)->toBe(1)
        ->and(DB::table('afina_external_refs')->where('entity_type', 'sales_order')->count())->toBe(1);
});

it('heals a kill between the POST and the local write by ref_ext: one Dolibarr order (MVP criterion 4)', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $runner = new AdolibarrKillingRunner(new DatabaseOperationRunner(60));
    $stack = adolibarrOrderStack($dolibarr, [], $runner);
    $event = adolibarrView(adolibarrCapture(), $stack->subscriber->id());

    expect(fn () => $stack->subscriber->handle($event))->toThrow(AdolibarrKilled::class);
    expect($dolibarr->creates)->toBe(1)
        ->and(adolibarrOrderBinding())->toBeNull()
        ->and(DB::table('afina_operations')->where('idempotency_key', 'like', '%/order/create/1001')->value('state'))->toBe('running');

    // Redelivered while the dead worker's lease is still live: nothing is sent, the delivery retries.
    $e = adolibarrCaught(fn () => $stack->subscriber->handle($event));
    expect($e)->toBeInstanceOf(RetryableIntegrationException::class)
        ->and($e->getMessage())->toStartWith('OPERATION_UNKNOWN:')
        ->and($dolibarr->creates)->toBe(1);

    // After the lease: the runner marks it unknown and the recovery finds the order by ref_ext.
    Carbon::setTestNow(Carbon::now()->addSeconds(61));

    foreach (range(1, 5) as $replay) {
        expect($stack->subscriber->handle($event)->kind)->toBe('succeeded');
    }

    $create = DB::table('afina_operations')->where('idempotency_key', 'like', '%/order/create/1001')->first();
    expect($dolibarr->creates)->toBe(1)
        ->and($dolibarr->validations)->toBe(1)
        ->and($create->state)->toBe('succeeded')
        ->and((int) $create->attempts)->toBe(1)
        ->and(adolibarrOrderBinding()->external_id)->toBe('2')
        ->and(json_decode(adolibarrOrderBinding()->metadata, true)['state'])->toBe('validated')
        ->and($dolibarr->unexpected)->toBe([]);
});

it('retries UNMAPPED_PRODUCT and succeeds once the SKU mapping is saved', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $dolibarr->sku2Linked = false;
    $stack = adolibarrOrderStack($dolibarr);
    $registry = new SubscriptionRegistry();
    $config = new Repository();
    $stack->subscriber->register($registry, $config);
    $publisher = new OutboxPublisher($registry, 'eu');
    $worker = adolibarrDeliveryWorker($registry, Minimiser::fromConfig((array) $config->get('cms.settings.aFina.minimisation')));

    $publisher->publish(adolibarrCapture());
    expect($worker->run()->retried)->toBe(1);

    $delivery = DB::table('afina_deliveries')->where('consumer_id', $stack->subscriber->id())->first();
    expect($delivery->status)->toBe(DeliveryStatus::RETRY)
        ->and($delivery->last_error)->toContain('UNMAPPED_PRODUCT')->toContain('[product_sku:DEMO-SKU-2]')
        ->and($dolibarr->creates)->toBe(0);

    $stack->mappings->put(new MappingChange(ProductIdentity::DOMAIN, 'DEMO-SKU-2', 2, ADOLIBARR_OCONN, 'live'));
    Carbon::setTestNow(Carbon::now()->addSeconds(30));

    expect($worker->run()->succeeded)->toBe(1)
        ->and($dolibarr->creates)->toBe(1)
        ->and(DB::table('afina_deliveries')->where('consumer_id', $stack->subscriber->id())->value('status'))->toBe(DeliveryStatus::SUCCEEDED);
    $dolibarr->http->assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/orders') && $r->data() == adolibarrRecordedCreate());
});

it('redelivers a dead delivery when the mapping it waited for is saved', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $dolibarr->sku2Linked = false;
    $stack = adolibarrOrderStack($dolibarr);
    $registry = new SubscriptionRegistry();
    $config = new Repository();
    $stack->subscriber->register($registry, $config);
    $stack->subscriber->requeueOnMapping($stack->mappings, new DeliveryOperations());
    $worker = adolibarrDeliveryWorker($registry, Minimiser::fromConfig((array) $config->get('cms.settings.aFina.minimisation')), 1);

    (new OutboxPublisher($registry, 'eu'))->publish(adolibarrCapture());
    expect($worker->run()->dead)->toBe(1);

    // Another mapping does not touch it; the one it names does.
    $stack->mappings->put(new MappingChange(ProductIdentity::DOMAIN, 'OTHER-SKU', 3, ADOLIBARR_OCONN, 'live'));
    expect(DB::table('afina_deliveries')->value('status'))->toBe(DeliveryStatus::DEAD);

    $stack->mappings->put(new MappingChange(ProductIdentity::DOMAIN, 'DEMO-SKU-2', 2, ADOLIBARR_OCONN, 'live'));
    expect(DB::table('afina_deliveries')->value('status'))->toBe(DeliveryStatus::QUEUED)
        ->and($worker->run()->succeeded)->toBe(1)
        ->and($dolibarr->creates)->toBe(1);
});

it('adopts the Dolibarr order that already carries the ref_ext instead of creating a second', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $dolibarr->exists = $dolibarr->validated = true;
    $stack = adolibarrOrderStack($dolibarr);

    $outcome = $stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id()));

    expect($outcome->receipt['exports'][0])->toMatchArray(['outcome' => 'adopted', 'state' => 'validated', 'dolibarr_order_id' => 2, 'ref' => 'SO2612-0002'])
        ->and($dolibarr->creates)->toBe(0)
        ->and($dolibarr->validations)->toBe(0)
        ->and(json_decode(adolibarrOrderBinding()->metadata, true)['adopted'])->toBeTrue();
    $dolibarr->http->assertNotSent(fn (Request $r) => $r->method() === 'POST' && str_contains($r->url(), '/orders'));
});

it('validates an adopted draft order before reading it back', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $dolibarr->exists = true;
    $stack = adolibarrOrderStack($dolibarr);

    $stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id()));

    expect($dolibarr->creates)->toBe(0)->and($dolibarr->validations)->toBe(1);
});

it('flags a read-back that differs from the EVO order and never creates another order', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $dolibarr->tamper = function (array $order): array {
        $order['lines'][1]['qty'] = '3';

        return $order;
    };
    $stack = adolibarrOrderStack($dolibarr);
    $event = adolibarrView(adolibarrCapture(), $stack->subscriber->id());

    $e = adolibarrCaught(fn () => $stack->subscriber->handle($event));
    expect($e)->toBeInstanceOf(PermanentIntegrationException::class)
        ->and($e->getMessage())->toStartWith('ORDER_STATE_CONFLICT:')->toContain('(lines)')
        ->and($e->remedy)->toBe('aDolibarr::global.error_order_state_conflict');
    expect(json_decode(adolibarrOrderBinding()->metadata, true))->toMatchArray(['state' => 'conflict', 'conflict' => 'lines']);

    // A redelivery reads the order again and stays parked while it still differs.
    expect(fn () => $stack->subscriber->handle($event))->toThrow(PermanentIntegrationException::class);

    // The operator adjusted the order in Dolibarr: the next redelivery clears the conflict.
    $dolibarr->tamper = null;

    expect($stack->subscriber->handle($event)->receipt['exports'][0])->toMatchArray(['state' => 'validated', 'ref' => 'SO2612-0002'])
        ->and(json_decode(adolibarrOrderBinding()->metadata, true))->not->toHaveKey('conflict')
        ->and($dolibarr->creates)->toBe(1)
        ->and($dolibarr->validations)->toBe(1);
});

it('waits for the operator on a refused lookup or create and runs again after the fix, with one POST', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr);
    $event = adolibarrView(adolibarrCapture(), $stack->subscriber->id());
    $once = function () use ($dolibarr): mixed {
        $dolibarr->onLookup = $dolibarr->onCreate = null;

        return adolibarrReplay('probe-supplierorders-module-off');
    };

    $dolibarr->onLookup = $once;
    $e = adolibarrCaught(fn () => $stack->subscriber->handle($event));
    expect($e)->toBeInstanceOf(PermanentIntegrationException::class)
        ->and($e->getMessage())->toStartWith('PERMISSION_DENIED:');

    $dolibarr->onCreate = $once;
    $e = adolibarrCaught(fn () => $stack->subscriber->handle($event));
    expect($e)->toBeInstanceOf(PermanentIntegrationException::class)
        ->and($e->getMessage())->toStartWith('PERMISSION_DENIED:')
        ->and($dolibarr->creates)->toBe(0)
        ->and(DB::table('afina_operations')->where('idempotency_key', 'like', '%/order/create/1001')->value('state'))->toBe('pending');

    expect($stack->subscriber->handle($event)->kind)->toBe('succeeded')
        ->and($dolibarr->creates)->toBe(1);
});

it('keeps a read-back that is still a draft after validation retryable', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $dolibarr->tamper = fn (array $order): array => ['statut' => '0'] + $order;
    $stack = adolibarrOrderStack($dolibarr);

    $e = adolibarrCaught(fn () => $stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id())));
    expect($e)->toBeInstanceOf(RetryableIntegrationException::class)
        ->and($e->getMessage())->toStartWith('INVALID_RESPONSE:');
    expect(json_decode(adolibarrOrderBinding()->metadata, true)['state'])->toBe('created');
});

it('hands the consumer only the allowlisted payment fields', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr);
    $registry = new SubscriptionRegistry();
    $config = new Repository(['cms' => ['settings' => ['aFina' => ['minimisation' => ['default' => ['mode' => 'observe'], 'recipients' => []]]]]]);
    $stack->subscriber->register($registry, $config);
    $minimiser = Minimiser::fromConfig((array) $config->get('cms.settings.aFina.minimisation'));
    $event = adolibarrCapture();

    $view = $minimiser->project(EventRecord::forEvent($event, 1, 'eu', 1), $stack->subscriber->id())->event->payload;

    expect($config->get('cms.settings.aFina.minimisation.recipients')[$stack->subscriber->id()])->toBe(ADolibarrSubscriber::MINIMISATION)
        // The kernel keeps a pruned object as an empty one: `context` arrives without any member.
        ->and($view)->toBe([
            'ledger_kind' => 'final',
            'method_code' => 'card',
            'environment' => 'live',
            'context' => [],
            'allocations' => [['commerce_source' => 'scommerce', 'order_local_id' => '1001']],
        ]);

    (new OutboxPublisher($registry, 'eu'))->publish($event);
    expect(adolibarrDeliveryWorker($registry, $minimiser)->run()->succeeded)->toBe(1)
        ->and($dolibarr->creates)->toBe(1);
});

it('keeps an operator minimisation policy and fails loudly on the observe-only view', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr);
    $registry = new SubscriptionRegistry();
    $id = $stack->subscriber->id();
    $config = new Repository(['cms' => ['settings' => ['aFina' => ['minimisation' => ['recipients' => [$id => ['mode' => 'observe']]]]]]]);
    $stack->subscriber->register($registry, $config);

    expect($config->get('cms.settings.aFina.minimisation.recipients')[$id])->toBe(['mode' => 'observe']);

    (new OutboxPublisher($registry, 'eu'))->publish(adolibarrCapture());
    expect(adolibarrDeliveryWorker($registry, Minimiser::fromConfig((array) $config->get('cms.settings.aFina.minimisation')))->run()->dead)->toBe(1)
        ->and(DB::table('afina_deliveries')->value('last_error'))->toContain('MINIMISATION_POLICY_MISSING')
        ->and($dolibarr->creates)->toBe(0);
});

it('takes only payments of its own environment', function () {
    $stack = adolibarrOrderStack(new AdolibarrFakeDolibarr());
    $registry = new SubscriptionRegistry();
    $stack->subscriber->register($registry, new Repository());

    expect($registry->consumersFor(adolibarrCapture()))->toBe([$stack->subscriber->id()])
        ->and($registry->consumersFor(adolibarrCapture('final', 'test')))->toBe([]);
});

it('ignores events that are not export triggers', function (Closure $event, array $config, Closure $arrange) {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr, $config);
    $arrange($stack);

    $outcome = $stack->subscriber->handle($event($stack->subscriber->id()));

    expect($outcome->kind)->toBe('succeeded')
        ->and($dolibarr->creates)->toBe(0)
        ->and(adolibarrOrderBinding())->toBeNull();
})->with([
    'kind not exported' => [fn (string $id) => adolibarrView(adolibarrCapture('deposit'), $id), ['sales_order' => ['export_on_kinds' => ['final']]], fn () => null],
    'method exports on order creation' => [fn (string $id) => adolibarrView(adolibarrCapture('final', 'live', '1001', 'cod'), $id), ['sales_order' => ['export_on_by_payment_method' => ['cod' => 'order_created']]], fn () => null],
    'caused by aDolibarr' => [fn (string $id) => IntegrationEvent::fromArray(['source' => 'adolibarr'] + adolibarrView(adolibarrCapture(), $id)->toArray()), [], fn () => null],
    'no order link' => [fn (string $id) => adolibarrView(adolibarrCapture('final', 'live', ''), $id), [], fn () => null],
    'cancelled order' => [fn (string $id) => adolibarrView(adolibarrCapture(), $id), [], fn ($stack) => $stack->shop->orders['1001'] = adolibarrOrder([], [], null, 9)],
]);

it('maps export failures to retryable and permanent delivery errors', function (Closure $arrange, string $class, string $code) {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr);
    $arrange($stack, $dolibarr);

    $e = adolibarrCaught(fn () => $stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id())));

    expect($e)->toBeInstanceOf($class)
        ->and($e->getMessage())->toStartWith($code . ':');
})->with([
    'unmapped payment method' => [fn ($s) => $s->mappings->put(new MappingChange('payment_method', 'card', null, ADOLIBARR_OCONN, 'live', expectedRevision: 1, tombstone: true)), RetryableIntegrationException::class, 'UNMAPPED_PAYMENT_METHOD'],
    'unmapped warehouse' => [fn ($s) => $s->mappings->put(new MappingChange('warehouse', 'default', null, ADOLIBARR_OCONN, 'live', expectedRevision: 1, tombstone: true)), RetryableIntegrationException::class, 'UNMAPPED_WAREHOUSE'],
    'foreign currency' => [fn ($s) => $s->shop->orders['1001'] = new OrderSnapshot('scommerce', '1001', null, 1, 'live', '77', null, [], [], 1, 2, '2026-12-06T10:00:00.000Z', '2026-12-06T10:00:00.000Z', 'CZK', Money::fromDecimalString('100.00', 'CZK'), [], false), PermanentIntegrationException::class, 'CURRENCY_UNSUPPORTED'],
    'order missing in the shop' => [fn ($s) => $s->shop->orders = [], PermanentIntegrationException::class, 'NOT_FOUND'],
    'Dolibarr rejects the order' => [fn ($s, $d) => $d->onCreate = fn () => adolibarrReplay('order-create-missing-socid'), PermanentIntegrationException::class, 'VALIDATION'],
    'Dolibarr fails during the create' => [fn ($s, $d) => $d->onCreate = fn () => Factory::response('{"error":{"code":500,"message":"boom"}}', 500), RetryableIntegrationException::class, 'OPERATION_UNKNOWN'],
]);

it('waits for an unresolved create, then exports with the current data instead of dying on IDEMPOTENCY_MISMATCH', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $dolibarr->onCreate = fn () => Factory::response('{"error":{"code":500,"message":"boom"}}', 500);
    $stack = adolibarrOrderStack($dolibarr);
    $event = adolibarrView(adolibarrCapture(), $stack->subscriber->id());

    expect(fn () => $stack->subscriber->handle($event))->toThrow(RetryableIntegrationException::class);

    // A second payment by another method changes the order body while the first outcome is unknown.
    $stack->mappings->put(new MappingChange('payment_method', 'bank', 7, ADOLIBARR_OCONN, 'live'));
    $dolibarr->onCreate = null;
    $second = adolibarrView(adolibarrCapture('final', 'live', '1001', 'bank'), $stack->subscriber->id());

    // Dolibarr holds no order for the ref_ext: recovery proves the first attempt absent, the current order is sent.
    expect($stack->subscriber->handle($second)->kind)->toBe('succeeded');

    $create = DB::table('afina_operations')->where('idempotency_key', 'like', '%/order/create/1001')->first();
    expect($dolibarr->creates)->toBe(1)
        ->and($create->state)->toBe('succeeded')
        ->and(json_decode(adolibarrOrderBinding()->metadata, true)['state'])->toBe('validated');
});

it('waits for a running create of a changed order, then adopts the order by ref_ext and verifies it', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr, [], new AdolibarrKillingRunner(new DatabaseOperationRunner(60)));
    $stack->mappings->put(new MappingChange('payment_method', 'bank', 7, ADOLIBARR_OCONN, 'live'));

    expect(fn () => $stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id())))->toThrow(AdolibarrKilled::class);

    // A second payment by another method: a different order body, the same create key.
    $second = adolibarrView(adolibarrCapture('final', 'live', '1001', 'bank'), $stack->subscriber->id());
    $e = adolibarrCaught(fn () => $stack->subscriber->handle($second));

    expect($e)->toBeInstanceOf(RetryableIntegrationException::class)
        ->and($e->getMessage())->toStartWith('OPERATION_UNKNOWN:');

    Carbon::setTestNow(Carbon::now()->addSeconds(61));

    expect($stack->subscriber->handle($second)->kind)->toBe('succeeded')
        ->and($dolibarr->creates)->toBe(1)
        ->and(json_decode(adolibarrOrderBinding()->metadata, true)['state'])->toBe('validated');
});

it('adds an adjustment line for a total that disagrees with the lines, or fails when told to', function () {
    $stack = adolibarrOrderStack(new AdolibarrFakeDolibarr());
    $order = adolibarrOrder([], [], '42.00');

    $e = adolibarrCaught(fn () => $stack->builder->build($order, 4, 'card'));
    expect($e)->toBeInstanceOf(SyncFailure::class)
        ->and($e->errorCode)->toBe('UNMAPPED_PRODUCT')
        ->and($e->mappingKey)->toBe('product_sku:ADJUSTMENT');

    $stack->mappings->put(new MappingChange(ProductIdentity::DOMAIN, 'ADJUSTMENT', 9, ADOLIBARR_OCONN, 'live'));
    $last = $stack->builder->build($order, 4, 'card')->lines[3];

    expect($last)->toMatchArray(['fk_product' => 9, 'product_type' => 1, 'qty' => 1, 'subprice' => -1.0, 'tva_tx' => 20.0, 'label' => 'Price adjustment (EVO)', 'ref_ext' => 'evo:line:adjustment', 'rang' => 4]);

    $strict = adolibarrOrderStack(new AdolibarrFakeDolibarr(), ['sales_order' => ['total_mismatch' => 'fail']]);
    $e = adolibarrCaught(fn () => $strict->builder->build($order, 4, 'card'));
    expect($e->errorCode)->toBe('ORDER_TOTAL_MISMATCH')->and($e->retryable)->toBeFalse();
});

it('turns an unlinked SKU into a free-text line when configured', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $dolibarr->sku2Linked = false;
    $stack = adolibarrOrderStack($dolibarr, ['sales_order' => ['unmapped_line' => 'free_text']]);

    $line = $stack->builder->build(adolibarrOrder(), 4, 'card')->lines[1];

    expect($line)->not->toHaveKey('fk_product')
        ->and($line)->toMatchArray(['product_type' => 0, 'label' => 'DEMO-SKU-2 Demo poster', 'subprice' => 7.0]);
});

it('adds no shipping line and no shipping method for a delivery-less checkout', function () {
    $stack = adolibarrOrderStack(new AdolibarrFakeDolibarr());

    $draft = $stack->builder->build(adolibarrOrder(['required' => false, 'method' => 'pickup'], [], '38.40'), 4, 'card');

    expect($draft->lines)->toHaveCount(2)
        ->and($draft->header)->not->toHaveKey('shipping_method_id');
});

it('fails a shipping line without a linked shipping product as UNMAPPED_SHIPPING_PRODUCT', function () {
    $stack = adolibarrOrderStack(new AdolibarrFakeDolibarr(), ['sales_order' => ['shipping_product_ref' => 'NO-SHIP']]);

    $e = adolibarrCaught(fn () => $stack->builder->build(adolibarrOrder(), 4, 'card'));
    expect($e->errorCode)->toBe('UNMAPPED_SHIPPING_PRODUCT')
        ->and($e->retryable)->toBeTrue()
        ->and($e->mappingKey)->toBe('product_sku:NO-SHIP');
});

it('hashes the draft and the recorded read-back alike', function () {
    $readBack = adolibarrFixture('order-export-readback')['body']['lines'];
    $sent = adolibarrRecordedCreate()['lines'];

    expect(DolibarrOrderDraft::hashLines($readBack))->toBe(DolibarrOrderDraft::hashLines($sent))
        ->and(DolibarrOrderDraft::hashLines(array_reverse($sent)))->toBe(DolibarrOrderDraft::hashLines($sent));
});

it('has an operator message for every export failure code', function () {
    $lang = require adolibarrPath('lang/en/global.php');

    foreach (['UNMAPPED_PAYMENT_METHOD', 'UNMAPPED_SHIPPING_METHOD', 'UNMAPPED_SHIPPING_PRODUCT', 'UNMAPPED_TAX_RATE', 'UNMAPPED_WAREHOUSE',
        'CURRENCY_UNSUPPORTED', 'ORDER_TOTAL_MISMATCH', 'ORDER_STATE_CONFLICT', 'IDEMPOTENCY_MISMATCH', 'MINIMISATION_POLICY_MISSING', 'NOT_MODIFIED', 'NOT_FOUND', 'INVALID_RESPONSE'] as $code) {
        expect($lang)->toHaveKey(str_replace('aDolibarr::global.', '', (new SyncFailure($code, 'x'))->messageKey()));
    }
});
