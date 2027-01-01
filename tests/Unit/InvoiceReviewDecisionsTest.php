<?php

require_once __DIR__ . '/../mcp.php';

use Carbon\Carbon;
use Elcreator\aDolibarr\Invoices\InvoiceReader;
use Elcreator\aDolibarr\Invoices\InvoiceReviews;
use Elcreator\aDolibarr\Invoices\InvoiceStore;
use Elcreator\aDolibarr\Invoices\InvoiceTracer;
use Elcreator\aDolibarr\Invoices\UnlinkedMoney;
use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceConflictException;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Support\Facades\DB;

// What a person decides on an invoice review, and what the decision counts for. Uses the fakes of InvoiceTraceTest.php.

/** While $stops is true, the first matching write fails before it is made, on every database. */
function adolibarrStopsAt(string $write, bool &$stops): void
{
    DB::connection()->beforeExecuting(function (string $sql) use ($write, &$stops): void {
        if ($stops && preg_match($write, $sql) === 1) {
            throw new RuntimeException('interrupted');
        }
    });
}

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

afterEach(function () {
    Carbon::setTestNow();
    $_SESSION = [];
    AdolibarrTestCore::$loginUserId = 0;
    AdolibarrTestCore::$permissions = [];
});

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

    expect($shown->details['invoice_ids'])->toBe('10')->and($now->details['invoice_ids'])->toBe('10, 11')->and($now->id)->not->toBe($shown->id)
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
    adolibarrForgetSource();

    expect($tells()->trace('1001')->review_revision)->toBe($revision + 1)->and(($this->open)()->details['invoice_ids'])->toBe('10, 11')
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
        ->and(($this->open)()->details['invoice_ids'])->toBe('10, 11');
});

it('rolls an interrupted reading back, and the next one raises the revision once', function () {
    adolibarrReadWith($this, ['10', '11', '12']);
    $revision = adolibarrReadWith($this, ['11', '12'])->review_revision;
    $this->dolibarr->order('2', ['12'], false);
    $stops = true;
    adolibarrStopsAt('/^(delete from|update) .?afina_external_refs/', $stops);

    expect(adolibarrCaught(fn () => ($this->tracer)()->trace('1001'))->getMessage())->toContain('interrupted')
        ->and(($this->row)()->review_revision)->toBe($revision)->and(($this->link)('11')->link)->toBe('linked');

    $stops = false;

    expect(($this->tracer)()->trace('1001')->review_revision)->toBe($revision + 1)->and(($this->tracer)()->trace('1001')->review_revision)->toBe($revision + 1);
});

// ---------------------------------------------------------------- an invoice of an order of another issuer

it('accepts exactly the invoices shown, with a reason, and opens again for another one only', function () {
    $this->issuer = 'fakturoid';
    AdolibarrTestCore::$config['site_timezone'] = 'America/New_York';
    adolibarrReadWith($this, ['10', '11']);
    $item = ($this->open)();
    $this->dolibarr->requests = [];

    expect(($this->keys)())->toBe(['recheck', 'accept_issuer'])->and($item->details['invoice_ids'])->toBe('10, 11')
        ->and($item->action('accept_issuer')->needsConfirm)->toBeTrue()
        ->and(adolibarrCaught(fn () => $this->reviews->resolveWith($item->id, 'accept_issuer', 'manager:5', ' '))->getMessage())->toContain('needs a reason')
        ->and(($this->open)()->id)->toBe($item->id);

    $this->reviews->resolveWith($item->id, 'accept_issuer', 'manager:5', 'proforma');

    expect($this->dolibarr->requests)->toBe([])->and(($this->open)())->toBeNull()
        ->and(($this->row)())->state->toBe(InvoiceTracer::OTHER_ISSUER)->decided_by->toBe('manager:5')->decided_action->toBe('accept_issuer')->decided_reason->toBe('proforma')
        ->and(($this->link)('10'))->issuer_accepted_by->toBe('manager:5')->issuer_accepted_reason->toBe('proforma')
        ->issuer_accepted_ts->toEqual(Carbon::now()->getTimestamp())->issuer_accepted_zone->toBe('America/New_York')
        // A repeated answer, such as a second click.
        ->and(adolibarrCaught(fn () => $this->reviews->resolveWith($item->id, 'accept_issuer', 'manager:6', 'again')))->toBeInstanceOf(ReviewException::class)
        ->and(($this->link)('10')->issuer_accepted_by)->toBe('manager:5');

    // The same ones never again: read again, changed, unlinked and linked.
    $this->dolibarr->invoice('10', '120.00000000', ['2'], '120.00000000');
    expect(adolibarrReadWith($this, ['10', '11'])->review_code)->toBeNull()
        ->and(adolibarrReadWith($this, ['11'])->review_code)->not->toBe(InvoiceTracer::REVIEW_OTHER_ISSUER);
    DB::table(InvoiceStore::LINKS)->whereNull('money_settled_at')->update(['money_settled_at' => Carbon::now()]);
    expect(adolibarrReadWith($this, ['10', '11'])->review_code)->toBeNull();

    // Another one opens it, and it names only that one.
    expect(adolibarrReadWith($this, ['10', '11', '12'])->review_code)->toBe(InvoiceTracer::REVIEW_OTHER_ISSUER)
        ->and(($this->open)()->details['invoice_ids'])->toBe('12');
});

it('does not accept an invoice that was not shown', function () {
    $this->issuer = 'fakturoid';
    $revision = adolibarrReadWith($this, ['10'])->review_revision;
    $shown = ($this->open)();

    expect(adolibarrReadWith($this, ['10'])->review_revision)->toBe($revision);

    adolibarrReadWith($this, ['10', '11']);

    expect(adolibarrCaught(fn () => $this->reviews->resolveWith($shown->id, 'accept_issuer', 'manager:5', 'proforma'))->getMessage())->toContain('changed since it was shown')
        ->and(($this->link)('10')->issuer_accepted_ts)->toBeNull()->and(($this->open)()->details['invoice_ids'])->toBe('10, 11');

    // One less is no reason for a new revision; the answer counts for what is left.
    $now = ($this->open)()->id;
    $this->dolibarr->invoice('11', '100.00000000', ['2'], '100.00000000', 3);
    adolibarrReadWith($this, ['10', '11']);

    expect(($this->open)())->id->toBe($now)->and(($this->open)()->details['invoice_ids'])->toBe('10');
});

it('opens the review again at the end of a reading that had stored one more invoice when the others were accepted', function () {
    $this->issuer = 'fakturoid';
    adolibarrReadWith($this, ['10']);
    $id = ($this->open)()->id;
    // Accepted while the reading that finds 11 is under way: it asks for the issuer after it stored the invoices.
    $tracer = adolibarrTracer($this->dolibarr, function () use ($id) {
        ($this->link)('11')->issuer_accepted_ts === null && ($this->row)()->review_code !== null && $this->reviews->resolveWith($id, 'accept_issuer', 'manager:5', 'proforma');

        return 'fakturoid';
    });
    $this->dolibarr->order('2', ['10', '11'], false);
    $tracer->trace('1001');

    expect(($this->link)('10')->issuer_accepted_ts)->not->toBeNull()->and(($this->link)('11')->issuer_accepted_ts)->toBeNull()
        ->and(($this->open)()->details['invoice_ids'])->toBe('11')->and(($this->open)()->id)->not->toBe($id);
});

it('never writes over an acceptance given while the order was read', function () {
    $this->issuer = 'fakturoid';
    adolibarrReadWith($this, ['10']);
    $id = ($this->open)()->id;
    adolibarrTracer($this->dolibarr, function () use ($id) {
        $this->reviews->resolveWith($id, 'accept_issuer', 'manager:5', 'proforma');

        return 'fakturoid';
    })->trace('1001');

    expect(($this->open)())->toBeNull()->and(($this->row)()->decided_action)->toBe('accept_issuer');
});

it('keeps nothing of an acceptance that was interrupted', function () {
    $this->issuer = 'fakturoid';
    adolibarrReadWith($this, ['10']);
    $id = ($this->open)()->id;
    $stops = true;
    adolibarrStopsAt('/^update .?adolibarr_invoice_traces/', $stops);

    expect(adolibarrCaught(fn () => $this->reviews->resolveWith($id, 'accept_issuer', 'manager:5', 'proforma'))->getMessage())->toContain('interrupted')
        ->and(($this->link)('10')->issuer_accepted_ts)->toBeNull();

    $stops = false;
    $this->reviews->resolveWith($id, 'accept_issuer', 'manager:5', 'proforma');

    expect(($this->open)())->toBeNull();
});

it('offers to accept only once the review names its invoices, which one from before the update does at its next reading', function () {
    $this->issuer = 'fakturoid';
    adolibarrReadWith($this, ['10']);
    DB::table(InvoiceStore::TRACES)->update(['review_invoices' => null]);

    expect(($this->keys)())->toBe(['recheck'])
        ->and(adolibarrCaught(fn () => $this->reviews->resolveWith(($this->open)()->id, 'accept_issuer', 'manager:5', 'proforma'))->getMessage())->toContain('names no invoice');

    adolibarrReadWith($this, ['10']);

    expect(($this->keys)())->toBe(['recheck', 'accept_issuer'])->and(($this->open)()->details['invoice_ids'])->toBe('10');
});

it('shows every invoice id in texts that aFina does not cut', function () {
    $this->issuer = 'fakturoid';
    $ids = array_map(strval(...), range(2000000001, 2000000020));

    foreach ($ids as $id) {
        $this->dolibarr->invoice($id, '1.00000000', ['2'], '1.00000000');
        $this->dolibarr->payments[$id] = [];
    }

    adolibarrReadWith($this, $ids);
    $shown = array_filter(($this->open)()->toArray()['details'], static fn (string $name) => str_starts_with($name, 'invoice_ids'), ARRAY_FILTER_USE_KEY);

    expect(explode(', ', implode(', ', $shown)))->toBe($ids);
});

it('counts an answer only for the invoices that fit in the review, and asks about the others next', function (string $action) {
    $ids = array_map('strval', range(1001, 1125));
    $money = $action === 'money_checked';
    $money || $this->issuer = 'fakturoid';

    foreach ($ids as $id) {
        // Paid, so that there may be money to ask about.
        $this->dolibarr->invoice($id, '1.00000000', ['2'], '0', 2);
        $this->dolibarr->payments[$id] = [];
    }

    adolibarrReadWith($this, $ids);
    $money && adolibarrReadWith($this, []);
    $item = ($this->open)()->toArray();
    $shown = static fn (array $item) => explode(', ', implode(', ', array_filter($item['details'], static fn (string $name) => str_starts_with($name, 'invoice_ids'), ARRAY_FILTER_USE_KEY)));

    expect($shown($item))->toBe(array_slice($ids, 0, 120))->and($item['details']['more_invoices'])->toBe('5');

    $this->reviews->resolveWith($item['id'], $action, 'manager:5', 'checked');
    adolibarrReadWith($this, $money ? [] : $ids);
    $next = ($this->open)()->toArray();

    expect(DB::table(InvoiceStore::LINKS)->whereNotNull($money ? 'money_settled_at' : 'issuer_accepted_ts')->count())->toBe(120)
        ->and($shown($next))->toBe(array_slice($ids, 120))->and($next['details'])->not->toHaveKey('more_invoices');

    $this->reviews->resolveWith($next['id'], $action, 'manager:5', 'checked');
    expect(adolibarrReadWith($this, $money ? [] : $ids)->review_code)->not->toBe($item['code']);
})->with(['accept_issuer', 'money_checked']);

it('gives the review a new revision when an invoice that did not fit comes into view', function () {
    $this->issuer = 'fakturoid';
    $ids = array_map('strval', range(1001, 1121));

    foreach ($ids as $id) {
        $this->dolibarr->invoice($id, '1.00000000', ['2'], '1.00000000');
        $this->dolibarr->payments[$id] = [];
    }

    $revision = adolibarrReadWith($this, $ids)->review_revision;

    expect(adolibarrReadWith($this, $ids)->review_revision)->toBe($revision)
        ->and(adolibarrReadWith($this, array_slice($ids, 1))->review_revision)->toBe($revision + 1);
});

it('does not count an answer about money for an invoice that came into view when a shown one was linked again', function () {
    $ids = array_map('strval', range(2001, 2121));

    foreach ($ids as $id) {
        $this->dolibarr->invoice($id, '1.00000000', ['2'], '0', 2);
        $this->dolibarr->payments[$id] = [];
    }

    adolibarrReadWith($this, $ids);
    $revision = adolibarrReadWith($this, [])->review_revision;
    // As a reading does first: the link is stored before the review is looked at again.
    DB::table(InvoiceStore::LINKS)->where('invoice_id', '2001')->update(['link' => 'linked']);
    $shown = ($this->open)()->toArray();

    expect(implode(', ', $shown['details']))->not->toContain('2001')->not->toContain('2121')->and($shown['details']['more_invoices'])->toBe('1');

    DB::beginTransaction();
    $this->dolibarr->order('2', ['2001'], false);
    expect(($this->tracer)()->trace('1001')->review_revision)->toBe($revision + 1)->and(implode(', ', ($this->open)()->toArray()['details']))->toContain('2121');
    DB::rollBack();

    $this->dolibarr->order('2', ['2001'], false);
    $this->reviews->resolveWith($shown['id'], 'money_checked', 'manager:5', '');
    expect(DB::table(InvoiceStore::LINKS)->whereNotNull('money_settled_at')->count())->toBe(119)
        ->and(($this->link)('2121')->money_settled_at)->toBeNull()->and(($this->open)()->details['invoice_ids'])->toBe('2121');
});

it('shows a binding conflict once the invoices of the other issuer are accepted', function () {
    $this->issuer = 'fakturoid';
    (new ExternalReferenceRepository())->attach(new ReferenceBinding(($this->tracer)()->binding('1001', '10'), '99'));
    adolibarrReadWith($this, ['10']);
    $this->reviews->resolveWith(($this->open)()->id, 'accept_issuer', 'manager:5', 'proforma');

    expect((new InvoiceStore())->due(ADOLIBARR_INV_CONN, 'live', 10))->toBe(['1001'])
        ->and(adolibarrReadWith($this, ['10'])->review_code)->toBe(InvoiceTracer::REVIEW_CONFLICT);
})->skip(fn () => !class_exists(ReferenceConflictException::class), 'Needs aFina 0.1.86, which tells its refusals apart.');

// ---------------------------------------------------------------- a review of the other environment

it('closes a review of the environment the connection left, with a reason, and opens it again after switching back', function (string $cause) {
    $this->issuer = $cause === InvoiceTracer::REVIEW_OTHER_ISSUER ? 'fakturoid' : null;
    $read = function () use ($cause) {
        $this->dolibarr->order('2', $cause === InvoiceTracer::REVIEW_OTHER_ISSUER ? ['10'] : [], $cause === InvoiceTracer::REVIEW_MISSING);

        return ($this->tracer)()->trace('1001');
    };
    $cause === InvoiceTracer::REVIEW_UNLINKED_MONEY && adolibarrReadWith($this, ['10']);
    $open = $read();
    expect($open->review_code)->toBe($cause)->and(adolibarrCaught(fn () => $this->reviews->resolveWith(($this->open)()->id, 'close_environment', 'manager:5', 'old'))
        ->getMessage())->toContain('offers no action');

    $this->environment = 'test';
    $this->dolibarr->requests = [];
    $item = ($this->open)();
    $money = $cause === InvoiceTracer::REVIEW_UNLINKED_MONEY;

    expect(($this->keys)())->toBe(['close_environment'])
        ->and($item->action('close_environment')->confirm)->toBe('aDolibarr::global.invoice_review_close_environment_' . ($money ? 'money_confirm' : 'confirm'))
        ->and(adolibarrCaught(fn () => $this->reviews->resolveWith($item->id, 'close_environment', 'manager:5', ''))->getMessage())->toContain('needs a reason');

    foreach (['recheck', 'accept_issuer', 'money_checked', 'link'] as $other) {
        expect(adolibarrCaught(fn () => $this->reviews->resolveWith($item->id, $other, 'manager:5', 'x'))->getMessage())->toContain('another environment');
    }

    $this->reviews->resolveWith($item->id, 'close_environment', 'manager:5', 'the test shop is gone');

    expect(($this->open)())->toBeNull()->and($this->dolibarr->requests)->toBe([])
        ->and(($this->row)())->decided_action->toBe('close_environment')->decided_by->toBe('manager:5')->decided_reason->toBe('the test shop is gone')
        ->and(DB::table(InvoiceStore::LINKS)->whereNotNull('money_settled_at')->orWhereNotNull('issuer_accepted_ts')->count())->toBe(0)
        ->and(adolibarrCaught(fn () => $this->reviews->resolveWith($item->id, 'close_environment', 'manager:5', 'again')))->toBeInstanceOf(ReviewException::class);

    // Switched back: due at once, and the cause still stands.
    $this->environment = 'live';

    expect((new InvoiceStore())->due(ADOLIBARR_INV_CONN, 'live', 10))->toBe(['1001'])->and($read()->review_code)->toBe($cause)
        ->and(($this->open)()->id)->not->toBe($item->id)->and(($this->row)()->review_revision)->toBe($open->review_revision + 2)
        ->and(($this->open)()->details['invoice_ids'] ?? '')->toBe($item->details['invoice_ids'] ?? '')
        ->and($read()->review_revision)->toBe($open->review_revision + 2);
})->with([InvoiceTracer::REVIEW_MISSING, InvoiceTracer::REVIEW_OTHER_ISSUER, InvoiceTracer::REVIEW_UNLINKED_MONEY]);

it('opens nothing again after switching back once the cause is gone', function () {
    adolibarrReadWith($this, ['10', '11']);
    adolibarrReadWith($this, ['11']);
    $this->environment = 'test';
    $this->reviews->resolveWith(($this->open)()->id, 'close_environment', 'manager:5', 'test only');
    $this->environment = 'live';

    expect(adolibarrReadWith($this, ['10', '11'])->review_code)->toBeNull()->and(($this->row)()->review_invoices)->toBeNull();
});

it('does not ask again about money a person checked, after a review of another cause was closed in the other environment', function () {
    adolibarrReadWith($this, ['10', '11']);
    adolibarrReadWith($this, ['11']);
    $this->reviews->resolveWith(($this->open)()->id, 'money_checked', 'manager:5', '');
    // Unlinked before aDolibarr kept what was checked: nobody asks about it now either.
    DB::table(InvoiceStore::LINKS)->update(['money_settled_at' => null]);
    $this->dolibarr->order('2', []);
    DB::table(InvoiceStore::LINKS)->where('invoice_id', '11')->delete();
    expect(($this->tracer)()->trace('1001')->review_code)->toBe(InvoiceTracer::REVIEW_MISSING);
    $this->environment = 'test';
    $this->reviews->resolveWith(($this->open)()->id, 'close_environment', 'manager:5', 'test only');

    expect(($this->tracer)()->trace('1001')->review_code)->toBe(InvoiceTracer::REVIEW_MISSING);
});

it('keeps the usual actions when the environment of the connection cannot be read', function () {
    adolibarrReadWith($this, ['10']);
    adolibarrReadWith($this, []);
    $reviews = new InvoiceReviews(new InvoiceStore(), fn () => throw new RuntimeException('paused'));

    expect(array_map(static fn ($a) => $a->key, $reviews->open(1)[0]->actions))->toBe(['money_checked'])
        ->and(adolibarrCaught(fn () => $reviews->resolveWith($reviews->open(1)[0]->id, 'close_environment', 'manager:5', 'x'))->getMessage())->toContain('not active');
});

// ---------------------------------------------------------------- who decides, through aFina

/** @return array{0: InvoiceReviews, 1: string, 2: array<string, string>} the reviews with one open that offers the action */
function adolibarrOffering(object $test, string $action): array
{
    if ($action === 'money_checked') {
        adolibarrReadWith($test, ['10', '11']);
        adolibarrReadWith($test, ['11']);

        return [$test->reviews, ($test->open)()->id, []];
    }

    $test->issuer = $action === 'accept_issuer' ? 'fakturoid' : null;
    $test->dolibarr->order('2', $action === 'accept_issuer' ? ['10'] : []);
    ($test->tracer)()->trace('1001');
    $test->environment = $action === 'close_environment' ? 'test' : 'live';

    return [$test->reviews, ($test->open)()->id, $action === 'link' ? ['invoice_id' => '10'] : []];
}

function adolibarrReviewOperations(object $test, string $channel, array $permissions): Operations
{
    adolibarrMcpAs(5, $permissions);
    $sources = new ReviewSources();
    $sources->add($test->reviews);
    $test->app->instance(ReviewSources::class, $sources);

    return new Operations($test->app, new Access(5, $channel));
}

it('lets only a person check money, accept, link by hand or close a review of the other environment', function (string $action) {
    [$reviews, $id, $inputs] = adolibarrOffering($this, $action);
    $all = [Permissions::VIEW, Permissions::MANAGE, Permissions::CAPTURE];
    $act = ['source' => InvoiceReviews::KEY, 'id' => $id, 'action' => $action, 'inputs' => $inputs, 'reason' => 'the owner said so', 'confirm' => true];
    $links = DB::table(InvoiceStore::LINKS)->get()->toArray();

    expect(adolibarrCaught(fn () => adolibarrReviewOperations($this, Access::MCP, $all)->reviewAct($act, true))->getMessage())->toContain('Only a person')
        // The package refuses it as well, for an aFina that does not.
        ->and(adolibarrCaught(fn () => $reviews->resolveWithInputs($id, $action, 'mcp:5', 'x', $inputs))->getMessage())->toContain('Only a person')
        ->and(($this->open)()->id)->toBe($id)->and(DB::table(InvoiceStore::LINKS)->get()->toArray())->toEqual($links);

    adolibarrReviewOperations($this, Access::MANAGER, $all)->reviewAct($act);

    expect(($this->row)()->decided_by)->toBe('manager:5')->and(($this->row)()->review_code)->toBeNull();
})->with(['accept_issuer', 'link', 'close_environment', 'money_checked']);

it('links an invoice by hand only for a manager who may capture payments', function () {
    [, $id, $inputs] = adolibarrOffering($this, 'link');
    $act = ['source' => InvoiceReviews::KEY, 'id' => $id, 'action' => 'link', 'inputs' => $inputs, 'reason' => 'found it', 'confirm' => true];
    $this->dolibarr->requests = [];
    $operations = adolibarrReviewOperations($this, Access::MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    $offered = array_column($operations->reviews(['source' => InvoiceReviews::KEY])['sources'][0]['items'][0]['actions'], null, 'key');

    expect($offered['link']['allowed'])->toBeFalse()->and($offered['recheck'])->not->toHaveKey('allowed')
        ->and(adolibarrCaught(fn () => $operations->reviewAct($act))->getMessage())->toContain(Permissions::CAPTURE)
        ->and($this->dolibarr->requests)->toBe([])->and(DB::table(InvoiceStore::LINKS)->count())->toBe(0);
});

it('says in every text of a review what it means, and that the money was not checked where it was not', function () {
    $texts = require adolibarrPath('lang/en/global.php');
    preg_match_all('/invoice_review_[a-z_]+/', (string) file_get_contents(adolibarrPath('src/Invoices/InvoiceReviews.php')), $used);

    foreach (array_filter(array_unique($used[0]), static fn (string $key) => !str_ends_with($key, '_')) as $key) {
        expect($texts)->toHaveKey($key);
    }

    expect($texts)->toHaveKeys(['invoice_review_close_environment_confirm', 'invoice_review_missing_remedy', 'invoice_review_unlinked_money_remedy', 'invoice_review_conflict_remedy', 'invoice_review_other_issuer_remedy'])
        ->and($texts['invoice_review_close_environment_money_confirm'])->toContain('without checking the money')->and(strlen($texts['invoice_review_close_environment_money_confirm']))->toBeLessThanOrEqual(500)
        ->and(strlen($texts['invoice_review_accept_issuer_confirm']))->toBeLessThanOrEqual(500);
});
