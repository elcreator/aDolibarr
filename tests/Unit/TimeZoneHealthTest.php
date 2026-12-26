<?php

require_once __DIR__ . '/../mcp.php';

use Carbon\Carbon;
use Elcreator\aDolibarr\Reconciliation\OrderAccess;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Connections\ConnectionManager;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Connections\ConnectorConnectionSource;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Mappings\MappingChange;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Operations\DatabaseOperationRunner;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Illuminate\Support\Facades\DB;

// A connection without the time zone of Dolibarr, checked by aFina itself. Uses the fakes of OrderExportTest.php.

beforeEach(function () {
    $this->app = adolibarrMcpBoot();
    $this->app->singleton(ConnectorRegistry::class);
    $this->connection = adolibarrMcpConnection();
    $this->dolibarr = new AdolibarrMcpDolibarr();
    adolibarrMcpWire($this->app, $this->dolibarr->http);
    $sources = new ConnectionSources();
    $sources->add(new ConnectorConnectionSource($this->app->make(ConnectorRegistry::class)));
    $this->manager = new ConnectionManager($this->app->make(ConnectionRepository::class), $sources);
});

afterEach(function () {
    Carbon::setTestNow();
    $_SESSION = [];
    AdolibarrTestCore::$loginUserId = 0;
    AdolibarrTestCore::$permissions = [];
});

it('is degraded until the time zone is saved, and says why and what to do', function () {
    $checked = $this->manager->test($this->connection->id());
    expect($checked->connection->status())->toBe('degraded')
        ->and($checked->check->message)->toContain('is not set')->toContain('Enter the time zone');

    $config = ['base_url' => 'https://erp.example.test', 'time_zone' => 'America/Chicago'];
    $saved = $this->manager->update($this->connection->id(), $checked->connection->configRevision(), $config);
    expect($saved->connection->status())->toBe('active')->and($saved->check->message)->toBe('');
});

it('names the missing time zone beside other problems, however many there are', function (array $routes) {
    foreach ($routes as $route) {
        $this->dolibarr->override[$route] = fn () => AdolibarrMcpDolibarr::json(['error' => ['code' => 403, 'message' => 'Forbidden']], 403);
    }

    $checked = $this->manager->test($this->connection->id());

    expect($checked->connection->status())->toBe('error')
        ->and($checked->check->message)->toContain('Enter the time zone')->toContain('PERMISSION_DENIED');
})->with([
    'one' => [['GET orders']],
    'all' => [['GET thirdparties', 'GET products', 'GET warehouses', 'GET orders', 'GET shipments']],
]);

it('exports an order over a degraded connection as over an active one', function () {
    $id = $this->manager->test($this->connection->id())->connection->id();
    $this->app->forgetInstance(SubscriptionRegistry::class);
    $dolibarr = new AdolibarrFakeDolibarr();
    $registry = adolibarrMcpWire($this->app, $dolibarr->http);
    $shop = new AdolibarrFakeShop();
    $shop->orders['1001'] = adolibarrOrder();
    $this->app->instance(OrderProviderInterface::class, $shop);
    $this->app->instance(OperationRunner::class, new DatabaseOperationRunner(60));

    foreach ([['payment_method', 'card', 6], ['shipping_method', 'courier', 2], ['tax_rate', 'SK', 20], ['warehouse', 'default', 1]] as [$domain, $key, $value]) {
        $this->app->make(MappingRepository::class)->put(new MappingChange($domain, $key, $value, $id, 'live'));
    }

    (new OutboxPublisher($registry, 'eu'))->publish(adolibarrCapture());
    $worker = adolibarrDeliveryWorker($registry, Minimiser::fromConfig((array) $this->app['config']->get('cms.settings.aFina.minimisation')));

    expect($worker->run()->succeeded)->toBe(1, (string) DB::table('afina_deliveries')->value('last_error'))
        ->and($dolibarr->creates)->toBe(1)
        ->and($this->app->make(ConnectionRepository::class)->get($id)->status())->toBe('degraded')
        // The way to the invoices and payments of the order.
        ->and(OrderAccess::of($id, $this->app, [])->scope->connectionId)->toBe($id);
});
