<?php

use Elcreator\aDolibarr\Connection\ConnectionSettings;
use Elcreator\aDolibarr\Dolibarr\DolibarrClient;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Facade;

/** Shared setup for the suite. Helpers are prefixed `adolibarr`. */

const ADOLIBARR_TEST_KEY = 'demo-dolapikey-1234567890abcdef';

function adolibarrPath(string $relative = ''): string
{
    return dirname(__DIR__) . ($relative === '' ? '' : '/' . ltrim($relative, '/'));
}

/** A fresh container with in-memory SQLite built by aFina's migrations. */
function adolibarrBoot(): Container
{
    $container = new Container();
    Container::setInstance($container);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($container);

    $capsule = new Capsule();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    $capsule->setEventDispatcher(new Dispatcher(new Container()));
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    Model::setConnectionResolver($capsule->getDatabaseManager());

    $container->instance('db', $capsule->getDatabaseManager());
    $container->instance('db.schema', $capsule->schema());
    $container->instance('config', new Repository(['app' => ['fallback_locale' => 'en']]));

    AdolibarrTestCore::$config = [];

    $files = glob(ADOLIBARR_AFINA_PATH . '/database/migrations/*.php') ?: [];
    sort($files);
    // The package's own tables after the kernel's.
    $files = array_merge($files, glob(adolibarrPath('database/migrations/*.php')) ?: []);
    // Each require of a migration declares a new anonymous class that is never freed: load each once.
    static $migrations = [];

    foreach ($files as $file) {
        ($migrations[$file] ??= require $file)->up();
    }

    return $container;
}

/** Sets the time zone of the business in aFina; null leaves it open. An older aFina has none: the test is skipped. */
function adolibarrBusinessZone(?string $zone): void
{
    class_exists(\Elcreator\aFina\Support\BusinessZone::class) || test()->markTestSkipped('Needs aFina 0.1.92, which has the time zone of the business.');
    $settings = Capsule::table('afina_settings');
    $settings->clone()->where('kind', 'business_zone')->delete();
    $zone === null || $settings->insert(['kind' => 'business_zone', 'setting_id' => 'time_zone', 'value' => json_encode($zone), 'version' => 1]);
}

/** A recorded fixture: `['status' => int, 'body' => mixed, ...]`. */
function adolibarrFixture(string $name, string $version = '20.0'): array
{
    $path = adolibarrPath("tests/fixtures/dolibarr/{$version}/{$name}.json");

    return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
}

/** A fake HTTP response replaying a fixture. */
function adolibarrReplay(string $name, array $headers = []): \GuzzleHttp\Promise\PromiseInterface
{
    $fixture = adolibarrFixture($name);

    return Factory::response(json_encode($fixture['body']), $fixture['status'], $headers + ['Content-Type' => 'application/json']);
}

/** Any request not matched by a fake fails the test. */
function adolibarrHttp(array $routes): Factory
{
    $http = new Factory();
    $http->fake($routes)->preventStrayRequests();

    return $http;
}

function adolibarrSettings(array $override = []): ConnectionSettings
{
    return ConnectionSettings::fromArray($override + ['base_url' => 'https://erp.example.test']);
}

function adolibarrClient(Factory $http, array $settings = [], ?callable $sleep = null): DolibarrClient
{
    return new DolibarrClient(adolibarrSettings($settings), ADOLIBARR_TEST_KEY, $http, $sleep ?? static function (int $us): void {
    });
}

function adolibarrRemoveTree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($items as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }

    @rmdir($path);
}

/** The throwable $call ends with; fails the test when it returns. */
function adolibarrCaught(callable $call): Throwable
{
    try {
        $call();
    } catch (Throwable $e) {
        return $e;
    }

    throw new RuntimeException('Expected an exception, none was thrown.');
}

/** The connection id the invoice tests run under. */
const ADOLIBARR_INV_CONN = '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e09';

/** Binds an exported order to its Dolibarr id and seeds its invoice trace, as a completed export does. */
function adolibarrInvoiceExport(string $orderId, string $dolibarrId, string $connection = ADOLIBARR_INV_CONN, string $environment = 'live', array $meta = []): void
{
    (new \Elcreator\aFina\References\ExternalReferenceRepository())->attach(new \Elcreator\aFina\References\ReferenceBinding((new \Elcreator\aDolibarr\Sync\SyncScope($connection, $environment))->reference(\Elcreator\aDolibarr\Orders\OrderExporter::ENTITY, 'order', $orderId), $dolibarrId,
        $meta + ['state' => 'validated', 'verified' => true, 'ref' => 'CO-' . $dolibarrId, 'commerce_source' => 'scommerce']));

    // As the export does once it completes.
    if (($meta['verified'] ?? true) === true) {
        \Elcreator\aDolibarr\Invoices\InvoiceStore::seed($connection, $environment, $orderId, $dolibarrId, 'scommerce');
    }
}

/** As an old export, which kept no commerce source of its order. */
function adolibarrForgetSource(): void
{
    $refs = \Illuminate\Support\Facades\DB::table('afina_external_refs');

    foreach ((clone $refs)->where('entity_type', \Elcreator\aDolibarr\Orders\OrderExporter::ENTITY)->get() as $row) {
        (clone $refs)->where('id', $row->id)->update(['metadata' => json_encode(array_diff_key(json_decode($row->metadata, true), ['commerce_source' => 1]))]);
    }
}
