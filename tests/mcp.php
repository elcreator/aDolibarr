<?php

// The eMCP and Laravel MCP stand-ins of the aFina kernel's suite, so the real tool classes run.
require_once ADOLIBARR_AFINA_PATH . '/tests/Support/McpStubs.php';

use Carbon\Carbon;
use Elcreator\aDolibarr\aDolibarrServiceProvider;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Delivery\DeliveryOperations;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Events\PaymentCaptured;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Container\Container;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Mcp\ResponseFactory;

/**
 * MCP test wiring, required by the MCP test files. The marker is planted wherever an API key or
 * customer data could hide: credentials, connection config, Dolibarr answers, delivery errors,
 * receipts and event payloads. No tool answer may contain it.
 */

const ADOLIBARR_MCP_MARKER = 'zzmarker7secret';
const ADOLIBARR_MCP_MANAGER = 5;

function adolibarrMcpBoot(): Container
{
    $app = adolibarrBoot();
    Carbon::setTestNow('2026-12-06 10:00:00');

    $app->instance(Crypt::class, new Crypt(Crypt::generateKey()));
    foreach ([ConnectionRepository::class, SubscriptionRegistry::class, MappingRepository::class, DeliveryOperations::class, ExternalReferenceRepository::class] as $class) {
        $app->singleton($class);
    }

    $loader = new ArrayLoader();
    $loader->addMessages('en', 'global', require adolibarrPath('lang/en/global.php'), 'aDolibarr');
    $app->instance('translator', new Translator($loader, 'en'));

    adolibarrMcpAs(ADOLIBARR_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);

    return $app;
}

/** The manager eMCP runs the call as, with that manager's permissions and role (1 is Administrator). */
function adolibarrMcpAs(int $userId, array $permissions = [], int $role = 2): void
{
    AdolibarrTestCore::$loginUserId = $userId;
    AdolibarrTestCore::$permissions = $permissions;
    $_SESSION['mgrRole'] = $role;
}

/**
 * Runs a tool class as eMCP would: handle() with the arguments.
 *
 * @return array{ok: bool, data: array<string, mixed>, json: string}
 */
function adolibarrMcpCall(string $class, array $args = []): array
{
    $response = (new $class())->handle(new McpRequest($args));

    if ($response instanceof ResponseFactory) {
        return ['ok' => true, 'data' => $response->getStructuredContent(), 'json' => $response->responses()[0]->text];
    }

    expect($response->isError())->toBeTrue();

    return ['ok' => false, 'data' => json_decode($response->text, true), 'json' => $response->text];
}

/** An active Dolibarr connection whose credentials and config carry the marker. */
function adolibarrMcpConnection(string $account = 'shop', string $provider = 'dolibarr'): Connection
{
    $repository = Container::getInstance()->make(ConnectionRepository::class);
    $connection = $repository->upsert(new ConnectionChange($provider, 'erp', 'live', $account, 'active',
        ['base_url' => 'https://erp.example.test', 'note' => ADOLIBARR_MCP_MARKER]));

    return $repository->replaceCredentials($connection->id(), 0, ['api_key' => ADOLIBARR_MCP_MARKER]);
}

/** Registers the provider and resolves the registry, so every active connection's consumer is subscribed. */
function adolibarrMcpWire(Container $app, Factory $http): SubscriptionRegistry
{
    $app->instance(Factory::class, $http);
    (new aDolibarrServiceProvider($app))->register();

    return $app->make(SubscriptionRegistry::class);
}

/** A capture of an order whose payload context carries the marker as personal data; returns the event id. */
function adolibarrMcpPublish(string $orderId, string $method = 'card'): string
{
    $payment = (object) [
        'uuid' => '0192a4f0-7c1e-7d3a-9b1e-' . substr(hash('sha256', 'p' . $orderId . $method), 0, 12),
        'order_local_id' => $orderId, 'commerce_source' => 'scommerce', 'connection_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e99',
        'provider' => 'mock', 'account_key' => 'acct_demo', 'ledger_kind' => 'final',
    ];
    $transaction = (object) [
        'fact_id' => '0192a4f0-7c1e-7d3a-9b1e-' . substr(hash('sha256', 'f' . $orderId . $method), 0, 12),
        'uuid' => '0192a4f0-7c1e-7d3a-9b1e-' . substr(hash('sha256', 't' . $orderId . $method), 0, 12),
        'provider_fact_id' => 'pi_' . $orderId, 'amount_minor' => 4320, 'currency' => 'EUR', 'method_code' => $method,
    ];
    $context = new ExecutionContext('live', $payment->connection_id, 'acct_demo', '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02', 'evo-web-user:' . ADOLIBARR_MCP_MARKER);
    $event = PaymentCaptured::event($payment, $transaction, $context, IntegrationEvent::newId(), '2026-12-06T09:00:00.000Z', '2026-12-06T09:00:00.100Z');
    // The Finance payment the event was published for: tools find an order's events through it.
    DB::table('afina_payments')->insert([
        'uuid' => $payment->uuid, 'connection_id' => $payment->connection_id, 'provider' => 'mock', 'account_key' => 'acct_demo', 'environment' => 'live',
        'commerce_source' => 'scommerce', 'order_local_type' => 'order', 'order_local_id' => $orderId, 'context' => json_encode($context->toArray()),
        'amount_minor' => 4320, 'currency' => 'EUR', 'ledger_kind' => 'final', 'method_code' => $method, 'status' => 'captured', 'captured_minor' => 4320,
        'remote_payment_id' => 'pi_' . $orderId, 'create_operation_key' => 'checkout:' . $payment->uuid, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
    ]);

    return (new OutboxPublisher(Container::getInstance()->make(SubscriptionRegistry::class), 'eu'))->publish($event)->record->event->event_id;
}

/** The delivery of an event to a consumer, moved to a state; returns its id. */
function adolibarrMcpDelivery(string $eventId, string $consumer, array $values = []): string
{
    DB::table('afina_deliveries')->where('event_id', $eventId)->where('consumer_id', $consumer)->update($values + ['updated_at' => Carbon::now()]);

    return (string) DB::table('afina_deliveries')->where('event_id', $eventId)->where('consumer_id', $consumer)->value('id');
}

/** aFina's OrderUpdated of a shop order with these source statuses; returns the event id. */
function adolibarrMcpOrderUpdated(string $orderId, int $status, int $paymentStatus): string
{
    $registry = Container::getInstance()->make(SubscriptionRegistry::class);

    return (new OutboxPublisher($registry, 'eu'))->publish(IntegrationEvent::fromArray([
        'event_id' => IntegrationEvent::newId(), 'event_type' => 'OrderUpdated', 'schema_version' => 1, 'source' => 'scommerce',
        'source_entity_type' => 'order', 'source_entity_id' => $orderId, 'occurred_at' => '2026-12-06T09:30:00.000Z', 'recorded_at' => '2026-12-06T09:30:00.000Z',
        'correlation_id' => IntegrationEvent::newId(),
        'payload' => ['source' => 'scommerce', 'local_id' => $orderId, 'environment' => 'live', 'status' => $status, 'payment_status' => $paymentStatus,
            'contact' => ['email' => 'ann.' . ADOLIBARR_MCP_MARKER . '@example.test']],
    ]))->record->event->event_id;
}

/** Dolibarr for the tools: recorded fixtures with the marker planted in every field a tool must not pass on. */
final class AdolibarrMcpDolibarr
{
    /** @var array<string, Closure(Request): mixed> route ("GET path") => answer, replacing the default */
    public array $override = [];
    public Factory $http;

    public function __construct()
    {
        $this->http = adolibarrHttp(['*' => fn (Request $r) => $this->answer($r)]);
    }

    private function answer(Request $r): mixed
    {
        $path = substr((string) parse_url($r->url(), PHP_URL_PATH), strlen('/api/index.php/'));
        $route = $r->method() . ' ' . $path;
        $m = ADOLIBARR_MCP_MARKER;

        if (isset($this->override[$route])) {
            return ($this->override[$route])($r);
        }

        return match ($route) {
            'GET status' => adolibarrReplay('status'),
            'GET thirdparties' => self::json([
                ['id' => '1', 'ref' => '1', 'name' => 'Demo Customer s.r.o.', 'code_client' => 'CU2612-00001', 'email' => "jane.{$m}@example.test", 'phone' => $m, 'ref_ext' => null, 'typent_code' => null],
                ['id' => '4', 'ref' => '4', 'name' => "Ann {$m}", 'code_client' => null, 'email' => "ann.{$m}@example.test", 'ref_ext' => 'evo:default:user:4f2a', 'typent_code' => null],
                ['id' => '5', 'ref' => '5', 'name' => "Bob {$m}", 'code_client' => 'CU2612-00005', 'email' => '', 'ref_ext' => null, 'typent_code' => 'TE_PRIVATE'],
                // Adopted by the customer sync by e-mail: nothing in Dolibarr says it is a shop customer.
                ['id' => '6', 'ref' => '6', 'name' => "Carl {$m}", 'code_client' => 'CU2612-00006', 'email' => "carl.{$m}@example.test", 'ref_ext' => null, 'typent_code' => null],
            ]),
            'GET products' => self::json(array_map(static fn (int $i) => ['id' => (string) $i, 'ref' => "DEMO-SKU-{$i}", 'label' => "Demo product {$i}",
                'description' => $m, 'note_private' => $m, 'price' => '10.00'], range(1, 12))),
            'GET products/1/stock' => adolibarrReplay('product-stock'),
            'GET products/12', 'GET products/17' => self::json(['id' => substr($path, 9), 'ref' => 'DEMO-SKU-' . substr($path, 9), 'label' => 'Demo product', 'note_private' => $m]),
            'GET products/ref/VASE-STONE' => self::json(['id' => '8', 'ref' => 'VASE-STONE', 'label' => 'Stone vase', 'note_private' => $m]),
            'GET warehouses/1' => self::json(['id' => '1', 'ref' => 'WH-MAIN', 'label' => 'Main']),
            'GET bankaccounts' => self::json([['id' => '1', 'ref' => 'BANK1', 'label' => 'Main account', 'iban' => "SK31{$m}", 'number' => $m, 'bic' => 'TATRSKBX', 'owner_name' => $m]]),
            'GET warehouses' => adolibarrReplay('warehouses-list'),
            'GET setup/dictionary/payment_types' => adolibarrReplay('setup-payment-types'),
            'GET setup/dictionary/shipping_methods' => adolibarrReplay('setup-shipping-methods'),
            'GET orders' => adolibarrReplay('orders-list'),
            'GET shipments' => adolibarrReplay('shipments-list'),
            'GET orders/2' => self::json(['note_public' => "Ann {$m}\nDemo street 1", 'note_private' => $m, 'thirdparty' => ['name' => $m, 'email' => $m]]
                + adolibarrFixture('order-export-readback')['body']),
            default => Factory::response(json_encode(['error' => ['code' => 404, 'message' => "Not found {$m}"]]), 404),
        };
    }

    public static function json(mixed $body, int $status = 200): mixed
    {
        return Factory::response(json_encode($body), $status, ['Content-Type' => 'application/json']);
    }
}
