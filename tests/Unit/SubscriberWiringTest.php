<?php

use Elcreator\aDolibarr\aDolibarrServiceProvider;
use Elcreator\aDolibarr\Orders\ADolibarrSubscriber;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Delivery\DeliveryOperations;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Security\Crypt;
use Illuminate\Container\Container;

const ADOLIBARR_RECIPIENTS = 'cms.settings.aFina.minimisation.recipients';

beforeEach(function () {
    $this->app = adolibarrBoot();
    $this->app->singleton(Crypt::class, static fn () => new Crypt(Crypt::generateKey()));
    $this->app->singleton(ConnectionRepository::class);
    $this->app->singleton(MappingRepository::class);
    $this->app->singleton(DeliveryOperations::class);
    $this->app->singleton(SubscriptionRegistry::class);
    $this->connections = $this->app->make(ConnectionRepository::class);
});

function adolibarrConnect(ConnectionRepository $repo, string $account, string $status = 'active', string $environment = 'live', string $provider = 'dolibarr'): string
{
    return $repo->upsert(new ConnectionChange($provider, 'erp', $environment, $account, $status, ['base_url' => 'https://erp.example.test']))->id();
}

/** Registers the provider, then resolves the kernel registry as the first consumer would. */
function adolibarrRegistry(Container $app): SubscriptionRegistry
{
    (new aDolibarrServiceProvider($app))->register();

    return $app->make(SubscriptionRegistry::class);
}

it('subscribes every active Dolibarr connection with its minimisation policy', function () {
    $live = adolibarrConnect($this->connections, 'acme');
    $test = adolibarrConnect($this->connections, 'acme', 'active', 'test');

    $registry = adolibarrRegistry($this->app);
    $ids = ["adolibarr/{$live}/live/orders.v1", "adolibarr/{$test}/test/orders.v1"];
    sort($ids, SORT_STRING);

    expect($registry->handledConsumers())->toBe($ids)
        ->and($registry->subscriber($ids[0]))->toBeInstanceOf(ADolibarrSubscriber::class)
        ->and($registry->environment("adolibarr/{$test}/test/orders.v1"))->toBe('test');

    $recipients = $this->app['config']->get(ADOLIBARR_RECIPIENTS);

    expect($recipients)->toHaveKeys($ids)
        ->and($recipients[$ids[0]])->toBe(ADolibarrSubscriber::MINIMISATION);
});

it('installs the policy before the delivery worker would read it', function () {
    adolibarrConnect($this->connections, 'acme');
    $registry = adolibarrRegistry($this->app);
    $id = $registry->handledConsumers()[0];

    // What DeliveryWorker builds its Minimiser from, right after the registry resolved.
    $minimiser = Elcreator\aFina\Minimisation\Minimiser::fromConfig((array) $this->app['config']->get('cms.settings.aFina.minimisation', []));
    $view = adolibarrView(adolibarrCapture(), $id);

    expect($minimiser->project(Elcreator\aFina\Events\EventRecord::forEvent(adolibarrCapture(), 1, 'eu', 1), $id)->event->payload)->toHaveKey('ledger_kind')
        ->and($view->payload)->toHaveKey('allocations');
});

it('registers nothing without an active Dolibarr connection', function () {
    adolibarrConnect($this->connections, 'paused', 'paused');
    adolibarrConnect($this->connections, 'disabled', 'disabled');
    adolibarrConnect($this->connections, 'other', 'active', 'live', 'otherprovider');

    $registry = adolibarrRegistry($this->app);

    expect($registry->handledConsumers())->toBe([])
        ->and($this->app['config']->get(ADOLIBARR_RECIPIENTS))->toBeNull();
});

it('does not touch the database when the provider registers', function () {
    adolibarrConnect($this->connections, 'acme');
    $queries = 0;
    $this->app['db']->connection()->listen(function () use (&$queries) {
        $queries++;
    });

    (new aDolibarrServiceProvider($this->app))->register();

    expect($queries)->toBe(0);
});

it('registers nothing and does not fail on a fresh install without kernel tables', function () {
    $this->app['db.schema']->drop('afina_connections');

    $registry = adolibarrRegistry($this->app);

    expect($registry->handledConsumers())->toBe([])
        ->and($this->app['config']->get(ADOLIBARR_RECIPIENTS))->toBeNull();
});

it('keeps an operator-configured policy for the same consumer', function () {
    $id = adolibarrConnect($this->connections, 'acme');
    $custom = ['mode' => 'allowlist', 'allow' => ['/ledger_kind'], 'mask' => []];
    $this->app['config']->set(ADOLIBARR_RECIPIENTS, ["adolibarr/{$id}/live/orders.v1" => $custom]);

    adolibarrRegistry($this->app);

    expect($this->app['config']->get(ADOLIBARR_RECIPIENTS)["adolibarr/{$id}/live/orders.v1"])->toBe($custom);
});

it('skips the integration when it is switched off', function () {
    adolibarrConnect($this->connections, 'acme');
    $this->app['config']->set('cms.settings.aDolibarr.enabled', false);
    expect(adolibarrRegistry($this->app)->handledConsumers())->toBe([]);
});

/** The subscriber the provider registered for the single connection, and its capture view. */
function adolibarrWiredDelivery(Container $app, string $kind = 'final'): array
{
    $subscriber = adolibarrRegistry($app)->subscriber(adolibarrRegistryId($app));

    return [$subscriber, adolibarrView(adolibarrCapture($kind), $subscriber->id())];
}

function adolibarrRegistryId(Container $app): string
{
    return $app->make(SubscriptionRegistry::class)->handledConsumers()[0];
}

it('fails the delivery permanently with ORDER_SOURCE_MISSING when no order source is bound', function () {
    adolibarrConnect($this->connections, 'acme');
    $http = adolibarrHttp([]);
    $this->app->instance(Illuminate\Http\Client\Factory::class, $http);
    [$subscriber, $view] = adolibarrWiredDelivery($this->app);

    $e = adolibarrCaught(fn () => $subscriber->handle($view));

    expect($e)->toBeInstanceOf(Elcreator\aFina\Delivery\PermanentIntegrationException::class)
        ->and($e->getMessage())->toStartWith('ORDER_SOURCE_MISSING:')
        ->and($e->getMessage())->toContain('nstall or enable an order source such as sCommerce, then redeliver')
        ->and($e)->not->toBeInstanceOf(Illuminate\Contracts\Container\BindingResolutionException::class)
        ->and((require adolibarrPath('lang/en/global.php'))['error_order_source_missing'])->toContain('redeliver');
    $http->assertNothingSent();
});

it('still registers the consumer without an order source, so the operator sees the failure', function () {
    adolibarrConnect($this->connections, 'acme');

    expect(adolibarrRegistry($this->app)->handledConsumers())->toHaveCount(1);
});

it('goes past the order source check when a provider is bound', function () {
    adolibarrConnect($this->connections, 'acme');
    $shop = new class implements Elcreator\aFina\Commerce\OrderProviderInterface {
        public int $loads = 0;

        public function get(string $localId): Elcreator\aFina\Commerce\OrderSnapshot
        {
            $this->loads++;

            throw new Elcreator\aFina\Commerce\NotFoundException("No order {$localId}.");
        }
    };
    $this->app->instance(Elcreator\aFina\Commerce\OrderProviderInterface::class, $shop);
    $this->app->instance(Illuminate\Http\Client\Factory::class, adolibarrHttp(['*' => Illuminate\Http\Client\Factory::response('{}', 200)]));
    [$subscriber, $view] = adolibarrWiredDelivery($this->app);

    $e = adolibarrCaught(fn () => $subscriber->handle($view));

    expect($e->getMessage())->not->toContain('ORDER_SOURCE_MISSING');
});

it('builds the order with the bound order details reader', function () {
    adolibarrConnect($this->connections, 'acme');
    $shop = new AdolibarrFakeShop();
    $shop->orders['1001'] = adolibarrOrder();
    $reader = new class implements Elcreator\aDolibarr\Orders\OrderDetailsReader {
        public function read(Elcreator\aFina\Commerce\OrderSnapshot $order): Elcreator\aDolibarr\Orders\OrderDetails
        {
            throw new RuntimeException("details read for order {$order->localId}");
        }
    };
    $this->app->instance(Elcreator\aFina\Commerce\OrderProviderInterface::class, $shop);
    $this->app->instance(Elcreator\aDolibarr\Orders\OrderDetailsReader::class, $reader);
    $this->app->instance(Elcreator\aFina\Operations\OperationRunner::class, new Elcreator\aFina\Operations\DatabaseOperationRunner(60));
    $this->app->instance(Illuminate\Http\Client\Factory::class, adolibarrHttp(['*' => function (Illuminate\Http\Client\Request $r) {
        return match (true) {
            str_contains($r->url(), 'MAIN_MONNAIE') => adolibarrReplay('setup-conf-main-currency'),
            $r->method() === 'POST' && str_ends_with($r->url(), '/thirdparties') => adolibarrReplay('thirdparty-create'),
            default => adolibarrReplay('thirdparties-list-empty'),
        };
    }]));
    [$subscriber, $view] = adolibarrWiredDelivery($this->app);

    expect(adolibarrCaught(fn () => $subscriber->handle($view))->getMessage())->toBe('details read for order 1001');
});

it('checks the status with a short single attempt before a timeout pauses the wired consumer', function (bool $statusAnswers, string $class) {
    adolibarrConnect($this->connections, 'acme');
    $this->app['config']->set('cms.settings.aDolibarr.health.liveness_timeout', 3);
    $this->app['config']->set('cms.settings.aDolibarr.client.read_retries', 0);
    $shop = new AdolibarrFakeShop();
    $shop->orders['1001'] = adolibarrOrder();
    $this->app->instance(Elcreator\aFina\Commerce\OrderProviderInterface::class, $shop);
    $this->app->instance(Elcreator\aFina\Operations\OperationRunner::class, new Elcreator\aFina\Operations\DatabaseOperationRunner(60));
    $status = 0;
    $this->app->instance(Illuminate\Http\Client\Factory::class, adolibarrHttp(['*' => function (Illuminate\Http\Client\Request $r) use ($statusAnswers, &$status) {
        if (str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/status')) {
            $status++;

            if ($statusAnswers) {
                return adolibarrReplay('status');
            }
        }

        throw new Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out');
    }]));
    [$subscriber, $view] = adolibarrWiredDelivery($this->app);

    $e = adolibarrCaught(fn () => $subscriber->handle($view));
    $client = (fn () => $this->client)->call((fn () => $this->liveness)->call($subscriber))();
    $settings = (fn () => $this->settings)->call($client);

    expect($e::class)->toBe($class)
        ->and($status)->toBe(1)
        ->and($settings->timeout)->toBe(3)
        ->and($settings->connectTimeout)->toBe(3);
})->with([
    'Dolibarr answers' => [true, Elcreator\aFina\Delivery\RetryableIntegrationException::class],
    'Dolibarr is down' => [false, Elcreator\aFina\Delivery\ServiceUnavailableException::class],
]);

it('hands the kernel Parking to the wired consumer, so an export wakes a cancellation parked on it', function () {
    adolibarrConnect($this->connections, 'acme');
    $parking = new Elcreator\aFina\Delivery\Parking();
    $this->app->instance(Elcreator\aFina\Delivery\Parking::class, $parking);

    [$subscriber] = adolibarrWiredDelivery($this->app);

    expect($subscriber)->toBeInstanceOf(ADolibarrSubscriber::class)
        ->and((fn () => $this->parking)->call($subscriber))->toBe($parking);
});

/** The order source the wired consumer's exporter was built with. */
function adolibarrWiredOrderSource(Container $app): object
{
    $app->instance(Elcreator\aFina\Operations\OperationRunner::class, new Elcreator\aFina\Operations\DatabaseOperationRunner(60));
    $app->instance(Illuminate\Http\Client\Factory::class, adolibarrHttp([]));
    [$subscriber] = adolibarrWiredDelivery($app);
    $exporter = (fn () => $this->exporter())->call($subscriber);

    return (fn () => $this->orders)->call($exporter);
}

it('takes the bound order provider over the bare sCommerce adapter of an older aFina', function () {
    adolibarrConnect($this->connections, 'acme');
    $shop = new AdolibarrFakeShop();
    $adapter = 0;
    $this->app->instance(Elcreator\aFina\Commerce\OrderProviderInterface::class, $shop);
    $this->app->bind('Elcreator\aFina\SCommerce\SCommerceAdapter', function () use (&$adapter) {
        $adapter++;

        return new AdolibarrFakeShop();
    });

    expect(adolibarrWiredOrderSource($this->app))->toBe($shop)
        ->and($adapter)->toBe(0);
});

it('falls back to the bare sCommerce adapter when an older aFina binds no order provider', function () {
    adolibarrConnect($this->connections, 'acme');
    $shop = new AdolibarrFakeShop();
    $this->app->instance('Elcreator\aFina\SCommerce\SCommerceAdapter', $shop);

    expect(adolibarrWiredOrderSource($this->app))->toBe($shop);
});

it('does not build the kernel Minimiser while it subscribes, so every policy is in before the worker reads them', function () {
    $ids = [adolibarrConnect($this->connections, 'acme'), adolibarrConnect($this->connections, 'beta')];
    // As aFina binds them.
    $this->app->singleton(Elcreator\aFina\Minimisation\Minimiser::class, fn ($app) => Elcreator\aFina\Minimisation\Minimiser::fromConfig(
        (array) $app['config']->get('cms.settings.aFina.minimisation', [])));
    $this->app->singleton(Elcreator\aFina\Delivery\DeliveryQueries::class, fn ($app) => new Elcreator\aFina\Delivery\DeliveryQueries(
        $app->make(Elcreator\aFina\Minimisation\Minimiser::class)));

    adolibarrRegistry($this->app);
    $minimiser = $this->app->resolved(Elcreator\aFina\Minimisation\Minimiser::class);

    expect($minimiser)->toBeFalse();

    foreach ($ids as $id) {
        $view = $this->app->make(Elcreator\aFina\Minimisation\Minimiser::class)
            ->project(Elcreator\aFina\Events\EventRecord::forEvent(adolibarrCapture(), 1, 'eu', 1), "adolibarr/{$id}/live/orders.v1")->event;

        expect($view->payload)->toHaveKey('allocations');
    }
});

it('registers nothing in the kernel when switched off, and everything when on', function () {
    adolibarrConnect($this->connections, 'acme');
    $this->app['config']->set('cms.settings.aDolibarr.enabled', false);
    $this->app->singleton(Elcreator\aFina\Connectors\ConnectorRegistry::class);

    expect(adolibarrRegistry($this->app)->handledConsumers())->toBe([])
        ->and($this->app->make(Elcreator\aFina\Connectors\ConnectorRegistry::class)->has('dolibarr'))->toBeFalse()
        ->and($this->app->bound(Elcreator\aDolibarr\Connection\DolibarrConnector::class))->toBeFalse();

    $this->app['config']->set('cms.settings.aDolibarr.enabled', true);
    $this->app->forgetInstance(SubscriptionRegistry::class);
    $this->app->forgetInstance(Elcreator\aFina\Connectors\ConnectorRegistry::class);

    expect(adolibarrRegistry($this->app)->handledConsumers())->not->toBe([])
        ->and($this->app->make(Elcreator\aFina\Connectors\ConnectorRegistry::class)->has('dolibarr'))->toBeTrue();
});
