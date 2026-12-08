<?php

require_once __DIR__ . '/../mcp.php';

use Carbon\Carbon;
use Elcreator\aDolibarr\aDolibarrServiceProvider;
use Elcreator\aDolibarr\Connection\DolibarrConnector;
use Elcreator\aDolibarr\KernelSupport;
use Elcreator\aDolibarr\Mcp\ADolibarrTool;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Events\SubscriptionRegistry;

/** What an aFina from before K39 lacks, as a requirement the installed one cannot meet. */
function adolibarrOldKernel(): KernelSupport
{
    return new KernelSupport([[ConnectionRepository::class, 'installedBeforeK39'], ['Elcreator\aFina\Delivery\NoSuchQueries', null]]);
}

/** A logger that keeps the errors. */
function adolibarrErrorLog(): object
{
    return new class {
        public array $errors = [];

        public function error(string $message, array $context = []): void
        {
            $this->errors[] = $message;
        }
    };
}

beforeEach(function () {
    $this->app = adolibarrMcpBoot();
    $this->connection = adolibarrMcpConnection();
    $this->dolibarr = new AdolibarrMcpDolibarr();
    $this->app->instance(Illuminate\Http\Client\Factory::class, $this->dolibarr->http);
    $this->args = ['connection' => $this->connection->id()];
});

afterEach(function () {
    Carbon::setTestNow();
    $_SESSION = [];
    AdolibarrTestCore::$loginUserId = 0;
    AdolibarrTestCore::$permissions = [];
});

it('finds every kernel API it needs in this aFina', function () {
    expect((new KernelSupport())->missing())->toBe([]);
});

it('names a missing class, method or parameter of the kernel', function () {
    $support = new KernelSupport([
        ['Elcreator\aFina\Delivery\NoSuchQueries', null],
        [ConnectionRepository::class, 'noSuchMethod'],
        [DeliveryOutcome::class, 'park', 'noSuchParameter'],
        [DeliveryOutcome::class, 'park', 'remedy'],
    ]);

    expect($support->missing())->toBe(['Elcreator\aFina\Delivery\NoSuchQueries', 'Elcreator\aFina\Connections\ConnectionRepository::noSuchMethod()',
        'Elcreator\aFina\Delivery\DeliveryOutcome::park($noSuchParameter)'])
        ->and($support->message())->toContain(KernelSupport::MINIMUM)->toContain('ConnectionRepository::noSuchMethod()');
});

it('registers no consumer on an aFina without the kernel APIs and logs one error naming the minimum aFina', function () {
    $this->app->instance(KernelSupport::class, adolibarrOldKernel());
    $log = adolibarrErrorLog();
    $this->app->instance('log', $log);

    (new aDolibarrServiceProvider($this->app))->register();
    $registry = $this->app->make(SubscriptionRegistry::class);

    expect($registry->handledConsumers())->toBe([])
        ->and($log->errors)->toHaveCount(1)
        ->and($log->errors[0])->toContain('K37')->toContain('K39')->toContain('ConnectionRepository::installedBeforeK39()')
        ->and($log->errors[0])->toContain('not registered');
});

it('says in adolibarr.status that aFina is too old, and refuses the tools that read kernel state', function () {
    $this->app->instance(KernelSupport::class, adolibarrOldKernel());
    adolibarrMcpWire($this->app, $this->dolibarr->http);

    $status = ADolibarrTool::operations()->status($this->args);

    expect($status['kernel'])->toBe(['supported' => false, 'minimum' => KernelSupport::MINIMUM,
        'missing' => ['Elcreator\aFina\Connections\ConnectionRepository::installedBeforeK39()', 'Elcreator\aFina\Delivery\NoSuchQueries']])
        ->and($status['consumer'])->toBe(['id' => $status['consumer']['id'], 'registered' => false, 'pause' => null, 'deliveries' => null])
        ->and($status['connection']['id'])->toBe($this->connection->id());

    foreach (['unmapped' => [], 'order' => ['order' => '1001'], 'exportRetry' => ['order' => '1001', 'reason' => 'x']] as $operation => $args) {
        $e = adolibarrCaught(fn () => ADolibarrTool::operations()->{$operation}($this->args + $args));

        expect($e)->toBeInstanceOf(AdminFailure::class)
            ->and($e->error)->toBe('adolibarr.afina_too_old', $operation)
            ->and($e->extra['minimum'])->toBe(KernelSupport::MINIMUM);
    }
});

it('reports a too old aFina as a failed step of Test connection', function () {
    $repo = $this->app->make(ConnectionRepository::class);

    $old = (new DolibarrConnector($repo, adolibarrHttp(['*' => fn () => adolibarrReplay('status')]), kernel: adolibarrOldKernel()))->health($this->connection);
    $current = (new DolibarrConnector($repo, adolibarrHttp(['*' => fn () => adolibarrReplay('status')])))->health($this->connection);

    expect($old['status'])->toBe('error')
        ->and($old['steps'][0])->toMatchArray(['id' => 'kernel', 'status' => 'fail', 'code' => 'AFINA_TOO_OLD', 'message_key' => 'aDolibarr::global.error_afina_too_old'])
        ->and($old['steps'][0]['replace']['missing'])->toContain('ConnectionRepository::installedBeforeK39()')
        ->and(array_column($current['steps'], 'id'))->not->toContain('kernel');
});
