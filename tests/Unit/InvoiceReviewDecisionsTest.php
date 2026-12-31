<?php

use Carbon\Carbon;
use Elcreator\aDolibarr\Invoices\InvoiceReader;
use Elcreator\aDolibarr\Invoices\InvoiceReviews;
use Elcreator\aDolibarr\Invoices\InvoiceStore;
use Elcreator\aDolibarr\Invoices\InvoiceTracer;
use Elcreator\aDolibarr\Invoices\UnlinkedMoney;
use Elcreator\aDolibarr\Orders\OrderExporter;
use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Illuminate\Support\Facades\DB;

// What a person decides on an invoice review, and what the decision counts for. Uses the fakes of InvoiceTraceTest.php.

beforeEach(function () {
    $this->app = adolibarrBoot();
    Carbon::setTestNow('2026-12-22 10:00:00');
    $this->dolibarr = new AdolibarrFakeInvoices();
    $this->issuer = null;
    // The environment the connection works in now.
    $this->environment = 'live';
    $this->tracer = fn (string $environment = 'live'): InvoiceTracer => adolibarrTracer($this->dolibarr, fn () => $this->issuer, environment: $environment);
    $this->reviews = new InvoiceReviews(new InvoiceStore(), fn () => ($this->tracer)($this->environment));
    $this->open = fn (): ?ReviewItem => $this->reviews->open(1)[0] ?? null;
    $this->row = fn (string $environment = 'live'): object => (new InvoiceStore())->trace(ADOLIBARR_INV_CONN, $environment, '1001');
    $this->link = fn (string $invoiceId): object => DB::table(InvoiceStore::LINKS)->where('invoice_id', $invoiceId)->first();
    $this->keys = fn (): array => array_map(static fn ($a) => $a->key, ($this->open)()->actions);

    foreach (['10', '11', '12'] as $id) {
        $this->dolibarr->invoice($id, '100.00000000', ['2'], '0', 2);
        $this->dolibarr->payments[$id] = [['amount' => '100.00000000', 'type' => 'VIR', 'date' => 1796601600, 'ref' => 'PAY-' . $id]];
    }

    adolibarrInvoiceExport('1001', '2');
});

afterEach(fn () => Carbon::setTestNow());

/** Dolibarr links these invoices to the order now, and the order is read. */
function adolibarrReadWith(object $test, array $invoices, string $environment = 'live'): object
{
    $test->dolibarr->order('2', $invoices, false);

    return ($test->tracer)($environment)->trace('1001');
}

it('gives an open money review a new revision when one more invoice waits, and an answer to the old one settles nothing', function () {
    adolibarrReadWith($this, ['10', '11', '12']);
    adolibarrReadWith($this, ['11', '12']);
    $shown = ($this->open)();
    adolibarrReadWith($this, ['12']);
    $now = ($this->open)();

    expect($shown->details['invoice_ids'])->toBe(['10'])->and($now->details['invoice_ids'])->toBe(['10', '11'])->and($now->id)->not->toBe($shown->id)
        ->and($now->createdAt->getTimestamp())->toBe($shown->createdAt->getTimestamp())
        ->and(adolibarrCaught(fn () => $this->reviews->resolveWith($shown->id, 'money_checked', 'manager:5', '')))->toBeInstanceOf(ReviewException::class)
        ->and(($this->link)('10')->money_settled_at)->toBeNull()->and(($this->link)('11')->money_settled_at)->toBeNull();

    $this->reviews->resolveWith($now->id, 'money_checked', 'manager:5', '');

    expect(($this->open)())->toBeNull()->and(($this->link)('10')->money_settled_at)->not->toBeNull()->and(($this->link)('11')->money_settled_at)->not->toBeNull();
});

it('keeps the revision of a money review while no invoice is added, also when one is linked again', function () {
    adolibarrReadWith($this, ['10', '11', '12']);
    $revision = adolibarrReadWith($this, ['12'])->review_revision;

    expect(adolibarrReadWith($this, ['12'])->review_revision)->toBe($revision)
        ->and(adolibarrReadWith($this, ['11', '12'])->review_revision)->toBe($revision)
        // Only an answer after this one was seen again counts for it.
        ->and(adolibarrReadWith($this, ['12'])->review_revision)->toBe($revision + 1);
});

it('gives a money review a new revision when an invoice a person checked is found still bound', function () {
    adolibarrReadWith($this, ['10', '11']);
    adolibarrReadWith($this, ['11']);
    $this->reviews->resolveWith(($this->open)()->id, 'money_checked', 'manager:5', '');
    $revision = adolibarrReadWith($this, [])->review_revision;
    $tells = fn () => new InvoiceTracer(new SyncScope(ADOLIBARR_INV_CONN, 'live'), new InvoiceReader(adolibarrClient($this->dolibarr->http())), new ExternalReferenceRepository(),
        new InvoiceStore(), unlinkedMoney: new UnlinkedMoney(fn () => throw new LogicException('Not asked without an order.'), fn () => null));
    // As after a detach that did not apply; the ledger cannot be told, because the order names no source.
    (new ExternalReferenceRepository())->attach(new ReferenceBinding(($this->tracer)()->binding('1001', '10'), '10', ['link' => 'linked']));
    DB::table('afina_external_refs')->where('entity_type', OrderExporter::ENTITY)->update(['metadata' => DB::raw("json_remove(metadata, '$.commerce_source')")]);

    expect($tells()->trace('1001')->review_revision)->toBe($revision + 1)->and(($this->open)()->details['invoice_ids'])->toBe(['10', '11'])
        ->and($tells()->trace('1001')->review_revision)->toBe($revision + 1);
});

it('checks only the money the review names, and keeps when an earlier one was checked', function () {
    adolibarrReadWith($this, ['10', '11', '12']);
    $this->dolibarr->invoice('12', '100.00000000', ['2'], '100.00000000');
    $this->dolibarr->payments['12'] = [];
    adolibarrReadWith($this, ['11', '12']);
    $this->reviews->resolveWith(($this->open)()->id, 'money_checked', 'manager:5', '');
    $first = ($this->link)('10')->money_settled_at;
    Carbon::setTestNow('2026-12-23 10:00:00');
    adolibarrReadWith($this, []);
    $this->reviews->resolveWith(($this->open)()->id, 'money_checked', 'manager:5', '');

    // 12 carries no money: nobody was asked about it.
    expect(($this->link)('10')->money_settled_at)->toBe($first)->and(($this->link)('11')->money_settled_at)->not->toBeNull()
        ->and(($this->link)('12')->money_settled_at)->toBeNull();
});

it('refuses an answer when the review changes between its check and its lock, and keeps nothing of it', function () {
    adolibarrReadWith($this, ['10', '11', '12']);
    adolibarrReadWith($this, ['11', '12']);
    $id = ($this->open)()->id;
    // Another worker reads the order while the connection of the answer is resolved.
    $reviews = new InvoiceReviews(new InvoiceStore(), function () {
        adolibarrReadWith($this, ['12']);

        return ($this->tracer)();
    });

    expect(adolibarrCaught(fn () => $reviews->resolveWith($id, 'money_checked', 'manager:5', ''))->getMessage())->toContain('changed since it was shown')
        ->and(($this->link)('10')->money_settled_at)->toBeNull()->and(($this->row)()->decided_by)->toBeNull()
        ->and(($this->open)()->details['invoice_ids'])->toBe(['10', '11']);
});

it('rolls an interrupted reading back, and the next one raises the revision once', function () {
    adolibarrReadWith($this, ['10', '11', '12']);
    $revision = adolibarrReadWith($this, ['11', '12'])->review_revision;
    $this->dolibarr->order('2', ['12'], false);
    DB::statement("CREATE TRIGGER stop BEFORE DELETE ON afina_external_refs BEGIN SELECT RAISE(ABORT, 'interrupted'); END");
    DB::statement("CREATE TRIGGER stop_update BEFORE UPDATE ON afina_external_refs BEGIN SELECT RAISE(ABORT, 'interrupted'); END");

    expect(adolibarrCaught(fn () => ($this->tracer)()->trace('1001'))->getMessage())->toContain('interrupted')
        ->and(($this->row)()->review_revision)->toBe($revision)->and(($this->link)('11')->link)->toBe('linked');

    DB::statement('DROP TRIGGER stop');
    DB::statement('DROP TRIGGER stop_update');

    expect(($this->tracer)()->trace('1001')->review_revision)->toBe($revision + 1)->and(($this->tracer)()->trace('1001')->review_revision)->toBe($revision + 1);
});
