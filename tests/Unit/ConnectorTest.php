<?php

use Elcreator\aDolibarr\aDolibarrServiceProvider;
use Elcreator\aDolibarr\Connection\DolibarrConnector;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Security\Crypt;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Client\Factory;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;

beforeEach(function () {
    $this->app = adolibarrBoot();
});

it('registers the Dolibarr manifest in the aFina registry', function () {
    $provider = new aDolibarrServiceProvider($this->app);
    $provider->register();
    $this->app->singleton(ConnectorRegistry::class);

    $manifest = $this->app->make(ConnectorRegistry::class)->get('dolibarr');

    expect($manifest->type)->toBe('erp')
        ->and($manifest->package)->toBe('elcreator/adolibarr')
        ->and($manifest->secretKeys())->toBe(['api_key'])
        ->and($manifest->connectorClass)->toBe(DolibarrConnector::class)
        ->and($manifest->domains)->toContain('sales_order', 'stock');
});

it('registers when the registry was resolved before the provider', function () {
    $registry = new ConnectorRegistry();
    $this->app->instance(ConnectorRegistry::class, $registry);

    (new aDolibarrServiceProvider($this->app))->register();
    $this->app->make(ConnectorRegistry::class);

    expect($registry->has('dolibarr'))->toBeTrue();
});

it('merges its config under cms.settings.aDolibarr', function () {
    (new aDolibarrServiceProvider($this->app))->register();

    expect($this->app['config']->get('cms.settings.aDolibarr.client.read_retries'))->toBe(2)
        ->and($this->app['config']->get('cms.settings.aDolibarr.health.budget'))->toBe(5);
});

it('exposes English messages and every key used in the source exists', function () {
    $translator = new Translator(new FileLoader(new Filesystem(), adolibarrPath('lang')), 'en');
    $this->app->instance('translator', $translator);
    (new aDolibarrServiceProvider($this->app))->boot();

    expect($translator->get('aDolibarr::global.module_name'))->toBe('aDolibarr');

    $messages = require adolibarrPath('lang/en/global.php');
    $used = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(adolibarrPath('src'), FilesystemIterator::SKIP_DOTS)) as $file) {
        preg_match_all("/aDolibarr::global\\.([a-z0-9_]+)/", (string) file_get_contents($file->getPathname()), $m);
        $used = [...$used, ...$m[1]];
    }

    // Dynamic keys: field_<setting key> and error_<code>.
    $manifest = DolibarrConnector::manifest();
    $dynamic = array_map(static fn ($f) => 'field_' . $f['key'], [...$manifest->publicSettings, ...$manifest->secretSettings]);

    $used = array_filter($used, static fn ($key) => !str_ends_with($key, '_'));

    expect(array_diff(array_unique([...$used, ...$dynamic]), array_keys($messages)))->toBe([]);

    foreach (['settings_invalid', 'connection_unreachable', 'tls_error', 'timeout', 'auth_invalid', 'permission_denied', 'module_disabled',
        'not_found', 'validation', 'conflict', 'rate_limited', 'server_error', 'invalid_response', 'redirect_refused', 'version_unsupported'] as $code) {
        expect($messages)->toHaveKey('error_' . $code);
    }
});

it('does not depend on aSync', function () {
    $composer = (string) file_get_contents(adolibarrPath('composer.json'));
    $sources = '';

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(adolibarrPath('src'), FilesystemIterator::SKIP_DOTS)) as $file) {
        $sources .= file_get_contents($file->getPathname());
    }

    expect(stripos($composer, 'async'))->toBeFalse()->and(stripos($sources, 'async'))->toBeFalse();
});

it('tests a stored connection with the decrypted key', function () {
    $repo = new ConnectionRepository(new Crypt(Crypt::generateKey()));
    $connection = $repo->upsert(new ConnectionChange('dolibarr', 'erp', 'live', 'acme', 'active', ['base_url' => 'https://erp.example.test']));
    $repo->replaceCredentials($connection->id(), 0, ['api_key' => ADOLIBARR_TEST_KEY]);

    $http = adolibarrHttp(adolibarrHealthRoutes());
    $report = (new DolibarrConnector($repo, $http))->health($connection);

    expect($report['status'])->toBe('active')->and($report['dolibarr_version'])->toBe('20.0.4')
        ->and(json_encode($report))->not->toContain(ADOLIBARR_TEST_KEY);
    $http->assertSent(fn ($r) => $r->header('DOLAPIKEY') === [ADOLIBARR_TEST_KEY]);
});

it('says that the time zone of Dolibarr is not set, and leaves the connection active', function () {
    $translator = new Translator(new FileLoader(new Filesystem(), adolibarrPath('lang')), 'en');
    $translator->addNamespace('aDolibarr', adolibarrPath('lang'));
    $this->app->instance('translator', $translator);
    $repo = new ConnectionRepository(new Crypt(Crypt::generateKey()));
    $health = function (string $account, array $config) use ($repo): array {
        $connection = $repo->upsert(new ConnectionChange('dolibarr', 'erp', 'live', $account, 'active', ['base_url' => 'https://erp.example.test'] + $config));
        $repo->replaceCredentials($connection->id(), 0, ['api_key' => ADOLIBARR_TEST_KEY]);

        return (new DolibarrConnector($repo, adolibarrHttp(adolibarrHealthRoutes())))->health($connection);
    };

    $unset = $health('acme', []);
    expect($unset['status'])->toBe('active')->and($unset['message'])->toContain('is not set')->and(array_column($unset['steps'], 'code'))->toContain('TIME_ZONE_NOT_SET');
    expect($health('texas', ['time_zone' => 'America/Chicago']))->not->toHaveKey('message')->status->toBe('active');
});

it('reads a config-declared key from the environment and reports a missing one', function () {
    $repo = new ConnectionRepository(new Crypt(Crypt::generateKey()));
    $connection = $repo->upsert(new ConnectionChange('dolibarr', 'erp', 'live', 'acme', 'active', [
        'base_url' => 'https://erp.example.test', 'api_key_env' => 'ADOLIBARR_TEST_KEY_ENV',
    ]));

    putenv('ADOLIBARR_TEST_KEY_ENV');
    $missing = (new DolibarrConnector($repo, adolibarrHttp([])))->health($connection);

    putenv('ADOLIBARR_TEST_KEY_ENV=' . ADOLIBARR_TEST_KEY);
    $ok = (new DolibarrConnector($repo, adolibarrHttp(adolibarrHealthRoutes())))->health($connection);
    putenv('ADOLIBARR_TEST_KEY_ENV');

    expect($missing['status'])->toBe('error')->and($ok['status'])->toBe('active');
});

it('builds a quick-read client whose timeouts are capped and which never retries', function () {
    $repo = new ConnectionRepository(new Crypt(Crypt::generateKey()));
    $connection = $repo->upsert(new ConnectionChange('dolibarr', 'erp', 'live', 'acme', 'active', ['base_url' => 'https://erp.example.test', 'connect_timeout' => 2]));
    $connector = new DolibarrConnector($repo, adolibarrHttp([]), ['read_retries' => 3]);
    $settings = static fn ($client) => (fn () => $this->settings)->call($client);

    $quick = $settings($connector->client($connection, 4));
    $full = $settings($connector->client($connection));

    expect([$quick->timeout, $quick->connectTimeout, $quick->readRetries])->toBe([4, 2, 0])
        ->and([$full->timeout, $full->connectTimeout, $full->readRetries])->toBe([20, 2, 3]);
});
