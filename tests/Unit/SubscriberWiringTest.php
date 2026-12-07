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
    $this->app['config']->set('cms.settings.aDolibarr.enable', false);


    expect(adolibarrRegistry($this->app)->handledConsumers())->toBe([]);
});
