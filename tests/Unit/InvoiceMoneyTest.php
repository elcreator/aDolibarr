<?php

use Carbon\Carbon;
use Elcreator\aDolibarr\aDolibarrServiceProvider;
use Elcreator\aDolibarr\Invoices\InvoiceReader;
use Elcreator\aDolibarr\Invoices\InvoiceStore;
use Elcreator\aDolibarr\Invoices\InvoiceTracer;
use Elcreator\aDolibarr\Invoices\MoneyReporter;
use Elcreator\aDolibarr\Orders\OrderExporter;
use Elcreator\aDolibarr\Orders\OrderExportSettings;
use Elcreator\aDolibarr\Reconciliation\OrderAccess;
use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFina\Finance\External\ExternalMovement;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceQuery;
use Illuminate\Support\Facades\DB;

// The payments and credit notes of an order's invoices, reported to aFina's money ledger. Uses the fakes of InvoiceTraceTest.php and OrderExportTest.php.

beforeEach(function () {
    MoneyReporter::supported() || $this->markTestSkipped('The money ledger needs aFina 0.1.82.');
    $this->app = adolibarrBoot();
    Carbon::setTestNow('2026-12-22 10:00:00');
    $this->dolibarr = new AdolibarrFakeInvoices();
    $this->app->instance('app', $this->app);
    $this->app->singleton(SubscriptionRegistry::class);
    $this->app->singleton(EventPublisher::class, fn ($app) => new OutboxPublisher($app->make(SubscriptionRegistry::class), 'local'));
    $this->app->singleton(ProviderRegistry::class);
    $this->app->make(ProviderRegistry::class)->registerInternalSource(MoneyReporter::SOURCE);
    $this->ledger = $this->app->make(ExternalMoneyLedger::class);
    // Shop totals in minor units by order id; an order that is not here cannot be read.
    $this->due = ['1001' => 10000, '1002' => 5000];
    $this->tracer = function (string $currency = 'EUR', ?bool $detaches = null, ?bool $daily = null, ?string $zone = null): InvoiceTracer {
        $shop = fn (string $id) => isset($this->due[$id]) ? ['source' => 'scommerce', 'total' => new Money($this->due[$id], $currency)] : null;

        return new InvoiceTracer(new SyncScope(ADOLIBARR_INV_CONN, 'live'), new InvoiceReader(adolibarrClient($this->dolibarr->http())), new ExternalReferenceRepository(),
            new InvoiceStore(), detaches: $detaches, money: new MoneyReporter($this->ledger, new ExternalReferenceRepository(), $shop, $daily, $zone));
    };
    // The website's time zone, the time now (UTC) and a payment of the whole order with this date in Dolibarr.
    $this->paidOn = function (string $zone, string $now, mixed $date): void {
        AdolibarrTestCore::$config['site_timezone'] = $zone;
        Carbon::setTestNow(Carbon::parse($now, 'UTC'));
        $this->dolibarr->payments['10'] = [adolibarrPay('100.00000000', 'PAY-D', 'VIR', $date)];
    };
    $this->money = fn (): ?object => DB::table(ExternalMoneyLedger::TABLE)->first();
    $this->movements = fn (): array => DB::table(ExternalMoneyLedger::TABLE)->orderBy('id')->get(['kind', 'remote_id', 'allocation_id', 'amount_minor', 'state', 'code', 'source'])
        ->map(static fn ($row) => (array) $row)->all();
    $this->events = fn (): int => DB::table(ExternalMoneyLedger::EVENTS)->count();

    // Order 1001 with one open invoice of its whole total.
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['10']);
    $this->dolibarr->invoice('10', '100.00000000', ['2'], '100.00000000');
});

afterEach(fn () => Carbon::setTestNow());

function adolibarrPay(string $amount, ?string $ref, ?string $type = 'VIR', mixed $date = '2026-12-07 23:30:00'): array
{
    return ['amount' => $amount, 'type' => $type, 'date' => $date, 'num' => '', 'ref' => $ref, 'ref_ext' => null, 'fk_bank_line' => '5'];
}

it('reports a partial payment and a credit note once, and withdraws what a complete list no longer shows', function () {
    $this->dolibarr->invoice('12', '0', [], '0', 1, ['type' => '2', 'fk_facture_source' => '10', 'total_ttc' => '-20.00000000']);
    $this->dolibarr->payments['10'] = [adolibarrPay('40.00000000', 'PAY2612-0001')];
    $tracer = ($this->tracer)();
    $tracer->trace('1001');
    $first = ($this->movements)();

    expect($first)->toHaveCount(2)
        ->and($first[0])->toBe(['kind' => 'payment', 'remote_id' => 'PAY2612-0001', 'allocation_id' => '10', 'amount_minor' => 4000, 'state' => 'review',
            'code' => 'EXTERNAL_MONEY_PARTIAL', 'source' => 'dolibarr'])
        ->and($first[1])->toMatchArray(['kind' => 'credit', 'remote_id' => '12', 'allocation_id' => '10', 'amount_minor' => 2000, 'state' => 'review']);

    // The same reading again adds nothing.
    $events = ($this->events)();
    $tracer->trace('1001');
    expect(($this->movements)())->toBe($first)->and(($this->events)())->toBe($events);

    // The payment list cannot be read, then lists a payment without its ref: neither says that the payment is gone.
    foreach ([500, [adolibarrPay('40.00000000', null)]] as $answer) {
        $this->dolibarr->payments['10'] = $answer;
        $tracer->trace('1001');
        expect(array_column(($this->movements)(), 'state'))->toBe(['review', 'review']);
    }

    // The accountant removed the payment and abandoned the credit note: withdrawn once.
    $this->dolibarr->payments['10'] = [];
    $this->dolibarr->invoices['12']['status'] = '3';
    $tracer->trace('1001');
    $events = ($this->events)();
    $tracer->trace('1001');

    expect(array_column(($this->movements)(), 'state'))->toBe(['deallocated', 'reversed'])
        ->and(($this->events)())->toBe($events)
        ->and(DB::table(MoneyReporter::TABLE)->count())->toBe(0);
});

it('counts a payment of what the order owes for it, with its day and method', function () {
    $this->dolibarr->payments['10'] = [adolibarrPay('100.00000000', 'PAY2612-0002')];
    ($this->tracer)()->trace('1001');
    $row = DB::table(ExternalMoneyLedger::TABLE)->first();

    expect($row->state)->toBe('adopted')->and($row->order_local_id)->toBe('1001')->and($row->method_code)->toBe('bank_transfer')
        ->and(substr((string) $row->occurred_at, 0, 10))->toBe('2026-12-07')
        ->and($this->ledger->position(new OrderIdentity('live', 'scommerce', '1001'), 'EUR', 10000)->openMinor)->toBe(0)
        ->and(DB::table('afina_payments')->value('provider'))->toBe('dolibarr');
});

it('keeps a credit note out of the cash', function () {
    $this->dolibarr->invoice('12', '0', [], '0', 1, ['type' => '2', 'fk_facture_source' => '10', 'total_ttc' => '-100.00000000']);
    ($this->tracer)()->trace('1001');
    $position = $this->ledger->position(new OrderIdentity('live', 'scommerce', '1001'), 'EUR', 10000);

    expect($position->creditMinor)->toBe(10000)->and($position->cashMinor)->toBe(0)->and(DB::table('afina_payments')->count())->toBe(0);
});

it('takes a payment type it does not know as other, never cash, and adds up the rows of one payment', function () {
    $this->dolibarr->payments['10'] = [adolibarrPay('30.00000000', 'PAY-1', 'PPL'), adolibarrPay('10.00000000', 'PAY-1', 'PPL'), adolibarrPay('5.00000000', 'PAY-2', 'LIQ'),
        adolibarrPay('-5.00000000', 'PAY-3')];
    ($this->tracer)()->trace('1001');

    expect(DB::table(ExternalMoneyLedger::TABLE)->orderBy('id')->get(['remote_id', 'amount_minor', 'method_code'])->map(static fn ($r) => array_values((array) $r))->all())
        ->toBe([['PAY-1', 4000, 'other'], ['PAY-2', 500, 'cash']]);
});

it('does not report a credit note, deposit or excess the invoice absorbed as a payment', function (string $type) {
    // The shape of Dolibarr 20.0.4 for a discount in the payment list: no ref_ext and no bank line.
    $this->dolibarr->payments['10'] = [['amount' => '20.00000000', 'type' => $type, 'date' => '2026-12-07 10:00:00', 'num' => '', 'ref' => 'AV2612-0001']];
    $this->dolibarr->invoice('12', '0', [], '0', 2, ['type' => '2', 'fk_facture_source' => '10', 'ref' => 'AV2612-0001', 'total_ttc' => '-20.00000000']);
    ($this->tracer)()->trace('1001');

    expect(array_map(static fn (array $m) => [$m['kind'], $m['remote_id'], $m['amount_minor']], ($this->movements)()))->toBe([['credit', '12', 2000]]);
})->with(['(CREDIT_NOTE)', '(DEPOSIT)', '(EXCESS RECEIVED)', '(EXCESS RECEIVED) (1)']);

it('reports a consolidated invoice only once every order Dolibarr lists for it is bound, for a person to choose', function () {
    adolibarrInvoiceExport('1002', '3');
    $this->dolibarr->order('3', ['10']);
    $this->dolibarr->invoice('10', '150.00000000', ['2', '3'], '0', 2);
    $this->dolibarr->payments['10'] = [adolibarrPay('100.00000000', 'PAY2612-0007')];
    $tracer = ($this->tracer)();
    $tracer->trace('1001');

    // It fits the first order exactly, but the second one is not bound yet.
    expect(($this->movements)())->toBe([]);

    $tracer->trace('1002');
    $candidates = array_column(json_decode((string) DB::table(ExternalMoneyLedger::TABLE)->value('candidates'), true), 'id');
    sort($candidates);

    expect(($this->movements)())->toHaveCount(1)->and(($this->movements)()[0]['code'])->toBe('EXTERNAL_MONEY_AMBIGUOUS')->and($candidates)->toBe(['1001', '1002']);
});

it('reports nothing while Dolibarr does not say which orders the invoice has, or lists one that was never exported', function (mixed $linked) {
    $this->dolibarr->payments['10'] = [adolibarrPay('100.00000000', 'PAY2612-0002')];
    $this->dolibarr->invoices['10']['linkedObjectsIds'] = $linked;
    ($this->tracer)()->trace('1001');

    expect(($this->movements)())->toBe([]);
})->with(['not said' => [null], 'no list' => [['commande' => '2']], 'an order of its own' => [['commande' => ['1' => '2', '2' => '99']]]]);

it('reports an invoice a manager linked, which lists no order', function () {
    $this->dolibarr->order('2', []);
    $this->dolibarr->invoices['10']['linkedObjectsIds'] = [];
    $this->dolibarr->payments['10'] = [adolibarrPay('100.00000000', 'PAY2612-0002')];
    ($this->tracer)()->link('1001', '10', 'admin', '');

    expect(array_column(($this->movements)(), 'state'))->toBe(['adopted']);
});

it('leaves out an order Dolibarr unlinked from the invoice', function (?bool $detaches) {
    adolibarrInvoiceExport('1002', '3');
    $this->dolibarr->order('3', ['10']);
    $this->dolibarr->invoice('10', '150.00000000', ['2', '3'], '150.00000000');
    $tracer = ($this->tracer)(detaches: $detaches);
    $tracer->trace('1001');
    $tracer->trace('1002');
    $this->dolibarr->order('3', []);
    $this->dolibarr->invoice('10', '100.00000000', ['2'], '0', 2);
    $this->dolibarr->payments['10'] = [adolibarrPay('100.00000000', 'PAY2612-0002')];
    $tracer->trace('1002');
    $tracer->trace('1001');

    expect(DB::table(ExternalMoneyLedger::TABLE)->value('order_local_id'))->toBe('1001')
        ->and(($this->movements)()[0]['state'])->toBe('adopted');
})->with(['as this aFina does it' => [null], 'only marked, on an aFina before 0.1.84' => [false]]);

it('leaves out an unlinked order that was not read again yet, but keeps one a manager linked', function (?bool $detaches, bool $manual) {
    adolibarrInvoiceExport('1002', '3');
    $this->dolibarr->order('3', ['10']);
    $this->dolibarr->invoice('10', '150.00000000', ['2', '3'], '150.00000000');
    $tracer = ($this->tracer)(detaches: $detaches);
    $tracer->trace('1001');
    $tracer->trace('1002');
    $manual && $tracer->link('1002', '10', 'admin', '');
    $this->dolibarr->order('3', []);
    $this->dolibarr->invoice('10', '100.00000000', ['2'], '0', 2);
    $this->dolibarr->payments['10'] = [adolibarrPay('100.00000000', 'PAY2612-0002')];
    // Order 1002 still has its binding of the reading before.
    $tracer->trace('1001');
    $row = DB::table(ExternalMoneyLedger::TABLE)->first();
    $candidates = array_column(json_decode((string) $row->candidates, true) ?? [], 'id');
    sort($candidates);

    // An adopted movement names its order; its candidates are cleared.
    expect([$row->state, $row->code, $row->order_local_id, $candidates])
        ->toBe($manual ? ['review', 'EXTERNAL_MONEY_AMBIGUOUS', null, ['1001', '1002']] : ['adopted', null, '1001', []]);
})->with(['as this aFina does it' => [null], 'only marked, on an aFina before 0.1.84' => [false]])->with(['linked by Dolibarr' => [false], 'linked by a manager' => [true]]);

it('withdraws nothing when the invoice was deleted', function () {
    $this->dolibarr->payments['10'] = [adolibarrPay('100.00000000', 'PAY2612-0002')];
    $tracer = ($this->tracer)();
    $tracer->trace('1001');
    unset($this->dolibarr->invoices['10']);
    $tracer->trace('1001');

    expect(array_column(($this->movements)(), 'state'))->toBe(['adopted'])->and(DB::table(MoneyReporter::TABLE)->count())->toBe(1);
});

it('still withdraws a payment removed after a reading that could show only a part of the list', function () {
    $this->dolibarr->payments['10'] = [adolibarrPay('30.00000000', 'PAY-1'), adolibarrPay('20.00000000', 'PAY-2')];
    $tracer = ($this->tracer)();
    $tracer->trace('1001');
    // The amount of PAY-2 is unreadable once: the stored list then holds PAY-1 only.
    $this->dolibarr->payments['10'] = [adolibarrPay('30.00000000', 'PAY-1'), adolibarrPay('?', 'PAY-2')];
    $tracer->trace('1001');
    expect(array_column(($this->movements)(), 'state'))->toBe(['review', 'review']);

    $this->dolibarr->payments['10'] = [adolibarrPay('30.00000000', 'PAY-1')];
    $tracer->trace('1001');

    expect(array_column(($this->movements)(), 'state', 'remote_id'))->toBe(['PAY-1' => 'review', 'PAY-2' => 'deallocated']);
});

it('withdraws a payment the list still shows with nothing left allocated', function (array $rows) {
    $this->dolibarr->payments['10'] = [adolibarrPay('100.00000000', 'PAY-1'), adolibarrPay('5.00000000', 'PAY-2')];
    $tracer = ($this->tracer)();
    $tracer->trace('1001');
    $open = fn () => $this->ledger->position(new OrderIdentity('live', 'scommerce', '1001'), 'EUR', 10000)->openMinor;
    expect($open())->toBe(0);

    // Beside a row without a ref the list is incomplete: that row may be a part of PAY-1.
    $this->dolibarr->payments['10'] = [...$rows, adolibarrPay('5.00000000', 'PAY-2'), adolibarrPay('100.00000000', null)];
    $tracer->trace('1001');
    expect($open())->toBe(0);

    $this->dolibarr->payments['10'] = [...$rows, adolibarrPay('5.00000000', 'PAY-2')];
    $tracer->trace('1001');
    $events = ($this->events)();
    $tracer->trace('1001');

    expect(array_column(($this->movements)(), 'state', 'remote_id'))->toBe(['PAY-1' => 'deallocated', 'PAY-2' => 'review'])
        ->and($open())->toBe(10000)
        ->and(($this->events)())->toBe($events)
        ->and(DB::table(MoneyReporter::TABLE)->pluck('remote_id')->all())->toBe(['PAY-2']);
})->with([
    'zero' => [[adolibarrPay('0.00000000', 'PAY-1')]],
    'negative' => [[adolibarrPay('-10.00000000', 'PAY-1')]],
    'rows that cancel out' => [[adolibarrPay('100.00000000', 'PAY-1'), adolibarrPay('-100.00000000', 'PAY-1')]],
]);

it('withdraws a credit note the list still shows with nothing on it', function () {
    $this->dolibarr->invoice('12', '0', [], '0', 1, ['type' => '2', 'fk_facture_source' => '10', 'total_ttc' => '-20.00000000']);
    $tracer = ($this->tracer)();
    $tracer->trace('1001');
    $this->dolibarr->invoices['12']['total_ttc'] = '0.00000000';
    $tracer->trace('1001');

    expect(array_column(($this->movements)(), 'state'))->toBe(['reversed'])->and(DB::table(MoneyReporter::TABLE)->count())->toBe(0);
});

it('reports no payment while the amount of any row cannot be read, but still a credit note', function () {
    $this->dolibarr->invoice('12', '0', [], '0', 1, ['type' => '2', 'fk_facture_source' => '10', 'total_ttc' => '-20.00000000']);
    $this->dolibarr->payments['10'] = [adolibarrPay('60.00000000', 'PAY-1'), adolibarrPay('?', 'PAY-1')];
    ($this->tracer)()->trace('1001');

    expect(array_column(($this->movements)(), 'kind'))->toBe(['credit']);
});

it('does not lower a payment already counted when one of its rows cannot be read', function () {
    $this->dolibarr->payments['10'] = [adolibarrPay('60.00000000', 'PAY-1'), adolibarrPay('40.00000000', 'PAY-1')];
    $tracer = ($this->tracer)();
    $tracer->trace('1001');
    $before = ($this->movements)();
    $events = ($this->events)();
    $this->dolibarr->payments['10'][1]['amount'] = '?';
    $tracer->trace('1001');

    expect($before[0])->toMatchArray(['amount_minor' => 10000, 'state' => 'adopted'])
        ->and(($this->movements)())->toBe($before)->and(($this->events)())->toBe($events);
});

it('reports no payment while any row has no ref, but still a credit note', function () {
    $this->dolibarr->invoice('12', '0', [], '0', 1, ['type' => '2', 'fk_facture_source' => '10', 'total_ttc' => '-20.00000000']);
    $this->dolibarr->payments['10'] = [adolibarrPay('60.00000000', 'PAY-1'), adolibarrPay('40.00000000', null)];
    $tracer = ($this->tracer)();
    $tracer->trace('1001');
    expect(array_column(($this->movements)(), 'kind'))->toBe(['credit']);

    // The next reading names it: the payment is reported whole.
    $this->dolibarr->payments['10'][1]['ref'] = 'PAY-1';
    $tracer->trace('1001');
    expect(array_column(($this->movements)(), 'amount_minor', 'kind'))->toBe(['credit' => 2000, 'payment' => 10000]);
});

it('does not lower a payment already counted when one of its rows lost its ref', function () {
    $this->dolibarr->payments['10'] = [adolibarrPay('60.00000000', 'PAY-1'), adolibarrPay('40.00000000', 'PAY-1')];
    $tracer = ($this->tracer)();
    $tracer->trace('1001');
    $before = ($this->movements)();
    $events = ($this->events)();
    $this->dolibarr->payments['10'][1]['ref'] = null;
    $tracer->trace('1001');

    expect($before[0])->toMatchArray(['amount_minor' => 10000, 'state' => 'adopted'])
        ->and(($this->movements)())->toBe($before)->and(($this->events)())->toBe($events);
});

it('still reports a payment beside an absorbed discount that has no ref', function () {
    $this->dolibarr->payments['10'] = [adolibarrPay('40.00000000', 'PAY-1'), adolibarrPay('20.00000000', null, '(DEPOSIT)')];
    ($this->tracer)()->trace('1001');

    expect(array_column(($this->movements)(), 'amount_minor', 'remote_id'))->toBe(['PAY-1' => 4000]);
});

it('tries a withdrawal the ledger could not take again at the next reading', function () {
    $this->dolibarr->payments['10'] = [adolibarrPay('100.00000000', 'PAY2612-0002')];
    $tracer = ($this->tracer)();
    $tracer->trace('1001');
    $this->dolibarr->payments['10'] = [];
    DB::statement('ALTER TABLE ' . ExternalMoneyLedger::EVENTS . ' RENAME TO away');
    $trace = $tracer->trace('1001');

    expect($trace->state)->toBe(InvoiceTracer::LINKED)->and(($this->movements)()[0]['state'])->toBe('adopted');

    DB::statement('ALTER TABLE away RENAME TO ' . ExternalMoneyLedger::EVENTS);
    $tracer->trace('1001');

    expect(($this->movements)()[0]['state'])->toBe('deallocated');
});

it('finishes the reading when the ledger refuses a report, and reports again once it can', function () {
    $this->dolibarr->payments['10'] = [adolibarrPay('100.00000000', 'PAY2612-0002')];
    $this->app->forgetInstance(ProviderRegistry::class);
    $this->ledger = $this->app->make(ExternalMoneyLedger::class); // without the source
    $tracer = ($this->tracer)();

    expect($tracer->trace('1001')->state)->toBe(InvoiceTracer::LINKED)->and($tracer->view('1001')['balance']['paid_minor'])->toBe(10000)
        ->and(($this->movements)())->toBe([]);

    $this->app->make(ProviderRegistry::class)->registerInternalSource(MoneyReporter::SOURCE);
    $tracer->trace('1001');

    expect(array_column(($this->movements)(), 'state'))->toBe(['adopted']);
});

it('reports nothing the ledger could keep without a note of it, and goes on once the table is there', function () {
    $this->dolibarr->payments['10'] = [adolibarrPay('100.00000000', 'PAY2612-0002')];
    DB::statement('ALTER TABLE ' . MoneyReporter::TABLE . ' RENAME TO away');

    expect(($this->tracer)()->trace('1001')->state)->toBe(InvoiceTracer::LINKED)->and(($this->movements)())->toBe([]);

    DB::statement('ALTER TABLE away RENAME TO ' . MoneyReporter::TABLE);
    ($this->tracer)()->trace('1001');

    expect(array_column(($this->movements)(), 'state'))->toBe(['adopted']);
});

it('never adopts money in another currency than the order, or for an order the shop cannot show', function (string $currency, array $due, string $code) {
    $this->due = $due;
    $this->dolibarr->payments['10'] = [adolibarrPay('100.00000000', 'PAY2612-0002')];
    ($this->tracer)($currency)->trace('1001');

    expect(($this->movements)()[0])->toMatchArray(['state' => 'review', 'code' => $code]);
})->with(['another currency' => ['USD', ['1001' => 10000], 'EXTERNAL_MONEY_UNMATCHED'], 'no order' => ['EUR', [], 'EXTERNAL_MONEY_OPEN_UNKNOWN']]);

it('names each order with the source it was exported from', function () {
    (new ExternalReferenceRepository())->attach(new ReferenceBinding(new ReferenceQuery('dolibarr', OrderExporter::ENTITY, 'order', '1001', ADOLIBARR_INV_CONN, 'live'), '2',
        ['state' => 'validated', 'verified' => true, 'commerce_source' => 'othershop']));
    $this->dolibarr->payments['10'] = [adolibarrPay('100.00000000', 'PAY2612-0002')];
    ($this->tracer)()->trace('1001');

    expect(DB::table(ExternalMoneyLedger::TABLE)->value('commerce_source'))->toBe('othershop');
});

it('reports only when the site switched it on', function (array $invoices, int $reported) {
    $this->dolibarr->payments['10'] = [adolibarrPay('100.00000000', 'PAY2612-0002')];
    $shop = new AdolibarrFakeShop();
    $shop->orders['1001'] = new OrderSnapshot(...(['total' => new Money(10000, 'EUR')] + get_object_vars(adolibarrOrder())));
    $access = new OrderAccess(new SyncScope(ADOLIBARR_INV_CONN, 'live'), OrderExportSettings::fromConfig([]), fn () => adolibarrClient($this->dolibarr->http()), static fn () => $shop);
    InvoiceTracer::make($access, $this->app, ['invoices' => $invoices])->trace('1001');

    expect(DB::table(ExternalMoneyLedger::TABLE)->where('state', 'adopted')->count())->toBe($reported)
        ->and(DB::table(MoneyReporter::TABLE)->count())->toBe($reported);
})->with(['default' => [(require __DIR__ . '/../../config/aDolibarr.php')['invoices'], 0], 'an older config' => [[], 0], 'on' => [['report_money' => true], 1]]);

it('registers the source of adopted money with the provider, whenever the registry appears', function (bool $before) {
    $this->app->forgetInstance(ProviderRegistry::class);
    $this->app->singleton(ProviderRegistry::class);
    $before && $this->app->make(ProviderRegistry::class);
    (new aDolibarrServiceProvider($this->app))->register();

    expect($this->app->make(ProviderRegistry::class)->hasInternalSource('dolibarr'))->toBeTrue();
})->with(['before' => [true], 'after' => [false]]);

it('works without the money ledger of a newer aFina', function () {
    expect(MoneyReporter::supported('Elcreator\aFina\Finance\External\NoSuchLedger'))->toBeFalse()->and(MoneyReporter::supported())->toBeTrue();
});

function adolibarrNeedsSiteDays(): void
{
    MoneyReporter::takesDay() || test()->markTestSkipped('Days at the website need aFina 0.1.87.');
}

it('reports the day of a payment as that day in every time zone of the website', function (string $zone, string $now) {
    adolibarrNeedsSiteDays();
    ($this->paidOn)($zone, $now, '2026-12-22 23:30:00');
    ($this->tracer)()->trace('1001');

    expect(($this->money)())->state->toBe('adopted')->occurred_on->toBe('2026-12-22')->day_zone->toBe($zone);

    // Read again later, it is the same day.
    Carbon::setTestNow(Carbon::parse('2026-12-24 12:00:00', 'UTC'));
    $events = ($this->events)();
    ($this->tracer)()->trace('1001');
    expect(($this->events)())->toBe($events)->and(($this->money)()->code)->toBeNull();
})->with([
    'west of UTC' => ['America/New_York', '2026-12-22 15:00:00'],
    // The day has begun there while midnight UTC of it is still ahead.
    'east of UTC' => ['Pacific/Auckland', '2026-12-21 12:00:00'],
    'UTC' => ['UTC', '2026-12-22 10:00:00'],
]);

it('holds a day that has not begun on the website, without a review, and reads the invoice again when it begins', function (string $zone, string $before, string $begins) {
    adolibarrNeedsSiteDays();
    ($this->paidOn)($zone, $before, '2026-12-23');
    $trace = ($this->tracer)()->trace('1001');

    expect(($this->money)())->toBeNull()
        ->and(DB::table(MoneyReporter::TABLE)->count())->toBe(0)
        ->and($trace->review_code)->toBeNull()
        ->and(substr((string) $trace->next_check_at, 0, 19))->toBe($begins);

    Carbon::setTestNow(Carbon::parse($begins, 'UTC'));
    ($this->tracer)()->poll(10, 100);
    expect(($this->money)())->state->toBe('adopted')->occurred_on->toBe('2026-12-23');
})->with([
    'west of UTC' => ['America/New_York', '2026-12-23 04:00:00', '2026-12-23 05:00:00'],
    'east of UTC' => ['Pacific/Auckland', '2026-12-22 10:00:00', '2026-12-22 11:00:00'],
    'UTC' => ['UTC', '2026-12-22 23:00:00', '2026-12-23 00:00:00'],
]);

it('keeps the day of a held payment over the runs of a cycle that skip its invoice', function () {
    adolibarrNeedsSiteDays();
    ($this->paidOn)('America/New_York', '2026-12-22 15:00:00', '2026-12-23');
    $this->dolibarr->order('2', ['10', '11', '12']);
    $this->dolibarr->invoice('11', '100.00000000', ['2'], '100.00000000');
    $this->dolibarr->invoice('12', '100.00000000', ['2'], '100.00000000');
    $tracer = ($this->tracer)();

    // Invoice 10 takes 3 requests and the order 1: the first run stops inside invoice 11, the second inside invoice 12.
    foreach ([['11', 5], ['12', 5]] as [$stopsAt, $requests]) {
        $tracer->poll(10, $requests);
        expect(DB::table(InvoiceStore::TRACES)->value('resume_invoice_id'))->toBe($stopsAt);
    }

    $tracer->poll(10, 100);
    $trace = DB::table(InvoiceStore::TRACES)->first();

    expect($trace)->resume_invoice_id->toBeNull()->resume_progress->toBeNull()
        ->and(substr((string) $trace->next_check_at, 0, 19))->toBe('2026-12-23 05:00:00');
});

it('stores the day of a held payment as a time of the server, not of UTC', function () {
    adolibarrNeedsSiteDays();
    $zone = date_default_timezone_get();
    date_default_timezone_set('Asia/Tokyo');

    try {
        ($this->paidOn)('America/New_York', '2026-12-23 04:00:00', '2026-12-23');
        Carbon::setTestNow(Carbon::parse('2026-12-23 04:00:00', 'UTC')->setTimezone('Asia/Tokyo'));

        // 05:00 UTC is 14:00 in Tokyo, where `next_check_at` is compared with the server's time.
        expect(substr((string) ($this->tracer)()->trace('1001')->next_check_at, 0, 19))->toBe('2026-12-23 14:00:00');
    } finally {
        date_default_timezone_set($zone);
    }
});

it('does not withdraw a reported payment whose day was moved ahead', function () {
    adolibarrNeedsSiteDays();
    ($this->paidOn)('America/New_York', '2026-12-22 15:00:00', '2026-12-22');
    ($this->tracer)()->trace('1001');
    ($this->paidOn)('America/New_York', '2026-12-22 15:00:00', '2026-12-28');
    ($this->tracer)()->trace('1001');

    expect(($this->money)())->state->toBe('adopted')->code->toBeNull()->occurred_on->toBe('2026-12-22');
});

it('reports midnight UTC to an aFina that takes no day', function () {
    ($this->paidOn)('America/New_York', '2026-12-22 15:00:00', '2026-12-22 23:30:00');
    ($this->tracer)(daily: false)->trace('1001');

    expect(($this->money)())->state->toBe('adopted')->occurred_at->toStartWith('2026-12-22 00:00:00');
});

it('takes no day before the migration of aFina that keeps it has run', function () {
    adolibarrNeedsSiteDays();
    DB::getSchemaBuilder()->table(ExternalMoneyLedger::TABLE, static fn ($table) => $table->dropColumn('day_zone'));

    expect(MoneyReporter::takesDay())->toBeFalse();
});

// aDolibarr reported midnight UTC until now: aFina 0.1.87 took it for the day before on a website west of UTC.
it('leaves the day of a payment aFina counted a day early to a person', function () {
    adolibarrNeedsSiteDays();
    ($this->paidOn)('America/New_York', '2026-12-22 15:00:00', '2026-12-22');
    ($this->tracer)(daily: false)->trace('1001');
    expect(($this->money)())->state->toBe('adopted')->occurred_on->toBe('2026-12-21');
    $payments = DB::table('afina_payments')->get()->all();

    ($this->tracer)()->trace('1001');
    expect(($this->money)())->code->toBe('EXTERNAL_MONEY_CASH_REDATED')->occurred_on->toBe('2026-12-21')->reported_on->toBe('2026-12-22')
        ->and(DB::table('afina_payments')->get()->all())->toEqual($payments);
});

it('gives a payment that still waits its right day, with an event', function () {
    adolibarrNeedsSiteDays();
    ($this->paidOn)('America/New_York', '2026-12-22 15:00:00', '2026-12-22');
    $this->dolibarr->payments['10'][0]['amount'] = '40.00000000';
    ($this->tracer)(daily: false)->trace('1001');
    expect(($this->money)())->state->toBe('review')->occurred_on->toBe('2026-12-21');
    $revision = ($this->money)()->revision;

    ($this->tracer)()->trace('1001');
    expect(($this->money)())->state->toBe('review')->occurred_on->toBe('2026-12-22')
        ->and((int) ($this->money)()->revision)->toBeGreaterThan((int) $revision)
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->where('kind', 'redated')->count())->toBe(1);
});

it('asks nothing about a payment recorded with its right day before', function (string $zone, bool $migrated) {
    adolibarrNeedsSiteDays();
    ($this->paidOn)($zone, '2026-12-22 15:00:00', '2026-12-22');
    ($this->tracer)(daily: false)->trace('1001');
    // An older aFina, or one before its migration, kept no day: it is the one in UTC.
    $migrated || DB::table(ExternalMoneyLedger::TABLE)->update(['occurred_on' => null, 'day_zone' => null]);
    $events = ($this->events)();
    ($this->tracer)()->trace('1001');

    expect(($this->money)()->code)->toBeNull()->and(($this->events)())->toBe($events);
})->with([
    'east of UTC' => ['Europe/Prague', true],
    'UTC' => ['UTC', true],
    'west of UTC, before the migration' => ['America/New_York', false],
]);

/** A credit note of 20.00 on invoice 10 with this date in Dolibarr. */
function adolibarrNote(AdolibarrFakeInvoices $dolibarr, mixed $date): void
{
    $dolibarr->invoice('12', '0', [], '0', 1, ['type' => '2', 'fk_facture_source' => '10', 'total_ttc' => '-20.00000000', 'date' => $date]);
}

function adolibarrMidnight(string $day, string $zone): int
{
    return (new DateTimeImmutable("{$day} 00:00:00", new DateTimeZone($zone)))->getTimestamp();
}

it('reports the day of a credit note as Dolibarr shows it, wherever the website and Dolibarr are', function (string $site, string $server, ?string $named) {
    adolibarrNeedsSiteDays();
    AdolibarrTestCore::$config['site_timezone'] = $site;
    Carbon::setTestNow('2027-01-05 10:00:00');
    adolibarrNote($this->dolibarr, adolibarrMidnight('2027-01-01', $server));
    ($this->tracer)(zone: $named)->trace('1001');
    $own = DB::table(MoneyReporter::TABLE)->first();

    expect(($this->money)())->kind->toBe('credit')->occurred_on->toBe('2027-01-01')
        ->and($own)->occurred_on->toBe('2027-01-01')->day_zone->toBe($named)->day_zone_from->toBe($named === null ? null : 'recorded');

    // The website moves: the same note keeps its day, and aFina is told nothing new.
    $events = ($this->events)();
    AdolibarrTestCore::$config['site_timezone'] = 'Pacific/Honolulu';
    ($this->tracer)(zone: $named)->trace('1001');
    expect(($this->events)())->toBe($events)->and(DB::table(MoneyReporter::TABLE)->first())->toEqual($own);
})->with([
    'website west of Dolibarr' => ['America/New_York', 'UTC', null],
    'website west of Dolibarr, zone set' => ['America/New_York', 'UTC', 'UTC'],
    'Dolibarr east of UTC' => ['Europe/Bratislava', 'Europe/Bratislava', null],
    'Dolibarr west of the website' => ['Europe/Bratislava', 'America/Chicago', null],
    'Dolibarr west of the website, zone set' => ['Europe/Bratislava', 'America/Chicago', 'America/Chicago'],
    // UTC+13 in January: only the setting tells its day.
    'Dolibarr in Auckland, zone set' => ['America/New_York', 'Pacific/Auckland', 'Pacific/Auckland'],
]);

it('takes the day of a credit note in the zone kept with it once the connection names none', function () {
    adolibarrNeedsSiteDays();
    adolibarrNote($this->dolibarr, adolibarrMidnight('2026-12-20', 'Pacific/Auckland'));
    ($this->tracer)(zone: 'Pacific/Auckland')->trace('1001');
    $events = ($this->events)();
    ($this->tracer)()->trace('1001');

    expect(($this->events)())->toBe($events)->and(DB::table(MoneyReporter::TABLE)->first())->occurred_on->toBe('2026-12-20')->day_zone->toBe('Pacific/Auckland');
});

it('reads the day of a credit note in any form', function (mixed $date, ?string $day) {
    adolibarrNeedsSiteDays();
    adolibarrNote($this->dolibarr, $date);
    ($this->tracer)()->trace('1001');

    expect(($this->money)())->kind->toBe('credit')->occurred_on->toBe($day);
})->with([
    'timestamp as text' => [(string) 1796515200, '2026-12-06'],
    'day' => ['2026-12-06', '2026-12-06'],
    'day with a time' => ['2026-12-06 00:00:00', '2026-12-06'],
    'day with an offset' => ['2026-12-06T00:00:00+13:00', '2026-12-06'],
    'nothing' => ['', null],
    'something else' => ['06/12/2026', null],
]);

// Until now the midnight of Dolibarr was reported as a time: on a website west of Dolibarr aFina took it for the day before.
it('opens no review for a credit note aFina has a day early, whatever became of it', function (string $state) {
    adolibarrNeedsSiteDays();
    AdolibarrTestCore::$config['site_timezone'] = 'America/New_York';
    adolibarrNote($this->dolibarr, 1796515200);
    // What the reports before did, and what became of the note.
    ($this->tracer)(daily: false)->trace('1001');
    expect(($this->money)())->occurred_on->toBe('2026-12-05')->state->toBe('review');
    $code = ($this->money)()->code;
    $order = ['commerce_source' => 'scommerce', 'order_local_type' => 'order', 'order_local_id' => '1001', 'applied_minor' => 2000];
    $state === 'review' || DB::table(ExternalMoneyLedger::TABLE)->update(['state' => $state, 'code' => null, 'opened_at' => null] + ($state === 'adopted' ? $order : []));

    ($this->tracer)()->trace('1001');
    $row = ($this->money)();

    expect($row->state)->toBe($state)
        ->and($row->code)->toBe($state === 'review' ? $code : null)
        // Of a note that counts already the day stays, and the one Dolibarr shows is noted beside it.
        ->and($row->occurred_on)->toBe($state === 'review' ? '2026-12-06' : '2026-12-05')
        ->and($row->reported_on)->toBe($state === 'review' ? null : '2026-12-06')
        ->and((int) $row->applied_minor)->toBe($state === 'adopted' ? 2000 : 0)
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->where('kind', 'redated')->count())->toBe(1)
        ->and(DB::table(ExternalMoneyLedger::TABLE)->count())->toBe(1);
})->with(['review', 'adopted', 'declined']);

it('tells an aFina that takes no day the same time of a credit note as before', function () {
    adolibarrNote($this->dolibarr, adolibarrMidnight('2026-12-06', 'Europe/Bratislava'));
    ($this->tracer)(daily: false, zone: 'Europe/Bratislava')->trace('1001');

    expect(($this->money)())->occurred_at->toStartWith('2026-12-05 23:00:00')
        ->and(DB::table(MoneyReporter::TABLE)->value('occurred_on'))->toBe('2026-12-06');
});

it('reports a credit note dated ahead at once, as it moves no money', function () {
    adolibarrNeedsSiteDays();
    adolibarrNote($this->dolibarr, adolibarrMidnight('2026-12-28', 'UTC'));
    ($this->tracer)()->trace('1001');

    expect(($this->money)())->kind->toBe('credit')->occurred_on->toBe('2026-12-28');
});

it('keeps the zone of Dolibarr with a payment, and works before its own migration ran', function () {
    adolibarrNeedsSiteDays();
    ($this->paidOn)('America/Los_Angeles', '2026-12-22 15:00:00', '2026-12-22 00:10:00');
    ($this->tracer)(zone: 'America/Chicago')->trace('1001');
    expect(DB::table(MoneyReporter::TABLE)->first())->occurred_on->toBe('2026-12-22')->day_zone->toBe('America/Chicago');

    $migration = require adolibarrPath('database/migrations/2026_12_26_000002_add_day_to_adolibarr_reported_money.php');
    $migration->down();
    ($this->tracer)(zone: 'America/Chicago')->trace('1001');
    expect(($this->money)())->state->toBe('adopted')->code->toBeNull();

    // Stopped halfway, it goes on; run again, it changes nothing.
    DB::getSchemaBuilder()->table(MoneyReporter::TABLE, static fn ($table) => $table->string('occurred_on', 10)->nullable());
    $migration->up();
    $migration->up();
    expect(DB::getSchemaBuilder()->hasColumns(MoneyReporter::TABLE, ['occurred_on', 'day_zone', 'day_zone_from']))->toBeTrue();
});

it('takes the time zone from the connection, and the day of an older order from the shop', function () {
    adolibarrNeedsSiteDays();
    AdolibarrTestCore::$config['site_timezone'] = 'Europe/Bratislava';
    adolibarrNote($this->dolibarr, adolibarrMidnight('2026-12-06', 'Pacific/Auckland'));
    $this->dolibarr->orders['2']['date'] = adolibarrMidnight('2026-12-06', 'Pacific/Auckland');
    $shop = new AdolibarrFakeShop();
    $shop->orders['1001'] = adolibarrOrder();
    $access = new OrderAccess(new SyncScope(ADOLIBARR_INV_CONN, 'live'), OrderExportSettings::forConnection([], ['time_zone' => 'Pacific/Auckland']),
        fn () => adolibarrClient($this->dolibarr->http()), static fn () => $shop);
    InvoiceTracer::make($access, $this->app, ['invoices' => ['report_money' => true]])->trace('1001');

    expect(DB::table(MoneyReporter::TABLE)->first())->occurred_on->toBe('2026-12-06')->day_zone->toBe('Pacific/Auckland')
        ->and(($this->money)()->occurred_on)->toBe('2026-12-06')
        ->and(DB::table('adolibarr_order_days')->first())->order_on->toBe('2026-12-06')->day_zone->toBe('Europe/Bratislava')->day_zone_from->toBe('assumed');
});

it('takes a payment date that arrives as a number for the day Dolibarr shows', function (string $site, string $server, ?string $named, bool $text) {
    adolibarrNeedsSiteDays();
    $date = adolibarrMidnight('2026-12-20', $server);
    ($this->paidOn)($site, '2026-12-22 15:00:00', $text ? (string) $date : $date);
    ($this->tracer)(zone: $named)->trace('1001');

    expect(($this->money)())->state->toBe('adopted')->occurred_on->toBe('2026-12-20')
        ->and(DB::table(MoneyReporter::TABLE)->first())->occurred_on->toBe('2026-12-20')->day_zone->toBe($named);

    // Read again, also after the website moved, it is the same day.
    [$events, $payments] = [($this->events)(), DB::table('afina_payments')->get()->all()];
    AdolibarrTestCore::$config['site_timezone'] = 'Pacific/Honolulu';
    ($this->tracer)(zone: $named)->trace('1001');
    expect(($this->events)())->toBe($events)->and(($this->money)()->code)->toBeNull()
        ->and(DB::table('afina_payments')->get()->all())->toEqual($payments);
})->with([
    'website west of Dolibarr' => ['America/Los_Angeles', 'Europe/Bratislava', null, false],
    'website west of Dolibarr, zone set' => ['America/Los_Angeles', 'Europe/Bratislava', 'Europe/Bratislava', true],
    'website east of Dolibarr' => ['Europe/Bratislava', 'America/Chicago', null, true],
    'website east of Dolibarr, zone set' => ['Europe/Bratislava', 'America/Chicago', 'America/Chicago', false],
    'Dolibarr in Auckland, zone set' => ['America/Los_Angeles', 'Pacific/Auckland', 'Pacific/Auckland', false],
]);

it('takes the day of a payment with a time of day from the time zone of Dolibarr', function () {
    adolibarrNeedsSiteDays();
    // Noon in Chicago is 18:00 UTC: only the zone tells the day.
    ($this->paidOn)('Europe/Bratislava', '2026-12-22 15:00:00', adolibarrMidnight('2026-12-20', 'America/Chicago') + 43200);
    ($this->tracer)(zone: 'America/Chicago')->trace('1001');

    expect(($this->money)())->state->toBe('adopted')->occurred_on->toBe('2026-12-20');
});

// Documented in docs/export.md: without the zone a number is read as the midnight of the server.
it('takes a number at or after 12:00 UTC for the next day while the time zone is not set', function (string $time, string $day) {
    adolibarrNeedsSiteDays();
    ($this->paidOn)('Europe/Bratislava', '2026-12-22 15:00:00', (new DateTimeImmutable("2026-12-20 {$time}", new DateTimeZone('UTC')))->getTimestamp());
    ($this->tracer)()->trace('1001');

    expect(($this->money)())->occurred_on->toBe($day);
})->with([['11:59:59', '2026-12-20'], ['12:00:00', '2026-12-21']]);

it('asks a person once about a counted payment whose number was taken for another day, and changes no day in Finance', function () {
    adolibarrNeedsSiteDays();
    ($this->paidOn)('America/New_York', '2026-12-22 15:00:00', adolibarrMidnight('2026-12-20', 'UTC'));
    ($this->tracer)(daily: false)->trace('1001');
    expect(($this->money)())->state->toBe('adopted')->occurred_on->toBe('2026-12-19');
    $payments = DB::table('afina_payments')->get()->all();

    ($this->tracer)()->trace('1001');
    expect(($this->money)())->code->toBe('EXTERNAL_MONEY_CASH_REDATED')->occurred_on->toBe('2026-12-19')->reported_on->toBe('2026-12-20')
        ->and(DB::table('afina_payments')->get()->all())->toEqual($payments);

    $events = ($this->events)();
    ($this->tracer)()->trace('1001');
    expect(($this->events)())->toBe($events);
});

it('opens no review for a counted payment whose number was taken for the same day', function () {
    adolibarrNeedsSiteDays();
    ($this->paidOn)('Europe/Bratislava', '2026-12-22 15:00:00', adolibarrMidnight('2026-12-20', 'Europe/Bratislava'));
    ($this->tracer)(daily: false)->trace('1001');
    $events = ($this->events)();
    ($this->tracer)()->trace('1001');

    expect(($this->money)())->state->toBe('adopted')->code->toBeNull()->occurred_on->toBe('2026-12-20')->and(($this->events)())->toBe($events);
});

function adolibarrNeedsDayZone(): void
{
    adolibarrNeedsSiteDays();
    property_exists(ExternalMovement::class, 'dayZone') || test()->markTestSkipped('The zone of a movement needs aFina 0.1.92.');
}

it('names the zone of Dolibarr with a payment, not that of the website or the business', function () {
    adolibarrNeedsDayZone();
    adolibarrBusinessZone('America/Los_Angeles');
    // 1 January 00:30 in Chicago, 31 December in Los Angeles.
    ($this->paidOn)('Europe/Bratislava', '2027-01-01 06:30:00', '2027-01-01 00:10:00');
    ($this->tracer)(zone: 'America/Chicago')->trace('1001');

    expect(($this->money)())->state->toBe('adopted')->occurred_on->toBe('2027-01-01')->day_zone->toBe('America/Chicago')
        ->and(DB::table('afina_transactions')->value('day_zone'))->toBe('America/Chicago');
});

it('keeps the zone of a payment recorded before, and asks nothing about it', function () {
    adolibarrNeedsDayZone();
    ($this->paidOn)('Europe/Bratislava', '2026-12-22 15:00:00', '2026-12-22');
    ($this->tracer)()->trace('1001');
    expect(($this->money)()->day_zone)->toBe('Europe/Bratislava');
    [$row, $events] = [($this->money)(), ($this->events)()];
    ($this->tracer)(zone: 'America/Chicago')->trace('1001');

    expect(($this->money)())->day_zone->toBe('Europe/Bratislava')->occurred_on->toBe($row->occurred_on)->occurred_at->toBe($row->occurred_at)->code->toBeNull()
        ->and(($this->events)())->toBe($events);
});

it('holds a payment until its day begins where Dolibarr works', function (string $site, string $server, string $before, string $begins) {
    adolibarrNeedsDayZone();
    ($this->paidOn)($site, $before, '2026-12-23');
    $trace = ($this->tracer)(zone: $server)->trace('1001');
    expect(($this->money)())->toBeNull()->and(substr((string) $trace->next_check_at, 0, 19))->toBe($begins);

    Carbon::setTestNow(Carbon::parse($begins, 'UTC'));
    ($this->tracer)(zone: $server)->poll(10, 100);
    expect(($this->money)())->state->toBe('adopted')->occurred_on->toBe('2026-12-23')->day_zone->toBe($server);
})->with([
    'website east of Dolibarr' => ['Europe/Bratislava', 'America/Chicago', '2026-12-23 05:00:00', '2026-12-23 06:00:00'],
    'website west of Dolibarr' => ['Pacific/Honolulu', 'Pacific/Auckland', '2026-12-22 10:00:00', '2026-12-22 11:00:00'],
]);

it('holds a new day of a payment aFina has until it begins in the zone kept with it', function (?string $server) {
    adolibarrNeedsDayZone();
    property_exists(Elcreator\aFina\Finance\External\MovementState::class, 'dayZone') || $this->markTestSkipped('Needs aFina 0.1.92, which tells the zone of a movement.');
    // Kept in Los Angeles; the website and Dolibarr are both ahead of it now.
    ($this->paidOn)('Europe/Bratislava', '2026-12-22 15:00:00', '2026-12-22');
    ($this->tracer)(zone: 'America/Los_Angeles')->trace('1001');
    ($this->paidOn)('Europe/Bratislava', '2026-12-23 07:00:00', '2026-12-23');
    $trace = ($this->tracer)(zone: $server)->trace('1001');

    expect(($this->money)())->occurred_on->toBe('2026-12-22')->day_zone->toBe('America/Los_Angeles')->code->toBeNull()
        ->and(substr((string) $trace->next_check_at, 0, 19))->toBe('2026-12-23 08:00:00');

    Carbon::setTestNow(Carbon::parse('2026-12-23 08:00:00', 'UTC'));
    ($this->tracer)(zone: $server)->poll(10, 100);
    expect(($this->money)()->code)->toBe(ExternalMoneyLedger::CASH_REDATED);
})->with(['Dolibarr moved' => ['America/Chicago'], 'zone cleared' => [null]]);

it('holds a new day of a payment kept without a zone until it has begun wherever aFina may take it', function (?string $server, string $begins) {
    adolibarrNeedsDayZone();
    ($this->paidOn)('Europe/Bratislava', '2026-12-22 15:00:00', '2026-12-22');
    ($this->tracer)()->trace('1001');
    DB::table(ExternalMoneyLedger::TABLE)->update(['day_zone' => null]);
    // The 23rd has begun in Bratislava only.
    ($this->paidOn)('Europe/Bratislava', '2026-12-22 23:30:00', '2026-12-23');
    $trace = ($this->tracer)(zone: $server)->trace('1001');

    expect(($this->money)()->occurred_on)->toBe('2026-12-22')->and(substr((string) $trace->next_check_at, 0, 19))->toBe($begins);
})->with(['no zone of Dolibarr' => [null, '2026-12-23 00:00:00'], 'Dolibarr in Chicago' => ['America/Chicago', '2026-12-23 06:00:00']]);

it('holds a payment aFina has with another zone until the day has begun in both', function () {
    adolibarrNeedsDayZone();
    ($this->paidOn)('America/Los_Angeles', '2026-12-22 15:00:00', '2026-12-22');
    $this->dolibarr->payments['10'][0]['amount'] = '40.00000000';
    ($this->tracer)()->trace('1001');
    expect(($this->money)())->state->toBe('review')->day_zone->toBe('America/Los_Angeles');

    // The day has begun in Bratislava at 23:00 UTC, in Los Angeles only at 08:00 UTC.
    ($this->paidOn)('America/Los_Angeles', '2026-12-23 01:00:00', '2026-12-23');
    $this->dolibarr->payments['10'][0]['amount'] = '40.00000000';
    $trace = ($this->tracer)(zone: 'Europe/Bratislava')->trace('1001');
    expect(($this->money)()->occurred_on)->toBe('2026-12-22')->and(substr((string) $trace->next_check_at, 0, 19))->toBe('2026-12-23 08:00:00');
});
