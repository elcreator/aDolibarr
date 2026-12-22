<?php

require_once __DIR__ . '/../mcp.php';
require_once __DIR__ . '/../reconciliation.php';

use Carbon\Carbon;
use Elcreator\aDolibarr\aDolibarrServiceProvider;
use Elcreator\aDolibarr\Console\RecheckCommand;
use Elcreator\aDolibarr\KernelSupport;
use Elcreator\aDolibarr\Mcp\Tools\OrderRecheckTool;
use Elcreator\aDolibarr\Mcp\Tools\OrderTool;
use Elcreator\aDolibarr\Orders\OrderExporter;
use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Reconciliation\Classification;
use Elcreator\aFina\Reconciliation\EntityIdentity;
use Elcreator\aFina\Reconciliation\Reconciliation;
use Elcreator\aFina\Reconciliation\ReconciliationReviews;
use Elcreator\aFina\Reconciliation\ReconciliationSources;
use Elcreator\aFina\Reconciliation\ScanRequest;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Console\OutputStyle;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

// The command and the tool as the provider wires them, with one Dolibarr per connection. Uses the fakes of OrderExportTest.php.

beforeEach(function () {
    $this->app = adolibarrMcpBoot();
    adolibarrBindReconciliation($this->app);
    Carbon::setTestNow('2026-12-06 10:10:00');
    $shop = new AdolibarrFakeShop();
    $shop->orders['1001'] = adolibarrOrder();
    $this->app->instance(OrderProviderInterface::class, $shop);

    // A completed export, for its reference.
    $stack = adolibarrOrderStack(new AdolibarrFakeDolibarr());
    $stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id()));
    $this->meta = json_decode(adolibarrOrderBinding()->metadata, true);
    DB::table('afina_external_refs')->delete();

    $this->servers = [];
    $this->app->instance(Factory::class, adolibarrHttp(['*' => function (Request $r) {
        $server = $this->servers[parse_url($r->url(), PHP_URL_HOST)];

        return (fn () => $this->answer($r))->call($server);
    }]));
    (new aDolibarrServiceProvider($this->app))->register();

    // A connection with its own Dolibarr, in which shop order 1001 is order 2.
    $this->connect = function (string $account, string $status = 'active', string $environment = 'live'): object {
        $connections = $this->app->make(ConnectionRepository::class);
        $connection = $connections->upsert(new ConnectionChange('dolibarr', 'erp', $environment, $account, $status, ['base_url' => "https://{$account}-{$environment}.example.test"]));
        $connection = $connections->replaceCredentials($connection->id(), 0, ['api_key' => 'test-key']);
        $dolibarr = $this->servers["{$account}-{$environment}.example.test"] = new AdolibarrFakeDolibarr();
        $dolibarr->exists = $dolibarr->validated = true;
        (new ExternalReferenceRepository())->attach(new ReferenceBinding(SyncScope::forConnection($connection, [])->reference(OrderExporter::ENTITY, 'order', '1001'), '2', $this->meta));

        return (object) ['id' => $connection->id(), 'dolibarr' => $dolibarr, 'list' => AdolibarrOrderList::on($dolibarr)];
    };
    $this->run = function (array $options = []): array {
        $command = new RecheckCommand();
        $output = new BufferedOutput();
        $input = new ArrayInput($options, $command->getDefinition());
        $command->setInput($input);
        $command->setOutput(new OutputStyle($input, $output));

        return [$command->handle($this->app), trim($output->fetch())];
    };
});

afterEach(function () {
    Carbon::setTestNow();
    $_SESSION = [];
    AdolibarrTestCore::$loginUserId = 0;
    AdolibarrTestCore::$permissions = [];
});

it('checks every active connection on its own; one that fails holds up no other', function () {
    $down = ($this->connect)('down');
    $acme = ($this->connect)('acme');
    $beta = ($this->connect)('beta');
    $paused = ($this->connect)('paused', 'paused');
    $down->list->list = fn () => AdolibarrOrderList::error(503);
    $beta->dolibarr->cancelled = true;

    [$code, $output] = ($this->run)();

    expect($code)->toBe(1)
        ->and($output)->toContain('[adolibarr:recheck] down live: ')
        ->and($output)->toContain('[adolibarr:recheck] acme live: 1 checked')
        ->and($output)->toContain('[adolibarr:recheck] beta live: 1 checked, 1 with something new')
        ->and($output)->not->toContain('paused')
        ->and($output)->not->toContain('test-key')
        ->and($paused->dolibarr->requests)->toBe(0)
        // The same order id in both: only the one that was cancelled is asked about.
        ->and(adolibarrRecord('2', $acme->id)->reviewCode)->toBeNull()
        ->and(adolibarrRecord('2', $acme->id)->classification)->toBe(Classification::UNCHANGED)
        ->and(adolibarrRecord('2', $beta->id)->reviewCode)->toBe(Reconciliation::EXTERNAL_CHANGE)
        ->and(adolibarrRecord('2', $paused->id))->toBeNull();

    $down->list->list = null;
    expect(($this->run)(['connection' => 'down'])[0])->toBe(0)
        ->and(adolibarrRecord('2', $down->id)->reviewCode)->toBeNull();
});

it('keeps the live and the test environment of one account apart', function () {
    $live = ($this->connect)('acme');
    $test = ($this->connect)('acme', 'active', 'test');
    $test->dolibarr->cancelled = true;

    [$code, $output] = ($this->run)(['connection' => 'acme']);

    expect($code)->toBe(0)
        ->and($output)->toContain('acme live: 1 checked')
        ->and($output)->toContain('acme test: 1 checked')
        ->and(adolibarrRecord('2', $live->id)->reviewCode)->toBeNull()
        ->and(adolibarrRecord('2', $test->id, 'test')->reviewCode)->toBe(Reconciliation::EXTERNAL_CHANGE)
        ->and(adolibarrRecord('2', $test->id))->toBeNull();

    // A connection asked for in the other environment is not read.
    $requests = $test->dolibarr->requests;
    $source = $this->app->make(ReconciliationSources::class)->get('dolibarr');
    expect(fn () => $source->readExternal(new EntityIdentity('dolibarr', 'live', OrderExporter::ENTITY, '2', $test->id)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $source->scan(new ScanRequest('dolibarr', 'live', OrderExporter::ENTITY, $test->id)))->toThrow(InvalidArgumentException::class)
        ->and($test->dolibarr->requests)->toBe($requests);
});

it('reads one order on request and says what came of it', function () {
    $acme = ($this->connect)('acme');

    $invoices = PHP_EOL . '[adolibarr:recheck] acme live: order 1001 invoices: pending, 0 found.';

    expect(($this->run)(['connection' => $acme->id, '--order' => '1001']))->toBe([0, '[adolibarr:recheck] acme live: order 1001: unchanged.' . $invoices]);

    $acme->dolibarr->cancelled = true;
    expect(($this->run)(['--order' => '1001']))->toBe([0, '[adolibarr:recheck] acme live: order 1001: external_only; a person has to decide (RECONCILE_EXTERNAL_CHANGE).' . $invoices]);

    $acme->list->read = fn () => AdolibarrOrderList::error(403);
    [$code, $output] = ($this->run)(['--order' => '1001']);
    expect($code)->toBe(1)->and($output)->toContain('not compared (unreadable, forbidden)');

    expect(($this->run)(['--order' => '4711']))->toBe([1, '[adolibarr:recheck] acme live: order 4711 has no completed export.'])
        ->and(($this->run)(['connection' => 'nobody']))->toBe([1, '[adolibarr:recheck] no active Dolibarr connection nobody.']);
});

it('has nothing to do without a connection or an export, and refuses an aFina that is too old', function () {
    expect(($this->run)())->toBe([0, '']);

    ($this->connect)('acme');
    DB::table('afina_external_refs')->delete();
    expect(($this->run)())->toBe([0, '[adolibarr:recheck] acme live: no completed export to check.']);

    $this->app->instance(KernelSupport::class, new KernelSupport([['No\Such\Kernel', 'method']]));
    [$code, $output] = ($this->run)();
    expect($code)->toBe(1)->and($output)->toContain('No\Such\Kernel');
});

it('stops at the configured bounds and goes on in the next run', function () {
    $acme = ($this->connect)('acme');
    $this->app['config']->set('cms.settings.aDolibarr.recheck.max_pages', 1);

    expect(($this->run)()[1])->toContain('stopped early (max_pages), the next run goes on.');
    ($this->run)();
    expect($acme->list->filters[1])->toContain('(t.rowid:>:2)');
});

it('adds one entry to the scheduler, none when it is switched off, and asks no database for it', function (mixed $minutes, ?string $expression) {
    $this->app->singleton(Schedule::class, static fn () => new Schedule('UTC'));
    $this->app->bind(Illuminate\Console\Scheduling\EventMutex::class, static fn () => new class implements Illuminate\Console\Scheduling\EventMutex {
        public function create(Illuminate\Console\Scheduling\Event $event)
        {
            return true;
        }

        public function exists(Illuminate\Console\Scheduling\Event $event)
        {
            return false;
        }

        public function forget(Illuminate\Console\Scheduling\Event $event)
        {
        }
    });
    $this->app->bind(Illuminate\Console\Scheduling\SchedulingMutex::class, static fn () => new class implements Illuminate\Console\Scheduling\SchedulingMutex {
        public function create(Illuminate\Console\Scheduling\Event $event, DateTimeInterface $time)
        {
            return true;
        }

        public function exists(Illuminate\Console\Scheduling\Event $event, DateTimeInterface $time)
        {
            return false;
        }
    });
    $minutes === null || $this->app['config']->set('cms.settings.aDolibarr.recheck.interval_minutes', $minutes);
    DB::enableQueryLog();
    $provider = new aDolibarrServiceProvider($this->app);
    $provider->boot();
    $provider->boot();
    $events = array_values(array_filter($this->app->make(Schedule::class)->events(), static fn ($event) => str_contains((string) $event->command, RecheckCommand::NAME)));

    expect(array_map(static fn ($event) => $event->expression, $events))->toBe($expression === null ? [] : [$expression])
        ->and(DB::getQueryLog())->toBe([]);
})->with([
    'by default' => [null, '*/15 * * * *'],
    'every five minutes' => [5, '*/5 * * * *'],
    'off' => [0, null],
]);

it('gives aFina one source for Dolibarr, which reads no order of a connection that is not in use', function () {
    $sources = $this->app->make(ReconciliationSources::class);
    $source = $sources->get('dolibarr');
    (new aDolibarrServiceProvider($this->app))->register();
    expect($source)->not->toBeNull()->and($sources->get('dolibarr'))->toBe($source);

    $acme = ($this->connect)('acme');
    $acme->dolibarr->cancelled = true;
    ($this->run)();
    $requests = $acme->dolibarr->requests;
    $this->app->make(ConnectionRepository::class)->upsert(new ConnectionChange('dolibarr', 'erp', 'live', 'acme', 'disabled', ['base_url' => 'https://acme-live.example.test'],
        expectedRevision: $this->app->make(ConnectionRepository::class)->get($acme->id)->configRevision()));
    $reviews = $this->app->make(ReconciliationReviews::class);
    $acme->dolibarr->cancelled = false;
    try {
        $reviews->resolveWithInputs($reviews->open(1)[0]->id, ReconciliationReviews::RECHECK, 'manager:5', '', []);
    } catch (Throwable) {
        // However aFina reports it.
    }

    expect($acme->dolibarr->requests)->toBe($requests)
        ->and($reviews->openCount())->toBe(1);
});

// ---------------------------------------------------------------- MCP

it('rechecks one order for an agent and shows in adolibarr.order where it stands, without any value', function () {
    $acme = ($this->connect)('acme');
    $args = ['connection' => $acme->id, 'order' => '1001'];
    expect(adolibarrMcpCall(OrderTool::class, $args)['data']['reconciliation'])->toBeNull();

    $acme->dolibarr->tamper = static fn (array $o) => ['socid' => '98765'] + $o;
    $answer = adolibarrMcpCall(OrderRecheckTool::class, $args);
    $seen = $answer['data']['reconciliation'];

    expect($answer['data'])->toMatchArray(['order' => '1001', 'connection_id' => $acme->id, 'outcome' => 'compared'])
        ->and($seen)->toMatchArray(['classification' => Classification::EXTERNAL_ONLY, 'review' => Reconciliation::EXTERNAL_CHANGE, 'failure' => null])
        ->and(array_keys($seen['fields']))->toBe(['thirdparty'])
        ->and($answer['json'])->not->toContain('98765')
        ->and(adolibarrMcpCall(OrderTool::class, $args)['data']['reconciliation']['review'])->toBe(Reconciliation::EXTERNAL_CHANGE);

    $acme->dolibarr->tamper = null;
    expect(adolibarrMcpCall(OrderRecheckTool::class, $args)['data']['reconciliation']['review'])->toBeNull()
        ->and(array_filter($acme->dolibarr->routes, static fn (string $route) => !str_starts_with($route, 'GET ')))->toBe([])
        ->and(adolibarrMcpCall(OrderRecheckTool::class, ['order' => '4711'] + $args)['data']['error'])->toBe('not_found');

    $paused = ($this->connect)('paused', 'paused');
    expect(adolibarrMcpCall(OrderRecheckTool::class, ['connection' => $paused->id] + $args)['data']['error'])->toBe('afina.conflict')
        ->and($paused->dolibarr->requests)->toBe(0);

    adolibarrMcpAs(7, [Permissions::VIEW]);
    $requests = $acme->dolibarr->requests;
    expect(adolibarrMcpCall(OrderRecheckTool::class, $args)['data']['error'])->toBe('forbidden')
        ->and($acme->dolibarr->requests)->toBe($requests);
});
