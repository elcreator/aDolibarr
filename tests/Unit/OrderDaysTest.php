<?php

use Carbon\Carbon;
use Elcreator\aDolibarr\aDolibarrServiceProvider;
use Elcreator\aDolibarr\Connection\DolibarrConnector;
use Elcreator\aDolibarr\Connection\TimeZoneCheck;
use Elcreator\aDolibarr\Console\OrderDaysCommand;
use Elcreator\aDolibarr\Invoices\InvoiceReader;
use Elcreator\aDolibarr\Invoices\InvoiceStore;
use Elcreator\aDolibarr\Invoices\InvoiceTracer;
use Elcreator\aDolibarr\Orders\OrderDays;
use Elcreator\aDolibarr\Orders\OrderExportSettings;
use Elcreator\aDolibarr\Support\DolibarrDay;
use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Setup\SetupChecks;
use Elcreator\aFina\Setup\SetupScope;
use Elcreator\aFina\Setup\SetupStatus;
use Elcreator\aFina\Support\BusinessZone;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

// The day of an order in Dolibarr. Uses the fakes of OrderExportTest.php and InvoiceTraceTest.php.

beforeEach(function () {
    $this->app = adolibarrBoot();
    $this->app->instance(ConnectionRepository::class, new ConnectionRepository(new Crypt(Crypt::generateKey())));
    Carbon::setTestNow('2027-01-02 10:00:00');
    $this->at = static fn (string $createdAt): OrderSnapshot => new OrderSnapshot(...(['createdAt' => $createdAt] + get_object_vars(adolibarrOrder())));
    $this->scope = new SyncScope(ADOLIBARR_INV_CONN, 'live');
    $this->row = static fn (): ?object => DB::table(OrderDays::TABLE)->first();
    $this->connection = fn (array $config = [], string $account = 'main') => $this->app->make(ConnectionRepository::class)
        ->upsert(new ConnectionChange('dolibarr', 'erp', 'live', $account, 'active', ['base_url' => 'https://erp.example.test'] + $config));
    $this->list = function (): string {
        $command = new OrderDaysCommand();
        $output = new BufferedOutput();
        $input = new ArrayInput([], $command->getDefinition());
        $command->setInput($input);
        $command->setOutput(new OutputStyle($input, $output));
        expect($command->handle($this->app))->toBe(0);

        return $output->fetch();
    };
});

afterEach(fn () => Carbon::setTestNow());

it('sends a time that Dolibarr cuts to the day of the order at the shop', function (string $site, string $createdAt, string $day, string $server, ?string $named) {
    AdolibarrTestCore::$config['site_timezone'] = $site;
    $stack = adolibarrOrderStack(new AdolibarrFakeDolibarr());
    $builder = $named === null ? $stack->builder : (fn () => new self($this->products, $this->mappings, $this->scope, OrderExportSettings::forConnection([], ['time_zone' => $named]),
        $this->details, $this->payments))->call($stack->builder);
    $sent = $builder->build(($this->at)($createdAt), 4, 'card')->header['date'];

    // What Dolibarr keeps: the day of the time in the zone of its server.
    expect((new DateTimeImmutable("@{$sent}"))->setTimezone(new DateTimeZone($server))->format('Y-m-d'))->toBe($day);
})->with([
    '1 January 00:30 in Bratislava' => ['Europe/Bratislava', '2026-12-31T23:30:00.000Z', '2027-01-01', 'UTC', null],
    '1 January 00:30 in New York' => ['America/New_York', '2027-01-01T05:30:00.000Z', '2027-01-01', 'America/Los_Angeles', null],
    '31 December 23:30 in New York' => ['America/New_York', '2027-01-01T04:30:00.000Z', '2026-12-31', 'Europe/Bratislava', null],
    '1 January 00:30 in Auckland' => ['Pacific/Auckland', '2026-12-31T11:30:00.000Z', '2027-01-01', 'UTC', null],
    'Dolibarr at UTC+12, zone not set' => ['Europe/Bratislava', '2026-12-31T23:30:00.000Z', '2027-01-01', 'Pacific/Tarawa', null],
    'Dolibarr at UTC-11, zone not set' => ['Europe/Bratislava', '2026-12-31T23:30:00.000Z', '2027-01-01', 'Pacific/Pago_Pago', null],
    'Dolibarr in Auckland' => ['Europe/Bratislava', '2026-12-31T23:30:00.000Z', '2027-01-01', 'Pacific/Auckland', 'Pacific/Auckland'],
    'Dolibarr in Chicago' => ['America/Los_Angeles', '2027-01-01T07:30:00.000Z', '2026-12-31', 'America/Chicago', 'America/Chicago'],
    'the repeated hour, first' => ['Europe/Bratislava', '2026-10-25T00:30:00.000Z', '2026-10-25', 'UTC', null],
    'the repeated hour, second' => ['Europe/Bratislava', '2026-10-25T01:30:00.000Z', '2026-10-25', 'UTC', null],
]);

it('keeps the day and its zone when the order is sent, and sends the same after the website moved', function () {
    AdolibarrTestCore::$config['site_timezone'] = 'Europe/Bratislava';
    $days = new OrderDays();
    $scope = $this->scope;

    expect($days->keep($scope, '1001', '2026-12-31T23:30:00.000Z'))->toBe('2027-01-01');
    AdolibarrTestCore::$config['site_timezone'] = 'America/New_York';
    expect($days->keep($scope, '1001', '2026-12-31T23:30:00.000Z'))->toBe('2027-01-01')
        ->and(($this->row)())->order_on->toBe('2027-01-01')->day_zone->toBe('Europe/Bratislava')->day_zone_from->toBe('recorded')
        ->and(OrderDays::of('2026-12-31T23:30:00.000Z'))->toBe('2026-12-31');
});

it('keeps the day with an export, and the date Dolibarr answers with', function () {
    AdolibarrTestCore::$config['site_timezone'] = 'Europe/Bratislava';
    $dolibarr = new AdolibarrFakeDolibarr();
    $stack = adolibarrOrderStack($dolibarr);
    $stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id()));

    expect(($this->row)())->order_id->toBe('1001')->order_on->toBe('2026-12-06')->day_zone->toBe('Europe/Bratislava')
        ->dolibarr_order_id->toBe('2')->dolibarr_date->toBe('2026-12-06T00:00:00Z');
});

it('exports before its own migration ran', function () {
    DB::getSchemaBuilder()->drop(OrderDays::TABLE);
    $stack = adolibarrOrderStack(new AdolibarrFakeDolibarr());

    expect($stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id()))->kind)->toBe('succeeded');

    $migration = require adolibarrPath('database/migrations/2026_12_26_000001_create_adolibarr_order_days.php');
    $migration->up();
    $migration->up();
    expect(OrderDays::installed())->toBeTrue();
});

it('lists an older order that has another day in Dolibarr, and changes nothing there', function () {
    AdolibarrTestCore::$config['site_timezone'] = 'Europe/Bratislava';
    $connection = ($this->connection)();
    $dolibarr = new AdolibarrFakeInvoices();
    $created = ['1001' => '2026-12-31T23:30:00.000Z', '1002' => '2026-12-31T12:00:00.000Z', '1003' => null];

    foreach (['1001' => '2', '1002' => '3', '1003' => '4'] as $orderId => $id) {
        adolibarrInvoiceExport((string) $orderId, $id, $connection->id());
        $dolibarr->order($id, [], false);
        $dolibarr->orders[$id]['date'] = adolibarrDayAt('2026-12-31', 'UTC');
    }

    $tracer = new InvoiceTracer(new SyncScope($connection->id(), 'live'), new InvoiceReader(adolibarrClient($dolibarr->http())), new ExternalReferenceRepository(), new InvoiceStore(),
        created: static fn (string $id): ?string => $created[$id]);
    $tracer->poll(10, 100);

    // The shop cannot tell the time of 1003: nothing is guessed.
    expect(DB::table(OrderDays::TABLE)->pluck('day_zone_from', 'order_id')->all())->toBe(['1001' => 'assumed', '1002' => 'assumed'])
        ->and(array_unique($dolibarr->requests))->toBe(['orders/2', 'orders/3', 'orders/4']);

    $out = ($this->list)();
    expect($out)->toContain('order 1001 is of 2027-01-01 in Europe/Bratislava (time zone assumed) and of 2026-12-31 in Dolibarr (id 2)')
        ->toContain('1 orders have another day')->toContain('the time zone of Dolibarr is not set')->not->toContain('order 1002');

    // Corrected in Dolibarr and read again, it leaves the list.
    $dolibarr->orders['2']['date'] = adolibarrDayAt('2027-01-01', 'UTC');
    $tracer->trace('1001');
    expect(($this->list)())->toContain('no order read so far has another day');
});

function adolibarrDayAt(string $day, string $zone): int
{
    return (new DateTimeImmutable("{$day} 00:00:00", new DateTimeZone($zone)))->getTimestamp();
}

it('reads the day Dolibarr shows without a zone for servers from UTC-11 to UTC+12', function (string $server) {
    expect(DolibarrDay::told(gmdate('Y-m-d\TH:i:s\Z', adolibarrDayAt('2027-01-01', $server)), null))->toBe('2027-01-01');
})->with(['Pacific/Pago_Pago', 'America/New_York', 'UTC', 'Europe/Bratislava', 'Asia/Tokyo', 'Pacific/Fiji']);

it('takes only the name of a time zone for the connection', function (string $zone, bool $ok) {
    expect(isset(DolibarrConnector::validateSettings(['base_url' => 'https://erp.example.test', 'time_zone' => $zone], 'live')['time_zone']))->toBe(!$ok)
        ->and(DolibarrDay::zone(['time_zone' => $zone]))->toBe($ok && $zone !== '' ? trim($zone) : null);
})->with([
    ['', true], ['America/Chicago', true], [' Europe/Bratislava ', true], ['UTC', true],
    ['+02:00', false], ['CET', false], ['Texas', false], ['europe/bratislava', false],
]);

it('shows on the readiness page whether the time zone of Dolibarr is set', function () {
    $this->app->singleton(ConnectorRegistry::class);
    $this->app->singleton(SetupChecks::class);
    (new aDolibarrServiceProvider($this->app))->register();
    $check = $this->app->make(SetupChecks::class)->get(TimeZoneCheck::KEY);
    $connection = ($this->connection)();

    expect($check->scopes())->toHaveCount(1);
    $result = $check->run(SetupScope::connection($connection));
    expect($result->status)->toBe(SetupStatus::ATTENTION)->and($result->findings[0]->code)->toBe('time_zone_missing')->and($result->findings[0]->continues)->toBeTrue();

    $named = ($this->connection)(['time_zone' => 'America/Chicago'], 'texas');
    expect($check->run(SetupScope::connection($named)))->status->toBe(SetupStatus::PASSED)->params->toBe(['zone' => 'America/Chicago']);
});

/** Exports order 1001 placed at a time, with a Dolibarr that names its zone; gives the time sent. */
function adolibarrExportPlaced(string $createdAt, string $dolibarrZone): int
{
    $sent = null;
    $dolibarr = new AdolibarrFakeDolibarr();
    $dolibarr->intercept = static function (string $path, \Illuminate\Http\Client\Request $request) use (&$sent) {
        $sent ??= $request->method() === 'POST' ? $request->data()['date'] ?? null : null;

        return null;
    };
    $stack = adolibarrOrderStack($dolibarr);
    (function () use ($dolibarrZone) {
        $this->settings = OrderExportSettings::forConnection([], ['time_zone' => $dolibarrZone]);
    })->bindTo($stack->builder, $stack->builder::class)();
    $stack->shop->orders['1001'] = new OrderSnapshot(...(['createdAt' => $createdAt] + get_object_vars(adolibarrOrder())));
    expect($stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id()))->kind)->toBe('succeeded');

    return (int) $sent;
}

function adolibarrDayIn(int $time, string $zone): string
{
    return (new DateTimeImmutable("@{$time}"))->setTimezone(new DateTimeZone($zone))->format('Y-m-d');
}

it('dates a new order in the time zone of the business, with the website and Dolibarr elsewhere', function (string $createdAt, string $day) {
    AdolibarrTestCore::$config['site_timezone'] = 'Europe/Bratislava';
    adolibarrBusinessZone('America/Los_Angeles');
    $sent = adolibarrExportPlaced($createdAt, 'America/Chicago');

    expect(adolibarrDayIn($sent, 'America/Chicago'))->toBe($day)
        ->and(($this->row)())->order_on->toBe($day)->day_zone->toBe('America/Los_Angeles')->day_zone_from->toBe('recorded');
})->with([
    // 1 January in Bratislava and Chicago already.
    '31 December 23:30 of the business' => ['2027-01-01T07:30:00.000Z', '2026-12-31'],
    '1 January 00:30 of the business' => ['2027-01-01T08:30:00.000Z', '2027-01-01'],
    '1 January 00:30 of the website' => ['2026-12-31T23:30:00.000Z', '2026-12-31'],
    'the repeated hour, first' => ['2026-11-01T08:30:00.000Z', '2026-11-01'],
    'the repeated hour, second' => ['2026-11-01T09:30:00.000Z', '2026-11-01'],
]);

it('dates an order at the website as before while the business has no time zone', function () {
    class_exists(BusinessZone::class) && adolibarrBusinessZone(null);
    AdolibarrTestCore::$config['site_timezone'] = 'Europe/Bratislava';
    $sent = adolibarrExportPlaced('2026-12-31T23:30:00.000Z', 'America/Chicago');

    expect(gmdate('Y-m-d H:i', $sent))->toBe('2027-01-01 11:30')
        ->and(($this->row)())->order_on->toBe('2027-01-01')->day_zone->toBe('Europe/Bratislava')->day_zone_from->toBe('recorded');
});

it('sends an order that was prepared with the same day after the settings changed, and a new one with another', function () {
    AdolibarrTestCore::$config['site_timezone'] = 'Europe/Bratislava';
    adolibarrBusinessZone('America/Los_Angeles');
    $days = new OrderDays();
    expect($days->keep($this->scope, '1001', '2027-01-01T07:30:00.000Z'))->toBe('2026-12-31');

    foreach (['Pacific/Auckland', null] as $zone) {
        adolibarrBusinessZone($zone);
        AdolibarrTestCore::$config['site_timezone'] = 'America/New_York';
        expect($days->keep($this->scope, '1001', '2027-01-01T07:30:00.000Z'))->toBe('2026-12-31')
            ->and(($this->row)())->day_zone->toBe('America/Los_Angeles');
    }

    expect($days->keep($this->scope, '1002', '2027-01-01T07:30:00.000Z'))->toBe('2027-01-01');
});

it('takes an order sent before days were kept at the website, not at the business', function () {
    AdolibarrTestCore::$config['site_timezone'] = 'Europe/Bratislava';
    adolibarrBusinessZone('America/Los_Angeles');
    (new OrderDays())->seen($this->scope, '1001', '2', '2027-01-01T00:00:00Z', static fn (): string => '2027-01-01T07:30:00.000Z');

    expect(($this->row)())->order_on->toBe('2027-01-01')->day_zone->toBe('Europe/Bratislava')->day_zone_from->toBe('assumed');
});

it('follows no setting while the day cannot be kept', function () {
    AdolibarrTestCore::$config['site_timezone'] = 'Europe/Bratislava';
    adolibarrBusinessZone('America/Los_Angeles');
    DB::getSchemaBuilder()->drop(OrderDays::TABLE);

    expect((new OrderDays())->keep($this->scope, '1001', '2027-01-01T07:30:00.000Z'))->toBe('2027-01-01')->and(OrderDays::zone())->toBe('Europe/Bratislava');
});

it('tells the setup check the time zone orders are dated in, not that of Dolibarr', function () {
    AdolibarrTestCore::$config['site_timezone'] = 'Europe/Bratislava';
    adolibarrBusinessZone('America/Los_Angeles');
    $this->app->singleton(ConnectorRegistry::class);
    $this->app->singleton(SetupChecks::class);
    (new aDolibarrServiceProvider($this->app))->register();
    $checks = $this->app->make(SetupChecks::class);
    // Registered twice, it describes the connection once.
    (new aDolibarrServiceProvider($this->app))->register();
    $connection = ($this->connection)(['time_zone' => 'America/Chicago']);

    expect($checks->described($connection)->booksZone)->toBe('America/Los_Angeles');
    adolibarrBusinessZone(null);
    expect($checks->described($connection))->booksZone->toBe('Europe/Bratislava')->mappings->toBeNull();
});
