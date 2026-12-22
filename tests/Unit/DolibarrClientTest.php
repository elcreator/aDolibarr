<?php

use Elcreator\aDolibarr\Connection\ConnectionSettings;
use Elcreator\aDolibarr\Dolibarr\DolibarrException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;

const ADOLIBARR_API = 'https://erp.example.test/api/index.php';

function adolibarrCode(callable $call): string
{
    try {
        $call();
    } catch (DolibarrException $e) {
        return $e->errorCode;
    }

    return 'NONE';
}

it('sends the DOLAPIKEY header and never puts the key in the URL', function () {
    $http = adolibarrHttp([ADOLIBARR_API . '/status' => adolibarrReplay('status')]);

    $response = adolibarrClient($http)->get('status');

    expect($response->data['success']['dolibarr_version'])->toBe('20.0.4');
    $http->assertSent(fn (Request $r) => $r->header('DOLAPIKEY') === [ADOLIBARR_TEST_KEY]
        && !str_contains($r->url(), ADOLIBARR_TEST_KEY));
});

it('refuses plain HTTP unless explicitly allowed, and URLs with credentials', function () {
    expect(fn () => ConnectionSettings::fromArray(['base_url' => 'http://erp.example.test']))->toThrow(DolibarrException::class)
        ->and(fn () => ConnectionSettings::fromArray(['base_url' => 'https://user:pw@erp.example.test']))->toThrow(DolibarrException::class)
        ->and(fn () => ConnectionSettings::fromArray([]))->toThrow(DolibarrException::class)
        ->and(ConnectionSettings::fromArray(['base_url' => 'http://localhost:8080', 'allow_http' => true])->apiBase())
        ->toBe('http://localhost:8080/api/index.php');
});

it('retries a GET on 503 and on transport errors, then succeeds', function () {
    $calls = 0;
    $sleeps = [];
    $http = adolibarrHttp(['*' => function () use (&$calls) {
        return match (++$calls) {
            1 => Factory::response('', 503),
            2 => throw new ConnectionException('cURL error 7: connection refused'),
            default => adolibarrReplay('status'),
        };
    }]);

    $response = adolibarrClient($http, [], function (int $us) use (&$sleeps) {
        $sleeps[] = $us;
    })->get('status');

    expect($response->status)->toBe(200)->and($calls)->toBe(3)->and($sleeps)->toHaveCount(2)
        ->and($sleeps[0])->toBeBetween(500_000, 625_000)->and($sleeps[1])->toBeBetween(1_000_000, 1_250_000);
});

it('gives up after the configured retries', function () {
    $calls = 0;
    $http = adolibarrHttp(['*' => function () use (&$calls) {
        $calls++;

        return Factory::response('', 502);
    }]);

    expect(adolibarrCode(fn () => adolibarrClient($http, ['read_retries' => 1])->get('orders')))->toBe('SERVER_ERROR')
        ->and($calls)->toBe(2);
});

it('never retries a write', function () {
    $calls = 0;
    $http = adolibarrHttp(['*' => function () use (&$calls) {
        $calls++;

        return Factory::response('', 503);
    }]);

    expect(adolibarrCode(fn () => adolibarrClient($http)->request('POST', 'orders', [], ['socid' => 1])))->toBe('SERVER_ERROR')
        ->and($calls)->toBe(1);

    $calls = 0;
    $http = adolibarrHttp(['*' => function () use (&$calls) {
        $calls++;

        throw new ConnectionException('cURL error 28: Operation timed out');
    }]);

    expect(adolibarrCode(fn () => adolibarrClient($http)->request('PUT', 'orders/1', [], [])))->toBe('TIMEOUT')
        ->and($calls)->toBe(1);
});

it('maps HTTP statuses to taxonomy codes', function (int $status, string $code) {
    $http = adolibarrHttp(['*' => Factory::response(json_encode(['error' => ['code' => $status, 'message' => 'Nope']]), $status)]);

    expect(adolibarrCode(fn () => adolibarrClient($http, ['read_retries' => 0])->get('orders')))->toBe($code);
})->with([
    [400, 'VALIDATION'], [401, 'AUTH_INVALID'], [403, 'PERMISSION_DENIED'], [404, 'NOT_FOUND'],
    [409, 'CONFLICT'], [429, 'RATE_LIMITED'], [500, 'SERVER_ERROR'], [501, 'MODULE_DISABLED'],
]);

it('maps recorded Dolibarr errors and keeps their message', function () {
    $http = adolibarrHttp(['*' => adolibarrReplay('order-create-missing-socid')]);

    try {
        adolibarrClient($http)->request('POST', 'orders', [], ['date' => 1]);
        $this->fail('expected an exception');
    } catch (DolibarrException $e) {
        expect($e->errorCode)->toBe('VALIDATION')->and($e->getMessage())->toContain('socid field missing');
    }
});

it('maps transport failures to timeout, TLS and unreachable', function (string $message, string $code) {
    $http = adolibarrHttp(['*' => fn () => throw new ConnectionException($message)]);

    expect(adolibarrCode(fn () => adolibarrClient($http, ['read_retries' => 0])->get('status')))->toBe($code);
})->with([
    ['cURL error 28: Operation timed out after 20001 milliseconds', 'TIMEOUT'],
    ['cURL error 60: SSL certificate problem: self-signed certificate', 'TLS_ERROR'],
    ['cURL error 6: Could not resolve host: erp.example.test', 'CONNECTION_UNREACHABLE'],
]);

it('rejects a 2xx body that is not JSON', function () {
    $http = adolibarrHttp(['*' => Factory::response('<html>Module Api must be enabled</html>', 200)]);

    expect(adolibarrCode(fn () => adolibarrClient($http)->get('status')))->toBe('INVALID_RESPONSE');
});

it('never leaks the API key into exceptions', function () {
    $echo = json_encode(['error' => ['message' => 'bad key ' . ADOLIBARR_TEST_KEY]]);
    $http = adolibarrHttp(['*' => Factory::response($echo, 401)]);

    try {
        adolibarrClient($http)->get('status');
        $this->fail('expected an exception');
    } catch (DolibarrException $e) {
        expect($e->getMessage())->not->toContain(ADOLIBARR_TEST_KEY)->and((string) $e)->not->toContain(ADOLIBARR_TEST_KEY);
    }

    $http = adolibarrHttp(['*' => fn () => throw new ConnectionException('failed with DOLAPIKEY: ' . ADOLIBARR_TEST_KEY)]);

    try {
        adolibarrClient($http, ['read_retries' => 0])->get('status');
    } catch (DolibarrException $e) {
        expect((string) $e)->not->toContain(ADOLIBARR_TEST_KEY)->and($e->getPrevious())->toBeNull();
    }
});

it('follows a same-origin redirect on GET and refuses foreign hosts', function () {
    $http = adolibarrHttp([
        ADOLIBARR_API . '/old' => Factory::response('', 301, ['Location' => '/api/index.php/status']),
        ADOLIBARR_API . '/status' => adolibarrReplay('status'),
        ADOLIBARR_API . '/away' => Factory::response('', 302, ['Location' => 'https://evil.example/status']),
        ADOLIBARR_API . '/downgrade' => Factory::response('', 302, ['Location' => 'http://erp.example.test/status']),
    ]);

    expect(adolibarrClient($http)->get('old')->status)->toBe(200)
        ->and(adolibarrCode(fn () => adolibarrClient($http)->get('away')))->toBe('REDIRECT_REFUSED')
        ->and(adolibarrCode(fn () => adolibarrClient($http)->get('downgrade')))->toBe('REDIRECT_REFUSED');

    $http->assertNotSent(fn (Request $r) => str_contains($r->url(), 'evil.example'));
});

it('counts every retry and redirect hop of a counting copy, and stops a retry the bound refuses', function () {
    $calls = 0;
    $http = adolibarrHttp([
        ADOLIBARR_API . '/old' => Factory::response('', 301, ['Location' => '/api/index.php/status']),
        ADOLIBARR_API . '/status' => adolibarrReplay('status'),
        ADOLIBARR_API . '/flaky' => function () use (&$calls) {
            return ++$calls === 1 ? Factory::response('', 503) : adolibarrReplay('status');
        },
        ADOLIBARR_API . '/down' => Factory::response('', 502),
    ]);
    $counted = 0;
    $client = adolibarrClient($http)->counting(function () use (&$counted): void {
        $counted++;
    });

    $client->get('old');
    $client->get('flaky');

    expect($counted)->toBe(4);

    // A bound of one request lets the first attempt go and stops the retry before it is sent.
    $sent = 0;
    $bounded = adolibarrClient($http, ['read_retries' => 2])->counting(function () use (&$sent): void {
        if (++$sent > 1) {
            throw new \RuntimeException('bound');
        }
    });

    expect(fn () => $bounded->get('down'))->toThrow(\RuntimeException::class, 'bound');
    $http->assertSentCount(5);
});

it('does not follow redirects for writes', function () {
    $http = adolibarrHttp(['*' => Factory::response('', 307, ['Location' => '/api/index.php/orders'])]);

    expect(adolibarrCode(fn () => adolibarrClient($http)->request('POST', 'orders', [], [])))->toBe('REDIRECT_REFUSED');
});

it('reports the recorded 304 of a repeated validation as NOT_MODIFIED, not as a redirect', function () {
    $http = adolibarrHttp(['*' => adolibarrReplay('order-export-validate-again')]);

    expect(adolibarrCode(fn () => adolibarrClient($http)->request('POST', 'orders/2/validate', [], ['idwarehouse' => 1, 'notrigger' => 0])))
        ->toBe('NOT_MODIFIED');
});

it('clamps timeouts and retries from the settings', function () {
    $settings = adolibarrSettings(['timeout' => 7, 'connect_timeout' => 3, 'read_retries' => 99]);

    expect($settings)->timeout->toBe(7)->connectTimeout->toBe(3)->readRetries->toBe(5)
        ->and(adolibarrSettings(['timeout' => 9999])->timeout)->toBe(120);
});

it('pages until an empty page, a short page or a 404', function () {
    $rows = static fn (int $from, int $n) => array_map(static fn ($i) => ['id' => $i], range($from, $from + $n - 1));
    $pages = [0 => $rows(1, 2), 1 => $rows(3, 2), 2 => []];
    $http = adolibarrHttp(['*' => function (Request $r) use ($pages) {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

        return Factory::response(json_encode($pages[(int) $q['page']]));
    }]);

    expect(array_column(iterator_to_array(adolibarrClient($http)->paginate('products', [], 2), false), 'id'))->toBe([1, 2, 3, 4]);

    $http = adolibarrHttp(['*' => function (Request $r) use ($rows) {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

        return (int) $q['page'] === 0 ? Factory::response(json_encode($rows(1, 2))) : Factory::response(json_encode(['error' => ['message' => 'Not Found']]), 404);
    }]);

    expect(iterator_to_array(adolibarrClient($http)->paginate('thirdparties', [], 2), false))->toHaveCount(2);

    $http = adolibarrHttp(['*' => Factory::response(json_encode($rows(1, 1)))]);
    expect(iterator_to_array(adolibarrClient($http)->paginate('orders', [], 5), false))->toHaveCount(1);

    $http = adolibarrHttp(['*' => adolibarrReplay('thirdparties-list-empty')]);
    expect(iterator_to_array(adolibarrClient($http)->paginate('thirdparties'), false))->toBe([]);
});

it('understands the pagination_data wrapper', function () {
    $http = adolibarrHttp(['*' => function (Request $r) {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
        $page = (int) $q['page'];

        return Factory::response(json_encode([
            'data' => [['id' => $page * 2 + 1], ['id' => $page * 2 + 2]],
            'pagination' => ['total' => 4, 'page' => $page, 'page_count' => 2, 'limit' => 2],
        ]));
    }]);

    $ids = array_column(iterator_to_array(adolibarrClient($http)->paginate('products', [], 2, true), false), 'id');

    expect($ids)->toBe([1, 2, 3, 4]);
    $http->assertSent(fn (Request $r) => str_contains($r->url(), 'pagination_data=true'));
});

it('parses the recorded wrapped products list', function () {
    $http = adolibarrHttp(['*' => adolibarrReplay('products-pagination-data')]);

    $rows = iterator_to_array(adolibarrClient($http)->paginate('products', [], 1, true), false);

    // The replay serves the same page every time: page_count 3 means three pages were read.
    expect($rows)->toHaveCount(3)->and($rows[0])->toHaveKey('ref');
});

it('tells Dolibarr being down from an error of one request, with the Retry-After it sent', function (Closure $answer, string $code, bool $down, ?int $retryAfter) {
    $http = adolibarrHttp(['*' => $answer]);

    try {
        adolibarrClient($http, ['read_retries' => 0])->request('POST', 'orders', [], ['socid' => 1]);
        $this->fail('expected an exception');
    } catch (DolibarrException $e) {
        expect($e->errorCode)->toBe($code)
            ->and($e->serviceDown())->toBe($down)
            ->and($e->retryAfter === null)->toBe($retryAfter === null)
            ->and(abs((int) $e->retryAfter - (int) $retryAfter))->toBeLessThanOrEqual(2); // an HTTP date is read against the clock
    }
})->with([
    'unreachable' => [fn () => throw new ConnectionException('cURL error 7: connection refused'), 'CONNECTION_UNREACHABLE', true, null],
    'timeout' => [fn () => throw new ConnectionException('cURL error 28: Operation timed out'), 'TIMEOUT', true, null],
    'bad gateway' => [fn () => Factory::response('<html>502</html>', 502), 'SERVER_ERROR', true, null],
    'unavailable with Retry-After' => [fn () => Factory::response('', 503, ['Retry-After' => '120']), 'SERVER_ERROR', true, 120],
    'gateway timeout' => [fn () => Factory::response('', 504), 'SERVER_ERROR', true, null],
    'rate limited with Retry-After' => [fn () => Factory::response('', 429, ['Retry-After' => '30']), 'RATE_LIMITED', true, 30],
    'rate limited with a date' => [fn () => Factory::response('', 429, ['Retry-After' => gmdate('D, d M Y H:i:s', time() + 3600) . ' GMT']), 'RATE_LIMITED', true, 3600],
    'rate limited without Retry-After' => [fn () => Factory::response('', 429), 'RATE_LIMITED', false, null],
    'bare 500 for this order' => [fn () => Factory::response('{"error":{"code":500,"message":"Error when creating order"}}', 500), 'SERVER_ERROR', false, null],
    'refused' => [fn () => Factory::response('{"error":{"code":400,"message":"socid field missing"}}', 400), 'VALIDATION', false, null],
    'TLS' => [fn () => throw new ConnectionException('cURL error 60: SSL certificate problem'), 'TLS_ERROR', false, null],
]);
