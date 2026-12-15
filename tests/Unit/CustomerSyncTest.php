<?php

use Elcreator\aDolibarr\Sync\CustomerSync;
use Elcreator\aDolibarr\Sync\SyncFailure;
use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aFina\Commerce\CustomerSnapshot;
use Elcreator\aFina\Operations\DatabaseOperationRunner;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;

const ADOLIBARR_C = 'https://erp.example.test/api/index.php/thirdparties';
const ADOLIBARR_CONN = '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e01';

/** Thirdparty routes: the filter in `sqlfilters` picks the recorded answer. */
function adolibarrCustomerHttp(array $answers = []): Factory
{
    $answers += [
        'create' => fn () => adolibarrReplay('thirdparty-create'),
        'ref_ext' => fn () => adolibarrReplay('thirdparties-list-empty'),
        'email' => fn () => adolibarrReplay('thirdparties-list-empty'),
    ];

    return adolibarrHttp([ADOLIBARR_C . '*' => function (Request $request) use ($answers) {
        if ($request->method() === 'POST') {
            return $answers['create']($request);
        }

        return str_contains(urldecode($request->url()), 't.ref_ext') ? $answers['ref_ext']($request) : $answers['email']($request);
    }]);
}

function adolibarrCustomerSync(Factory $http, bool $matchByEmail = false): CustomerSync
{
    return new CustomerSync(
        adolibarrClient($http),
        new ExternalReferenceRepository(),
        new DatabaseOperationRunner(60),
        new SyncScope(ADOLIBARR_CONN),
        'test-hmac-key',
        $matchByEmail,
    );
}

function adolibarrRegistered(): CustomerSnapshot
{
    return new CustomerSnapshot('scommerce', '77', null, 'Web Customer', 'web.demo@example.test', '+421900000000');
}

function adolibarrGuest(string $email = 'guest.demo@example.test'): CustomerSnapshot
{
    return new CustomerSnapshot('scommerce', null, 'gst_8f2c1d9a4b6e', 'Guest Buyer', $email, '');
}

function adolibarrWrites(Factory $http): int
{
    return $http->recorded(fn (Request $r) => $r->method() === 'POST')->count();
}

beforeEach(function () {
    adolibarrBoot();
});

it('creates the thirdparty of a registered customer and links it by user id', function () {
    $http = adolibarrCustomerHttp();

    expect(adolibarrCustomerSync($http)->resolve(adolibarrRegistered()))->toBe(4);

    $ref = (new ExternalReferenceRepository())->find((new SyncScope(ADOLIBARR_CONN))->reference('customer', 'evo_user', '77'));
    expect($ref->externalId)->toBe('4')
        ->and($ref->metadata['ref_ext'])->toBe('evo:default:user:77');
    $http->assertSent(fn (Request $r) => $r->method() === 'POST' && $r['ref_ext'] === 'evo:default:user:77' && $r['client'] === 1 && $r->hasHeader('DOLAPIKEY'));
});

it('sends the country of a new thirdparty, and no country field when the order has none', function () {
    $http = adolibarrCustomerHttp();
    adolibarrCustomerSync($http)->resolve(adolibarrRegistered(), 'SK');
    adolibarrCustomerSync($http)->resolve(adolibarrGuest());

    $bodies = $http->recorded(fn (Request $r) => $r->method() === 'POST')->map(fn (array $pair) => $pair[0]->data())->values();
    expect($bodies[0]['country_code'])->toBe('SK')
        ->and($bodies[1])->not->toHaveKey('country_code');
});

it('creates the thirdparty of a guest and links it by the guest token', function () {
    $http = adolibarrCustomerHttp();

    expect(adolibarrCustomerSync($http)->resolve(adolibarrGuest()))->toBe(4);

    $ref = (new ExternalReferenceRepository())->find((new SyncScope(ADOLIBARR_CONN))->reference('customer', 'guest', 'gst_8f2c1d9a4b6e'));
    expect($ref->externalId)->toBe('4')
        ->and($ref->metadata['ref_ext'])->toMatch('/^evo:default:guest:[0-9a-f]{24}$/');
});

it('does not create a duplicate on a repeated resolve', function () {
    $http = adolibarrCustomerHttp();
    $sync = adolibarrCustomerSync($http);

    expect($sync->resolve(adolibarrRegistered()))->toBe(4)
        ->and($sync->resolve(adolibarrRegistered()))->toBe(4)
        ->and(adolibarrWrites($http))->toBe(1);

    $http = adolibarrCustomerHttp();
    $guestSync = adolibarrCustomerSync($http);
    $guestSync->resolve(adolibarrGuest());
    $guestSync->resolve(adolibarrGuest());
    expect(adolibarrWrites($http))->toBe(1);
});

it('derives no identifier from the email', function () {
    $email = 'guest.demo@example.test';
    $http = adolibarrCustomerHttp();
    adolibarrCustomerSync($http)->resolve(adolibarrGuest($email));

    $stored = json_encode([
        DB::table('afina_external_refs')->get()->all(),
        DB::table('afina_operations')->pluck('idempotency_key')->all(),
    ]);
    $sent = '';
    $http->recorded(function (Request $r) use (&$sent) {
        $sent .= $r->url() . json_encode($r->data());
    });
    $identifiers = $stored . json_encode(DB::table('afina_external_refs')->pluck('metadata')->all());
    $refExt = DB::table('afina_external_refs')->value('metadata');

    foreach ([$email, strtolower($email)] as $plain) {
        foreach (['sha1', 'md5', 'sha256'] as $algo) {
            expect($identifiers)->not->toContain(hash($algo, $plain))
                ->and($refExt)->not->toContain(substr(hash($algo, $plain), 0, 16));
        }
    }

    expect($identifiers)->not->toContain($email)
        ->and(DB::table('afina_external_refs')->value('local_id'))->toBe('gst_8f2c1d9a4b6e')
        ->and(DB::table('afina_operations')->value('idempotency_key'))->toStartWith('adolibarr/' . ADOLIBARR_CONN . '/thirdparty/create/g-');
});

it('does not adopt a thirdparty by email unless asked to', function () {
    $http = adolibarrCustomerHttp(['email' => fn () => adolibarrReplay('thirdparties-by-email-single')]);

    adolibarrCustomerSync($http)->resolve(new CustomerSnapshot('scommerce', '5', null, 'Jane', 'jane.demo@example.test', ''));

    expect(adolibarrWrites($http))->toBe(1);
    $http->assertNotSent(fn (Request $r) => str_contains(urldecode($r->url()), 't.email'));
});

it('adopts the single email match when matching is on', function () {
    $http = adolibarrCustomerHttp(['email' => fn () => adolibarrReplay('thirdparties-by-email-single')]);

    $id = adolibarrCustomerSync($http, true)->resolve(new CustomerSnapshot('scommerce', '5', null, 'Jane', 'jane.demo@example.test', ''));

    expect($id)->toBe(1)
        ->and(adolibarrWrites($http))->toBe(0)
        ->and(DB::table('afina_external_refs')->value('external_id'))->toBe('1');
});

it('reports an ambiguous email match as a failure item and links nothing', function () {
    $http = adolibarrCustomerHttp(['email' => fn () => adolibarrReplay('thirdparties-by-email-twin')]);

    try {
        adolibarrCustomerSync($http, true)->resolve(new CustomerSnapshot('scommerce', '5', null, 'Twin', 'twin.demo@example.test', ''));
        $this->fail('expected a failure item');
    } catch (SyncFailure $e) {
        expect($e->errorCode)->toBe('CUSTOMER_AMBIGUOUS')->and($e->retryable)->toBeFalse();
    }

    expect(adolibarrWrites($http))->toBe(0)
        ->and(DB::table('afina_external_refs')->count())->toBe(0);
});

it('does not adopt a thirdparty that is linked to another customer', function () {
    $http = adolibarrCustomerHttp(['email' => fn () => adolibarrReplay('thirdparties-by-email-single')]);
    adolibarrCustomerSync($http, true)->resolve(new CustomerSnapshot('scommerce', '5', null, 'Jane', 'jane.demo@example.test', ''));

    expect(fn () => adolibarrCustomerSync($http, true)->resolve(new CustomerSnapshot('scommerce', '6', null, 'Other', 'jane.demo@example.test', '')))
        ->toThrow(SyncFailure::class);
    expect(DB::table('afina_external_refs')->count())->toBe(1);
});

it('refuses a customer without any identity', function () {
    $sync = adolibarrCustomerSync(adolibarrCustomerHttp());

    $e = adolibarrCaught(fn () => $sync->resolve(new CustomerSnapshot('scommerce', null, null, 'Nobody', 'a@example.test', '')));

    expect($e)->toBeInstanceOf(SyncFailure::class)
        ->and($e->errorCode)->toBe('CUSTOMER_IDENTITY_MISSING');
});

it('recovers an unknown creation by the natural key instead of creating twice', function () {
    $http = adolibarrCustomerHttp([
        'create' => fn () => Factory::response('{"error":{"code":500,"message":"boom"}}', 500),
        'ref_ext' => fn () => adolibarrReplay('thirdparties-by-ref-ext'),
    ]);
    $sync = adolibarrCustomerSync($http);

    $e = adolibarrCaught(fn () => $sync->resolve(adolibarrRegistered()));
    expect($e)->toBeInstanceOf(SyncFailure::class)
        ->and($e->errorCode)->toBe('OPERATION_UNKNOWN')
        ->and($e->retryable)->toBeTrue();
    // The retry asks Dolibarr by `ref_ext` and finds the thirdparty the first attempt created.
    expect($sync->resolve(adolibarrRegistered()))->toBe(4)
        ->and(adolibarrWrites($http))->toBe(1);
});

it('keeps an unrecoverable unknown creation retryable', function () {
    $http = adolibarrCustomerHttp([
        'create' => fn () => Factory::response('{"error":{"code":500,"message":"boom"}}', 500),
        'ref_ext' => fn () => Factory::response('{"error":{"code":500,"message":"boom"}}', 500),
    ]);

    try {
        adolibarrCustomerSync($http)->resolve(adolibarrRegistered());
        $this->fail('expected a failure item');
    } catch (SyncFailure $e) {
        expect($e->errorCode)->toBe('OPERATION_UNKNOWN')->and($e->retryable)->toBeTrue();
    }

    expect(DB::table('afina_external_refs')->count())->toBe(0);
});

it('reports a Dolibarr refusal with its code and runs the step again once it is fixed', function (int $status, string $code) {
    $dolibarr = (object) ['refuses' => true];
    $http = adolibarrCustomerHttp(['create' => fn () => $dolibarr->refuses
        ? Factory::response('{"error":{"code":' . $status . ',"message":"refused"}}', $status)
        : adolibarrReplay('thirdparty-create')]);
    $sync = adolibarrCustomerSync($http);

    $e = adolibarrCaught(fn () => $sync->resolve(adolibarrRegistered()));
    expect($e)->toBeInstanceOf(SyncFailure::class)
        ->and($e->errorCode)->toBe($code)
        ->and($e->retryable)->toBeFalse()
        ->and(DB::table('afina_operations')->where('idempotency_key', 'like', '%/thirdparty/create/%')->value('state'))->toBe('pending');

    // The operator fixed the key, the rights or the data: the same step goes through.
    $dolibarr->refuses = false;

    expect($sync->resolve(adolibarrRegistered()))->toBe(4)
        ->and(adolibarrWrites($http))->toBe(2)
        ->and(DB::table('afina_external_refs')->count())->toBe(1);
})->with([
    'bad request' => [400, 'VALIDATION'],
    'bad key' => [401, 'AUTH_INVALID'],
    'no rights' => [403, 'PERMISSION_DENIED'],
]);

it('keeps the create key when the contact data changed after an unknown creation', function () {
    $http = adolibarrCustomerHttp([
        'create' => fn () => Factory::response('{"error":{"code":500,"message":"boom"}}', 500),
        'ref_ext' => fn () => adolibarrReplay('thirdparties-by-ref-ext'),
    ]);
    $sync = adolibarrCustomerSync($http);

    expect(fn () => $sync->resolve(adolibarrRegistered()))->toThrow(SyncFailure::class);

    $renamed = new CustomerSnapshot('scommerce', '77', null, 'Renamed Customer', 'renamed.demo@example.test', '');

    expect($sync->resolve($renamed))->toBe(4)
        ->and(adolibarrWrites($http))->toBe(1);
});

it('needs a key for guest identifiers', function () {
    expect(fn () => new CustomerSync(adolibarrClient(adolibarrCustomerHttp()), new ExternalReferenceRepository(), new DatabaseOperationRunner(60), new SyncScope('c'), ''))
        ->toThrow(InvalidArgumentException::class);
});

it('marks an unknown creation cut off by an outage as Dolibarr being down, a bare 500 not', function (Closure $create, Closure $refExt, bool $down) {
    $http = adolibarrCustomerHttp(['create' => $create, 'ref_ext' => $refExt]);
    $sync = adolibarrCustomerSync($http);

    $e = adolibarrCaught(fn () => $sync->resolve(adolibarrRegistered()));
    expect($e)->toBeInstanceOf(SyncFailure::class)
        ->and($e->errorCode)->toBe('OPERATION_UNKNOWN')
        ->and($e->retryable)->toBeTrue()
        ->and($e->serviceDown)->toBe($down);

    // The next attempt proves the creation by ref_ext; an outage during that check keeps it down.
    $again = adolibarrCaught(fn () => $sync->resolve(adolibarrRegistered()));
    expect($again->errorCode)->toBe('OPERATION_UNKNOWN')
        ->and($again->serviceDown)->toBe($down)
        ->and(adolibarrWrites($http))->toBeLessThanOrEqual(1); // a POST that threw is not recorded
})->with([
    'timeout on the create' => [fn () => throw new Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out'),
        fn () => throw new Illuminate\Http\Client\ConnectionException('cURL error 7: connection refused'), true],
    'gateway down on the create' => [fn () => Factory::response('<html>Bad gateway</html>', 502),
        fn () => Factory::response('', 503, ['Retry-After' => '120']), true],
    'bare 500 on the create' => [fn () => Factory::response('{"error":{"code":500,"message":"boom"}}', 500),
        fn () => Factory::response('{"error":{"code":500,"message":"boom"}}', 500), false],
]);

it('keeps an unreachable Dolibarr on the create as a retryable outage that was not sent', function () {
    $http = adolibarrCustomerHttp(['create' => fn () => throw new Illuminate\Http\Client\ConnectionException('cURL error 7: connection refused')]);

    $e = adolibarrCaught(fn () => adolibarrCustomerSync($http)->resolve(adolibarrRegistered()));

    expect($e->errorCode)->toBe('CONNECTION_UNREACHABLE')
        ->and($e->retryable)->toBeTrue()
        ->and($e->serviceDown)->toBeTrue()
        ->and(DB::table('afina_operations')->where('idempotency_key', 'like', '%/thirdparty/create/%')->value('state'))->toBe('pending');
});
