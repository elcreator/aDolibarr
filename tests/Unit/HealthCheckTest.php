<?php

use Elcreator\aDolibarr\Connection\HealthCheck;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;

const ADOLIBARR_H = 'https://erp.example.test/api/index.php';

function adolibarrHealthRoutes(array $override = []): array
{
    return $override + [
        ADOLIBARR_H . '/status' => adolibarrReplay('status'),
        ADOLIBARR_H . '/thirdparties*' => adolibarrReplay('thirdparties-list'),
        ADOLIBARR_H . '/products/*/stock*' => adolibarrReplay('product-stock'),
        ADOLIBARR_H . '/products*' => adolibarrReplay('products-list'),
        ADOLIBARR_H . '/warehouses*' => adolibarrReplay('warehouses-list'),
        ADOLIBARR_H . '/orders*' => adolibarrReplay('orders-list'),
        ADOLIBARR_H . '/shipments*' => adolibarrReplay('shipments-list'),
    ];
}

const ADOLIBARR_DOMAINS = ['customer', 'product', 'stock', 'sales_order', 'shipment'];

function adolibarrStep(array $report, string $prefix): ?array
{
    foreach ($report['steps'] as $step) {
        if (str_starts_with($step['id'], $prefix)) {
            return $step;
        }
    }

    return null;
}

it('reports the version and green probes for the recorded stand', function () {
    $http = adolibarrHttp(adolibarrHealthRoutes());

    $report = (new HealthCheck($http))->run(['base_url' => 'https://erp.example.test'], ADOLIBARR_TEST_KEY, ADOLIBARR_DOMAINS)->toArray();

    expect($report['status'])->toBe('active')
        ->and($report['dolibarr_version'])->toBe('20.0.4')
        ->and($report['features']['usf_complete'])->toBeTrue()
        ->and(array_unique(array_column($report['steps'], 'status')))->toBe(['ok'])
        ->and(array_column($report['steps'], 'id'))->toContain('probe:stock:products/{product}/stock');
    $http->assertSent(fn (Request $r) => str_contains($r->url(), '/products/1/stock'));
});

it('probes only enabled domains', function () {
    $http = adolibarrHttp(adolibarrHealthRoutes());

    (new HealthCheck($http))->run(['base_url' => 'https://erp.example.test'], ADOLIBARR_TEST_KEY, ['customer']);

    $http->assertNotSent(fn (Request $r) => str_contains($r->url(), '/orders'));
});

it('fails on invalid settings or a missing key without any request', function () {
    $http = adolibarrHttp([]);
    $check = new HealthCheck($http);

    expect($check->run(['base_url' => 'http://erp.example.test'], ADOLIBARR_TEST_KEY, [])->toArray())
        ->status->toBe('error')->and(adolibarrStep($check->run(['base_url' => 'https://erp.example.test'], '', [])->toArray(), 'settings')['code'])->toBe('SETTINGS_INVALID');
    $http->assertNothingSent();
});

it('maps a 401 on /status to AUTH_INVALID', function () {
    $http = adolibarrHttp(['*' => adolibarrReplay('status-without-key')]);

    $report = (new HealthCheck($http))->run(['base_url' => 'https://erp.example.test'], ADOLIBARR_TEST_KEY, ADOLIBARR_DOMAINS)->toArray();

    expect($report['status'])->toBe('error')->and(adolibarrStep($report, 'status')['code'])->toBe('AUTH_INVALID');
});

it('refuses Dolibarr older than 18 and skips the probes', function () {
    $http = adolibarrHttp(['*' => Factory::response(json_encode(['success' => ['code' => 200, 'dolibarr_version' => '17.0.3', 'access_locked' => '0']]))]);

    $report = (new HealthCheck($http))->run(['base_url' => 'https://erp.example.test'], ADOLIBARR_TEST_KEY, ADOLIBARR_DOMAINS)->toArray();

    expect($report['status'])->toBe('error')
        ->and(adolibarrStep($report, 'status')['code'])->toBe('VERSION_UNSUPPORTED')
        ->and($report['steps'])->toHaveCount(2);
});

it('warns when access is locked', function () {
    $http = adolibarrHttp(adolibarrHealthRoutes([ADOLIBARR_H . '/status' => Factory::response(json_encode(['success' => ['dolibarr_version' => '20.0.4', 'access_locked' => '1']]))]));

    $report = (new HealthCheck($http))->run(['base_url' => 'https://erp.example.test'], ADOLIBARR_TEST_KEY, ['customer'])->toArray();

    expect($report['status'])->toBe('degraded')->and(adolibarrStep($report, 'status')['code'])->toBe('ACCESS_LOCKED');
});

it('gives the rights probes their codes', function () {
    $http = adolibarrHttp(adolibarrHealthRoutes([
        ADOLIBARR_H . '/orders*' => adolibarrReplay('probe-supplierorders-module-off'),
        ADOLIBARR_H . '/shipments*' => Factory::response('', 501),
        ADOLIBARR_H . '/thirdparties*' => adolibarrReplay('thirdparties-list-empty'),
    ]));

    $report = (new HealthCheck($http))->run(['base_url' => 'https://erp.example.test'], ADOLIBARR_TEST_KEY, ADOLIBARR_DOMAINS)->toArray();

    expect(adolibarrStep($report, 'probe:sales_order')['code'])->toBe('PERMISSION_DENIED')
        ->and(adolibarrStep($report, 'probe:shipment')['code'])->toBe('MODULE_DISABLED')
        // An empty thirdparties list is a 404 on Dolibarr 20: the module is there.
        ->and(adolibarrStep($report, 'probe:customer')['status'])->toBe('ok')
        ->and($report['status'])->toBe('error');
});

it('stays inside the time budget and marks skipped probes', function () {
    $now = 0.0;
    $http = adolibarrHttp(adolibarrHealthRoutes());
    // Every clock read advances time, so the budget runs out mid-way.
    $check = new HealthCheck($http, 5, function () use (&$now) {
        return $now += 0.8;
    });

    $report = $check->run(['base_url' => 'https://erp.example.test'], ADOLIBARR_TEST_KEY, ADOLIBARR_DOMAINS)->toArray();
    $skipped = array_filter($report['steps'], static fn ($s) => $s['code'] === 'BUDGET_EXHAUSTED');

    expect($skipped)->not->toBe([])->and($report['status'])->toBe('degraded')
        ->and($report['duration_ms'])->toBeGreaterThan(0);
});

it('uses a single attempt per request', function () {
    $calls = 0;
    $http = adolibarrHttp(['*' => function () use (&$calls) {
        $calls++;

        return Factory::response('', 503);
    }]);

    (new HealthCheck($http))->run(['base_url' => 'https://erp.example.test'], ADOLIBARR_TEST_KEY, ADOLIBARR_DOMAINS);

    expect($calls)->toBe(1);
});
