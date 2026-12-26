<?php

require_once __DIR__ . '/../reconciliation.php';

use Carbon\Carbon;
use Elcreator\aDolibarr\Connection\Liveness;
use Elcreator\aDolibarr\Orders\ADolibarrSubscriber;
use Elcreator\aDolibarr\Orders\DolibarrOrderDraft;
use Elcreator\aDolibarr\Orders\LineTax;
use Elcreator\aDolibarr\Orders\OrderDetails;
use Elcreator\aDolibarr\Orders\OrderDetailsReader;
use Elcreator\aDolibarr\Orders\OrderExporter;
use Elcreator\aDolibarr\Orders\OrderExportSettings;
use Elcreator\aDolibarr\Orders\OrderLineBuilder;
use Elcreator\aDolibarr\Orders\OrderPaymentsReader;
use Elcreator\aDolibarr\Orders\OrderTotals;
use Elcreator\aDolibarr\Reconciliation\OrderAccess;
use Elcreator\aDolibarr\Sync\CustomerSync;
use Elcreator\aDolibarr\Sync\ProductIdentity;
use Elcreator\aDolibarr\Sync\SyncFailure;
use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderTotals as KernelOrderTotals;
use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Commerce\PostalAddress;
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
use Elcreator\aFina\Delivery\ServiceUnavailableException;
use Elcreator\aFina\Events\EventRecord;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Events\PaymentCaptured;
use Elcreator\aFina\Finance\Internal\CaptureTreatment;
use Elcreator\aFina\Finance\Internal\InternalCapture;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\Payments\PaymentQueries;
use Elcreator\aFina\Finance\ProviderRegistry;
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
use Illuminate\Http\Client\ConnectionException;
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
    /** @var (Closure(): mixed)|null runs before the validate POST; a non-null answer replaces it */
    public ?Closure $onValidate = null;
    /** @var (Closure(string): mixed)|null answers every request while Dolibarr is down */
    public ?Closure $outage = null;
    /** @var (Closure(): mixed)|null answers the liveness check instead of the recorded status */
    public ?Closure $onStatus = null;
    public int $statusChecks = 0;
    public int $requests = 0;
    /** @var list<string> every request, as `METHOD path` */
    public array $routes = [];
    /** @var (Closure(string, Request): mixed)|null answers a request first; null leaves it to the recorded answers */
    public ?Closure $intercept = null;
    /** Cancellation (D11): the order's state in Dolibarr and the PUTs that cancel it. */
    public bool $cancelled = false;
    public bool $billed = false;
    public bool $shipped = false;
    public bool $keepsStatus = false;
    public ?string $stockOnValidate = null;
    public int $cancels = 0;
    public Factory $http;

    public function __construct()
    {
        $this->http = adolibarrHttp(['*' => fn (Request $r) => $this->answer($r)]);
    }

    private function answer(Request $r): mixed
    {
        $path = substr((string) parse_url($r->url(), PHP_URL_PATH), strlen('/api/index.php/'));
        $route = $r->method() . ' ' . $path;
        $this->requests++;
        $this->routes[] = $route;
        $this->statusChecks += $route === 'GET status' ? 1 : 0;

        if ($this->outage !== null) {
            return ($this->outage)($route);
        }

        if ($this->intercept !== null && ($answer = ($this->intercept)($route, $r)) !== null) {
            return $answer;
        }

        return match (true) {
            $route === 'GET status' => $this->onStatus !== null ? ($this->onStatus)() : adolibarrReplay('status'),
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
            $route === 'PUT orders/2' => $this->cancelOrder($r),
            $route === 'GET orders/2/shipment' => $this->shipped ? Factory::response('[{"id":"1","ref":"SH2612-0001"}]', 200, ['Content-Type' => 'application/json'])
                : Factory::response('{"error":{"code":404,"message":"Shipments not found"}}', 404),
            $route === 'GET setup/conf/STOCK_CALCULATE_ON_VALIDATE_ORDER' => $this->stockOnValidate === null
                ? Factory::response('{"error":{"code":400,"message":"Error Bad or unknown value for constantname"}}', 400)
                : Factory::response(json_encode($this->stockOnValidate), 200, ['Content-Type' => 'application/json']),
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
        if ($this->onValidate !== null && ($answer = ($this->onValidate)()) !== null) {
            return $answer;
        }

        if ($this->validated) {
            return adolibarrReplay('order-export-validate-again');
        }

        $this->validations++;
        $this->validated = true;

        return adolibarrReplay('order-export-validate');
    }

    private function cancelOrder(Request $r): mixed
    {
        if ($r->data() !== ['statut' => -1, 'status' => -1]) {
            return $this->stray('PUT orders/2 ' . json_encode($r->data()));
        }

        $this->cancels++;
        $this->cancelled = !$this->keepsStatus;

        return $this->order('order-export-readback');
    }

    /** The recorded order, as a draft until the fake has validated it. */
    public function order(string $fixture): mixed
    {
        $body = adolibarrFixture($fixture)['body'];
        $patch = function (array $order): array {
            if (!$this->validated) {
                $order['statut'] = $order['status'] = '0';
                $order['ref'] = '(PROV2)';
            }

            if ($this->cancelled) {
                $order['statut'] = $order['status'] = '-1';
            }

            $order['billed'] = $this->billed ? '1' : '0';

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

/** What the shop knows beyond the kernel snapshot: reference, line taxes, totals, voucher flags. */
final class AdolibarrFakeDetails implements OrderDetailsReader
{
    public ?OrderDetails $details = null;

    public function read(OrderSnapshot $order): OrderDetails
    {
        return $this->details ?? new OrderDetails();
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
function adolibarrOrder(array $shipping = [], array $lines = [], ?string $total = null, int $status = 1, int $paymentStatus = 3, ?string $reference = null, ?KernelOrderTotals $totals = null): OrderSnapshot
{
    $lines = $lines ?: [
        new OrderLine('501:0', 501, 0, 'DEMO-SKU-1', 'DEMO-SKU-1', 'Demo mug', '2', adolibarrMoney('15.00'), adolibarrMoney('30.00'), true, true),
        new OrderLine('502:0', 502, 0, 'DEMO-SKU-2', 'DEMO-SKU-2', 'Demo poster', '1', adolibarrMoney('8.40'), adolibarrMoney('8.40'), true, true),
    ];

    return new OrderSnapshot(
        'scommerce', '1001', null, 1, 'live', '77', null,
        ['name' => 'Web Customer', 'email' => 'web.demo@example.test', 'phone' => '+421900000000'],
        $shipping + ['method' => 'courier', 'title' => 'Courier', 'cost' => '4.80', 'address' => 'Demo street 1', 'zip' => '81101', 'city' => 'Bratislava', 'country' => 'SK'],
        $status, $paymentStatus, '2026-12-06T10:00:00.000Z', '2026-12-06T10:00:00.000Z', 'EUR', adolibarrMoney($total ?? '43.20'), $lines, false,
        $reference, $totals,
    );
}

function adolibarrCapture(string $kind = 'final', string $environment = 'live', string $orderId = '1001', string $method = 'card', bool $internal = false, int $amountMinor = 4320): IntegrationEvent
{
    // An internal payment source (K21): provider is the source id, no connection, no account.
    $payment = (object) [
        'uuid' => '0192a4f0-7c1e-7d3a-9b1e-' . substr(hash('sha256', $kind . $orderId . $environment . $method), 0, 12),
        'order_local_id' => $orderId,
        'commerce_source' => 'scommerce',
        'connection_id' => $internal ? '' : '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e99',
        'provider' => $internal ? $method : 'mock',
        'account_key' => $internal ? '' : 'acct_demo',
        'ledger_kind' => $kind,
    ];
    $transaction = (object) [
        'fact_id' => '0192a4f0-7c1e-7d3a-9b1e-' . substr(hash('sha256', 'fact' . $kind . $orderId . $method), 0, 12),
        'uuid' => '0192a4f0-7c1e-7d3a-9b1e-' . substr(hash('sha256', 'tx' . $kind . $orderId . $method), 0, 12),
        'provider_fact_id' => 'pi_demo_' . $kind . '_' . $method,
        'amount_minor' => $amountMinor,
        'currency' => 'EUR',
        'method_code' => $method,
    ];
    $context = new ExecutionContext($environment, $payment->connection_id, $payment->account_key, '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02', 'user-7');

    return PaymentCaptured::event($payment, $transaction, $context, IntegrationEvent::newId(), '2026-12-06T10:05:00.000Z', '2026-12-06T10:05:00.100Z');
}

/** The view the subscriber gets in production: the event through its installed minimisation policy. */
function adolibarrView(IntegrationEvent $event, string $consumerId): IntegrationEvent
{
    $minimiser = new Minimiser([$consumerId => ADolibarrSubscriber::MINIMISATION]);

    return $minimiser->project(EventRecord::forEvent($event, 1, 'eu', 1), $consumerId)->event;
}

/** Scope, mappings, runner and the subscriber wired as for one live connection. */
function adolibarrOrderStack(AdolibarrFakeDolibarr $dolibarr, array $config = [], ?OperationRunner $runner = null, bool $reconcile = false): object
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
    $details = new AdolibarrFakeDetails();
    $builder = new OrderLineBuilder($products, $mappings, $scope, $settings, $details, new OrderPaymentsReader($mappings, $scope));
    $orders = $reconcile ? adolibarrReconciliation(new OrderAccess($scope, $settings, static fn () => $client, static fn () => $shop)) : null;
    $exporter = new OrderExporter($client, $shop, new CustomerSync($client, $references, $runner, $scope, 'test-hmac-key'), $builder, $references, $runner, $scope, $settings, $orders);

    return (object) [
        'subscriber' => new ADolibarrSubscriber($exporter, $scope, $settings, new Liveness(fn () => adolibarrClient($dolibarr->http, ['read_retries' => 0]), (int) ($config['health']['liveness_ttl'] ?? 0))),
        'builder' => $builder,
        'mappings' => $mappings,
        'shop' => $shop,
        'scope' => $scope,
        'details' => $details,
        'orders' => $orders,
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

/**
 * The recorded create body with the ranks sent since D07: count + 1 onwards instead of the
 * recorded 1..count, which Dolibarr stored shifted (see `order-export-readback`), and 11:30 UTC of the order's day
 * instead of its time (since TZ02).
 */
function adolibarrExpectedCreate(): array
{
    $body = ['date' => 1796556600] + adolibarrRecordedCreate();

    foreach ($body['lines'] as $i => $line) {
        $body['lines'][$i]['rang'] = count($body['lines']) + 1 + $i;
    }

    return $body;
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

    expect($draft->body())->toEqual(adolibarrExpectedCreate())
        ->and($draft->refExt())->toBe('evo:default:order:1001')
        ->and($draft->warehouseId)->toBe(1);
});

it('gives a new thirdparty the country of the buyer: billing, then contact, then delivery', function (array $change, ?string $expected) {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr);
    $stack->mappings->put(new MappingChange('tax_rate', '*', 20, ADOLIBARR_OCONN, 'live'));
    $stack->shop->orders['1001'] = new OrderSnapshot(...($change + get_object_vars(adolibarrOrder())));

    $stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id()));

    $sent = $dolibarr->http->recorded(fn (Request $r) => str_ends_with($r->url(), '/thirdparties') && $r->method() === 'POST')->first()[0]->data();
    expect($sent['country_code'] ?? null)->toBe($expected);
})->with([
    'delivery only' => [[], 'SK'],
    'contact' => [['contact' => ['name' => 'Web Customer', 'email' => 'web.demo@example.test', 'country' => 'cz']], 'CZ'],
    'billing' => [['billingAddress' => new PostalAddress(country: 'AT'), 'contact' => ['name' => 'Web Customer', 'country' => 'CZ']], 'AT'],
    'a name is no code' => [['shipping' => ['method' => 'courier', 'title' => 'Courier', 'cost' => '4.80', 'country' => 'Slovakia']], null],
]);

it('exports the order on PaymentCaptured: create, validate and read back', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr);

    $outcome = $stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id()));

    expect($outcome->kind)->toBe('succeeded')
        ->and($outcome->receipt['exports'][0])->toMatchArray(['state' => 'validated', 'outcome' => 'exported', 'dolibarr_order_id' => 2, 'ref' => 'SO2612-0002'])
        ->and($dolibarr->creates)->toBe(1)
        ->and($dolibarr->validations)->toBe(1)
        ->and($dolibarr->unexpected)->toBe([]);

    $dolibarr->http->assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/orders') && $r->data() == adolibarrExpectedCreate());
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
    $dolibarr->http->assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/orders') && $r->data() == adolibarrExpectedCreate());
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

it('verifies an adopted draft order against the EVO order, then validates and reads it back', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $dolibarr->exists = true;
    $stack = adolibarrOrderStack($dolibarr);

    $outcome = $stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id()));
    $routes = array_map(static fn (array $pair) => $pair[0]->method() . ' ' . substr((string) parse_url($pair[0]->url(), PHP_URL_PATH), strlen('/api/index.php/')),
        $dolibarr->http->recorded()->all());
    $orderRoutes = array_values(array_filter($routes, static fn (string $route) => str_contains($route, 'orders/2')));

    expect($outcome->receipt['exports'][0])->toMatchArray(['outcome' => 'adopted', 'state' => 'validated'])
        ->and($dolibarr->creates)->toBe(0)
        ->and($dolibarr->validations)->toBe(1)
        ->and($orderRoutes)->toBe(['GET orders/2', 'POST orders/2/validate', 'GET orders/2']);
});

it('never validates a found draft that differs from the EVO order, adopted or recovered', function (bool $recovered) {
    $dolibarr = new AdolibarrFakeDolibarr();
    $dolibarr->exists = !$recovered;
    $stack = adolibarrOrderStack($dolibarr, [], $recovered ? new AdolibarrKillingRunner(new DatabaseOperationRunner(60)) : null);
    $event = adolibarrView(adolibarrCapture(), $stack->subscriber->id());

    if ($recovered) {
        // The create reached Dolibarr, its answer was lost: the recovery finds the order by ref_ext, adopted=false.
        expect(fn () => $stack->subscriber->handle($event))->toThrow(AdolibarrKilled::class);
        Carbon::setTestNow(Carbon::now()->addSeconds(61));
    }

    $dolibarr->tamper = function (array $order): array {
        $order['lines'][0]['subprice'] = '1.00000000';

        return $order;
    };

    $e = adolibarrCaught(fn () => $stack->subscriber->handle($event));
    expect($e)->toBeInstanceOf(PermanentIntegrationException::class)
        ->and($e->getMessage())->toStartWith('ORDER_STATE_CONFLICT:')->toContain('(lines)')
        ->and($dolibarr->validations)->toBe(0)
        ->and($dolibarr->creates)->toBe($recovered ? 1 : 0)
        ->and(json_decode(adolibarrOrderBinding()->metadata, true))->toMatchArray(['state' => 'conflict', 'conflict' => 'lines', 'adopted' => !$recovered]);
    $dolibarr->http->assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/validate'));

    // A replay of the binding compares again before validating.
    expect(fn () => $stack->subscriber->handle($event))->toThrow(PermanentIntegrationException::class)
        ->and($dolibarr->validations)->toBe(0);
})->with(['adopted by ref_ext' => [false], 'recovered after a lost answer' => [true]]);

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
        ->and($e->remedy)->toBe('aDolibarr::global.error_order_state_conflict')
        ->and($dolibarr->validations)->toBe(0);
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

it('never validates a draft whose VAT code or discount differs at the same rate and price, and does once it is repaired', function (bool $recovered, array $change, string $detail) {
    $dolibarr = new AdolibarrFakeDolibarr();
    $dolibarr->exists = !$recovered;
    $stack = adolibarrOrderStack($dolibarr, [], $recovered ? new AdolibarrKillingRunner(new DatabaseOperationRunner(60)) : null);
    $event = adolibarrView(adolibarrCapture(), $stack->subscriber->id());

    if ($recovered) {
        expect(fn () => $stack->subscriber->handle($event))->toThrow(AdolibarrKilled::class);
        Carbon::setTestNow(Carbon::now()->addSeconds(61));
    }

    // The recorded read-back lists the shipping line first, so lines[0] is not the first item.
    $dolibarr->tamper = function (array $order) use ($change): array {
        $order['lines'][0] = $change + $order['lines'][0];

        return $order;
    };

    $e = adolibarrCaught(fn () => $stack->subscriber->handle($event));
    expect($e)->toBeInstanceOf(PermanentIntegrationException::class)
        ->and($e->getMessage())->toStartWith('ORDER_STATE_CONFLICT:')->toContain("(lines): evo:line:shipping {$detail}; adjust it")
        ->and($dolibarr->validations)->toBe(0)
        ->and(json_decode(adolibarrOrderBinding()->metadata, true))->toMatchArray(['state' => 'conflict', 'conflict' => 'lines']);

    $dolibarr->tamper = null;
    $receipt = $stack->subscriber->handle($event)->receipt['exports'][0];

    expect($receipt)->toMatchArray(['state' => 'validated'])->not->toHaveKey('unverified')
        ->and(json_decode(adolibarrOrderBinding()->metadata, true))->not->toHaveKey('conflict')
        ->and($dolibarr->creates)->toBe($recovered ? 1 : 0)
        ->and($dolibarr->validations)->toBe(1);
})->with(['adopted' => [false], 'recovered' => [true]])->with([
    'VAT code' => [['vat_src_code' => 'REVERSE'], 'vat_code REVERSE instead of none'],
    'discount' => [['remise_percent' => '10', 'total_ht' => '3.60000000'], 'discount 10 instead of 0'],
]);

it('exports on a Dolibarr that adds the local taxes of the seller by itself, and says they are unverified', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $dolibarr->tamper = function (array $order): array {
        $order['lines'][0]['localtax1_tx'] = '5.2000';

        return $order;
    };
    $stack = adolibarrOrderStack($dolibarr);

    expect($stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id()))->receipt['exports'][0])
        ->toMatchArray(['state' => 'validated', 'unverified' => ['local_tax1']]);
});

it('flags a VAT code that changed while the order was being validated', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $dolibarr->tamper = function (array $order) use ($dolibarr): array {
        $order['lines'][0]['vat_src_code'] = $dolibarr->validated ? 'REVERSE' : '';

        return $order;
    };
    $stack = adolibarrOrderStack($dolibarr);

    expect(adolibarrCaught(fn () => $stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id())))->getMessage())->toContain('vat_code REVERSE')
        ->and(json_decode(adolibarrOrderBinding()->metadata, true))->toMatchArray(['state' => 'conflict'])->not->toHaveKey('verified');
});

it('finishes a draft bound before the line baseline on its old hash, and says what stayed unverified', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $dolibarr->onValidate = fn () => throw new AdolibarrKilled('worker killed before the validation');
    $stack = adolibarrOrderStack($dolibarr);
    $event = adolibarrView(adolibarrCapture(), $stack->subscriber->id());
    adolibarrCaught(fn () => $stack->subscriber->handle($event));
    $meta = json_decode(adolibarrOrderBinding()->metadata, true);
    expect($meta)->toHaveKeys(['lines', 'lines_hash']);
    unset($meta['lines']);
    DB::table('afina_external_refs')->where('id', adolibarrOrderBinding()->id)->update(['metadata' => json_encode($meta)]);
    DB::table('afina_operations')->where('idempotency_key', 'like', '%/order/validate/1001')->delete();
    $dolibarr->onValidate = null;

    $dolibarr->tamper = function (array $order): array {
        $order['lines'][0]['qty'] = '3';

        return $order;
    };
    expect(adolibarrCaught(fn () => $stack->subscriber->handle($event))->getMessage())->toContain('(lines); adjust it')
        ->and($dolibarr->validations)->toBe(0);

    $dolibarr->tamper = null;
    $unverified = ['vat_code', 'local_tax1', 'local_tax2', 'line_type', 'tax_base'];

    expect($stack->subscriber->handle($event)->receipt['exports'][0])->toMatchArray(['state' => 'validated', 'unverified' => $unverified])
        // No baseline is made up from what Dolibarr holds.
        ->and(json_decode(adolibarrOrderBinding()->metadata, true))->toMatchArray(['unverified' => $unverified])->not->toHaveKey('lines')
        ->and($dolibarr->validations)->toBe(1);
});

it('does not validate on a read-back without the quantity of a line, and tries again', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $dolibarr->tamper = function (array $order): array {
        unset($order['lines'][0]['qty']);

        return $order;
    };
    $stack = adolibarrOrderStack($dolibarr);
    $event = adolibarrView(adolibarrCapture(), $stack->subscriber->id());

    $e = adolibarrCaught(fn () => $stack->subscriber->handle($event));
    expect($e)->toBeInstanceOf(RetryableIntegrationException::class)
        ->and($e->getMessage())->toStartWith('INVALID_RESPONSE:')->toContain('does not show qty')
        ->and(json_decode(adolibarrOrderBinding()->metadata, true)['state'])->toBe('created')
        ->and($dolibarr->validations)->toBe(0);

    $dolibarr->tamper = null;
    expect($stack->subscriber->handle($event)->kind)->toBe('succeeded');
});

it('does not flag a free-text line whose text the read-back leaves out, and tries again', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $dolibarr->sku2Linked = false;
    $free = static function (array $order, array $text): array {
        $i = array_search('evo:line:1:DEMO-SKU-2', array_column($order['lines'], 'ref_ext'), true);
        $order['lines'][$i] = ['fk_product' => null] + $text + array_diff_key($order['lines'][$i], ['label' => 1, 'desc' => 1]);

        return $order;
    };
    $dolibarr->tamper = static fn (array $order) => $free($order, []);
    $stack = adolibarrOrderStack($dolibarr, ['sales_order' => ['unmapped_line' => 'free_text']]);
    $event = adolibarrView(adolibarrCapture(), $stack->subscriber->id());

    $e = adolibarrCaught(fn () => $stack->subscriber->handle($event));
    expect($e)->toBeInstanceOf(RetryableIntegrationException::class)
        ->and($e->getMessage())->toStartWith('INVALID_RESPONSE:')->toContain('does not show product')
        ->and(json_decode(adolibarrOrderBinding()->metadata, true)['state'])->toBe('created')
        ->and($dolibarr->validations)->toBe(0);

    $dolibarr->tamper = static fn (array $order) => $free($order, ['label' => null, 'desc' => 'DEMO-SKU-2 Demo poster']);
    expect($stack->subscriber->handle($event)->kind)->toBe('succeeded')
        ->and($dolibarr->creates)->toBe(1);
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

    // The exact class: a service outage is a subclass of the plain retryable exception.
    expect($e::class)->toBe($class)
        ->and($e->getMessage())->toStartWith($code . ':');
})->with([
    'unmapped payment method' => [fn ($s) => $s->mappings->put(new MappingChange('payment_method', 'card', null, ADOLIBARR_OCONN, 'live', expectedRevision: 1, tombstone: true)), RetryableIntegrationException::class, 'UNMAPPED_PAYMENT_METHOD'],
    'unmapped warehouse' => [fn ($s) => $s->mappings->put(new MappingChange('warehouse', 'default', null, ADOLIBARR_OCONN, 'live', expectedRevision: 1, tombstone: true)), RetryableIntegrationException::class, 'UNMAPPED_WAREHOUSE'],
    'foreign currency' => [fn ($s) => $s->shop->orders['1001'] = new OrderSnapshot('scommerce', '1001', null, 1, 'live', '77', null, [], [], 1, 3, '2026-12-06T10:00:00.000Z', '2026-12-06T10:00:00.000Z', 'CZK', Money::fromDecimalString('100.00', 'CZK'), [], false), PermanentIntegrationException::class, 'CURRENCY_UNSUPPORTED'],
    'order missing in the shop' => [fn ($s) => $s->shop->orders = [], PermanentIntegrationException::class, 'NOT_FOUND'],
    'Dolibarr rejects the order' => [fn ($s, $d) => $d->onCreate = fn () => adolibarrReplay('order-create-missing-socid'), PermanentIntegrationException::class, 'VALIDATION'],
    'Dolibarr fails during the create' => [fn ($s, $d) => $d->onCreate = fn () => Factory::response('{"error":{"code":500,"message":"boom"}}', 500), RetryableIntegrationException::class, 'OPERATION_UNKNOWN'],
    'Dolibarr cannot be reached' => [fn ($s, $d) => $d->outage = fn () => throw new ConnectionException('cURL error 7: connection refused'), ServiceUnavailableException::class, 'CONNECTION_UNREACHABLE'],
    'Dolibarr does not answer in time' => [fn ($s, $d) => $d->outage = fn () => throw new ConnectionException('cURL error 28: Operation timed out'), ServiceUnavailableException::class, 'TIMEOUT'],
    'a proxy answers 502' => [fn ($s, $d) => $d->outage = fn () => Factory::response('<html>Bad gateway</html>', 502), ServiceUnavailableException::class, 'SERVER_ERROR'],
    'the create times out while Dolibarr answers' => [fn ($s, $d) => $d->onCreate = fn () => throw new ConnectionException('cURL error 28: Operation timed out'), RetryableIntegrationException::class, 'OPERATION_UNKNOWN'],
    'the create times out and so does the status check' => [function ($s, $d) {
        $d->onCreate = $d->onStatus = fn () => throw new ConnectionException('cURL error 28: Operation timed out');
    }, ServiceUnavailableException::class, 'OPERATION_UNKNOWN'],
    'a read times out while Dolibarr answers' => [fn ($s, $d) => $d->onLookup = fn () => throw new ConnectionException('cURL error 28: Operation timed out'), RetryableIntegrationException::class, 'TIMEOUT'],
    'a read times out and the status check gets a 503' => [function ($s, $d) {
        $d->onLookup = fn () => throw new ConnectionException('cURL error 28: Operation timed out');
        $d->onStatus = fn () => Factory::response('', 503);
    }, ServiceUnavailableException::class, 'TIMEOUT'],
    'the create meets a 503' => [fn ($s, $d) => $d->onCreate = fn () => Factory::response('', 503), ServiceUnavailableException::class, 'OPERATION_UNKNOWN'],
    'rate limited with Retry-After' => [fn ($s, $d) => $d->onLookup = fn () => Factory::response('', 429, ['Retry-After' => '30']), ServiceUnavailableException::class, 'RATE_LIMITED'],
    'rate limited without Retry-After' => [fn ($s, $d) => $d->onLookup = fn () => Factory::response('', 429), RetryableIntegrationException::class, 'RATE_LIMITED'],
    'read-back without the thirdparty' => [fn ($s, $d) => $d->tamper = fn (array $o) => array_diff_key($o, ['socid' => 1]), RetryableIntegrationException::class, 'INVALID_RESPONSE'],
    'unparseable read-back' => [fn ($s, $d) => $d->tamper = fn (array $o) => array_diff_key($o, ['lines' => 1]), RetryableIntegrationException::class, 'INVALID_RESPONSE'],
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
    $lines = $stack->builder->build($order, 4, 'card')->lines;

    expect($lines[2])->toMatchArray(['fk_product' => 9, 'product_type' => 1, 'qty' => 1, 'subprice' => -1.0, 'tva_tx' => 20.0, 'label' => 'Price adjustment (EVO)', 'ref_ext' => 'evo:line:adjustment', 'rang' => 7])
        // The shipping line stays last.
        ->and($lines[3])->toMatchArray(['ref_ext' => 'evo:line:shipping', 'rang' => 8]);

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
        'UNMAPPED_TAX_CODE', 'UNMAPPED_VOUCHER_PRODUCT', 'UNMAPPED_VOUCHER_USE', 'VOUCHER_TREATMENT_UNKNOWN', 'VOUCHER_USE_UNPLACED', 'ORDER_TAX_MISMATCH',
        'CURRENCY_UNSUPPORTED', 'ORDER_TOTAL_MISMATCH', 'ORDER_STATE_CONFLICT', 'AWAITING_PAYMENT_RECORD', 'IDEMPOTENCY_MISMATCH', 'MINIMISATION_POLICY_MISSING', 'NOT_MODIFIED', 'NOT_FOUND', 'INVALID_RESPONSE'] as $code) {
        expect($lang)->toHaveKey(str_replace('aDolibarr::global.', '', (new SyncFailure($code, 'x'))->messageKey()));
    }
});

function adolibarrGiftLine(string $sku = 'GIFT-25', string $amount = '25.00'): OrderLine
{
    return new OrderLine('9:0', 9, 0, $sku, $sku, 'Gift card 25 EUR', '1', adolibarrMoney($amount), adolibarrMoney($amount), false, false);
}

it('sends the shop order of lines with the shipping line last and ranks Dolibarr keeps', function () {
    $lines = adolibarrOrderStack(new AdolibarrFakeDolibarr())->builder->build(adolibarrOrder(), 4, 'card')->lines;

    // Dolibarr 20 stored the recorded ranks 1, 2, 3 as 5, 6, 3: the shipping line came first.
    expect(array_column(adolibarrFixture('order-export-readback')['body']['lines'], 'rang', 'ref_ext'))
        ->toBe(['evo:line:shipping' => '3', 'evo:line:0:DEMO-SKU-1' => '5', 'evo:line:1:DEMO-SKU-2' => '6'])
        ->and(array_column($lines, 'rang', 'ref_ext'))
        ->toBe(['evo:line:0:DEMO-SKU-1' => 4, 'evo:line:1:DEMO-SKU-2' => 5, 'evo:line:shipping' => 6]);
});

it('maps the tax rate and code of each line and falls back to the order rate', function () {
    $stack = adolibarrOrderStack(new AdolibarrFakeDolibarr());
    $stack->mappings->put(new MappingChange(OrderLineBuilder::TAX_CODE, 'SK-RED', ['rate' => 10, 'vat_src_code' => 'RED'], ADOLIBARR_OCONN, 'live'));
    $stack->details->details = new OrderDetails(lineTaxes: [1 => new LineTax(10.0, 'SK-RED', '0.76', true)]);

    $lines = $stack->builder->build(adolibarrOrder(), 4, 'card')->lines;

    expect($lines[0])->toMatchArray(['tva_tx' => 20.0, 'subprice' => 12.5])->not->toHaveKey('vat_src_code')
        ->and($lines[1])->toMatchArray(['tva_tx' => 10.0, 'vat_src_code' => 'RED', 'subprice' => 7.63636])
        ->and($lines[2])->toMatchArray(['ref_ext' => 'evo:line:shipping', 'tva_tx' => 20.0]);
});

it('takes a line rate as given, 0 % included, and the line price basis over the setting', function () {
    $stack = adolibarrOrderStack(new AdolibarrFakeDolibarr());
    // No tax_rate mapping at all: no line needs the order rate.
    $stack->mappings->put(new MappingChange('tax_rate', 'SK', null, ADOLIBARR_OCONN, 'live', expectedRevision: 1, tombstone: true));
    $stack->details->details = new OrderDetails(
        lineTaxes: [0 => new LineTax(0.0), 1 => new LineTax(5.0, 'UNKNOWN-CODE', null, false)],
        totals: new OrderTotals(shippingTaxRate: 10.0),
    );

    $lines = $stack->builder->build(adolibarrOrder(), 4, 'card')->lines;

    expect($lines[0])->toMatchArray(['tva_tx' => 0.0, 'subprice' => 15.0])
        // An unmapped code keeps the shop rate and sends no Dolibarr VAT code.
        ->and($lines[1])->toMatchArray(['tva_tx' => 5.0, 'subprice' => 8.4])->not->toHaveKey('vat_src_code')
        ->and($lines[2])->toMatchArray(['tva_tx' => 10.0, 'subprice' => 4.36364]);
});

it('fails a tax code without a rate as UNMAPPED_TAX_CODE until the mapping is saved', function () {
    $stack = adolibarrOrderStack(new AdolibarrFakeDolibarr());
    $stack->details->details = new OrderDetails(lineTaxes: [0 => new LineTax(null, 'SK-STD')]);

    $e = adolibarrCaught(fn () => $stack->builder->build(adolibarrOrder(), 4, 'card'));
    expect($e)->toBeInstanceOf(SyncFailure::class)
        ->and($e->errorCode)->toBe('UNMAPPED_TAX_CODE')
        ->and($e->retryable)->toBeTrue()
        ->and($e->mappingKey)->toBe('tax_code:SK-STD');

    $stack->mappings->put(new MappingChange(OrderLineBuilder::TAX_CODE, 'SK-STD', 20, ADOLIBARR_OCONN, 'live'));

    expect($stack->builder->build(adolibarrOrder(), 4, 'card')->lines[0])->toMatchArray(['tva_tx' => 20.0, 'subprice' => 12.5]);
});

it('exports a voucher line to its own product at 0 % without resolving the gift card SKU', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr, ['sales_order' => ['voucher_skus' => ['GIFT-*']]]);
    $stack->mappings->put(new MappingChange(OrderLineBuilder::VOUCHER_PRODUCT, '*', ['id' => 12, 'vat_src_code' => 'MPV'], ADOLIBARR_OCONN, 'live'));
    $order = adolibarrOrder([], [new OrderLine('501:0', 501, 0, 'DEMO-SKU-1', 'DEMO-SKU-1', 'Demo mug', '2', adolibarrMoney('15.00'), adolibarrMoney('30.00'), true, true), adolibarrGiftLine()], '59.80');

    $lines = $stack->builder->build($order, 4, 'card')->lines;

    expect($lines[0])->toMatchArray(['fk_product' => 1, 'tva_tx' => 20.0, 'subprice' => 12.5])
        ->and($lines[1])->toMatchArray(['fk_product' => 12, 'product_type' => 1, 'qty' => 1, 'subprice' => 25.0, 'tva_tx' => 0.0, 'vat_src_code' => 'MPV', 'label' => 'Gift card 25 EUR', 'ref_ext' => 'evo:line:1:GIFT-25'])
        ->and($lines)->toHaveCount(3)
        ->and($dolibarr->unexpected)->toBe([]);
    $dolibarr->http->assertNotSent(fn (Request $r) => str_contains($r->url(), 'GIFT-25'));
});

it('exports a guest gift-card-only order without a tax rate mapping, on the voucher flag of the shop', function () {
    $stack = adolibarrOrderStack(new AdolibarrFakeDolibarr());
    $stack->mappings->put(new MappingChange('tax_rate', 'SK', null, ADOLIBARR_OCONN, 'live', expectedRevision: 1, tombstone: true));
    $stack->mappings->put(new MappingChange(OrderLineBuilder::VOUCHER_PRODUCT, 'GIFT-50', 13, ADOLIBARR_OCONN, 'live'));
    $stack->details->details = new OrderDetails(vouchers: [0]);

    $draft = $stack->builder->build(adolibarrOrder(['required' => false, 'method' => '', 'cost' => 0, 'country' => ''], [adolibarrGiftLine('GIFT-50', '50.00')], '50.00'), 4, 'card');

    expect($draft->lines)->toHaveCount(1)
        ->and($draft->lines[0])->toMatchArray(['fk_product' => 13, 'tva_tx' => 0.0, 'subprice' => 50.0, 'rang' => 2])->not->toHaveKey('vat_src_code');
});

it('parks an unmapped voucher product and redelivers it once the mapping is saved', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr, ['sales_order' => ['voucher_skus' => [' GIFT-25 ', '']]]);
    $stack->shop->orders['1001'] = adolibarrOrder(['required' => false, 'cost' => 0], [adolibarrGiftLine()], '25.00');
    $registry = new SubscriptionRegistry();
    $config = new Repository();
    $stack->subscriber->register($registry, $config);
    $stack->subscriber->requeueOnMapping($stack->mappings, new DeliveryOperations());
    $worker = adolibarrDeliveryWorker($registry, Minimiser::fromConfig((array) $config->get('cms.settings.aFina.minimisation')), 1);

    (new OutboxPublisher($registry, 'eu'))->publish(adolibarrCapture());
    expect($worker->run()->dead)->toBe(1)
        ->and(DB::table('afina_deliveries')->value('last_error'))->toContain('UNMAPPED_VOUCHER_PRODUCT')->toContain('[voucher_product:GIFT-25]');

    $stack->mappings->put(new MappingChange(OrderLineBuilder::VOUCHER_PRODUCT, 'GIFT-25', 12, ADOLIBARR_OCONN, 'live'));

    expect(DB::table('afina_deliveries')->value('status'))->toBe(DeliveryStatus::QUEUED);
});

it('checks the mapped taxes against the shop totals and fails a difference beyond rounding with a code', function (?OrderTotals $totals, array $lineTaxes, ?string $code) {
    $stack = adolibarrOrderStack(new AdolibarrFakeDolibarr());
    $stack->details->details = new OrderDetails(lineTaxes: $lineTaxes, totals: $totals);

    if ($code === null) {
        expect($stack->builder->build(adolibarrOrder(), 4, 'card')->lines)->toHaveCount(3);

        return;
    }

    $e = adolibarrCaught(fn () => $stack->builder->build(adolibarrOrder(), 4, 'card'));
    expect($e)->toBeInstanceOf(SyncFailure::class)
        ->and($e->errorCode)->toBe($code)
        ->and($e->retryable)->toBeFalse();
})->with([
    'totals match' => [new OrderTotals('43.20', '7.20'), [0 => new LineTax(20.0, null, '5.00')], null],
    'rounding is tolerated' => [new OrderTotals(43.21, 7.21), [], null],
    'tax total differs' => [new OrderTotals('43.20', '3.60'), [], 'ORDER_TAX_MISMATCH'],
    'line tax differs' => [null, [1 => new LineTax(20.0, null, '0.70')], 'ORDER_TAX_MISMATCH'],
    // The adjustment line never absorbs a difference to the shop's own totals.
    'grand total differs' => [new OrderTotals('45.00'), [], 'ORDER_TOTAL_MISMATCH'],
]);

it('reports a tax mismatch as a permanent delivery error', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr);
    $stack->details->details = new OrderDetails(totals: new OrderTotals(null, '9.99'));

    $e = adolibarrCaught(fn () => $stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id())));

    expect($e)->toBeInstanceOf(PermanentIntegrationException::class)
        ->and($e->getMessage())->toStartWith('ORDER_TAX_MISMATCH:')
        ->and($e->remedy)->toBe('aDolibarr::global.error_order_tax_mismatch')
        ->and($dolibarr->creates)->toBe(0);
});

it('skips the tax checks when taxes are off', function () {
    $stack = adolibarrOrderStack(new AdolibarrFakeDolibarr(), ['tax' => ['mode' => 'none']]);
    $stack->details->details = new OrderDetails(lineTaxes: [0 => new LineTax(20.0, 'SK-STD', '5.00')], totals: new OrderTotals('43.20', '7.20', 20.0));

    expect(array_column($stack->builder->build(adolibarrOrder(), 4, 'card')->lines, 'tva_tx'))->toBe([0.0, 0.0, 0.0]);
});

it('sends the shop order number as ref_client and keeps the order id in ref_ext and the keys', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr);
    $stack->details->details = new OrderDetails(reference: 'DEMO-1001');

    $outcome = $stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id()));

    expect($outcome->receipt['exports'][0])->toMatchArray(['state' => 'validated', 'outcome' => 'exported'])
        ->and($dolibarr->creates)->toBe(1)
        ->and(DB::table('afina_operations')->pluck('idempotency_key')->all())->toContain('adolibarr/' . ADOLIBARR_OCONN . '/order/create/1001');
    $dolibarr->http->assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/orders')
        && $r->data()['ref_client'] === 'DEMO-1001' && $r->data()['ref_ext'] === 'evo:default:order:1001'
        && str_starts_with($r->data()['note_private'], 'EVO order DEMO-1001 (#1001)'));
});

it('still adopts the existing Dolibarr order by ref_ext when the shop order number is sent', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $dolibarr->exists = $dolibarr->validated = true;
    $stack = adolibarrOrderStack($dolibarr);
    $stack->details->details = new OrderDetails(reference: 'DEMO-1001');
    $event = adolibarrView(adolibarrCapture(), $stack->subscriber->id());

    foreach (range(1, 3) as $replay) {
        expect($stack->subscriber->handle($event)->receipt['exports'][0])->toMatchArray(['dolibarr_order_id' => 2, 'state' => 'validated']);
    }

    expect($dolibarr->creates)->toBe(0)
        ->and(json_decode(adolibarrOrderBinding()->metadata, true))->toMatchArray(['adopted' => true, 'ref_ext' => 'evo:default:order:1001']);
    $dolibarr->http->assertSent(fn (Request $r) => $r->method() === 'GET' && str_contains(urldecode($r->url()), "t.ref_ext:=:'evo:default:order:1001'"));
});

it('reads the voucher SKUs from config', function () {
    expect(OrderExportSettings::fromConfig(['sales_order' => ['voucher_skus' => [' GIFT-* ', '', 'MPV-1']]])->voucherSkus)->toBe(['GIFT-*', 'MPV-1'])
        ->and((new OrderExportSettings())->voucherSkus)->toBe([]);
});

it('fails a voucher line the shop charged tax on instead of sending it at 0 %', function (LineTax $tax) {
    $stack = adolibarrOrderStack(new AdolibarrFakeDolibarr(), ['sales_order' => ['voucher_skus' => ['GIFT-25']]]);
    $stack->mappings->put(new MappingChange(OrderLineBuilder::VOUCHER_PRODUCT, '*', 12, ADOLIBARR_OCONN, 'live'));
    $stack->details->details = new OrderDetails(lineTaxes: [0 => $tax]);
    $order = adolibarrOrder(['required' => false, 'cost' => 0], [adolibarrGiftLine()], '25.00');

    $e = adolibarrCaught(fn () => $stack->builder->build($order, 4, 'card'));

    expect($e)->toBeInstanceOf(SyncFailure::class)
        ->and($e->errorCode)->toBe('ORDER_TAX_MISMATCH')
        ->and($e->getMessage())->toContain('GIFT-25');

    $stack->details->details = new OrderDetails(lineTaxes: [0 => new LineTax(0.0, 'MPV', '0.00')]);
    expect($stack->builder->build($order, 4, 'card')->lines[0])->toMatchArray(['fk_product' => 12, 'tva_tx' => 0.0]);
})->with([
    'a rate' => [new LineTax(20.0)],
    'a tax amount' => [new LineTax(null, null, '4.17')],
]);

/** Order 1001 with the K22 snapshot fields: line rates 20 % and 10 %, the shop's totals and order number. */
function adolibarrTaxedOrder(int $paymentStatus = 3, ?string $total = null, ?KernelOrderTotals $totals = null): OrderSnapshot
{
    return adolibarrOrder([], [
        new OrderLine('501:0', 501, 0, 'DEMO-SKU-1', 'DEMO-SKU-1', 'Demo mug', '2', adolibarrMoney('15.00'), adolibarrMoney('30.00'), true, true,
            '20', null, adolibarrMoney('5.00'), true),
        new OrderLine('502:0', 502, 0, 'DEMO-SKU-2', 'DEMO-SKU-2', 'Demo poster', '1', adolibarrMoney('8.40'), adolibarrMoney('8.40'), true, true,
            '10', 'SK-RED', adolibarrMoney('0.76'), true),
    ], $total, 1, $paymentStatus, 'DEMO-1001', $totals ?? new KernelOrderTotals(
        shippingTaxRate: '20', taxTotal: adolibarrMoney('6.56'), grandTotal: adolibarrMoney('43.20'), pricesIncludeTax: true,
    ));
}

it('takes the line rates, tax codes, totals and order number from the kernel snapshot', function () {
    $stack = adolibarrOrderStack(new AdolibarrFakeDolibarr());
    $stack->mappings->put(new MappingChange(OrderLineBuilder::TAX_CODE, 'SK-RED', ['rate' => 10, 'vat_src_code' => 'RED'], ADOLIBARR_OCONN, 'live'));

    $draft = $stack->builder->build(adolibarrTaxedOrder(), 4, 'card');

    expect($draft->header['ref_client'])->toBe('DEMO-1001')
        ->and($draft->header['ref_ext'])->toBe('evo:default:order:1001')
        ->and($draft->lines[0])->toMatchArray(['tva_tx' => 20.0, 'subprice' => 12.5])->not->toHaveKey('vat_src_code')
        ->and($draft->lines[1])->toMatchArray(['tva_tx' => 10.0, 'vat_src_code' => 'RED', 'subprice' => 7.63636])
        ->and($draft->lines[2])->toMatchArray(['ref_ext' => 'evo:line:shipping', 'tva_tx' => 20.0, 'subprice' => 4.0]);
});

it('checks the snapshot tax amounts and totals in minor units', function (Closure $order, string $code) {
    $stack = adolibarrOrderStack(new AdolibarrFakeDolibarr());

    $e = adolibarrCaught(fn () => $stack->builder->build($order(), 4, 'card'));

    expect($e)->toBeInstanceOf(SyncFailure::class)->and($e->errorCode)->toBe($code);
})->with([
    'order tax total' => [fn () => adolibarrTaxedOrder(3, null, new KernelOrderTotals(taxTotal: adolibarrMoney('7.20'))), 'ORDER_TAX_MISMATCH'],
    'grand total' => [fn () => adolibarrTaxedOrder(3, null, new KernelOrderTotals(grandTotal: adolibarrMoney('44.00'))), 'ORDER_TOTAL_MISMATCH'],
    'line tax amount' => [fn () => adolibarrOrder([], [
        new OrderLine('501:0', 501, 0, 'DEMO-SKU-1', 'DEMO-SKU-1', 'Demo mug', '2', adolibarrMoney('15.00'), adolibarrMoney('30.00'), true, true, '20', null, adolibarrMoney('2.50')),
        new OrderLine('502:0', 502, 0, 'DEMO-SKU-2', 'DEMO-SKU-2', 'Demo poster', '1', adolibarrMoney('8.40'), adolibarrMoney('8.40'), true, true),
    ]), 'ORDER_TAX_MISMATCH'],
]);

it('lets a bound details reader override the snapshot part by part', function () {
    $stack = adolibarrOrderStack(new AdolibarrFakeDolibarr());
    $stack->details->details = new OrderDetails(reference: 'SHOP-77', lineTaxes: [1 => new LineTax(0.0)]);

    $draft = $stack->builder->build(adolibarrTaxedOrder(3, null, new KernelOrderTotals(shippingTaxRate: '20')), 4, 'card');

    expect($draft->header['ref_client'])->toBe('SHOP-77')
        // Line 0 keeps the snapshot rate, line 1 takes the reader's.
        ->and(array_column($draft->lines, 'tva_tx'))->toBe([20.0, 0.0, 20.0])
        ->and(OrderDetails::fromSnapshot(adolibarrOrder())->lineTaxes)->toBe([])
        ->and(OrderDetails::fromSnapshot(adolibarrOrder())->reference)->toBeNull();
});

it('splits the adjustment of a mixed-rate order by the gross of each rate, summing to the difference', function () {
    $stack = adolibarrOrderStack(new AdolibarrFakeDolibarr());
    $stack->mappings->put(new MappingChange(ProductIdentity::DOMAIN, 'ADJUSTMENT', 9, ADOLIBARR_OCONN, 'live'));
    $stack->mappings->put(new MappingChange(OrderLineBuilder::TAX_CODE, 'SK-RED', ['rate' => 10, 'vat_src_code' => 'RED'], ADOLIBARR_OCONN, 'live'));
    // A 1.20 coupon on 30.00 at 20 % and 8.40 at 10 %; no tax_rate mapping is needed.
    $stack->mappings->put(new MappingChange('tax_rate', 'SK', null, ADOLIBARR_OCONN, 'live', expectedRevision: 1, tombstone: true));
    $order = adolibarrTaxedOrder(3, '42.00', new KernelOrderTotals(shippingTaxRate: '20'));

    $lines = $stack->builder->build($order, 4, 'card')->lines;
    $adjustments = array_values(array_filter($lines, static fn (array $l) => str_starts_with($l['ref_ext'], 'evo:line:adjustment')));

    expect($adjustments)->toHaveCount(2)
        ->and($adjustments[0])->toMatchArray(['fk_product' => 9, 'ref_ext' => 'evo:line:adjustment:1', 'tva_tx' => 20.0, 'subprice' => -0.78333])->not->toHaveKey('vat_src_code')
        ->and($adjustments[1])->toMatchArray(['fk_product' => 9, 'ref_ext' => 'evo:line:adjustment:2', 'tva_tx' => 10.0, 'vat_src_code' => 'RED', 'subprice' => -0.23636])
        ->and(end($lines)['ref_ext'])->toBe('evo:line:shipping');

    // Gross parts: -0.94 at 20 % and -0.26 at 10 %, together the -1.20 difference.
    $gross = array_sum(array_map(static fn (array $l) => round($l['subprice'] * (1 + $l['tva_tx'] / 100), 2), $adjustments));
    expect(round($gross, 2))->toBe(-1.2);
});

it('puts the adjustment of a single-rate order at that rate, not the order rate', function () {
    $stack = adolibarrOrderStack(new AdolibarrFakeDolibarr());
    $stack->mappings->put(new MappingChange(ProductIdentity::DOMAIN, 'ADJUSTMENT', 9, ADOLIBARR_OCONN, 'live'));
    $line = static fn (string $sku, int $id, string $price) => new OrderLine("{$id}:0", $id, 0, $sku, $sku, $sku, '1', adolibarrMoney($price), adolibarrMoney($price), true, true, '10');

    $lines = $stack->builder->build(adolibarrOrder([], [$line('DEMO-SKU-1', 501, '20.00'), $line('DEMO-SKU-2', 502, '10.00')], '33.80'), 4, 'card')->lines;

    expect($lines[2])->toMatchArray(['ref_ext' => 'evo:line:adjustment', 'tva_tx' => 10.0, 'subprice' => -0.90909]);
});

it('puts the adjustment on the price basis of the lines it adjusts, so net lines get a net adjustment', function () {
    $stack = adolibarrOrderStack(new AdolibarrFakeDolibarr());
    $stack->mappings->put(new MappingChange(ProductIdentity::DOMAIN, 'ADJUSTMENT', 9, ADOLIBARR_OCONN, 'live'));
    $line = static fn (string $sku, int $id, string $qty, string $unit, string $total, string $tax) => new OrderLine("{$id}:0", $id, 0, $sku, $sku, $sku, $qty,
        adolibarrMoney($unit), adolibarrMoney($total), true, true, '20', null, adolibarrMoney($tax), false);
    // Prices without tax (tax.prices_include_tax stays true): 43.20 net of lines and shipping, a 44.20 net total.
    $order = adolibarrOrder([], [$line('DEMO-SKU-1', 501, '2', '15.00', '30.00', '6.00'), $line('DEMO-SKU-2', 502, '1', '8.40', '8.40', '1.68')], '44.20', 1, 3, null,
        new KernelOrderTotals(shippingTaxRate: '20', taxTotal: adolibarrMoney('8.84'), grandTotal: adolibarrMoney('53.04'), pricesIncludeTax: false));

    $lines = $stack->builder->build($order, 4, 'card')->lines;

    expect((new OrderExportSettings())->pricesIncludeTax)->toBeTrue()
        ->and($lines[2])->toMatchArray(['ref_ext' => 'evo:line:adjustment', 'tva_tx' => 20.0, 'subprice' => 1.0])
        ->and($lines[3])->toMatchArray(['ref_ext' => 'evo:line:shipping', 'tva_tx' => 20.0, 'subprice' => 4.8]);
});

it('skips an order that is not fully paid without calling Dolibarr, and exports it on the capture that completes it', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr);
    $stack->mappings->put(new MappingChange('payment_method', 'giftcard', 8, ADOLIBARR_OCONN, 'live'));
    $stack->shop->orders['1001'] = adolibarrOrder([], [], null, 1, 2);

    $outcome = $stack->subscriber->handle(adolibarrView(adolibarrCapture('final', 'live', '1001', 'giftcard', true, 2500), $stack->subscriber->id()));

    expect($outcome->kind)->toBe('succeeded')
        ->and($outcome->receipt['exports'])->toBe([['order_id' => '1001', 'state' => 'skipped', 'skipped' => 'awaiting_full_payment']])
        ->and(adolibarrOrderBinding())->toBeNull();
    $dolibarr->http->assertNothingSent();

    $stack->shop->orders['1001'] = adolibarrOrder();
    $outcome = $stack->subscriber->handle(adolibarrView(adolibarrCapture('final', 'live', '1001', 'card', false, 1820), $stack->subscriber->id()));

    expect($outcome->receipt['exports'][0])->toMatchArray(['state' => 'validated', 'outcome' => 'exported'])
        ->and($dolibarr->creates)->toBe(1);
    $dolibarr->http->assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/orders') && $r->data()['mode_reglement_id'] === 6);
});

it('exports at any payment status when no paid status is configured', function () {
    $settings = OrderExportSettings::fromConfig(['sales_order' => ['paid_statuses' => []]]);
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr, ['sales_order' => ['paid_statuses' => []]]);
    $stack->shop->orders['1001'] = adolibarrOrder([], [], null, 1, 2);

    expect($settings->paidStatuses)->toBe([])
        ->and((new OrderExportSettings())->paidStatuses)->toBe([3])
        ->and(OrderExportSettings::fromConfig(['sales_order' => ['paid_statuses' => ['3', 7]]])->paidStatuses)->toBe([3, 7])
        ->and($stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id()))->receipt['exports'][0]['state'])->toBe('validated');
});

it('exports a gift-card-paid order through the delivery worker with the giftcard payment type mapping', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr);
    $registry = new SubscriptionRegistry();
    $config = new Repository();
    $stack->subscriber->register($registry, $config);
    $stack->subscriber->requeueOnMapping($stack->mappings, new DeliveryOperations());
    $worker = adolibarrDeliveryWorker($registry, Minimiser::fromConfig((array) $config->get('cms.settings.aFina.minimisation')), 1);
    $capture = adolibarrCapture('final', 'live', '1001', 'giftcard', true);

    expect($capture->connection_id)->toBeNull()
        ->and($capture->payload['provider'])->toBe('giftcard')
        ->and($capture->payload['provider_account'])->toBe('');

    (new OutboxPublisher($registry, 'eu'))->publish($capture);
    expect($worker->run()->dead)->toBe(1)
        ->and(DB::table('afina_deliveries')->value('last_error'))->toContain('UNMAPPED_PAYMENT_METHOD')->toContain('[payment_method:giftcard]')
        ->and($dolibarr->creates)->toBe(0);

    // E.g. a "Gift card" entry added to Dolibarr's payment types dictionary.
    $stack->mappings->put(new MappingChange('payment_method', 'giftcard', 8, ADOLIBARR_OCONN, 'live'));

    expect($worker->run()->succeeded)->toBe(1)
        ->and($dolibarr->creates)->toBe(1);
    $dolibarr->http->assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/orders')
        && $r->data()['mode_reglement_id'] === 8 && str_contains($r->data()['note_private'], 'Payment method: giftcard'));
});

/**
 * Stands in for aFina's sCommerce ledger consumer: recording the capture makes the order paid, and
 * aFina's order ingest then publishes an OrderUpdated of the order, as the sCommerce payment events do.
 */
final class AdolibarrFakeLedger implements Elcreator\aFina\Delivery\EventSubscriberInterface
{
    public bool $broken = false;
    public bool $publishes = true;

    public function __construct(private AdolibarrFakeShop $shop, private SubscriptionRegistry $registry)
    {
    }

    public function id(): string
    {
        return ADolibarrSubscriber::SHOP_LEDGER_CONSUMER;
    }

    public function eventTypes(): array
    {
        return [PaymentCaptured::TYPE];
    }

    public function handle(IntegrationEvent $event): Elcreator\aFina\Delivery\DeliveryOutcome
    {
        if ($this->broken) {
            throw new PermanentIntegrationException('LEDGER_BROKEN: the ledger refused the payment.');
        }

        $this->shop->orders['1001'] = adolibarrOrder();

        if ($this->publishes) {
            (new OutboxPublisher($this->registry, 'eu'))->publish(adolibarrOrderUpdated(1, 3));
        }

        return Elcreator\aFina\Delivery\DeliveryOutcome::succeeded([]);
    }
}

/** An unpaid-looking order 1001, the ledger stand-in and a worker, aDolibarr subscribed before the ledger. */
function adolibarrLedgerStack(AdolibarrFakeDolibarr $dolibarr): object
{
    $stack = adolibarrOrderStack($dolibarr);
    $stack->shop->orders['1001'] = adolibarrOrder([], [], null, 1, 0);
    $registry = new SubscriptionRegistry();
    $config = new Repository();
    $stack->subscriber->register($registry, $config);
    $stack->ledger = new AdolibarrFakeLedger($stack->shop, $registry);
    $registry->register($stack->ledger, '', SubscriptionRegistry::ALL);
    $stack->registry = $registry;
    $stack->worker = adolibarrDeliveryWorker($registry, Minimiser::fromConfig((array) $config->get('cms.settings.aFina.minimisation')));
    $stack->delivery = fn (string $consumer, string $type = PaymentCaptured::TYPE) => DB::table('afina_deliveries as d')->join('afina_events as e', 'e.event_id', '=', 'd.event_id')
        ->where('d.consumer_id', $consumer)->where('e.event_type', $type)->select('d.*')->first();

    return $stack;
}

it('parks an unpaid-looking order while the shop has not recorded the same capture, and the order update wakes it to export', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrLedgerStack($dolibarr);
    $consumer = $stack->subscriber->id();

    (new OutboxPublisher($stack->registry, 'eu'))->publish(adolibarrCapture());
    $first = $stack->worker->run();
    $parked = ($stack->delivery)($consumer);

    // aDolibarr ran before the ledger consumer of the same event; parking cost nothing and paused nothing.
    expect($first->toArray())->toMatchArray(['parked' => 1, 'succeeded' => 2, 'retried' => 0, 'dead' => 0])
        ->and($parked->status)->toBe(DeliveryStatus::PARKED)
        ->and((int) $parked->attempts)->toBe(0)
        ->and($parked->park_code)->toBe('AWAITING_PAYMENT_RECORD')
        // The operator sees what to do meanwhile, as aFina's park remedy.
        ->and($parked->remedy)->toBe('aDolibarr::global.error_awaiting_payment_record')
        // Woken by the order event: the first recheck would only come a minute later.
        ->and(Carbon::parse($parked->next_at)->equalTo(Carbon::now()))->toBeTrue()
        ->and(($stack->delivery)(ADolibarrSubscriber::SHOP_LEDGER_CONSUMER)->status)->toBe(DeliveryStatus::SUCCEEDED)
        ->and(adolibarrPause($consumer)?->paused_at)->toBeNull()
        ->and($dolibarr->creates)->toBe(0);

    // The clock does not move: only the order event can have made it due.
    $stack->worker->run();
    $done = ($stack->delivery)($consumer);

    expect($done->status)->toBe(DeliveryStatus::SUCCEEDED)
        ->and($done->park_code)->toBeNull()
        ->and((int) $done->attempts)->toBe(1)
        ->and($dolibarr->creates)->toBe(1)
        ->and($dolibarr->validations)->toBe(1)
        ->and(DB::table('afina_delivery_wakes')->count())->toBe(0)
        ->and(($stack->delivery)($consumer, 'OrderUpdated')->status)->toBe(DeliveryStatus::SUCCEEDED);
});

it('parks on the shop order with the AWAITING_PAYMENT_RECORD code, without using up an attempt', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrLedgerStack($dolibarr);
    $stack->ledger->broken = true;
    $consumer = $stack->subscriber->id();

    (new OutboxPublisher($stack->registry, 'eu'))->publish(adolibarrCapture());

    foreach (range(1, 8) as $run) {
        $stack->worker->run();
        Carbon::setTestNow(Carbon::now()->addHours(7));
    }

    $parked = ($stack->delivery)($consumer);

    expect($parked->status)->toBe(DeliveryStatus::PARKED)
        ->and((int) $parked->attempts)->toBe(0)
        ->and($parked->park_code)->toBe('AWAITING_PAYMENT_RECORD')
        ->and($parked->error_code)->toBe('AWAITING_PAYMENT_RECORD')
        ->and((int) $parked->park_checks)->toBe(8)
        ->and(json_decode($parked->wake_on, true))->toBe([['source' => 'scommerce', 'entity_type' => 'order', 'entity_id' => '1001']])
        ->and(DB::table('afina_delivery_wakes')->where('delivery_id', $parked->id)->pluck('subject_key')->all())->toBe(['scommerce/order/1001'])
        ->and(adolibarrPause($consumer)?->paused_at)->toBeNull()
        ->and($dolibarr->creates)->toBe(0);
});

it('keeps a capture whose shop ledger delivery is dead parked with a hint, and exports once only the ledger is redelivered', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrLedgerStack($dolibarr);
    $stack->ledger->broken = true;
    $consumer = $stack->subscriber->id();

    (new OutboxPublisher($stack->registry, 'eu'))->publish(adolibarrCapture());
    $stack->worker->run();
    $stack->worker->run();
    Carbon::setTestNow(Carbon::now()->addMinutes(5));
    $stack->worker->run();
    $parked = ($stack->delivery)($consumer);

    expect(($stack->delivery)(ADolibarrSubscriber::SHOP_LEDGER_CONSUMER)->status)->toBe(DeliveryStatus::DEAD)
        ->and($parked->status)->toBe(DeliveryStatus::PARKED)
        ->and((int) $parked->attempts)->toBe(0)
        ->and($parked->park_reason)->toContain('is dead')->toContain(ADolibarrSubscriber::SHOP_LEDGER_CONSUMER)->toContain('redeliver')
        ->and($parked->remedy)->toBe('aDolibarr::global.error_awaiting_payment_record_ledger_dead')
        ->and(Carbon::parse($parked->next_at)->greaterThan(Carbon::now()))->toBeTrue()
        ->and($dolibarr->creates)->toBe(0);

    // The operator fixes the ledger and redelivers only its delivery; the order update wakes aDolibarr's.
    $stack->ledger->broken = false;
    (new DeliveryOperations())->redeliver((string) ($stack->delivery)(ADolibarrSubscriber::SHOP_LEDGER_CONSUMER)->id, 'operator', 'Ledger fixed.');
    $stack->worker->run();
    $stack->worker->run();

    expect(($stack->delivery)(ADolibarrSubscriber::SHOP_LEDGER_CONSUMER)->status)->toBe(DeliveryStatus::SUCCEEDED)
        ->and(($stack->delivery)($consumer)->status)->toBe(DeliveryStatus::SUCCEEDED)
        ->and($dolibarr->creates)->toBe(1)
        ->and(DB::table('afina_delivery_actions')->where('delivery_id', $parked->id)->count())->toBe(0);
});

it('falls back to the recheck when the shop records the capture without an order event', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrLedgerStack($dolibarr);
    $stack->ledger->publishes = false;
    $consumer = $stack->subscriber->id();

    (new OutboxPublisher($stack->registry, 'eu'))->publish(adolibarrCapture());
    $stack->worker->run();
    $stack->worker->run();

    expect(($stack->delivery)($consumer)->status)->toBe(DeliveryStatus::PARKED)
        ->and($dolibarr->creates)->toBe(0);

    Carbon::setTestNow(Carbon::now()->addSeconds(61));
    $stack->worker->run();

    expect(($stack->delivery)($consumer)->status)->toBe(DeliveryStatus::SUCCEEDED)
        ->and($dolibarr->creates)->toBe(1);
});

/** A worker whose pause probes Dolibarr every 300 s, as aFina's default. */
function adolibarrOutageWorker(SubscriptionRegistry $registry, Repository $config, int $attempts): DeliveryWorker
{
    return adolibarrDeliveryWorker($registry, Minimiser::fromConfig((array) $config->get('cms.settings.aFina.minimisation')), $attempts);
}

function adolibarrPause(string $consumer): ?object
{
    return DB::table('afina_consumer_pauses')->where('consumer_id', $consumer)->first();
}

it('pauses the consumer while Dolibarr is down without using up attempts, probes it, and exports once it is back', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $dolibarr->outage = fn () => throw new ConnectionException('cURL error 7: connection refused');
    $stack = adolibarrOrderStack($dolibarr);
    $registry = new SubscriptionRegistry();
    $config = new Repository();
    $stack->subscriber->register($registry, $config);
    $worker = adolibarrOutageWorker($registry, $config, 2);
    $consumer = $stack->subscriber->id();

    (new OutboxPublisher($registry, 'eu'))->publish(adolibarrCapture());
    $worker->run();

    $delivery = DB::table('afina_deliveries')->where('consumer_id', $consumer)->first();
    expect($delivery->status)->toBe(DeliveryStatus::RETRY)
        ->and((int) $delivery->attempts)->toBe(0)
        ->and($delivery->error_code)->toBe('CONNECTION_UNREACHABLE')
        ->and($delivery->last_error)->toContain('ServiceUnavailableException')
        ->and(adolibarrPause($consumer)->paused_at)->not->toBeNull();

    // Paused: no worker calls Dolibarr until the probe is due.
    $calls = $dolibarr->requests;
    Carbon::setTestNow(Carbon::now()->addSeconds(120));
    $worker->run();
    expect($dolibarr->requests)->toBe($calls);

    // More probes than the attempt budget: still waiting, never dead.
    foreach (range(1, 4) as $probe) {
        Carbon::setTestNow(Carbon::now()->addSeconds(301));
        $worker->run();

        expect($dolibarr->requests)->toBeGreaterThan($calls)
            ->and(DB::table('afina_deliveries')->where('consumer_id', $consumer)->value('status'))->toBe(DeliveryStatus::RETRY)
            ->and((int) DB::table('afina_deliveries')->where('consumer_id', $consumer)->value('attempts'))->toBe(0);
        $calls = $dolibarr->requests;
    }

    // Dolibarr is back: the next probe exports the order and lifts the pause.
    $dolibarr->outage = null;
    Carbon::setTestNow(Carbon::now()->addSeconds(301));

    expect($worker->run()->succeeded)->toBe(1)
        ->and(DB::table('afina_deliveries')->where('consumer_id', $consumer)->value('status'))->toBe(DeliveryStatus::SUCCEEDED)
        ->and(adolibarrPause($consumer)->paused_at)->toBeNull()
        ->and($dolibarr->creates)->toBe(1)
        ->and(json_decode(adolibarrOrderBinding()->metadata, true)['state'])->toBe('validated');
});

it('waits for Dolibarr when the create is cut off and its proof meets the outage, then finds the order by ref_ext', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    // The POST reaches Dolibarr and stores the order, but the answer is lost in the outage.
    $dolibarr->onCreate = function () use ($dolibarr) {
        $dolibarr->creates++;
        $dolibarr->exists = true;

        throw new ConnectionException('cURL error 28: Operation timed out');
    };
    // Dolibarr does not answer its status check either: it is down, not stuck on this order.
    $dolibarr->onStatus = fn () => throw new ConnectionException('cURL error 28: Operation timed out');
    $stack = adolibarrOrderStack($dolibarr);
    $registry = new SubscriptionRegistry();
    $config = new Repository();
    $stack->subscriber->register($registry, $config);
    $worker = adolibarrOutageWorker($registry, $config, 2);
    $consumer = $stack->subscriber->id();

    (new OutboxPublisher($registry, 'eu'))->publish(adolibarrCapture());
    $worker->run();
    expect(DB::table('afina_deliveries')->where('consumer_id', $consumer)->value('error_code'))->toBe('OPERATION_UNKNOWN')
        ->and((int) DB::table('afina_deliveries')->where('consumer_id', $consumer)->value('attempts'))->toBe(0)
        ->and($dolibarr->statusChecks)->toBe(1)
        ->and(adolibarrPause($consumer)->paused_at)->not->toBeNull();

    // Only the ref_ext check is down at the probe: the order cannot be proven, the delivery keeps waiting.
    $dolibarr->onLookup = fn () => Factory::response('', 503);
    Carbon::setTestNow(Carbon::now()->addSeconds(301));
    $worker->run();
    expect((int) DB::table('afina_deliveries')->where('consumer_id', $consumer)->value('attempts'))->toBe(0)
        ->and(adolibarrPause($consumer)->paused_at)->not->toBeNull();

    $dolibarr->onLookup = null;
    Carbon::setTestNow(Carbon::now()->addSeconds(301));

    expect($worker->run()->succeeded)->toBe(1)
        ->and($dolibarr->creates)->toBe(1)
        ->and(json_decode(adolibarrOrderBinding()->metadata, true)['state'])->toBe('validated')
        ->and(adolibarrPause($consumer)->paused_at)->toBeNull();
});

it('keeps errors of one order as plain retries that use attempts and never pause the consumer', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $dolibarr->sku2Linked = false;
    $stack = adolibarrOrderStack($dolibarr);
    $registry = new SubscriptionRegistry();
    $config = new Repository();
    $stack->subscriber->register($registry, $config);
    $worker = adolibarrOutageWorker($registry, $config, 5);

    (new OutboxPublisher($registry, 'eu'))->publish(adolibarrCapture());
    $worker->run();

    $delivery = DB::table('afina_deliveries')->where('consumer_id', $stack->subscriber->id())->first();
    $pause = adolibarrPause($stack->subscriber->id());
    expect($delivery->error_code)->toBe('UNMAPPED_PRODUCT')
        ->and((int) $delivery->attempts)->toBe(1)
        ->and($pause === null || $pause->paused_at === null)->toBeTrue();
});

it('retries an order whose create always times out while Dolibarr answers, until it is dead, and never pauses the consumer', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $dolibarr->onCreate = fn () => throw new ConnectionException('cURL error 28: Operation timed out');
    $stack = adolibarrOrderStack($dolibarr);
    $registry = new SubscriptionRegistry();
    $config = new Repository();
    $stack->subscriber->register($registry, $config);
    $worker = adolibarrOutageWorker($registry, $config, 2);
    $consumer = $stack->subscriber->id();

    (new OutboxPublisher($registry, 'eu'))->publish(adolibarrCapture());
    $worker->run();

    $delivery = DB::table('afina_deliveries')->where('consumer_id', $consumer)->first();
    $pause = adolibarrPause($consumer);
    expect($delivery->status)->toBe(DeliveryStatus::RETRY)
        ->and((int) $delivery->attempts)->toBe(1)
        ->and($delivery->error_code)->toBe('OPERATION_UNKNOWN')
        ->and($delivery->last_error)->not->toContain('ServiceUnavailableException')
        ->and($dolibarr->statusChecks)->toBe(1)
        ->and($pause === null || $pause->paused_at === null)->toBeTrue();

    // The next attempt proves the first create absent by ref_ext, sends it again and meets the same timeout.
    Carbon::setTestNow(Carbon::now()->addHours(2));
    $worker->run();

    $delivery = DB::table('afina_deliveries')->where('consumer_id', $consumer)->first();
    $pause = adolibarrPause($consumer);
    expect($delivery->status)->toBe(DeliveryStatus::DEAD)
        ->and((int) $delivery->attempts)->toBe(2)
        ->and($delivery->error_code)->toBe('OPERATION_UNKNOWN')
        ->and($delivery->last_error)->toContain('Dolibarr answers its status check')
        ->and($dolibarr->statusChecks)->toBe(2)
        ->and($pause === null || $pause->paused_at === null)->toBeTrue();
});

it('adopts by ref_ext the order whose create timed out while Dolibarr answered', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    // Dolibarr stores the order but the answer comes too late.
    $dolibarr->onCreate = function () use ($dolibarr) {
        $dolibarr->creates++;
        $dolibarr->exists = true;

        throw new ConnectionException('cURL error 28: Operation timed out');
    };
    $stack = adolibarrOrderStack($dolibarr);
    $registry = new SubscriptionRegistry();
    $config = new Repository();
    $stack->subscriber->register($registry, $config);
    $worker = adolibarrOutageWorker($registry, $config, 5);
    $consumer = $stack->subscriber->id();

    (new OutboxPublisher($registry, 'eu'))->publish(adolibarrCapture());
    $worker->run();
    $pause = adolibarrPause($consumer);
    expect((int) DB::table('afina_deliveries')->where('consumer_id', $consumer)->value('attempts'))->toBe(1)
        ->and($pause === null || $pause->paused_at === null)->toBeTrue();

    $dolibarr->onCreate = null;
    Carbon::setTestNow(Carbon::now()->addHours(2));

    expect($worker->run()->succeeded)->toBe(1)
        ->and($dolibarr->creates)->toBe(1)
        ->and(json_decode(adolibarrOrderBinding()->metadata, true)['state'])->toBe('validated');
});

it('with a 60 s cache, checks the status once for several timeouts of one subscriber, and again after it expires', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $dolibarr->onLookup = fn () => throw new ConnectionException('cURL error 28: Operation timed out');
    $stack = adolibarrOrderStack($dolibarr, ['health' => ['liveness_ttl' => 60]]);
    $event = adolibarrView(adolibarrCapture(), $stack->subscriber->id());

    foreach (range(1, 3) as $try) {
        expect(adolibarrCaught(fn () => $stack->subscriber->handle($event))::class)->toBe(RetryableIntegrationException::class);
    }

    expect($dolibarr->statusChecks)->toBe(1);

    // Dolibarr went down meanwhile: the cached answer expires and the next timeout pauses.
    $dolibarr->onStatus = fn () => throw new ConnectionException('cURL error 28: Operation timed out');
    Carbon::setTestNow(Carbon::now()->addSeconds(61));

    expect(adolibarrCaught(fn () => $stack->subscriber->handle($event))::class)->toBe(ServiceUnavailableException::class)
        ->and($dolibarr->statusChecks)->toBe(2);
});

it('pauses on connection failures and 502, 503 and 504 without a status check', function (Closure $arrange, string $code) {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr);
    $arrange($dolibarr);

    $e = adolibarrCaught(fn () => $stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id())));

    expect($e::class)->toBe(ServiceUnavailableException::class)
        ->and($e->getMessage())->toStartWith($code . ':')
        ->and($dolibarr->statusChecks)->toBe(0);
})->with([
    'unreachable' => [fn ($d) => $d->outage = fn () => throw new ConnectionException('cURL error 7: connection refused'), 'CONNECTION_UNREACHABLE'],
    '502' => [fn ($d) => $d->outage = fn () => Factory::response('', 502), 'SERVER_ERROR'],
    '503' => [fn ($d) => $d->outage = fn () => Factory::response('', 503), 'SERVER_ERROR'],
    '504' => [fn ($d) => $d->outage = fn () => Factory::response('', 504), 'SERVER_ERROR'],
    'the create meets a 504' => [fn ($d) => $d->onCreate = fn () => Factory::response('', 504), 'OPERATION_UNKNOWN'],
    'the lookup is rate limited with Retry-After' => [fn ($d) => $d->onLookup = fn () => Factory::response('', 429, ['Retry-After' => '30']), 'RATE_LIMITED'],
]);

it('keeps every timeout an outage without a liveness check, as before', function () {
    $subscriber = new ADolibarrSubscriber(fn () => throw new SyncFailure('OPERATION_UNKNOWN', 'The order creation has no confirmed outcome yet.', true, null, true, null, 'TIMEOUT'),
        new SyncScope(ADOLIBARR_OCONN), OrderExportSettings::fromConfig([]));

    expect(adolibarrCaught(fn () => $subscriber->handle(adolibarrView(adolibarrCapture(), $subscriber->id())))::class)->toBe(ServiceUnavailableException::class);
});

// ---------------------------------------------------------------- D11: cancellation

/** aFina's OrderUpdated of order 1001 with these sCommerce statuses (9 canceled, 6 refunded). */
function adolibarrOrderUpdated(int $status = 9, int $paymentStatus = 6, string $environment = 'live'): IntegrationEvent
{
    $payload = json_decode(json_encode(adolibarrOrder([], [], null, $status, $paymentStatus)->toArray()), true);
    $payload['environment'] = $environment;

    return IntegrationEvent::fromArray([
        'event_id' => IntegrationEvent::newId(), 'event_type' => 'OrderUpdated', 'schema_version' => 1, 'source' => 'scommerce',
        'source_entity_type' => 'order', 'source_entity_id' => '1001', 'occurred_at' => '2026-12-06T10:20:00.000Z', 'recorded_at' => '2026-12-06T10:20:00.000Z',
        'correlation_id' => IntegrationEvent::newId(), 'payload' => $payload,
    ]);
}

/** Order 1001 exported and validated, then cancelled and fully refunded in the shop. */
function adolibarrExportedThenCancelled(AdolibarrFakeDolibarr $dolibarr, array $config = []): object
{
    $stack = adolibarrOrderStack($dolibarr, $config);
    $stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id()));
    $stack->shop->orders['1001'] = adolibarrOrder([], [], null, 9, 6);

    return $stack;
}

it('cancels the validated Dolibarr order of a cancelled and fully refunded shop order, once', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrExportedThenCancelled($dolibarr);
    $event = adolibarrView(adolibarrOrderUpdated(), $stack->subscriber->id());

    $outcome = $stack->subscriber->handle($event);
    $again = $stack->subscriber->handle($event);
    $capture = $stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id()));

    expect($outcome->receipt['cancel'])->toMatchArray(['state' => 'cancelled', 'outcome' => 'cancelled', 'dolibarr_order_id' => 2, 'ref' => 'SO2612-0002'])
        ->and($again->receipt['cancel'])->toMatchArray(['state' => 'cancelled', 'outcome' => 'unchanged'])
        // A replayed capture neither validates nor touches the cancelled order.
        ->and($capture->receipt['exports'][0])->toMatchArray(['state' => 'cancelled', 'outcome' => 'unchanged'])
        ->and($dolibarr->cancels)->toBe(1)
        ->and($dolibarr->validations)->toBe(1)
        ->and($dolibarr->unexpected)->toBe([])
        ->and(json_decode(adolibarrOrderBinding()->metadata, true))->toMatchArray(['state' => 'cancelled', 'ref_ext' => 'evo:default:order:1001'])
        ->and(DB::table('afina_operations')->where('state', 'succeeded')->pluck('idempotency_key')->all())->toContain('adolibarr/' . ADOLIBARR_OCONN . '/order/cancel/1001');
});

it('takes a Dolibarr order already cancelled by hand as done, without writing', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrExportedThenCancelled($dolibarr);
    $dolibarr->cancelled = true;

    $outcome = $stack->subscriber->handle(adolibarrView(adolibarrOrderUpdated(), $stack->subscriber->id()));

    expect($outcome->receipt['cancel'])->toMatchArray(['state' => 'cancelled', 'outcome' => 'already_cancelled'])
        ->and($dolibarr->cancels)->toBe(0);
});

it('skips other order changes without reading the shop or Dolibarr', function (Closure $event) {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrExportedThenCancelled($dolibarr);
    [$loads, $requests] = [$stack->shop->loads, $dolibarr->requests];

    $outcome = $stack->subscriber->handle(adolibarrView($event(), $stack->subscriber->id()));

    expect($outcome->kind)->toBe('succeeded')
        ->and($outcome->receipt['skipped'])->toBeIn(['not_cancelled', 'other_environment', 'not_handled'])
        ->and($stack->shop->loads)->toBe($loads)
        ->and($dolibarr->requests)->toBe($requests);
})->with([
    'paid order changed' => [fn () => adolibarrOrderUpdated(1, 3)],
    'cancelled, refund still pending' => [fn () => adolibarrOrderUpdated(9, 3)],
    'cancelled, partly refunded' => [fn () => adolibarrOrderUpdated(9, 7)],
    'other environment' => [fn () => adolibarrOrderUpdated(9, 6, 'test')],
    'caused by aDolibarr' => [fn () => IntegrationEvent::fromArray(['source' => 'adolibarr'] + adolibarrOrderUpdated()->toArray())],
]);

it('leaves an order it never exported, or one the shop no longer reports cancelled, alone', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr);
    $stack->shop->orders['1001'] = adolibarrOrder([], [], null, 9, 6);
    $unexported = $stack->subscriber->handle(adolibarrView(adolibarrOrderUpdated(), $stack->subscriber->id()));

    $reopened = adolibarrExportedThenCancelled($dolibarr = new AdolibarrFakeDolibarr());
    $reopened->shop->orders['1001'] = adolibarrOrder([], [], null, 1, 3);
    $stale = $reopened->subscriber->handle(adolibarrView(adolibarrOrderUpdated(), $reopened->subscriber->id()));

    expect($unexported->receipt['cancel'])->toMatchArray(['state' => 'skipped', 'skipped' => 'not_exported'])
        ->and($stale->receipt['cancel'])->toMatchArray(['state' => 'skipped', 'skipped' => 'not_cancelled'])
        ->and($dolibarr->cancels)->toBe(0);
});

it('refuses to cancel an invoiced, shipped, closed or foreign Dolibarr order, or one whose validation moved stock', function (Closure $arrange, string $code) {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrExportedThenCancelled($dolibarr);
    $arrange($dolibarr);

    try {
        $stack->subscriber->handle(adolibarrView(adolibarrOrderUpdated(), $stack->subscriber->id()));
        $error = null;
    } catch (PermanentIntegrationException $e) {
        $error = $e;
    }

    expect($error)->not->toBeNull()
        ->and($error->getMessage())->toStartWith($code . ':')
        ->and($error->remedy)->toBe('aDolibarr::global.error_' . strtolower($code))
        ->and($dolibarr->cancels)->toBe($code === 'ORDER_CANCEL_FAILED' ? 1 : 0)
        ->and(json_decode(adolibarrOrderBinding()->metadata, true)['state'])->toBe('validated');
})->with([
    'invoiced' => [fn ($d) => $d->billed = true, 'ORDER_CANCEL_BLOCKED'],
    'shipped' => [fn ($d) => $d->shipped = true, 'ORDER_CANCEL_BLOCKED'],
    'closed' => [fn ($d) => $d->tamper = fn (array $o) => ['statut' => '3', 'status' => '3'] + $o, 'ORDER_CANCEL_BLOCKED'],
    'not our ref_ext' => [fn ($d) => $d->tamper = fn (array $o) => ['ref_ext' => 'other:42'] + $o, 'ORDER_CANCEL_BLOCKED'],
    'stock moved on validation' => [fn ($d) => $d->stockOnValidate = '1', 'ORDER_CANCEL_STOCK'],
    'Dolibarr kept the status' => [fn ($d) => $d->keepsStatus = true, 'ORDER_CANCEL_FAILED'],
]);

it('cancels through the delivery worker on the minimised order event, and subscribes only when enabled', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrExportedThenCancelled($dolibarr);
    $registry = new SubscriptionRegistry();
    $config = new Repository(['cms' => ['settings' => ['aFina' => ['minimisation' => ['default' => ['mode' => 'observe'], 'recipients' => []]]]]]);
    $stack->subscriber->register($registry, $config);
    $minimiser = Minimiser::fromConfig((array) $config->get('cms.settings.aFina.minimisation'));
    $event = adolibarrOrderUpdated();

    $view = $minimiser->project(EventRecord::forEvent($event, 1, 'eu', 1), $stack->subscriber->id())->event->payload;
    (new OutboxPublisher($registry, 'eu'))->publish($event);
    $report = adolibarrDeliveryWorker($registry, $minimiser)->run();
    $off = adolibarrOrderStack(new AdolibarrFakeDolibarr(), ['sales_order' => ['cancel_on_refund' => false]]);

    // Pruned objects stay as empty ones; no contact, address, amount or line member arrives.
    expect($view)->toMatchArray(['source' => 'scommerce', 'local_id' => '1001', 'environment' => 'live', 'status' => 9, 'payment_status' => 6])
        ->and(json_encode($view))->not->toContain('example.test')->not->toContain('Demo street')->not->toContain('DEMO-SKU')->not->toContain('43.2')
        ->and($report->succeeded)->toBe(1)
        ->and($dolibarr->cancels)->toBe(1)
        ->and($stack->subscriber->eventTypes())->toBe([PaymentCaptured::TYPE, 'OrderUpdated'])
        ->and($off->subscriber->eventTypes())->toBe([PaymentCaptured::TYPE]);
});

it('turns cancellation off instead of failing deliveries under an operator policy without the statuses', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrExportedThenCancelled($dolibarr);
    $id = $stack->subscriber->id();
    // The policy D10 installed, kept by an operator.
    $old = ['mode' => 'allowlist', 'allow' => ['/allocations/*/commerce_source', '/allocations/*/order_local_id', '/ledger_kind', '/method_code', '/environment']];
    $config = new Repository(['cms' => ['settings' => ['aFina' => ['minimisation' => ['recipients' => [$id => $old]]]]]]);
    $registry = new SubscriptionRegistry();
    $stack->subscriber->register($registry, $config);
    $minimiser = Minimiser::fromConfig((array) $config->get('cms.settings.aFina.minimisation'));
    $stripped = $minimiser->project(EventRecord::forEvent(adolibarrOrderUpdated(), 1, 'eu', 1), $id)->event;

    (new OutboxPublisher($registry, 'eu'))->publish(adolibarrOrderUpdated());

    expect($stack->subscriber->eventTypes())->toBe([PaymentCaptured::TYPE])
        ->and($registry->consumersFor(adolibarrOrderUpdated()))->toBe([])
        ->and(DB::table('afina_deliveries')->where('consumer_id', $id)->count())->toBe(0)
        // A delivery queued before the policy changed is skipped, not failed.
        ->and($stack->subscriber->handle($stripped)->receipt)->toBe(['skipped' => 'cancel_off_minimisation'])
        ->and(ADolibarrSubscriber::policyCarriesStatuses(['recipients' => [$id => ADolibarrSubscriber::MINIMISATION]], $id))->toBeTrue()
        ->and(ADolibarrSubscriber::policyCarriesStatuses(['recipients' => [$id => ['mode' => 'observe']]], $id))->toBeFalse()
        ->and($dolibarr->cancels)->toBe(0);
});

it('has an operator message for every cancellation failure code', function () {
    $lang = require adolibarrPath('lang/en/global.php');

    foreach (['ORDER_CANCEL_BLOCKED', 'ORDER_CANCEL_STOCK', 'ORDER_CANCEL_FAILED', 'ORDER_CHANGED_IN_DOLIBARR', 'ORDER_RECHECK_PENDING'] as $code) {
        expect($lang)->toHaveKey(str_replace('aDolibarr::global.', '', (new SyncFailure($code, 'x'))->messageKey()));
    }
});

// ---------------------------------------------------------------- D13: validate only a checked order

it('does not validate the draft of an order cancelled and refunded by another worker during the create', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr);
    $cancel = null;
    // Another worker handles the cancellation while the POST runs: there is no binding to cancel yet.
    $dolibarr->onCreate = function () use ($dolibarr, &$stack, &$cancel): mixed {
        $stack->shop->orders['1001'] = adolibarrOrder([], [], null, 9, 6);
        $cancel = $stack->subscriber->handle(adolibarrView(adolibarrOrderUpdated(), $stack->subscriber->id()));
        $dolibarr->creates++;
        $dolibarr->exists = true;

        return adolibarrReplay('order-export-create');
    };
    $capture = adolibarrView(adolibarrCapture(), $stack->subscriber->id());

    $outcome = $stack->subscriber->handle($capture);
    $replay = $stack->subscriber->handle($capture);
    $again = $stack->subscriber->handle(adolibarrView(adolibarrOrderUpdated(), $stack->subscriber->id()));

    expect($cancel->receipt['cancel'])->toMatchArray(['state' => 'skipped', 'skipped' => 'not_exported'])
        ->and($outcome->receipt['exports'][0])->toMatchArray(['state' => 'cancelled', 'outcome' => 'cancelled_before_validation', 'dolibarr_order_id' => 2, 'ref' => '(PROV2)'])
        ->and($replay->receipt['exports'][0])->toMatchArray(['state' => 'cancelled', 'outcome' => 'unchanged'])
        ->and($again->receipt['cancel'])->toMatchArray(['state' => 'cancelled', 'outcome' => 'unchanged'])
        ->and($dolibarr->creates)->toBe(1)
        ->and($dolibarr->validations)->toBe(0)
        ->and($dolibarr->cancels)->toBe(0)
        ->and($dolibarr->unexpected)->toBe([])
        ->and(json_decode(adolibarrOrderBinding()->metadata, true))->toMatchArray(['state' => 'cancelled', 'ref_ext' => 'evo:default:order:1001']);
    $dolibarr->http->assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/validate'));
});

it('leaves the draft of an order that moved to a skipped status during the create, and validates it once it is paid again', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr);
    $dolibarr->onCreate = function () use ($dolibarr, &$stack): mixed {
        // Cancelled, the refund still pending: not a cancellation yet, but a skipped status.
        $stack->shop->orders['1001'] = adolibarrOrder([], [], null, 9, 3);
        $stack->subscriber->handle(adolibarrView(adolibarrOrderUpdated(9, 3), $stack->subscriber->id()));
        $dolibarr->onCreate = null;
        $dolibarr->creates++;
        $dolibarr->exists = true;

        return adolibarrReplay('order-export-create');
    };
    $capture = adolibarrView(adolibarrCapture(), $stack->subscriber->id());

    $outcome = $stack->subscriber->handle($capture);

    expect($outcome->receipt['exports'][0])->toBe(['order_id' => '1001', 'state' => 'skipped', 'skipped' => 'order_status', 'dolibarr_order_id' => 2, 'ref' => '(PROV2)'])
        ->and($dolibarr->validations)->toBe(0)
        ->and(json_decode(adolibarrOrderBinding()->metadata, true))->toMatchArray(['state' => 'created'])->not->toHaveKey('verified');

    $stack->shop->orders['1001'] = adolibarrOrder();

    expect($stack->subscriber->handle($capture)->receipt['exports'][0])->toMatchArray(['state' => 'validated', 'outcome' => 'exported', 'ref' => 'SO2612-0002'])
        ->and($dolibarr->creates)->toBe(1)
        ->and($dolibarr->validations)->toBe(1);
});

// ---------------------------------------------------------------- D14: parked waits, cancelled Dolibarr orders

it('stops with DOLIBARR_ORDER_CANCELLED instead of validating a draft cancelled in Dolibarr, and exports once it is reopened', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr);
    // The operator cancels the fresh draft in Dolibarr before the export validates it.
    $dolibarr->onCreate = function () use ($dolibarr): mixed {
        $dolibarr->onCreate = null;
        $dolibarr->creates++;
        $dolibarr->exists = true;
        $dolibarr->cancelled = true;

        return adolibarrReplay('order-export-create');
    };
    $capture = adolibarrView(adolibarrCapture(), $stack->subscriber->id());

    $error = adolibarrCaught(fn () => $stack->subscriber->handle($capture));

    expect($error)->toBeInstanceOf(PermanentIntegrationException::class)
        ->and($error->getMessage())->toStartWith('DOLIBARR_ORDER_CANCELLED:')
        ->and($error->remedy)->toBe('aDolibarr::global.error_dolibarr_order_cancelled')
        ->and($dolibarr->validations)->toBe(0)
        ->and(json_decode(adolibarrOrderBinding()->metadata, true))->toMatchArray(['state' => 'created'])->not->toHaveKey('verified');
    $dolibarr->http->assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/validate'));

    // Reopened in Dolibarr (validated again), then redelivered: the binding was not made final.
    $dolibarr->cancelled = false;
    $dolibarr->validated = true;

    expect($stack->subscriber->handle($capture)->receipt['exports'][0])->toMatchArray(['state' => 'validated', 'outcome' => 'exported', 'ref' => 'SO2612-0002'])
        ->and($dolibarr->creates)->toBe(1)
        ->and($dolibarr->validations)->toBe(0)
        ->and($dolibarr->unexpected)->toBe([]);
});

it('also refuses a Dolibarr order cancelled while it was being validated', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr);
    $dolibarr->onValidate = function () use ($dolibarr): mixed {
        $dolibarr->cancelled = true;

        return null;
    };

    $error = adolibarrCaught(fn () => $stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id())));

    expect($error)->toBeInstanceOf(PermanentIntegrationException::class)
        ->and($error->getMessage())->toStartWith('DOLIBARR_ORDER_CANCELLED:')
        ->and(json_decode(adolibarrOrderBinding()->metadata, true)['state'])->toBe('created');
});

it('parks a cancellation that arrives while the export has not validated the draft yet, then cancels the validated order', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr);
    $cancel = null;
    // The shop order is cancelled and refunded after the export read it again, while it validates.
    $dolibarr->onValidate = function () use ($dolibarr, &$stack, &$cancel): mixed {
        $dolibarr->onValidate = null;
        $stack->shop->orders['1001'] = adolibarrOrder([], [], null, 9, 6);
        $cancel = $stack->subscriber->handle(adolibarrView(adolibarrOrderUpdated(), $stack->subscriber->id()));

        return null;
    };

    $export = $stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id()));

    expect($cancel->kind)->toBe('parked')
        ->and($cancel->code)->toBe('AWAITING_ORDER_EXPORT')
        ->and($cancel->remedy)->toBe('aDolibarr::global.error_awaiting_order_export')
        ->and(array_map(fn ($s) => $s->key(), $cancel->wakeOn))->toBe(['adolibarr/order_export/' . ADOLIBARR_OCONN . ':live:1001', 'scommerce/order/1001'])
        ->and($dolibarr->cancels)->toBe(0)
        ->and($export->receipt['exports'][0])->toMatchArray(['state' => 'validated', 'outcome' => 'exported']);

    $again = $stack->subscriber->handle(adolibarrView(adolibarrOrderUpdated(), $stack->subscriber->id()));

    expect($again->receipt['cancel'])->toMatchArray(['state' => 'cancelled', 'outcome' => 'cancelled'])
        ->and($dolibarr->cancels)->toBe(1)
        ->and($dolibarr->validations)->toBe(1)
        ->and($dolibarr->unexpected)->toBe([])
        ->and(json_decode(adolibarrOrderBinding()->metadata, true)['state'])->toBe('cancelled');
});

it('keeps a parked cancellation free of attempts and pauses, and the redelivered export wakes it', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr);
    $registry = new SubscriptionRegistry();
    $config = new Repository();
    $stack->subscriber->register($registry, $config);
    $worker = adolibarrDeliveryWorker($registry, Minimiser::fromConfig((array) $config->get('cms.settings.aFina.minimisation')));
    $consumer = $stack->subscriber->id();
    $delivery = fn (string $type) => DB::table('afina_deliveries as d')->join('afina_events as e', 'e.event_id', '=', 'd.event_id')
        ->where('d.consumer_id', $consumer)->where('e.event_type', $type)->select('d.*')->first();
    // Dolibarr refuses the validation until the operator fixes it: the export stops after the draft.
    $dolibarr->onValidate = fn () => Factory::response('{"error":{"code":400,"message":"Bad request"}}', 400);

    (new OutboxPublisher($registry, 'eu'))->publish(adolibarrCapture());
    $worker->run();

    expect($delivery(PaymentCaptured::TYPE)->status)->toBe(DeliveryStatus::DEAD)
        ->and(json_decode(adolibarrOrderBinding()->metadata, true)['state'])->toBe('created');

    $stack->shop->orders['1001'] = adolibarrOrder([], [], null, 9, 6);
    (new OutboxPublisher($registry, 'eu'))->publish(adolibarrOrderUpdated());

    foreach (range(1, 4) as $run) {
        Carbon::setTestNow(Carbon::now()->addHours($run === 1 ? 0 : 7));
        $worker->run();
    }

    $parked = $delivery('OrderUpdated');

    expect($parked->status)->toBe(DeliveryStatus::PARKED)
        // Not due on its own: only the export can make it run now.
        ->and(Carbon::parse($parked->next_at)->greaterThan(Carbon::now()))->toBeTrue()
        ->and($parked->park_code)->toBe('AWAITING_ORDER_EXPORT')
        ->and($parked->remedy)->toBe('aDolibarr::global.error_awaiting_order_export')
        ->and((int) $parked->attempts)->toBe(0)
        ->and(adolibarrPause($consumer)?->paused_at)->toBeNull()
        ->and($dolibarr->cancels)->toBe(0);

    // Fixed and redelivered: the export reads the order again, finds it cancelled and wakes the cancellation.
    $dolibarr->onValidate = null;
    (new DeliveryOperations())->redeliver((string) $delivery(PaymentCaptured::TYPE)->id, 'operator', 'Validation fixed.');
    $worker->run();
    $worker->run();

    expect($delivery(PaymentCaptured::TYPE)->status)->toBe(DeliveryStatus::SUCCEEDED)
        ->and($delivery('OrderUpdated')->status)->toBe(DeliveryStatus::SUCCEEDED)
        ->and(json_decode($delivery('OrderUpdated')->remote_receipt, true)['cancel'])->toMatchArray(['state' => 'cancelled', 'outcome' => 'unchanged'])
        ->and($dolibarr->validations)->toBe(0)
        ->and($dolibarr->cancels)->toBe(0);
});

it('still refuses a cancellation for good when the draft is foreign or the export left it on purpose', function (Closure $arrange) {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr);
    $arrange($dolibarr, $stack);
    $stack->shop->orders['1001'] = adolibarrOrder([], [], null, 9, 6);

    $error = adolibarrCaught(fn () => $stack->subscriber->handle(adolibarrView(adolibarrOrderUpdated(), $stack->subscriber->id())));

    expect($error)->toBeInstanceOf(PermanentIntegrationException::class)
        ->and($error->getMessage())->toStartWith('ORDER_CANCEL_BLOCKED:')
        ->and($dolibarr->cancels)->toBe(0);
})->with([
    'foreign ref_ext on an unfinished export' => [function (AdolibarrFakeDolibarr $dolibarr, object $stack) {
        $dolibarr->onValidate = fn () => Factory::response('{"error":{"code":400,"message":"Bad request"}}', 400);
        adolibarrCaught(fn () => $stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id())));
        $dolibarr->tamper = fn (array $o) => ['ref_ext' => 'other:42'] + $o;
    }],
    'draft left for a skipped status' => [function (AdolibarrFakeDolibarr $dolibarr, object $stack) {
        $dolibarr->onCreate = function () use ($dolibarr, $stack): mixed {
            $stack->shop->orders['1001'] = adolibarrOrder([], [], null, 9, 3);
            $dolibarr->onCreate = null;
            $dolibarr->creates++;
            $dolibarr->exists = true;

            return adolibarrReplay('order-export-create');
        };
        $stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id()));
    }],
    'draft without auto_validate' => [function (AdolibarrFakeDolibarr $dolibarr, object &$stack) {
        $stack = adolibarrOrderStack($dolibarr, ['sales_order' => ['auto_validate' => false]]);
        $stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id()));
    }],
    'draft exported without auto_validate, the setting turned on since' => [function (AdolibarrFakeDolibarr $dolibarr, object $stack) {
        $off = adolibarrOrderStack($dolibarr, ['sales_order' => ['auto_validate' => false]]);
        $off->subscriber->handle(adolibarrView(adolibarrCapture(), $off->subscriber->id()));
    }],
]);

/** Order 1001 whose draft the export left because the order moved to a skipped status during the create. */
function adolibarrDraftLeftForStatus(AdolibarrFakeDolibarr $dolibarr, object $stack): void
{
    $dolibarr->onCreate = function () use ($dolibarr, $stack): mixed {
        // Cancelled, the refund still pending: not a cancellation yet, but a skipped status.
        $stack->shop->orders['1001'] = adolibarrOrder([], [], null, 9, 3);
        $dolibarr->onCreate = null;
        $dolibarr->creates++;
        $dolibarr->exists = true;

        return adolibarrReplay('order-export-create');
    };
    $stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id()));
}

it('checks the payment status again before validating a draft it left for a skipped status', function () {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr);
    adolibarrDraftLeftForStatus($dolibarr, $stack);
    $capture = adolibarrView(adolibarrCapture(), $stack->subscriber->id());
    // Out of the skipped status, but partly refunded meanwhile: no longer fully paid.
    $stack->shop->orders['1001'] = adolibarrOrder([], [], null, 1, 5);

    expect($stack->subscriber->handle($capture)->receipt['exports'][0])->toBe(['order_id' => '1001', 'state' => 'skipped', 'skipped' => 'awaiting_full_payment', 'dolibarr_order_id' => 2, 'ref' => '(PROV2)'])
        ->and($dolibarr->validations)->toBe(0)
        ->and(json_decode(adolibarrOrderBinding()->metadata, true))->toMatchArray(['state' => 'created', 'skipped' => 'awaiting_full_payment'])->not->toHaveKey('verified');
    $dolibarr->http->assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/validate'));

    $stack->shop->orders['1001'] = adolibarrOrder();

    expect($stack->subscriber->handle($capture)->receipt['exports'][0])->toMatchArray(['state' => 'validated', 'outcome' => 'exported'])
        ->and($dolibarr->creates)->toBe(1)
        ->and($dolibarr->validations)->toBe(1);
});

it('clears a stored skip or conflict before validating, so a cancellation meanwhile parks instead of failing', function (Closure $arrange) {
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr);
    $arrange($dolibarr, $stack);
    $stack->shop->orders['1001'] = adolibarrOrder();
    $cancel = null;
    // The shop order is cancelled and refunded while the resumed export validates the draft.
    $dolibarr->onValidate = function () use ($dolibarr, $stack, &$cancel): mixed {
        $dolibarr->onValidate = null;
        $stack->shop->orders['1001'] = adolibarrOrder([], [], null, 9, 6);

        try {
            $cancel = $stack->subscriber->handle(adolibarrView(adolibarrOrderUpdated(), $stack->subscriber->id()));
        } catch (Throwable $e) {
            $cancel = $e;
        }

        return null;
    };

    $export = $stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id()));

    expect($cancel)->not->toBeInstanceOf(Throwable::class)
        ->and($cancel->kind)->toBe('parked')
        ->and($cancel->code)->toBe('AWAITING_ORDER_EXPORT')
        ->and($export->receipt['exports'][0])->toMatchArray(['state' => 'validated', 'outcome' => 'exported'])
        ->and($dolibarr->cancels)->toBe(0);

    expect($stack->subscriber->handle(adolibarrView(adolibarrOrderUpdated(), $stack->subscriber->id()))->receipt['cancel'])->toMatchArray(['state' => 'cancelled', 'outcome' => 'cancelled'])
        ->and($dolibarr->creates)->toBe(1)
        ->and($dolibarr->validations)->toBe(1)
        ->and($dolibarr->cancels)->toBe(1)
        ->and($dolibarr->unexpected)->toBe([]);
})->with([
    'draft left for a skipped status' => [fn (AdolibarrFakeDolibarr $dolibarr, object $stack) => adolibarrDraftLeftForStatus($dolibarr, $stack)],
    'draft flagged as a conflict, adjusted since' => [function (AdolibarrFakeDolibarr $dolibarr, object $stack) {
        $dolibarr->tamper = function (array $order): array {
            $order['lines'][1]['qty'] = '3';

            return $order;
        };
        adolibarrCaught(fn () => $stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id())));
        expect(json_decode(adolibarrOrderBinding()->metadata, true)['state'])->toBe('conflict');
        $dolibarr->tamper = null;
    }],
]);

it('has an operator message for every park and new failure code', function () {
    $lang = require adolibarrPath('lang/en/global.php');

    foreach (['AWAITING_PAYMENT_RECORD', 'AWAITING_PAYMENT_RECORD_LEDGER_DEAD', 'AWAITING_ORDER_EXPORT', 'DOLIBARR_ORDER_CANCELLED'] as $code) {
        expect($lang)->toHaveKey('error_' . strtolower($code));
    }
});

// ---------------------------------------------------------------- ACC-19b: gift cards by treatment

/** An aFina before 0.1.85 cannot carry a treatment. */
function adolibarrNoTreatments(): bool
{
    return !class_exists(CaptureTreatment::class);
}

/**
 * Order 1001 (43.20 with 7.20 VAT at 20 %) with aFina's own payment tables, and a Dolibarr that reads back the lines it
 * was sent. `card()` pays with a gift card, `bank()` through a gateway, `run()` delivers.
 *
 * @param array<string, mixed>|null $policy an operator's minimisation policy for the consumer
 */
function adolibarrVoucherStack(array $config = [], ?array $policy = null): object
{
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr, $config);
    $stack->dolibarr = $dolibarr;
    $stack->sent = null;
    $dolibarr->intercept = static function (string $route, Request $r) use ($stack): mixed {
        if ($route === 'POST orders') {
            $stack->sent = $r->data();
        }

        if ($route !== 'GET orders/2' || $stack->sent === null) {
            return null;
        }

        $lines = array_map(static fn (array $line) => array_map('strval', $line) + ['remise_percent' => '0', 'info_bits' => '0', 'vat_src_code' => '',
            'total_ht' => (string) round($line['qty'] * $line['subprice'], 2)], $stack->sent['lines']);

        return Factory::response(json_encode(['lines' => $lines, 'socid' => $stack->sent['socid'], 'ref_ext' => $stack->sent['ref_ext'], 'statut' => $stack->dolibarr->validated ? '1' : '0']
            + adolibarrFixture('order-export-readback')['body']), 200, ['Content-Type' => 'application/json']);
    };

    foreach ([['payment_method', 'giftcard', 8], ['voucher_use', 'single_purpose', ['id' => 31, 'vat_src_code' => 'SPV']], ['voucher_use', 'promotional', 32]] as [$domain, $key, $value]) {
        $stack->mappings->put(new MappingChange($domain, $key, $value, ADOLIBARR_OCONN, 'live'));
    }

    $registry = new SubscriptionRegistry();
    $config = new Repository(['cms' => ['settings' => ['aFina' => ['minimisation' => ['recipients' => $policy === null ? [] : [$stack->subscriber->id() => $policy]]]]]]);
    $stack->subscriber->register($registry, $config);
    $stack->subscriber->requeueOnMapping($stack->mappings, new DeliveryOperations());
    $minimiser = Minimiser::fromConfig((array) $config->get('cms.settings.aFina.minimisation'));
    Illuminate\Container\Container::getInstance()->instance(Minimiser::class, $minimiser);
    $worker = adolibarrDeliveryWorker($registry, $minimiser, 1);
    $providers = new ProviderRegistry();
    $providers->registerInternalSource('giftcard');
    $publisher = new OutboxPublisher($registry, 'eu');

    $stack->run = static fn () => $worker->run();
    $stack->error = static fn (): string => (string) DB::table('afina_deliveries')->where('status', DeliveryStatus::DEAD)->value('last_error');
    $stack->card = static function (string $amount, ?string $treatment, string $kind = 'final', string $orderType = 'order') use ($providers, $publisher): string {
        $role = ['promotional' => 'discount', 'unknown' => 'review'][$treatment] ?? 'payment';
        $reference = IntegrationEvent::newId();

        return DB::transaction(static fn () => (new InternalPayments($providers, $publisher))->capture(new InternalCapture(...[
            'source' => 'giftcard', 'reference' => $reference, 'money' => adolibarrMoney($amount), 'environment' => 'live', 'ledgerKind' => $kind,
            'commerceSource' => 'scommerce', 'orderLocalId' => '1001', 'methodCode' => 'giftcard', 'orderLocalType' => $orderType,
            ...($treatment === null ? [] : ['treatment' => new CaptureTreatment($role, $treatment, 'movement-' . $treatment)]),
        ])))->paymentId;
    };
    $stack->bank = static function (int $minor) use ($publisher): void {
        $event = adolibarrCapture('final', 'live', '1001', 'card', false, $minor);
        DB::table('afina_payments')->insert(['uuid' => $event->source_entity_id, 'connection_id' => $event->connection_id, 'provider' => 'mock', 'account_key' => 'acct_demo',
            'environment' => 'live', 'collection_owner' => 'external', 'commerce_source' => 'scommerce', 'order_local_type' => 'order', 'order_local_id' => '1001', 'context' => '{}',
            'amount_minor' => $minor, 'currency' => 'EUR', 'ledger_kind' => 'final', 'method_code' => 'card', 'status' => 'captured', 'captured_minor' => $minor,
            'remote_payment_id' => 'pi_demo', 'create_operation_key' => 'demo-create', 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
        $publisher->publish($event);
    };

    return $stack;
}

/** Pays the first part with a card while the order is not fully paid yet, then the rest through a gateway. */
function adolibarrPayWithCard(object $stack, string $amount, ?string $treatment, int $rest): string
{
    $order = $stack->shop->orders['1001'];
    $stack->shop->orders['1001'] = adolibarrOrder([], $order->lines, $order->total->toDecimalString(), 1, 2);
    $id = ($stack->card)($amount, $treatment);
    ($stack->run)();
    $stack->shop->orders['1001'] = $order;
    ($stack->bank)($rest);

    return $id;
}

/** @return array{net: float, tax: float, total: float} what Dolibarr computes from the lines */
function adolibarrSums(array $lines): array
{
    $net = array_sum(array_map(static fn (array $l) => round($l['qty'] * $l['subprice'], 2), $lines));
    $tax = array_sum(array_map(static fn (array $l) => round(round($l['qty'] * $l['subprice'], 2) * $l['tva_tx'] / 100, 2), $lines));

    return ['net' => round($net, 2), 'tax' => round($tax, 2), 'total' => round($net + $tax, 2)];
}

/** @return list<array{int, float, float, string}> product, net price, VAT rate and VAT code of the lines a card's use added */
function adolibarrUseLines(array $lines): array
{
    return array_values(array_map(static fn (array $l) => [$l['fk_product'], (float) $l['subprice'], (float) $l['tva_tx'], $l['vat_src_code'] ?? ''],
        array_filter($lines, static fn (array $l) => preg_match('/^evo:line:(promotional|single_purpose):/', $l['ref_ext']) === 1)));
}

it('books the use of a gift card by its treatment, although another payment completes the order', function (?string $treatment, array $added, array $sums) {
    $stack = adolibarrVoucherStack();
    adolibarrPayWithCard($stack, '24.00', $treatment, 1920);

    expect(($stack->run)()->succeeded)->toBe(1)
        ->and($stack->dolibarr->creates)->toBe(1)
        ->and(adolibarrUseLines($stack->sent['lines']))->toBe($added)
        ->and(adolibarrSums($stack->sent['lines']))->toBe($sums)
        ->and($stack->sent['mode_reglement_id'])->toBe(6)
        ->and(json_decode(adolibarrOrderBinding()->metadata, true)['state'])->toBe('validated');
})->with([
    'none given: a plain payment' => [null, [], ['net' => 36.0, 'tax' => 7.2, 'total' => 43.2]],
    'multi-purpose: taxed now' => ['multi_purpose', [], ['net' => 36.0, 'tax' => 7.2, 'total' => 43.2]],
    'customer credit: a plain payment' => ['customer_credit', [], ['net' => 36.0, 'tax' => 7.2, 'total' => 43.2]],
    // 24.00 of the 43.20 was taxed when the card was sold: its 4.00 VAT is not charged again.
    'single-purpose: not taxed again' => ['single_purpose', [[31, -20.0, 20.0, ''], [31, 24.0, 0.0, 'SPV']], ['net' => 40.0, 'tax' => 3.2, 'total' => 43.2]],
    'promotional: a discount' => ['promotional', [[32, -20.0, 20.0, '']], ['net' => 16.0, 'tax' => 3.2, 'total' => 19.2]],
])->skip(fn () => adolibarrNoTreatments(), 'aFina 0.1.85 carries the treatment');

it('sends the recorded order body unchanged for cards that are plain payments', function (?string $treatment) {
    $stack = adolibarrVoucherStack();
    adolibarrPayWithCard($stack, '24.00', $treatment, 1920);
    ($stack->run)();

    expect($stack->sent)->toEqual(adolibarrExpectedCreate());
})->with([null, 'multi_purpose'])->skip(fn () => adolibarrNoTreatments(), 'aFina 0.1.85 carries the treatment');

it('keeps the export waiting on a card of unknown treatment until a person decides about that payment', function () {
    $stack = adolibarrVoucherStack();
    $payment = adolibarrPayWithCard($stack, '24.00', 'unknown', 1920);

    expect(($stack->run)()->dead)->toBe(1)
        ->and(($stack->error)())->toContain('VOUCHER_TREATMENT_UNKNOWN')->toContain("[voucher_treatment:{$payment}]")->toContain('movement-unknown')
        ->and($stack->dolibarr->creates)->toBe(0);

    // A wildcard decides about nothing.
    $stack->mappings->put(new MappingChange('voucher_treatment', '*', 'multi_purpose', ADOLIBARR_OCONN, 'live'));
    expect(($stack->run)()->dead)->toBe(1)->and($stack->dolibarr->creates)->toBe(0);

    $stack->mappings->put(new MappingChange('voucher_treatment', $payment, 'promotional', ADOLIBARR_OCONN, 'live'));
    expect(($stack->run)()->succeeded)->toBe(1)
        ->and(adolibarrUseLines($stack->sent['lines']))->toBe([[32, -20.0, 20.0, '']]);
})->skip(fn () => adolibarrNoTreatments(), 'aFina 0.1.85 carries the treatment');

it('waits when an operator policy hides the treatment, and exports a card without one as before', function (?string $treatment, bool $waits) {
    $old = ['mode' => 'allowlist', 'allow' => ['/allocations/*/commerce_source', '/allocations/*/order_local_id', '/ledger_kind', '/method_code', '/environment']];
    $stack = adolibarrVoucherStack([], $old);
    adolibarrPayWithCard($stack, '24.00', $treatment, 1920);
    ($stack->run)();

    expect($stack->dolibarr->creates)->toBe($waits ? 0 : 1)
        ->and(str_contains(($stack->error)(), 'VOUCHER_TREATMENT_UNKNOWN'))->toBe($waits);
})->with([['single_purpose', true], [null, false]])->skip(fn () => adolibarrNoTreatments(), 'aFina 0.1.85 carries the treatment');

it('waits when it has no event of a card payment, such as one from before the connection', function () {
    $stack = adolibarrVoucherStack();
    $payment = adolibarrPayWithCard($stack, '24.00', 'promotional', 1920);
    DB::table('afina_deliveries')->whereIn('event_id', DB::table('afina_events')->where('source_entity_id', $payment)->pluck('event_id'))->delete();

    expect(($stack->run)()->dead)->toBe(1)
        ->and(($stack->error)())->toContain('has no readable event')->toContain("[voucher_treatment:{$payment}]")
        ->and($stack->dolibarr->creates)->toBe(0);
})->skip(fn () => adolibarrNoTreatments(), 'aFina 0.1.85 carries the treatment');

it('waits for the voucher_use product and exports once it is mapped', function () {
    $stack = adolibarrVoucherStack();
    $found = $stack->mappings->getExact(new MappingQuery('voucher_use', 'promotional', ADOLIBARR_OCONN, 'live'));
    $stack->mappings->put(new MappingChange('voucher_use', 'promotional', 0, ADOLIBARR_OCONN, 'live', expectedRevision: $found->revision));
    adolibarrPayWithCard($stack, '24.00', 'promotional', 1920);

    expect(($stack->run)()->dead)->toBe(1)
        ->and(($stack->error)())->toContain('UNMAPPED_VOUCHER_USE')->toContain('[voucher_use:promotional]');

    $stack->mappings->put(new MappingChange('voucher_use', 'promotional', 32, ADOLIBARR_OCONN, 'live', expectedRevision: $found->revision + 1));
    expect(($stack->run)()->succeeded)->toBe(1);
})->skip(fn () => adolibarrNoTreatments(), 'aFina 0.1.85 carries the treatment');

it('never gives a promotional card as the payment type', function (bool $bankFirst, ?int $type, array $sums) {
    $stack = adolibarrVoucherStack();
    $order = $stack->shop->orders['1001'];

    if ($bankFirst) {
        $stack->shop->orders['1001'] = adolibarrOrder([], [], null, 1, 2);
        ($stack->bank)(1920);
        ($stack->run)();
        $stack->shop->orders['1001'] = $order;
    }

    ($stack->card)($bankFirst ? '24.00' : '43.20', 'promotional');

    expect(($stack->run)()->succeeded)->toBe(1)
        ->and($stack->sent['mode_reglement_id'] ?? null)->toBe($type)
        ->and($stack->sent['note_private'])->not->toContain('giftcard')
        ->and(adolibarrSums($stack->sent['lines']))->toBe($sums);
})->with([
    'the rest paid by card before' => [true, 6, ['net' => 16.0, 'tax' => 3.2, 'total' => 19.2]],
    'nothing else paid' => [false, null, ['net' => 0.0, 'tax' => 0.0, 'total' => 0.0]],
])->skip(fn () => adolibarrNoTreatments(), 'aFina 0.1.85 carries the treatment');

it('waits when a promotional card completes an order whose real payment has no event here', function () {
    $stack = adolibarrVoucherStack();
    $order = $stack->shop->orders['1001'];
    $stack->shop->orders['1001'] = adolibarrOrder([], [], null, 1, 2);
    ($stack->bank)(1920);
    $payment = DB::table('afina_payments')->value('uuid');
    DB::table('afina_deliveries')->delete();
    $stack->shop->orders['1001'] = $order;
    ($stack->card)('24.00', 'promotional');

    expect(($stack->run)()->dead)->toBe(1)
        ->and(($stack->error)())->toContain('UNMAPPED_PAYMENT_METHOD')->toContain("[payment_method:{$payment}]")
        ->and($stack->dolibarr->creates)->toBe(0);

    $stack->mappings->put(new MappingChange('payment_method', $payment, 6, ADOLIBARR_OCONN, 'live'));

    expect(($stack->run)()->succeeded)->toBe(1)
        ->and($stack->sent['mode_reglement_id'])->toBe(6)
        ->and($stack->sent['note_private'])->not->toContain($payment)->not->toContain('giftcard')
        ->and(adolibarrUseLines($stack->sent['lines']))->toBe([[32, -20.0, 20.0, '']]);
})->skip(fn () => adolibarrNoTreatments(), 'aFina 0.1.85 carries the treatment');

it('places a single-purpose card in an order with several VAT rates only by the rate it was sold at', function () {
    $stack = adolibarrVoucherStack();
    // 30.00 and shipping 4.80 at 20 %, 8.40 at 10 %.
    $stack->details->details = new OrderDetails(lineTaxes: [1 => new LineTax(rate: 10.0)]);
    $payment = adolibarrPayWithCard($stack, '24.00', 'single_purpose', 1920);

    // The rate mapping comes first: adolibarr.status shows the first one.
    expect(($stack->run)()->dead)->toBe(1)
        ->and(($stack->error)())->toContain('VOUCHER_USE_UNPLACED')->toContain("[voucher_use:single_purpose] [voucher_treatment:{$payment}]")
        ->and($stack->dolibarr->creates)->toBe(0);

    $revision = $stack->mappings->getExact(new MappingQuery('voucher_use', 'single_purpose', ADOLIBARR_OCONN, 'live'))->revision;
    $stack->mappings->put(new MappingChange('voucher_use', 'single_purpose', ['id' => 31, 'rate' => 20], ADOLIBARR_OCONN, 'live', expectedRevision: $revision));

    expect(($stack->run)()->succeeded)->toBe(1)
        ->and(adolibarrUseLines($stack->sent['lines']))->toBe([[31, -20.0, 20.0, ''], [31, 24.0, 0.0, '']]);
})->skip(fn () => adolibarrNoTreatments(), 'aFina 0.1.85 carries the treatment');

it('splits a promotional card by the gross at each rate and never discounts a gift card sold in the order', function () {
    $stack = adolibarrVoucherStack(['sales_order' => ['voucher_skus' => ['GIFT-*']]]);
    $stack->mappings->put(new MappingChange('voucher_product', '*', 12, ADOLIBARR_OCONN, 'live'));
    $stack->shop->orders['1001'] = adolibarrOrder([], [...adolibarrOrder()->lines, adolibarrGiftLine()], '68.20');
    $stack->details->details = new OrderDetails(lineTaxes: [1 => new LineTax(rate: 10.0)]);
    adolibarrPayWithCard($stack, '21.60', 'promotional', 4660);

    expect(($stack->run)()->succeeded)->toBe(1)
        // Half of 34.80 at 20 % and of 8.40 at 10 %.
        ->and(adolibarrUseLines($stack->sent['lines']))->toBe([[32, -14.5, 20.0, ''], [32, -3.81818, 10.0, '']])
        ->and(adolibarrSums($stack->sent['lines'])['total'])->toBe(46.6);
})->skip(fn () => adolibarrNoTreatments(), 'aFina 0.1.85 carries the treatment');

/** Four lines of 12.00, each at its own rate, and no shipping: an amount of 0.02 splits into quarters of a cent. */
function adolibarrFourRates(object $stack, string $total): OrderSnapshot
{
    $stack->details->details = new OrderDetails(lineTaxes: [new LineTax(20.0), new LineTax(10.0), new LineTax(5.0), new LineTax(0.0)]);
    $lines = array_map(static fn (int $i) => new OrderLine("60{$i}:0", 600 + $i, 0, 'DEMO-SKU-1', 'DEMO-SKU-1', 'Demo mug', '1',
        adolibarrMoney('12.00'), adolibarrMoney('12.00'), true, true), range(0, 3));

    return adolibarrOrder(['required' => false], $lines, $total);
}

it('never turns a share of a small promotional discount into a charge', function () {
    $stack = adolibarrVoucherStack();
    $stack->shop->orders['1001'] = adolibarrFourRates($stack, '48.00');
    adolibarrPayWithCard($stack, '0.02', 'promotional', 4798);

    expect(($stack->run)()->succeeded)->toBe(1)
        // One cent off at 10 % and one at 5 %.
        ->and(adolibarrUseLines($stack->sent['lines']))->toBe([[32, -0.00909, 10.0, ''], [32, -0.00952, 5.0, '']]);
})->skip(fn () => adolibarrNoTreatments(), 'aFina 0.1.85 carries the treatment');

it('never gives a share of a small price adjustment the other sign', function (string $total, array $prices) {
    $stack = adolibarrOrderStack(new AdolibarrFakeDolibarr(), ['sales_order' => ['total_tolerance' => '0']]);
    $stack->mappings->put(new MappingChange(ProductIdentity::DOMAIN, 'ADJUSTMENT', 9, ADOLIBARR_OCONN, 'live'));
    $lines = $stack->builder->build(adolibarrFourRates($stack, $total), 4, 'card')->lines;
    $adjustments = array_filter($lines, static fn (array $l) => str_starts_with($l['ref_ext'], 'evo:line:adjustment:'));

    expect(array_column($adjustments, 'subprice', 'ref_ext'))->toBe($prices);
})->with([
    'below the lines' => ['47.98', ['evo:line:adjustment:2' => -0.00909, 'evo:line:adjustment:3' => -0.00952]],
    'above the lines' => ['48.02', ['evo:line:adjustment:2' => 0.00909, 'evo:line:adjustment:3' => 0.00952]],
]);

it('names the card payment when it paid more than the lines it can pay, so a decision about it redelivers', function (string $treatment) {
    $stack = adolibarrVoucherStack(['sales_order' => ['voucher_skus' => ['GIFT-*']]]);
    $stack->mappings->put(new MappingChange('voucher_product', '*', 12, ADOLIBARR_OCONN, 'live'));
    $stack->shop->orders['1001'] = adolibarrOrder([], [...adolibarrOrder()->lines, adolibarrGiftLine()], '68.20');
    // 50.00 of the 68.20, but only 43.20 is not a gift card sold here.
    $payment = adolibarrPayWithCard($stack, '50.00', $treatment, 1820);

    expect(($stack->run)()->dead)->toBe(1)
        ->and(($stack->error)())->toContain('VOUCHER_USE_UNPLACED')->toContain("[voucher_treatment:{$payment}]")
        ->and($stack->dolibarr->creates)->toBe(0);

    $stack->mappings->put(new MappingChange('voucher_treatment', $payment, 'multi_purpose', ADOLIBARR_OCONN, 'live'));

    expect(($stack->run)()->succeeded)->toBe(1)
        ->and(adolibarrUseLines($stack->sent['lines']))->toBe([]);
})->with(['promotional', 'single_purpose'])->skip(fn () => adolibarrNoTreatments(), 'aFina 0.1.85 carries the treatment');

it('also names the discount that leaves a single-purpose card too little to pay', function () {
    $stack = adolibarrVoucherStack(['sales_order' => ['voucher_skus' => ['GIFT-*']]]);
    $stack->mappings->put(new MappingChange('voucher_product', '*', 12, ADOLIBARR_OCONN, 'live'));
    $order = adolibarrOrder([], [...adolibarrOrder()->lines, adolibarrGiftLine()], '68.20');
    $stack->shop->orders['1001'] = adolibarrOrder([], $order->lines, '68.20', 1, 2);
    $discount = ($stack->card)('13.20', 'promotional');
    ($stack->run)();
    $stack->shop->orders['1001'] = $order;
    $payment = adolibarrPayWithCard($stack, '36.00', 'single_purpose', 1900);

    expect(($stack->run)()->dead)->toBe(1)
        ->and(($stack->error)())->toContain("[voucher_treatment:{$discount}]")->toContain("[voucher_treatment:{$payment}]");

    $stack->mappings->put(new MappingChange('voucher_treatment', $discount, 'multi_purpose', ADOLIBARR_OCONN, 'live'));

    expect(($stack->run)()->succeeded)->toBe(1)
        ->and(adolibarrUseLines($stack->sent['lines']))->toBe([[31, -30.0, 20.0, ''], [31, 36.0, 0.0, 'SPV']]);
})->skip(fn () => adolibarrNoTreatments(), 'aFina 0.1.85 carries the treatment');

it('takes a discount off before a single-purpose card pays, and refuses cards that paid more than their lines', function (string $single, ?array $added) {
    $stack = adolibarrVoucherStack();
    $order = $stack->shop->orders['1001'];
    $stack->shop->orders['1001'] = adolibarrOrder([], [], null, 1, 2);
    ($stack->card)('13.20', 'promotional');
    ($stack->run)();
    $stack->shop->orders['1001'] = $order;
    ($stack->card)($single, 'single_purpose');
    ($stack->run)();

    expect($added === null ? ($stack->error)() : adolibarrUseLines($stack->sent['lines']))->{$added === null ? 'toContain' : 'toBe'}($added ?? 'VOUCHER_USE_UNPLACED');
})->with([
    'all of the rest' => ['30.00', [[32, -11.0, 20.0, ''], [31, -25.0, 20.0, ''], [31, 30.0, 0.0, 'SPV']]],
    'more than the rest' => ['36.00', null],
])->skip(fn () => adolibarrNoTreatments(), 'aFina 0.1.85 carries the treatment');

it('waits when the order was paid more than once over, so the card may have its money back, and takes the word of a person', function (string $decision, array $added) {
    $stack = adolibarrVoucherStack();
    $payment = adolibarrPayWithCard($stack, '24.00', 'promotional', 4320);

    expect(($stack->run)()->dead)->toBe(1)
        ->and(($stack->error)())->toContain('VOUCHER_USE_UNPLACED')->toContain("[voucher_treatment:{$payment}]");

    $stack->mappings->put(new MappingChange('voucher_treatment', $payment, $decision, ADOLIBARR_OCONN, 'live'));

    expect(($stack->run)()->succeeded)->toBe(1)
        ->and(adolibarrUseLines($stack->sent['lines']))->toBe($added);
})->with([['returned', []], ['promotional', [[32, -20.0, 20.0, '']]]])->skip(fn () => adolibarrNoTreatments(), 'aFina 0.1.85 carries the treatment');

it('ignores a card payment that aFina knows was refunded', function () {
    $stack = adolibarrVoucherStack();
    $payment = adolibarrPayWithCard($stack, '24.00', 'promotional', 4320);
    DB::table('afina_payments')->where('uuid', $payment)->update(['refunded_minor' => 2400]);

    expect(($stack->run)()->succeeded)->toBe(1)
        ->and($stack->sent)->toEqual(adolibarrExpectedCreate());
})->skip(fn () => adolibarrNoTreatments(), 'aFina 0.1.85 carries the treatment');

it('ignores a card that paid a record of another type with the same id', function () {
    $stack = adolibarrVoucherStack();
    $order = $stack->shop->orders['1001'];
    $stack->shop->orders['1001'] = adolibarrOrder([], [], null, 1, 2);
    ($stack->card)('24.00', 'promotional', orderType: 'subscription');
    ($stack->run)();
    $stack->shop->orders['1001'] = $order;
    ($stack->bank)(4320);

    expect(($stack->run)()->succeeded)->toBe(1)
        ->and($stack->sent)->toEqual(adolibarrExpectedCreate());
})->skip(fn () => adolibarrNoTreatments(), 'aFina 0.1.85 carries the treatment');

it('finds a card payment behind more failed attempts than one page of payments holds', function () {
    $stack = adolibarrVoucherStack();
    $order = $stack->shop->orders['1001'];
    $stack->shop->orders['1001'] = adolibarrOrder([], [], null, 1, 2);
    ($stack->card)('24.00', 'promotional');
    ($stack->run)();
    $failed = array_map(static fn (int $i) => ['uuid' => IntegrationEvent::newId(), 'connection_id' => 'demo', 'provider' => 'mock', 'account_key' => 'acct_demo',
        'environment' => 'live', 'collection_owner' => 'external', 'commerce_source' => 'scommerce', 'order_local_type' => 'order', 'order_local_id' => '1001', 'context' => '{}',
        'amount_minor' => 1920, 'currency' => 'EUR', 'ledger_kind' => 'final', 'method_code' => 'card', 'status' => 'failed', 'create_operation_key' => "failed-{$i}",
        'created_at' => Carbon::now(), 'updated_at' => Carbon::now()], range(1, PaymentQueries::MAX_LIMIT));

    foreach (array_chunk($failed, 40) as $rows) {
        DB::table('afina_payments')->insert($rows);
    }

    $stack->shop->orders['1001'] = $order;
    ($stack->bank)(1920);

    expect(($stack->run)()->succeeded)->toBe(1)
        ->and(adolibarrUseLines($stack->sent['lines']))->toBe([[32, -20.0, 20.0, '']]);
})->skip(fn () => adolibarrNoTreatments(), 'aFina 0.1.85 carries the treatment');

it('leaves an order without VAT as it is when a single-purpose card paid it', function () {
    $stack = adolibarrVoucherStack(['tax' => ['mode' => 'none']]);
    adolibarrPayWithCard($stack, '24.00', 'single_purpose', 1920);

    expect(($stack->run)()->succeeded)->toBe(1)
        ->and(adolibarrUseLines($stack->sent['lines']))->toBe([]);
})->skip(fn () => adolibarrNoTreatments(), 'aFina 0.1.85 carries the treatment');

it('checks that a single-purpose card fits the goods of an order without VAT, not the gift cards sold in it', function (string $amount, int $rest, bool $fits) {
    $stack = adolibarrVoucherStack(['sales_order' => ['voucher_skus' => ['GIFT-*']]]);
    $stack->mappings->put(new MappingChange('voucher_product', '*', 12, ADOLIBARR_OCONN, 'live'));
    $goods = new OrderLine('501:0', 501, 0, 'DEMO-SKU-1', 'DEMO-SKU-1', 'Demo mug', '1', adolibarrMoney('10.00'), adolibarrMoney('10.00'), true, true);
    $order = adolibarrOrder(['cost' => '0'], [$goods, adolibarrGiftLine('GIFT-100', '100.00')], '110.00');
    $stack->details->details = new OrderDetails(lineTaxes: [0 => new LineTax(rate: 0.0)]);
    $stack->shop->orders['1001'] = adolibarrOrder(['cost' => '0'], [$goods, adolibarrGiftLine('GIFT-100', '100.00')], '110.00', 1, 2);
    $payment = ($stack->card)($amount, 'single_purpose');
    ($stack->run)();
    $stack->shop->orders['1001'] = $order;
    ($stack->bank)($rest);
    $result = ($stack->run)();

    if (!$fits) {
        expect($result->dead)->toBe(1)
            ->and(($stack->error)())->toContain('VOUCHER_USE_UNPLACED')->toContain("paid {$amount} of order 1001, more than the lines they can pay (10.00)")
            ->toContain("[voucher_treatment:{$payment}]")
            ->and($stack->dolibarr->creates)->toBe(0);

        $stack->mappings->put(new MappingChange('voucher_treatment', $payment, 'multi_purpose', ADOLIBARR_OCONN, 'live'));
        $result = ($stack->run)();
    }

    expect($result->succeeded)->toBe(1)
        ->and($stack->dolibarr->creates)->toBe(1)
        ->and(adolibarrUseLines($stack->sent['lines']))->toBe([]);
})->with([
    'all of the goods' => ['10.00', 10000, true],
    'more than the goods' => ['50.00', 6000, false],
])->skip(fn () => adolibarrNoTreatments(), 'aFina 0.1.85 carries the treatment');
