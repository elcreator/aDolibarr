<?php

use Carbon\Carbon;
use Elcreator\aDolibarr\Invoices\InvoiceReader;
use Elcreator\aDolibarr\Invoices\InvoiceReviews;
use Elcreator\aDolibarr\Invoices\InvoiceStore;
use Elcreator\aDolibarr\Invoices\InvoiceTracer;
use Elcreator\aDolibarr\Invoices\MoneyReporter;
use Elcreator\aDolibarr\Invoices\UnlinkedMoney;
use Elcreator\aDolibarr\Orders\OrderExporter;
use Elcreator\aDolibarr\Orders\OrderExportSettings;
use Elcreator\aDolibarr\Reconciliation\OrderAccess;
use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\Privacy\ErasurePepper;
use Elcreator\aFina\Privacy\Erasures;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceConflictException;
use Illuminate\Support\Facades\DB;

// The money of an invoice Dolibarr unlinked, told to aFina's ledger (0.1.86), and what aFina's refusals of a binding lead to.
// Uses the fakes of InvoiceTraceTest.php and OrderExportTest.php.

beforeEach(function () {
    $this->app = adolibarrBoot();
    Carbon::setTestNow('2026-12-22 10:00:00');
    $this->dolibarr = new AdolibarrFakeInvoices();
    $this->app->instance('app', $this->app);
    $this->app->singleton(SubscriptionRegistry::class);
    $this->app->singleton(EventPublisher::class, fn ($app) => new OutboxPublisher($app->make(SubscriptionRegistry::class), 'local'));
    $this->app->singleton(ProviderRegistry::class);
    $this->app->make(ProviderRegistry::class)->registerInternalSource(MoneyReporter::SOURCE);
    $this->ledger = $this->app->make(ExternalMoneyLedger::class);
    $this->app->instance(ExternalMoneyLedger::class, $this->ledger);
    $this->references = new ExternalReferenceRepository();
    $this->source = 'scommerce';
    // $tells false: as with an aFina whose ledger cannot be told.
    $this->tracer = function (bool $tells = true, bool $reports = true): InvoiceTracer {
        $shop = fn (string $id) => $this->source === '' ? null : ['source' => $this->source, 'total' => new Money(10000, 'EUR')];

        return new InvoiceTracer(new SyncScope(ADOLIBARR_INV_CONN, 'live'), new InvoiceReader(adolibarrClient($this->dolibarr->http())), $this->references, new InvoiceStore(),
            money: $reports ? new MoneyReporter($this->ledger, $this->references, $shop) : null, unlinkedMoney: $tells ? new UnlinkedMoney(fn () => $this->ledger, $shop) : null);
    };
    $this->movement = fn (): array => array_values((array) DB::table(ExternalMoneyLedger::TABLE)->first(['kind', 'state', 'code']));
    $this->events = fn (): int => DB::table(ExternalMoneyLedger::EVENTS)->count();
    $this->position = fn () => $this->ledger->position(new OrderIdentity('live', 'scommerce', '1001'), 'EUR', 10000);
    $this->next = fn (): string => substr((string) DB::table(InvoiceStore::TRACES)->value('next_check_at'), 0, 16);
    $this->withPayment = function () {
        $this->dolibarr->invoice('10', '100.00000000', ['2'], '0', 2);
        $this->dolibarr->payments['10'] = [['amount' => '100.00000000', 'type' => 'VIR', 'date' => '2026-12-07 23:30:00', 'ref' => 'PAY2612-0001']];
    };
    $this->withCredit = function () {
        $this->dolibarr->invoice('12', '0', [], '0', 1, ['type' => '2', 'fk_facture_source' => '10', 'total_ttc' => '-100.00000000']);
    };

    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['10'], false);
    $this->dolibarr->invoice('10', '100.00000000', ['2'], '100.00000000');
});

afterEach(fn () => Carbon::setTestNow());

$noUnbound = fn () => !UnlinkedMoney::supported();
$noTypes = fn () => !class_exists(ReferenceConflictException::class);

it('takes a credit of an unlinked invoice off the order, and counts it again once the invoice is linked again', function () {
    ($this->withCredit)();
    $tracer = ($this->tracer)();
    $tracer->trace('1001');
    expect(($this->position)()->creditMinor)->toBe(10000);

    $this->dolibarr->order('2', [], false);
    $trace = $tracer->trace('1001');

    expect(($this->movement)())->toBe(['credit', 'deallocated', null])->and(($this->position)()->creditMinor)->toBe(0)
        ->and($trace->review_code)->toBeNull()
        ->and($this->references->find($tracer->binding('1001', '10')))->toBeNull();

    // Read again, nothing more happens.
    $events = ($this->events)();
    $tracer->trace('1001');
    expect(($this->events)())->toBe($events);

    $this->dolibarr->order('2', ['10'], false);
    $tracer->trace('1001');
    expect(($this->position)()->creditMinor)->toBe(10000);
})->skip($noUnbound, 'aFina 0.1.86 tells its ledger');

it('lets aFina ask about a payment of an unlinked invoice, also while money is not reported any more', function (bool $reports) {
    ($this->withPayment)();
    ($this->tracer)()->trace('1001');
    $this->dolibarr->order('2', [], false);
    $trace = ($this->tracer)(reports: $reports)->trace('1001');

    expect(($this->movement)())->toBe(['payment', 'adopted', ExternalMoneyLedger::UNBOUND])
        ->and(($this->position)()->cashMinor)->toBe(10000)
        ->and($trace->review_code)->toBeNull();
})->with(['reported' => [true], 'switched off' => [false]])->skip($noUnbound, 'aFina 0.1.86 tells its ledger');

it('tells the ledger as the site is set up', function () {
    ($this->withPayment)();
    ($this->tracer)()->trace('1001');
    $this->dolibarr->order('2', [], false);
    $access = new OrderAccess(new SyncScope(ADOLIBARR_INV_CONN, 'live'), OrderExportSettings::fromConfig([]), fn () => adolibarrClient($this->dolibarr->http()),
        static fn () => new AdolibarrFakeShop());
    $trace = InvoiceTracer::make($access, $this->app, [])->trace('1001');

    expect(($this->movement)()[2])->toBe(UnlinkedMoney::supported() ? 'EXTERNAL_MONEY_UNBOUND' : null)
        ->and($trace->review_code)->toBe(UnlinkedMoney::supported() ? null : InvoiceTracer::REVIEW_UNLINKED_MONEY);
});

it('hands a money review from before the upgrade over to the ledger once, and closes it with a note', function (bool $listed) {
    ($this->withPayment)();
    $old = ($this->tracer)(tells: false);
    $old->trace('1001');
    $this->dolibarr->order('2', [], false);
    $open = $old->trace('1001');
    expect($open->review_code)->toBe(InvoiceTracer::REVIEW_UNLINKED_MONEY)->and(($this->movement)()[2])->toBeNull();

    // Also while Dolibarr does not say what is linked to the order.
    if (!$listed) {
        unset($this->dolibarr->orders['2']['linkedObjectsIds']);
    }

    $closed = ($this->tracer)()->trace('1001');

    expect(($this->movement)()[2])->toBe(ExternalMoneyLedger::UNBOUND)
        ->and($closed->review_code)->toBeNull()->and($closed->review_revision)->toBe($open->review_revision + 1)
        ->and($closed->decided_by)->toBe(InvoiceTracer::SYSTEM)->and($closed->decided_action)->toBe(InvoiceTracer::HANDED_OVER)
        ->and($closed->decided_reason)->toContain('Invoices: 10');

    $events = ($this->events)();
    expect(($this->tracer)()->trace('1001')->review_revision)->toBe($closed->review_revision)->and(($this->events)())->toBe($events);
})->with(['listed' => [true], 'not listed' => [false]])->skip($noUnbound, 'aFina 0.1.86 tells its ledger');

it('does not ask again about money a person checked before the upgrade', function () {
    ($this->withPayment)();
    $old = ($this->tracer)(tells: false);
    $old->trace('1001');
    $this->dolibarr->order('2', [], false);
    $open = $old->trace('1001');
    (new InvoiceReviews(new InvoiceStore(), fn () => $old))->resolveWith($open->id . ':' . $open->review_revision, InvoiceReviews::MONEY_CHECKED, 'admin', 'ok');
    $trace = ($this->tracer)()->trace('1001');

    expect(($this->movement)()[2])->toBeNull()->and($trace->review_code)->toBeNull()->and($trace->decided_by)->toBe('admin');
})->skip($noUnbound, 'aFina 0.1.86 tells its ledger');

it('asks a person itself while the ledger cannot be told, and hands over once it can', function (string $why) {
    ($this->withPayment)();
    ($this->tracer)()->trace('1001');
    $this->dolibarr->order('2', [], false);
    $columns = ['bound_through', 'unbound_from', 'waiting_code'];

    if ($why === 'source') {
        // An old export kept no source, and the shop cannot show the order now.
        DB::table('afina_external_refs')->where('entity_type', OrderExporter::ENTITY)->update(['metadata' => DB::raw("json_remove(metadata, '$.commerce_source')")]);
        $this->source = '';
    } else {
        foreach ($columns as $column) {
            DB::statement('ALTER TABLE ' . ExternalMoneyLedger::TABLE . " RENAME COLUMN {$column} TO {$column}_x");
        }

        $this->ledger = $this->app->build(ExternalMoneyLedger::class);
    }

    expect(($this->tracer)()->trace('1001')->review_code)->toBe(InvoiceTracer::REVIEW_UNLINKED_MONEY)
        ->and($this->references->find(($this->tracer)()->binding('1001', '10')))->toBeNull();

    $this->source = 'scommerce';

    foreach ($why === 'source' ? [] : $columns as $column) {
        DB::statement('ALTER TABLE ' . ExternalMoneyLedger::TABLE . " RENAME COLUMN {$column}_x TO {$column}");
    }

    expect(($this->tracer)()->trace('1001')->review_code)->toBeNull()->and(($this->movement)()[2])->toBe(ExternalMoneyLedger::UNBOUND);
})->with(['no source' => ['source'], 'no migration' => ['migration']])->skip($noUnbound, 'aFina 0.1.86 tells its ledger');

it('unlinks nothing when telling the ledger fails, and tells it at the next reading', function () {
    ($this->withPayment)();
    $tracer = ($this->tracer)();
    $tracer->trace('1001');
    $this->dolibarr->order('2', [], false);
    $armed = true;
    DB::listen(function ($query) use (&$armed) {
        if ($armed && str_starts_with($query->sql, 'insert') && str_contains($query->sql, ExternalMoneyLedger::EVENTS)) {
            $armed = false;

            throw new RuntimeException('connection lost');
        }
    });

    expect(fn () => $tracer->trace('1001'))->toThrow(RuntimeException::class)
        ->and(DB::table(InvoiceStore::LINKS)->value('link'))->toBe('linked')
        ->and($this->references->find($tracer->binding('1001', '10')))->not->toBeNull()
        ->and(($this->movement)()[2])->toBeNull();

    $tracer->trace('1001');
    expect(($this->movement)()[2])->toBe(ExternalMoneyLedger::UNBOUND)->and(DB::table(InvoiceStore::LINKS)->value('link'))->toBe('unlinked');
})->skip($noUnbound, 'aFina 0.1.86 tells its ledger');

it('tells the ledger again when a detach did not apply and the money was counted again meanwhile', function () {
    ($this->withCredit)();
    $tracer = ($this->tracer)();
    $tracer->trace('1001');
    $binding = $tracer->binding('1001', '10');
    $this->dolibarr->order('2', [], false);
    $tracer->trace('1001');

    // As after a detach that did not apply: still bound, and a report counted the credit again.
    $this->references->attach(new ReferenceBinding($binding, '10', ['link' => 'linked']));
    $this->dolibarr->order('2', ['10'], false);
    $facts = (new InvoiceReader(adolibarrClient($this->dolibarr->http())))->facts($this->dolibarr->invoices['10']);
    (new MoneyReporter($this->ledger, $this->references, fn () => ['source' => 'scommerce', 'total' => new Money(10000, 'EUR')]))->report(new SyncScope(ADOLIBARR_INV_CONN, 'live'), $facts);
    expect(($this->position)()->creditMinor)->toBe(10000);

    $this->dolibarr->order('2', [], false);
    $tracer->trace('1001');
    expect(($this->position)()->creditMinor)->toBe(0)->and($this->references->find($binding))->toBeNull();
})->skip($noUnbound, 'aFina 0.1.86 tells its ledger');

it('opens a review when another id has the binding of an invoice, until it is bound', function () {
    $tracer = ($this->tracer)();
    $this->references->attach(new ReferenceBinding($tracer->binding('1001', '10'), '99', ['link' => 'linked']));
    $trace = $tracer->trace('1001');
    $reviews = new InvoiceReviews(new InvoiceStore(), fn () => $tracer);
    $item = $reviews->open(1)[0];

    expect($trace->review_code)->toBe(InvoiceTracer::REVIEW_CONFLICT)->and(($this->next)())->toBe('2026-12-23 10:00')
        ->and($item->title)->toContain('invoice_review_conflict')->and($item->details['invoice_ids'])->toBe(['10'])->and($item->details['bound_ids'])->toBe(['99'])
        ->and(fn () => $reviews->resolveWith($item->id, InvoiceReviews::RECHECK, 'admin', ''))->toThrow('under another invoice id')
        ->and($tracer->trace('1001')->review_revision)->toBe($trace->review_revision);

    $this->references->detach($tracer->binding('1001', '10'), 'corrected');
    $reviews->resolveWith($item->id, InvoiceReviews::RECHECK, 'admin', 'corrected');

    expect($reviews->open(1))->toBe([])->and($this->references->find($tracer->binding('1001', '10'))?->externalId)->toBe('10');
})->skip($noTypes, 'aFina 0.1.86 tells its refusals apart');

it('reads the order again in the next run when other workers kept changing a binding, without a review', function () {
    ($this->withPayment)();
    $tracer = ($this->tracer)();
    $this->references->attach(new ReferenceBinding($tracer->binding('1001', '10'), '10', ['link' => 'manual']));
    // Every read of the binding is followed by a change of another worker, so the attach gives up.
    $busy = true;
    DB::listen(function ($query) use (&$busy) {
        if ($busy && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'afina_external_refs')) {
            $busy = false;
            DB::table('afina_external_refs')->where('entity_type', InvoiceTracer::ENTITY)->increment('revision');
            $busy = true;
        }
    });
    $trace = $tracer->trace('1001');
    $busy = false;

    expect($trace->review_code)->toBeNull()->and($trace->state)->toBe(InvoiceTracer::LINKED)->and(($this->next)())->toBe('2026-12-22 10:00')
        ->and($tracer->poll(10, 100))->toBe(1)->and(($this->next)())->toBe('2026-12-29 10:00');
})->skip($noTypes, 'aFina 0.1.86 tells its refusals apart');

it('stops binding an erased subject: no review and no early reading', function () {
    ($this->withPayment)();
    putenv(ErasurePepper::ENV . '=' . str_repeat('ab', 32));

    try {
        (new Erasures())->remember('erasure-1', ['1001']);
        $trace = ($this->tracer)()->trace('1001');

        expect($trace->review_code)->toBeNull()->and(($this->next)())->toBe('2026-12-29 10:00')
            ->and($this->references->find(($this->tracer)()->binding('1001', '10')))->toBeNull();
    } finally {
        putenv(ErasurePepper::ENV);
    }
});
