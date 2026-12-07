<?php

use Carbon\Carbon;
use Elcreator\aDolibarr\Connection\Liveness;
use Elcreator\aDolibarr\Dolibarr\DolibarrException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;

beforeEach(function () {
    Carbon::setTestNow('2026-12-06 10:10:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

/** A liveness check against a fake Dolibarr that answers /status with $answer and counts the checks. */
function adolibarrLiveness(Closure $answer, int $ttl = 60): object
{
    $probe = (object) ['checks' => 0, 'paths' => []];
    $http = adolibarrHttp(['*' => function (Request $r) use ($answer, $probe) {
        $probe->checks++;
        $probe->paths[] = $r->method() . ' ' . parse_url($r->url(), PHP_URL_PATH);

        return $answer();
    }]);
    $probe->liveness = new Liveness(fn () => adolibarrClient($http, ['read_retries' => 0]), $ttl);

    return $probe;
}

it('tells whether Dolibarr answers its status check', function (Closure $answer, bool $alive) {
    $probe = adolibarrLiveness($answer);

    expect($probe->liveness->alive())->toBe($alive)
        ->and($probe->paths)->toBe(['GET /api/index.php/status']);
})->with([
    'status' => [fn () => adolibarrReplay('status'), true],
    'refused key' => [fn () => adolibarrReplay('status-without-key'), true],
    'bare 500' => [fn () => Factory::response('{"error":{"code":500,"message":"boom"}}', 500), true],
    'rate limited without Retry-After' => [fn () => Factory::response('', 429), true],
    'timeout' => [fn () => throw new ConnectionException('cURL error 28: Operation timed out'), false],
    'unreachable' => [fn () => throw new ConnectionException('cURL error 7: connection refused'), false],
    'TLS' => [fn () => throw new ConnectionException('cURL error 60: SSL certificate problem'), false],
    '502' => [fn () => Factory::response('', 502), false],
    '503' => [fn () => Factory::response('', 503), false],
    '504' => [fn () => Factory::response('', 504), false],
    'rate limited with Retry-After' => [fn () => Factory::response('', 429, ['Retry-After' => '30']), false],
]);

it('counts a client that cannot be built as no answer', function () {
    $liveness = new Liveness(fn () => throw new DolibarrException('SETTINGS_INVALID', 'The Dolibarr base URL is missing or malformed.'));

    expect($liveness->alive())->toBeFalse();
});

it('reuses its answer for the cache time, then checks again', function () {
    $down = false;
    $probe = adolibarrLiveness(function () use (&$down) {
        return $down ? throw new ConnectionException('cURL error 28: Operation timed out') : adolibarrReplay('status');
    });

    expect($probe->liveness->alive())->toBeTrue();
    $down = true;
    Carbon::setTestNow(Carbon::now()->addSeconds(59));
    expect($probe->liveness->alive())->toBeTrue()
        ->and($probe->checks)->toBe(1);

    Carbon::setTestNow(Carbon::now()->addSeconds(1));
    expect($probe->liveness->alive())->toBeFalse()
        ->and($probe->liveness->alive())->toBeFalse()
        ->and($probe->checks)->toBe(2);
});

it('checks every time with a zero cache time', function () {
    $probe = adolibarrLiveness(fn () => adolibarrReplay('status'), 0);

    $probe->liveness->alive();
    $probe->liveness->alive();

    expect($probe->checks)->toBe(2);
});

it('checks before every timeout by default, so an outage right after a good answer still pauses', function () {
    $config = require __DIR__ . '/../../config/aDolibarr.php';
    $down = false;
    $probe = adolibarrLiveness(function () use (&$down) {
        return $down ? throw new ConnectionException('cURL error 28: Operation timed out') : adolibarrReplay('status');
    }, (int) $config['health']['liveness_ttl']);

    expect($config['health']['liveness_ttl'])->toBe(0)
        ->and($probe->liveness->alive())->toBeTrue();

    $down = true;

    expect($probe->liveness->alive())->toBeFalse()
        ->and($probe->checks)->toBe(2);
});
