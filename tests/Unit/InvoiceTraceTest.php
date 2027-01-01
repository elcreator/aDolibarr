<?php

use Carbon\Carbon;
use Elcreator\aDolibarr\Dolibarr\DolibarrClient;
use Elcreator\aDolibarr\Invoices\InvoiceGate;
use Elcreator\aDolibarr\Invoices\InvoiceReader;
use Elcreator\aDolibarr\Invoices\InvoiceReviews;
use Elcreator\aDolibarr\Invoices\InvoiceStore;
use Elcreator\aDolibarr\Invoices\InvoiceTracer;
use Elcreator\aDolibarr\Invoices\PostingReader;
use Elcreator\aDolibarr\Orders\OrderExporter;
use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Finance\External\AdoptionTarget;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFina\Finance\External\ExternalMovement;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\Privacy\ErasurePepper;
use Elcreator\aFina\Privacy\Erasures;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\References\ExternalIdentity;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;

// Hand-written answers in the shape Dolibarr 20.0 is assumed to give: the ordinary cases here have not been replaced by recordings yet
// (tests/Unit/InvoiceRecordedTest.php replays the recorded ones once tests/record-fixtures.php has run). Refusals, failures, bounds and a ledger
// reader's own requests stay hand-written, since Dolibarr cannot be made to give them.

/** A Dolibarr that serves orders, invoices, payments and credit notes from arrays, and counts every request. */
final class AdolibarrFakeInvoices
{
    /** @var array<string, array<string, mixed>> */
    public array $orders = [];
    /** @var array<string, array<string, mixed>> */
    public array $invoices = [];
    /** @var array<string, list<array<string, mixed>>|int> a status code answers instead of the list */
    public array $payments = [];
    /** @var list<string> */
    public array $requests = [];
    /** @var list<string> the credit-note id each list of credit notes starts after, '' for the first */
    public array $after = [];
    /** @var int|null the HTTP status Dolibarr answers with to a credit-note list that has `t.rowid` in sqlfilters */
    public ?int $refuseRowid = null;
    /** @var int|null the same for a list that asks for a sort */
    public ?int $refuseSort = null;
    /** @var int|null the same for every credit-note list */
    public ?int $refuseList = null;
    /** @var bool a list always answers with its first page */
    public bool $ignorePage = false;
    /** @var list<string> the sqlfilters and page of every credit-note list asked for */
    public array $lists = [];

    public function http(): Factory
    {
        return adolibarrHttp(['*' => function (Request $request) {
            $path = substr((string) parse_url($request->url(), PHP_URL_PATH), strlen('/api/index.php/'));
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $this->requests[] = $path;
            $json = static fn ($body, int $status = 200) => Factory::response(json_encode($body), $status, ['Content-Type' => 'application/json']);
            $missing = $json(['error' => ['code' => 404, 'message' => 'Not Found']], 404);

            if (preg_match('#^orders/(\d+)$#', $path, $m)) {
                return isset($this->orders[$m[1]]) ? $json($this->orders[$m[1]]) : $missing;
            }

            if (preg_match('#^invoices/(\d+)/payments$#', $path, $m)) {
                $payments = $this->payments[$m[1]] ?? [];

                return is_int($payments) ? $json(['error' => ['code' => $payments]], $payments) : $json($payments);
            }

            if (preg_match('#^invoices/(\d+)$#', $path, $m)) {
                return isset($this->invoices[$m[1]]) ? $json($this->invoices[$m[1]]) : $missing;
            }

            if ($path === 'invoices' && preg_match("#t\\.fk_facture_source:=:(\\d+)#", (string) ($query['sqlfilters'] ?? ''), $m)) {
                $after = preg_match("#t\\.rowid:>:(\\d+)#", (string) $query['sqlfilters'], $a) ? $a[1] : '';
                $this->after[] = $after;
                $this->lists[] = $query['sqlfilters'] . '|' . ($query['page'] ?? 0);
                $refused = $this->refuseList ?? ($after !== '' ? $this->refuseRowid : null) ?? (isset($query['sortfield']) ? $this->refuseSort : null);

                if ($refused !== null) {
                    return $json(['error' => ['code' => $refused, 'message' => 'refused']], $refused);
                }

                $notes = array_values(array_filter($this->invoices, static fn (array $i) => (string) ($i['fk_facture_source'] ?? '') === $m[1] && (int) $i['type'] === 2
                    && (int) $i['id'] > (int) $after));
                usort($notes, static fn (array $a, array $b) => (int) $a['id'] <=> (int) $b['id']);

                $page = array_slice($notes, ($this->ignorePage ? 0 : (int) ($query['page'] ?? 0)) * (int) ($query['limit'] ?? 100), (int) ($query['limit'] ?? 100));

                return $page === [] && (int) ($query['page'] ?? 0) === 0 ? $missing : $json($page);
            }

            if (str_starts_with($path, 'accountancy/')) {
                return $json([]);
            }

            throw new RuntimeException("Unexpected request {$path}");
        }]);
    }

    public function order(string $id, array $invoices, bool $billed = true, string $socid = '7'): void
    {
        $this->orders[$id] = ['id' => $id, 'socid' => $socid, 'billed' => $billed ? '1' : '0', 'linkedObjectsIds' => $invoices === [] ? [] : ['facture' => array_combine(
            array_map(static fn ($i) => (string) (100 + (int) $i), $invoices), $invoices)]];
    }

    /** @param list<string> $orders Dolibarr order ids the invoice is linked to */
    public function invoice(string $id, string $total, array $orders, string $remain, int $status = 1, array $extra = []): void
    {
        $this->invoices[$id] = $extra + ['id' => $id, 'ref' => 'FA2612-' . str_pad($id, 4, '0', STR_PAD_LEFT), 'type' => '0', 'socid' => '7', 'status' => (string) $status,
            'multicurrency_code' => 'EUR', 'multicurrency_tx' => '1.00000000', 'total_ttc' => $total, 'remaintopay' => $remain, 'date' => 1796515200,
            'date_validation' => 1796590063, 'linkedObjectsIds' => ['commande' => array_combine($orders, $orders)]];
    }
}

function adolibarrTracer(AdolibarrFakeInvoices $dolibarr, ?Closure $issuer = null, ?PostingReader $posting = null, string $connection = ADOLIBARR_INV_CONN,
    string $environment = 'live'): InvoiceTracer
{
    return new InvoiceTracer(new SyncScope($connection, $environment), new InvoiceReader(adolibarrClient($dolibarr->http()), $posting), new ExternalReferenceRepository(),
        new InvoiceStore(), $issuer);
}

beforeEach(function () {
    $this->app = adolibarrBoot();
    Carbon::setTestNow('2026-12-22 10:00:00');
    $this->dolibarr = new AdolibarrFakeInvoices();
});

afterEach(fn () => Carbon::setTestNow());

it('traces two orders on one invoice: each order is bound to it, and their own balance is not known', function () {
    adolibarrInvoiceExport('1001', '2');
    adolibarrInvoiceExport('1002', '3');
    $this->dolibarr->order('2', ['10']);
    $this->dolibarr->order('3', ['10']);
    $this->dolibarr->invoice('10', '150.00000000', ['2', '3'], '150.00000000');
    $tracer = adolibarrTracer($this->dolibarr);

    expect($tracer->trace('1001')->state)->toBe(InvoiceTracer::LINKED)
        ->and($tracer->trace('1002')->state)->toBe(InvoiceTracer::LINKED);

    $bound = (new ExternalReferenceRepository())->reverse(new ExternalIdentity('dolibarr', 'invoice', '10', ADOLIBARR_INV_CONN, 'live'));
    $view = $tracer->view('1001');

    $orders = array_map(static fn ($r) => $r->local->localId, $bound);
    sort($orders);

    expect($orders)->toBe(['1001', '1002'])
        ->and($view['balance'])->toBe(['invoiced_minor' => null, 'paid_minor' => null, 'credited_minor' => null, 'remaining_minor' => null])
        ->and($view['invoices'][0])->toMatchArray(['id' => '10', 'ref' => 'FA2612-0010', 'link' => 'linked', 'status' => 'validated', 'total_minor' => 15000,
            'remaining_minor' => 15000, 'orders_on_invoice' => 2, 'issued_at' => '2026-12-06T00:00:00Z'])
        ->and($view['invoices'][0]['payment'])->toBe(['status' => 'none', 'paid_minor' => 0, 'payments' => []]);
});

it('traces one order on two invoices with a partial payment and a credit note, each status apart, and sums its balance', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['10', '11']);
    $this->dolibarr->invoice('10', '100.00000000', ['2'], '60.00000000');
    $this->dolibarr->invoice('11', '50.00000000', ['2'], '30.00000000');
    $this->dolibarr->invoice('12', '20.00000000', [], '0', 1, ['type' => '2', 'fk_facture_source' => '11', 'ref' => 'AV2612-0001', 'total_ttc' => '-20.00000000']);
    $this->dolibarr->payments['10'] = [['amount' => '40.00000000', 'type' => 'VIR', 'date' => 1796601600, 'num' => '', 'ref' => 'PAY2612-0001', 'fk_bank_line' => '5']];
    $tracer = adolibarrTracer($this->dolibarr);

    $tracer->trace('1001');
    $view = $tracer->view('1001');
    [$first, $second] = $view['invoices'];

    expect($view['state'])->toBe(InvoiceTracer::LINKED)
        ->and($first['payment'])->toEqual(['status' => 'partial', 'paid_minor' => 4000,
            'payments' => [['ref' => 'PAY2612-0001', 'amount_minor' => 4000, 'date' => '2026-12-07T00:00:00Z', 'type' => 'VIR']]])
        ->and($first['credit'])->toBe(['status' => 'none', 'credited_minor' => 0, 'credit_notes' => []])
        ->and($second['payment']['status'])->toBe('none')
        ->and($second['credit'])->toEqual(['status' => 'partial', 'credited_minor' => 2000,
            'credit_notes' => [['id' => '12', 'ref' => 'AV2612-0001', 'amount_minor' => 2000, 'date' => '2026-12-06T00:00:00Z']]])
        ->and($view['balance'])->toBe(['invoiced_minor' => 15000, 'paid_minor' => 4000, 'credited_minor' => 2000, 'remaining_minor' => 9000])
        ->and($view['currency'])->toBe('EUR');
});

it('reads the same answers again without writing anything', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['10']);
    $this->dolibarr->invoice('10', '100.00000000', ['2'], '60.00000000');
    $this->dolibarr->payments['10'] = [['amount' => '40.00000000', 'type' => 'VIR', 'date' => 1796601600, 'ref' => 'PAY2612-0001']];
    $tracer = adolibarrTracer($this->dolibarr);
    $tracer->trace('1001');
    $links = DB::table(InvoiceStore::LINKS)->get()->toArray();
    $references = DB::table('afina_external_refs')->orderBy('id')->get(['id', 'revision', 'metadata'])->toArray();

    Carbon::setTestNow('2026-12-23 10:00:00');
    $tracer->trace('1001');

    expect(DB::table(InvoiceStore::LINKS)->get()->toArray())->toEqual($links)
        ->and(DB::table('afina_external_refs')->orderBy('id')->get(['id', 'revision', 'metadata'])->toArray())->toEqual($references)
        ->and(DB::table(InvoiceStore::TRACES)->value('checked_at'))->toStartWith('2026-12-23');

    // A payment booked since is a change of that invoice only.
    $this->dolibarr->payments['10'][] = ['amount' => '60.00000000', 'type' => 'CB', 'date' => 1796688000, 'ref' => 'PAY2612-0002'];
    $this->dolibarr->invoices['10']['remaintopay'] = '0';
    $this->dolibarr->invoices['10']['status'] = '2';
    $tracer->trace('1001');

    expect($tracer->view('1001')['invoices'][0])->toMatchArray(['status' => 'paid', 'remaining_minor' => 0])
        ->and($tracer->view('1001')['invoices'][0]['payment']['status'])->toBe('paid')
        ->and(DB::table(InvoiceStore::LINKS)->value('changed_at'))->toStartWith('2026-12-23');
});

it('keeps the posting status unsupported without a ledger reader, and unknown when the ledger cannot be read', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['10']);
    $this->dolibarr->invoice('10', '100.00000000', ['2'], '100.00000000');

    adolibarrTracer($this->dolibarr)->trace('1001');
    expect(adolibarrTracer($this->dolibarr)->view('1001')['invoices'][0]['posting'])->toBe(['status' => 'unsupported', 'posted_at' => null, 'reason' => 'no_ledger_reader']);

    $down = new class implements PostingReader {
        public function posting(DolibarrClient $client, array $invoice): array
        {
            throw new RuntimeException('ledger API unavailable');
        }
    };
    adolibarrTracer($this->dolibarr, posting: $down)->trace('1001');
    expect(adolibarrTracer($this->dolibarr)->view('1001')['invoices'][0]['posting'])->toBe(['status' => 'unknown', 'posted_at' => null, 'reason' => 'ledger_unavailable']);

    $posted = new class implements PostingReader {
        public function posting(DolibarrClient $client, array $invoice): array
        {
            return ['status' => 'posted', 'at' => '2026-12-20T09:00:00Z'];
        }
    };
    adolibarrTracer($this->dolibarr, posting: $posted)->trace('1001');
    expect(adolibarrTracer($this->dolibarr)->view('1001')['invoices'][0]['posting'])->toBe(['status' => 'posted', 'posted_at' => '2026-12-20T09:00:00Z', 'reason' => null]);
});

it('keeps what Dolibarr does not say unknown, never zero', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['10', '11']);
    $this->dolibarr->invoice('10', '100.00000000', ['2'], '100.00000000');
    // Another currency than the main one: the totals are in the main currency only.
    $this->dolibarr->invoice('11', '100.00000000', ['2'], '100.00000000', 1, ['multicurrency_code' => 'CZK', 'multicurrency_tx' => '25.10000000']);
    $this->dolibarr->payments['10'] = 500;
    $tracer = adolibarrTracer($this->dolibarr);
    $tracer->trace('1001');
    [$first, $second] = $tracer->view('1001')['invoices'];

    expect($first['payment'])->toBe(['status' => 'unknown', 'paid_minor' => null, 'payments' => []])
        ->and($first['total_minor'])->toBe(10000)
        ->and($second)->toMatchArray(['currency' => null, 'total_minor' => null, 'remaining_minor' => null])
        ->and($tracer->view('1001')['balance'])->toBe(['invoiced_minor' => null, 'paid_minor' => null, 'credited_minor' => null, 'remaining_minor' => null]);
});

it('waits while the order is not invoiced, and opens a review when Dolibarr says invoiced but links no invoice', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', [], billed: false);
    $tracer = adolibarrTracer($this->dolibarr);

    expect($tracer->trace('1001'))->state->toBe(InvoiceTracer::PENDING)->review_code->toBeNull();

    $this->dolibarr->order('2', []);
    $trace = $tracer->trace('1001');
    $reviews = new InvoiceReviews(new InvoiceStore(), fn () => $tracer);
    $item = $reviews->open(1)[0];

    expect($trace)->state->toBe(InvoiceTracer::MISSING_LINK)->review_code->toBe(InvoiceTracer::REVIEW_MISSING)
        ->and($reviews->openCount())->toBe(1)
        ->and($item->code)->toBe('INVOICE_LINK_MISSING')
        ->and($item->closableBy)->toBe(ReviewItem::CLOSABLE_ACTIONS_ONLY)
        ->and(array_map(static fn ($a) => $a->key, $item->actions))->toBe(['recheck', 'link'])
        ->and(adolibarrCaught(fn () => $reviews->resolve($item->id, 'manager:5', 'done'))->getMessage())->toContain('closes only')
        ->and(adolibarrCaught(fn () => $reviews->dismiss($item->id, 'manager:5', ''))->getMessage())->toContain('closes only');

    // Read again before the accountant fixed it: it stays open, and the decision is recorded.
    expect(adolibarrCaught(fn () => $reviews->resolveWith($item->id, 'recheck', 'manager:5', 'asked the accountant')))->toBeInstanceOf(ReviewException::class)
        ->and($reviews->openCount())->toBe(1)
        ->and(DB::table(InvoiceStore::TRACES)->first())->decided_by->toBe('manager:5')->decided_reason->toBe('asked the accountant');

    // The accountant links the invoice in Dolibarr; reading again closes the review.
    $this->dolibarr->order('2', ['10']);
    $this->dolibarr->invoice('10', '100.00000000', ['2'], '100.00000000');
    $reviews->resolveWith($item->id, 'recheck', 'manager:5', '');

    expect($reviews->openCount())->toBe(0)
        ->and(DB::table(InvoiceStore::TRACES)->value('state'))->toBe(InvoiceTracer::LINKED)
        ->and($reviews->find($item->id))->toBeNull();
});

it('opens no review while Dolibarr does not list the linked objects of the order, and keeps what it read when an invoice cannot be read', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->orders['2'] = ['id' => '2', 'socid' => '7', 'billed' => '1'];
    $tracer = adolibarrTracer($this->dolibarr);

    expect($tracer->trace('1001'))->state->toBe(InvoiceTracer::PENDING)->review_code->toBeNull();

    $this->dolibarr->order('2', ['10', '11']);
    $this->dolibarr->invoice('10', '100.00000000', ['2'], '100.00000000');
    // Another object than the invoice asked for says nothing about it.
    $this->dolibarr->invoices['11'] = ['id' => '99'];
    Carbon::setTestNow('2026-12-22 11:00:00');

    expect(adolibarrCaught(fn () => $tracer->trace('1001')))->toBeInstanceOf(Elcreator\aDolibarr\Dolibarr\DolibarrException::class)
        ->and(DB::table(InvoiceStore::LINKS)->pluck('invoice_id')->all())->toBe(['10'])
        ->and(DB::table(InvoiceStore::TRACES)->value('next_check_at'))->toStartWith('2026-12-23 11:00');
});

it('links an invoice a manager names only when Dolibarr shows an issued invoice of the same thirdparty', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', []);
    $this->dolibarr->invoice('10', '100.00000000', [], '100.00000000', 1, ['socid' => '8']);
    $this->dolibarr->invoice('11', '100.00000000', [], '100.00000000', 0);
    $this->dolibarr->invoice('12', '100.00000000', [], '0', 1, ['type' => '2']);
    $this->dolibarr->invoice('13', '100.00000000', [], '100.00000000');
    $tracer = adolibarrTracer($this->dolibarr);
    $tracer->trace('1001');
    $reviews = new InvoiceReviews(new InvoiceStore(), fn () => $tracer);
    $id = $reviews->open(1)[0]->id;
    $link = fn (string $invoice) => adolibarrCaught(fn () => $reviews->resolveWithInputs($id, 'link', 'manager:5', 'FA2612-0013 is the invoice', ['invoice_id' => $invoice]))->getMessage();

    expect($link('10'))->toContain('not for the thirdparty')
        ->and($link('11'))->toContain('not issued')
        ->and($link('12'))->toContain('credit note')
        ->and($link('99'))->toContain('no invoice 99')
        ->and($link('../10'))->toContain('no invoice')
        ->and(DB::table(InvoiceStore::LINKS)->count())->toBe(0);

    $reviews->resolveWithInputs($id, 'link', 'manager:5', 'FA2612-0013 is the invoice', ['invoice_id' => '13']);
    $trace = DB::table(InvoiceStore::TRACES)->first();

    expect($reviews->openCount())->toBe(0)
        ->and($trace)->state->toBe(InvoiceTracer::LINKED)->decided_action->toBe('link')->decided_reason->toBe('FA2612-0013 is the invoice')
        ->and(DB::table(InvoiceStore::LINKS)->value('link'))->toBe('manual')
        ->and((new ExternalReferenceRepository())->find($tracer->binding('1001', '13'))?->externalId)->toBe('13');

    // The manual link survives the next reading, though Dolibarr still links nothing.
    $tracer->trace('1001');
    expect($tracer->view('1001')['invoices'][0])->toMatchArray(['id' => '13', 'link' => 'manual']);
});

it('refuses a decision on a review shown before it changed', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', []);
    $tracer = adolibarrTracer($this->dolibarr);
    $tracer->trace('1001');
    $reviews = new InvoiceReviews(new InvoiceStore(), fn () => $tracer);
    $old = $reviews->open(1)[0]->id;

    // Closed and opened again: a new revision.
    $this->dolibarr->order('2', [], billed: false);
    $tracer->trace('1001');
    $this->dolibarr->order('2', []);
    $tracer->trace('1001');

    expect(adolibarrCaught(fn () => $reviews->resolveWith($old, 'recheck', 'manager:5', ''))->getMessage())->toContain('not open any more')
        ->and($reviews->open(1)[0]->id)->not->toBe($old);
});

it('refuses an action on a review once its connection works in another environment', function () {
    adolibarrInvoiceExport('1001', '2');
    adolibarrInvoiceExport('1001', '2', ADOLIBARR_INV_CONN, 'test');
    $this->dolibarr->order('2', []);
    $this->dolibarr->invoice('13', '100.00000000', [], '100.00000000');
    adolibarrTracer($this->dolibarr)->trace('1001');
    // The connection switched from live to test while the live review is open.
    $reviews = new InvoiceReviews(new InvoiceStore(), fn () => adolibarrTracer($this->dolibarr, environment: 'test'));
    $id = $reviews->open(1)[0]->id;
    $this->dolibarr->requests = [];

    expect(adolibarrCaught(fn () => $reviews->resolveWith($id, 'recheck', 'manager:5', ''))->getMessage())->toContain('another environment')
        ->and(adolibarrCaught(fn () => $reviews->resolveWithInputs($id, 'link', 'manager:5', '', ['invoice_id' => '13']))->getMessage())->toContain('another environment')
        ->and($this->dolibarr->requests)->toBe([])
        ->and(DB::table(InvoiceStore::TRACES)->where('environment', 'live')->first())->review_code->toBe(InvoiceTracer::REVIEW_MISSING)->decided_by->toBeNull()
        ->and(DB::table(InvoiceStore::TRACES)->where('environment', 'test')->value('decided_by'))->toBeNull()
        ->and(DB::table(InvoiceStore::LINKS)->count())->toBe(0)
        ->and($reviews->find($id))->not->toBeNull();
});

it('flags a Dolibarr invoice of an order aFina gave to another service', function () {
    adolibarrInvoiceExport('1001', '2');
    adolibarrInvoiceExport('1002', '3');
    $this->dolibarr->order('2', ['10']);
    $this->dolibarr->order('3', ['11']);
    $this->dolibarr->invoice('10', '100.00000000', ['2'], '100.00000000');
    $this->dolibarr->invoice('11', '100.00000000', ['3'], '100.00000000');
    $asked = [];
    $issuer = static function (string $environment, string $source, string $orderId) use (&$asked): ?string {
        $asked[] = "{$environment}/{$source}/{$orderId}";

        return $orderId === '1001' ? 'fakturoid' : 'dolibarr';
    };
    $tracer = adolibarrTracer($this->dolibarr, $issuer);

    expect($tracer->trace('1001'))->state->toBe(InvoiceTracer::OTHER_ISSUER)->review_code->toBe(InvoiceTracer::REVIEW_OTHER_ISSUER)
        ->and($tracer->trace('1002'))->state->toBe(InvoiceTracer::LINKED)->review_code->toBeNull()
        ->and($asked)->toBe(['live/scommerce/1001', 'live/scommerce/1002'])
        ->and(array_map(static fn ($a) => $a->key, (new InvoiceReviews(new InvoiceStore(), fn () => $tracer))->open(1)[0]->actions))->toBe(['recheck', 'accept_issuer']);
});

it('keeps connections and environments apart', function () {
    $other = '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e10';
    adolibarrInvoiceExport('1001', '2');
    adolibarrInvoiceExport('1001', '2', $other);
    adolibarrInvoiceExport('1001', '2', ADOLIBARR_INV_CONN, 'test');
    $this->dolibarr->order('2', ['10']);
    $this->dolibarr->invoice('10', '100.00000000', ['2'], '100.00000000');

    adolibarrTracer($this->dolibarr)->trace('1001');

    expect(adolibarrTracer($this->dolibarr, connection: $other)->view('1001'))->toMatchArray(['state' => 'pending', 'invoices' => [], 'balance' => null])
        ->and(adolibarrTracer($this->dolibarr, environment: 'test')->view('1001'))->toMatchArray(['state' => 'pending', 'invoices' => []])
        ->and(adolibarrTracer($this->dolibarr)->view('1001')['invoices'])->toHaveCount(1)
        ->and(adolibarrTracer($this->dolibarr, connection: $other)->trace('9999'))->toBeNull()
        ->and((new ExternalReferenceRepository())->reverse(new ExternalIdentity('dolibarr', 'invoice', '10', $other, 'live')))->toBe([]);
});

it('polls the seeded exports that are due within its bounds', function () {
    adolibarrInvoiceExport('1001', '2');
    adolibarrInvoiceExport('1002', '3');
    adolibarrInvoiceExport('1003', '4', meta: ['state' => 'created', 'verified' => false]);
    $this->dolibarr->order('2', ['10']);
    $this->dolibarr->order('3', [], billed: false);
    $this->dolibarr->invoice('10', '100.00000000', ['2'], '0', 2);
    $this->dolibarr->payments['10'] = [['amount' => '100.00000000', 'type' => 'VIR', 'date' => 1796601600, 'ref' => 'PAY2612-0001']];
    $tracer = adolibarrTracer($this->dolibarr);

    // One order's reading takes 4 requests: the bound stops before the next order.
    expect($tracer->poll(10, 4))->toBe(1)
        ->and($this->dolibarr->requests)->toBe(['orders/2', 'invoices/10', 'invoices/10/payments', 'invoices'])
        ->and($tracer->poll(10, 100))->toBe(1)
        ->and(DB::table(InvoiceStore::TRACES)->orderBy('order_id')->pluck('state', 'order_id')->all())->toBe(['1001' => 'linked', '1002' => 'pending']);

    // Nothing is due until its time: a paid and settled invoice after stale_days, the rest after interval_hours.
    $this->dolibarr->requests = [];
    expect($tracer->poll(10, 100))->toBe(0);
    Carbon::setTestNow('2026-12-23 10:00:01');
    expect($tracer->poll(10, 100))->toBe(1)
        ->and($this->dolibarr->requests)->toBe(['orders/3']);

    // A seed again changes nothing, and an unfinished export is traced as pending without a request.
    InvoiceStore::seed(ADOLIBARR_INV_CONN, 'live', '1001', '2', 'scommerce');
    $this->dolibarr->requests = [];
    expect(DB::table(InvoiceStore::TRACES)->where('order_id', '1001')->value('state'))->toBe('linked')
        ->and($tracer->trace('1003')->state)->toBe(InvoiceTracer::PENDING)
        ->and($this->dolibarr->requests)->toBe([]);
});

it('never lets aDolibarr create an invoice: capability, configuration and the issuer of the order all have to allow it', function () {
    $dolibarr = static fn () => 'dolibarr';

    expect((new InvoiceGate(true, $dolibarr))->refusals('live', 'scommerce', '1001'))->toBe(['capability'])
        ->and((new InvoiceGate(false, $dolibarr, true))->refusals('live', 'scommerce', '1001'))->toBe(['configuration'])
        ->and((new InvoiceGate(true, static fn () => 'fakturoid', true))->refusals('live', 'scommerce', '1001'))->toBe(['issuer:fakturoid'])
        ->and((new InvoiceGate(true, static fn () => null, true))->refusals('live', 'scommerce', '1001'))->toBe(['issuer_unknown'])
        ->and((new InvoiceGate(true, null, true))->allows('live', 'scommerce', '1001'))->toBeFalse()
        ->and((new InvoiceGate(true, $dolibarr, true))->allows('live', 'scommerce', '1001'))->toBeTrue()
        // The package declares invoicing as external_only, so the gate built from the declaration never allows it.
        ->and(InvoiceGate::declared(null, true, $dolibarr)->refusals('live', 'scommerce', '1001'))->toBe(['capability']);
});

it('reads the service aFina gave the order to, and an order of another service ends as other_issuer', function () {
    DB::table('afina_document_issuers')->insert(['id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e77', 'environment' => 'live', 'source' => 'scommerce', 'local_type' => 'order',
        'local_id' => '1001', 'state' => 'assigned', 'provider' => 'fakturoid', 'rule' => 'rule:1', 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
    $this->app->singleton(Elcreator\aFina\Documents\Issuers\DocumentIssuers::class, static fn ($app) => new Elcreator\aFina\Documents\Issuers\DocumentIssuers(
        new Elcreator\aFina\Documents\Issuers\IssuerRegistry(), static fn () => null, $app->make(Elcreator\aFina\Documents\DocumentQueries::class),
        $app->make(Elcreator\aFina\Delivery\DeliveryOperations::class), $app->make(Elcreator\aFina\Checkpoints\CheckpointRepository::class)));
    $issuer = InvoiceTracer::issuer($this->app);

    expect($issuer('live', 'scommerce', '1001'))->toBe('fakturoid')
        ->and($issuer('live', 'scommerce', '1002'))->toBeNull()
        ->and($issuer('test', 'scommerce', '1001'))->toBeNull();

    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['10']);
    $this->dolibarr->invoice('10', '100.00000000', ['2'], '100.00000000');

    expect(adolibarrTracer($this->dolibarr, $issuer)->trace('1001')->state)->toBe(InvoiceTracer::OTHER_ISSUER);
});

it('goes on with the next order when tracing one fails in an unexpected way, and checks that one again later', function () {
    adolibarrInvoiceExport('1001', '2');
    adolibarrInvoiceExport('1002', '3');
    $this->dolibarr->order('2', ['10']);
    $this->dolibarr->order('3', ['11']);
    $this->dolibarr->invoice('10', '100.00000000', ['2'], '100.00000000');
    $this->dolibarr->invoice('11', '100.00000000', ['3'], '100.00000000');
    $issuer = static fn (string $environment, string $source, string $orderId) => $orderId === '1001' ? throw new LogicException('broken') : null;
    $tracer = adolibarrTracer($this->dolibarr, $issuer);

    expect($tracer->poll(10, 100))->toBe(2)
        ->and(DB::table(InvoiceStore::TRACES)->orderBy('order_id')->pluck('next_check_at', 'order_id')->map(fn ($at) => substr((string) $at, 0, 16))->all())
        ->toBe(['1001' => '2026-12-23 10:00', '1002' => '2026-12-23 10:00'])
        ->and($tracer->poll(10, 100))->toBe(0);
});


it('keeps its request bound inside an order, counts every page of credit notes, and goes on where it stopped', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['10', '11', '12']);

    foreach (['10', '11', '12'] as $id) {
        $this->dolibarr->invoice($id, '100.00000000', ['2'], '100.00000000');
    }

    $tracer = adolibarrTracer($this->dolibarr);
    // Invoice 10 takes 3 requests, so with the order's 1 the bound of 6 stops invoice 11 before its credit notes.
    $tracer->poll(10, 6);

    expect($this->dolibarr->requests)->toBe(['orders/2', 'invoices/10', 'invoices/10/payments', 'invoices', 'invoices/11', 'invoices/11/payments'])
        ->and(DB::table(InvoiceStore::LINKS)->pluck('invoice_id')->all())->toBe(['10'])
        ->and(DB::table(InvoiceStore::TRACES)->first())->resume_invoice_id->toBe('11')->state->toBe('pending')->review_code->toBeNull();

    $this->dolibarr->requests = [];
    $tracer->poll(10, 5);

    // Invoice 10 is not read again; the order is, and the cycle ends with invoice 12.
    expect(array_slice($this->dolibarr->requests, 0, 2))->toBe(['orders/2', 'invoices/11'])
        ->and(array_count_values($this->dolibarr->requests)['invoices/10'] ?? 0)->toBe(0)
        ->and(DB::table(InvoiceStore::TRACES)->first())->resume_invoice_id->toBe('12')->state->toBe('pending');

    $this->dolibarr->requests = [];
    $tracer->poll(10, 100);

    expect(DB::table(InvoiceStore::LINKS)->pluck('invoice_id')->all())->toBe(['10', '11', '12'])
        ->and(DB::table(InvoiceStore::TRACES)->first())->resume_invoice_id->toBeNull()->state->toBe(InvoiceTracer::LINKED);

    // 120 credit notes are 3 pages: each page counts as a request.
    adolibarrInvoiceExport('1002', '3');
    $this->dolibarr->order('3', ['20']);
    $this->dolibarr->invoice('20', '100.00000000', ['3'], '100.00000000');

    for ($i = 0; $i < 120; $i++) {
        $this->dolibarr->invoice((string) (500 + $i), '1.00000000', [], '0', 1, ['type' => '2', 'fk_facture_source' => '20', 'total_ttc' => '-1.00000000']);
    }

    $this->dolibarr->requests = [];
    $tracer->poll(10, 5);

    expect(count($this->dolibarr->requests))->toBe(5)
        ->and(DB::table(InvoiceStore::TRACES)->where('order_id', '1002')->value('resume_invoice_id'))->toBe('20')
        ->and(DB::table(InvoiceStore::LINKS)->where('order_id', '1002')->count())->toBe(0);

    $tracer->poll(10, 6);

    expect(DB::table(InvoiceStore::TRACES)->where('order_id', '1002')->value('state'))->toBe(InvoiceTracer::LINKED)
        ->and($tracer->view('1002')['invoices'][0]['credit'])->toMatchArray(['status' => 'full', 'credited_minor' => 12000]);
});

it('goes on inside the credit notes of one invoice when they take more than the bound of a run', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['20']);
    $this->dolibarr->invoice('20', '200.00000000', ['2'], '100.00000000');
    $this->dolibarr->payments['20'] = [['ref' => 'PAY-1', 'amount' => '50.00000000', 'date' => '2026-12-20', 'type' => 'VIR']];

    for ($i = 0; $i < 150; $i++) {
        $this->dolibarr->invoice((string) (500 + $i), '1.00000000', [], '0', 1, ['type' => '2', 'fk_facture_source' => '20', 'total_ttc' => '-1.00000000']);
    }

    $tracer = adolibarrTracer($this->dolibarr);
    $runs = [];

    // At the smallest bound, 4 requests: the order and the invoice each run, then what is left of the invoice.
    for ($run = 0; $run < 3; $run++) {
        $this->dolibarr->requests = [];
        $tracer->poll(10, 4);
        $runs[] = $this->dolibarr->requests;
    }

    expect($runs)->toBe([
        ['orders/2', 'invoices/20', 'invoices/20/payments', 'invoices'],
        ['orders/2', 'invoices/20', 'invoices', 'invoices'],
        ['orders/2', 'invoices/20', 'invoices'],
    ])
        ->and($this->dolibarr->after)->toBe(['', '549', '599', '649'])
        ->and(DB::table(InvoiceStore::TRACES)->first())->state->toBe(InvoiceTracer::LINKED)->resume_invoice_id->toBeNull()->resume_progress->toBeNull()
        ->and($tracer->view('1001')['invoices'][0]['credit'])->toMatchArray(['status' => 'partial', 'credited_minor' => 15000])
        ->and($tracer->view('1001')['invoices'][0]['payment'])->toMatchArray(['paid_minor' => 5000]);
});

it('keeps what a run read of an invoice only for that invoice', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['20']);
    $this->dolibarr->invoice('20', '200.00000000', ['2'], '100.00000000');

    for ($i = 0; $i < 60; $i++) {
        $this->dolibarr->invoice((string) (500 + $i), '1.00000000', [], '0', 1, ['type' => '2', 'fk_facture_source' => '20', 'total_ttc' => '-1.00000000']);
    }

    $tracer = adolibarrTracer($this->dolibarr);
    $tracer->poll(10, 4);
    $kept = DB::table(InvoiceStore::TRACES)->value('resume_progress');

    // A run that stops before the credit notes keeps what the last one read.
    $tracer->poll(10, 1);
    expect(DB::table(InvoiceStore::TRACES)->value('resume_progress'))->toBe($kept)
        ->and(json_decode((string) $kept, true))->toMatchArray(['invoice' => '20', 'after' => '549'])
        ->and(json_decode((string) $kept, true)['notes'])->toHaveCount(50);

    // Dolibarr now links another invoice first: what was read of invoice 20 is not used for it.
    $this->dolibarr->order('2', ['19', '20']);
    $this->dolibarr->invoice('19', '100.00000000', ['2'], '100.00000000');
    DB::table(InvoiceStore::TRACES)->update(['resume_invoice_id' => '19']);
    $tracer->poll(10, 100);

    expect($tracer->view('1001')['invoices'])->toHaveCount(2)
        ->and(collect($tracer->view('1001')['invoices'])->firstWhere('id', '19')['credit'])->toMatchArray(['status' => 'none', 'credited_minor' => 0])
        ->and(collect($tracer->view('1001')['invoices'])->firstWhere('id', '20')['credit'])->toMatchArray(['credited_minor' => 6000])
        ->and(DB::table(InvoiceStore::TRACES)->value('resume_progress'))->toBeNull();
});

it('stops inside an order when the time is up', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['10', '11']);
    $this->dolibarr->invoice('10', '100.00000000', ['2'], '100.00000000');
    $this->dolibarr->invoice('11', '100.00000000', ['2'], '100.00000000');
    $left = 5;

    adolibarrTracer($this->dolibarr)->poll(10, 100, function () use (&$left): bool {
        return $left-- > 0;
    });

    // The check before the order and one before each request: the order's 1 and the first invoice's 3 fit, the second invoice does not.
    expect(count($this->dolibarr->requests))->toBe(4)
        ->and(DB::table(InvoiceStore::TRACES)->value('resume_invoice_id'))->toBe('11');
});

it('keeps an open missing-link review while a reading does not list the linked objects', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', []);
    $tracer = adolibarrTracer($this->dolibarr);

    expect($tracer->trace('1001'))->review_code->toBe(InvoiceTracer::REVIEW_MISSING);

    $revision = DB::table(InvoiceStore::TRACES)->value('review_revision');
    $this->dolibarr->orders['2'] = ['id' => '2', 'socid' => '7', 'billed' => '1'];

    expect($tracer->trace('1001'))->review_code->toBe(InvoiceTracer::REVIEW_MISSING)->state->toBe(InvoiceTracer::MISSING_LINK)->review_revision->toBe($revision);

    // An answer that lists them and shows an invoice closes it.
    $this->dolibarr->order('2', ['10']);
    $this->dolibarr->invoice('10', '100.00000000', ['2'], '100.00000000');

    expect($tracer->trace('1001'))->review_code->toBeNull()->state->toBe(InvoiceTracer::LINKED);
});

it('opens an issuer review only for an active invoice, and closes it once the accountant abandons the invoice', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['10']);
    $this->dolibarr->invoice('10', '100.00000000', ['2'], '100.00000000');
    $tracer = adolibarrTracer($this->dolibarr, static fn () => 'fakturoid');

    expect($tracer->trace('1001'))->review_code->toBe(InvoiceTracer::REVIEW_OTHER_ISSUER);

    $this->dolibarr->invoice('10', '100.00000000', ['2'], '100.00000000', 3);

    expect($tracer->trace('1001'))->review_code->toBeNull()->state->toBe(InvoiceTracer::LINKED);

    // A new active invoice of the other service's order reopens it.
    $this->dolibarr->order('2', ['10', '11']);
    $this->dolibarr->invoice('11', '100.00000000', ['2'], '100.00000000');

    expect($tracer->trace('1001'))->review_code->toBe(InvoiceTracer::REVIEW_OTHER_ISSUER);
});

it('detaches the binding of an invoice Dolibarr no longer links to the order, keeps the others, and binds it again once listed', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['10', '11']);
    $this->dolibarr->invoice('10', '100.00000000', ['2'], '100.00000000');
    $this->dolibarr->invoice('11', '50.00000000', ['2'], '50.00000000');
    $tracer = adolibarrTracer($this->dolibarr);
    $tracer->trace('1001');
    $references = new ExternalReferenceRepository();
    $link = fn (string $invoice) => $references->find($tracer->binding('1001', $invoice))?->metadata['link'];

    expect($link('10'))->toBe('linked')->and($link('11'))->toBe('linked');

    $this->dolibarr->order('2', ['11']);
    $tracer->trace('1001');
    $tracer->trace('1001');
    $history = $references->history($tracer->binding('1001', '10'));

    expect($link('10'))->toBeNull()
        ->and($history)->toHaveCount(1)
        ->and($history[0]->isLive())->toBeFalse()
        ->and($history[0]->detachReason)->toBe(InvoiceTracer::DETACH_REASON)
        ->and($link('11'))->toBe('linked')
        ->and(DB::table(InvoiceStore::LINKS)->where('invoice_id', '10')->value('link'))->toBe('unlinked');

    // Listed again, it is bound again: the same row, once, however often it is read.
    $this->dolibarr->order('2', ['10', '11']);
    $tracer->trace('1001');
    $tracer->trace('1001');
    $history = $references->history($tracer->binding('1001', '10'));

    expect($link('10'))->toBe('linked')
        ->and($history)->toHaveCount(1)
        ->and($history[0]->isLive())->toBeTrue()
        ->and(DB::table(InvoiceStore::LINKS)->where('invoice_id', '10')->value('link'))->toBe('linked');
})->skip(fn () => !method_exists(ExternalReferenceRepository::class, 'detach'), 'Needs aFina 0.1.84, which ends a binding.');

it('only marks the binding unlinked on an aFina that cannot detach, and detaches it once aFina can', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['10', '11']);
    $this->dolibarr->invoice('10', '100.00000000', ['2'], '100.00000000');
    $this->dolibarr->invoice('11', '50.00000000', ['2'], '50.00000000');
    $old = new InvoiceTracer(new SyncScope(ADOLIBARR_INV_CONN, 'live'), new InvoiceReader(adolibarrClient($this->dolibarr->http())), new ExternalReferenceRepository(),
        new InvoiceStore(), detaches: false);
    $old->trace('1001');
    $references = new ExternalReferenceRepository();
    $link = fn (string $invoice) => $references->find($old->binding('1001', $invoice))?->metadata['link'];

    $this->dolibarr->order('2', ['11']);
    $old->trace('1001');

    expect($link('10'))->toBe('unlinked')->and($link('11'))->toBe('linked');

    // After the upgrade the row is unlinked already, so nothing is marked anew: the stale binding is detached all the same.
    adolibarrTracer($this->dolibarr)->trace('1001');

    expect($link('10'))->toBeNull()->and($link('11'))->toBe('linked')
        ->and($references->history($old->binding('1001', '10'))[0]->detachReason)->toBe(InvoiceTracer::DETACH_REASON);

    // An older aFina links it again as before.
    $this->dolibarr->order('2', ['10', '11']);
    $old->trace('1001');

    expect($link('10'))->toBe('linked');
})->skip(fn () => !method_exists(ExternalReferenceRepository::class, 'detach'), 'Needs aFina 0.1.84, which ends a binding.');

it('lets a payment on an invoice unlinked from the second order bind only the first, in the kernel ledger', function () {
    adolibarrInvoiceExport('1001', '2');
    adolibarrInvoiceExport('1002', '3');
    $this->dolibarr->order('2', ['10']);
    $this->dolibarr->order('3', ['10']);
    $this->dolibarr->invoice('10', '150.00000000', ['2', '3'], '150.00000000');
    $tracer = adolibarrTracer($this->dolibarr);
    $tracer->trace('1001');
    $tracer->trace('1002');
    $this->app->instance('app', $this->app);
    $this->app->singleton(SubscriptionRegistry::class);
    $this->app->singleton(EventPublisher::class, fn ($app) => new OutboxPublisher($app->make(SubscriptionRegistry::class), 'local'));
    $this->app->singleton(ProviderRegistry::class);
    $this->app->make(ProviderRegistry::class)->registerInternalSource('dolibarr');
    $ledger = $this->app->make(ExternalMoneyLedger::class);
    $observe = function (string $payment) use ($ledger): array {
        $target = static fn (string $order) => new AdoptionTarget(new OrderIdentity('live', 'scommerce', $order), 'org-1', 'EUR', 15000,
            new ExternalIdentity('dolibarr', 'invoice', '10', ADOLIBARR_INV_CONN, 'live'), 'FA2612-0010');
        $ledger->observe(new ExternalMovement('dolibarr', ADOLIBARR_INV_CONN, 'live', 'org-1', ExternalMovement::PAYMENT, $payment, new Money(15000, 'EUR'),
            [$target('1001'), $target('1002')], occurredAt: '2026-12-22T09:00:00.000Z'));
        $candidates = json_decode((string) DB::table(ExternalMoneyLedger::TABLE)->where('remote_id', $payment)->value('candidates'), true);

        return array_values(array_map(static fn (array $c) => $c['id'], array_filter($candidates, static fn (array $c) => $c['bound'])));
    };

    expect($observe('pay-1'))->toBe(['1001', '1002']);

    $this->dolibarr->order('3', []);
    $tracer->trace('1002');

    expect($observe('pay-2'))->toBe(['1001']);

    // Linked again, it binds both again.
    $this->dolibarr->order('3', ['10']);
    $tracer->trace('1002');

    expect($observe('pay-3'))->toBe(['1001', '1002']);
})->skip(fn () => !method_exists(ExternalReferenceRepository::class, 'detach'), 'Needs aFina 0.1.84, which ends a binding.');

it('opens a review when it detaches an invoice whose money the ledger may count for the order already, until a person checked it', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['10', '11']);
    $this->dolibarr->invoice('10', '150.00000000', ['2'], '0.00000000', 2);
    $this->dolibarr->invoice('11', '50.00000000', ['2'], '50.00000000');
    $this->dolibarr->payments['10'] = [['amount' => '150.00000000', 'ref' => 'PAY-1', 'type' => 'VIR', 'date' => 1796601600]];
    $this->dolibarr->payments['11'] = [];
    $tracer = adolibarrTracer($this->dolibarr);
    $tracer->trace('1001');
    $this->app->instance('app', $this->app);
    $this->app->singleton(SubscriptionRegistry::class);
    $this->app->singleton(EventPublisher::class, fn ($app) => new OutboxPublisher($app->make(SubscriptionRegistry::class), 'local'));
    $this->app->singleton(ProviderRegistry::class);
    $ledger = $this->app->make(ExternalMoneyLedger::class);
    $order = new OrderIdentity('live', 'scommerce', '1001');
    $credit = new ExternalMovement('dolibarr', ADOLIBARR_INV_CONN, 'live', 'org-1', ExternalMovement::CREDIT, 'cn-1', new Money(15000, 'EUR'),
        [new AdoptionTarget($order, 'org-1', 'EUR', 15000, new ExternalIdentity('dolibarr', 'invoice', '10', ADOLIBARR_INV_CONN, 'live'), 'FA2612-0010')]);

    expect($ledger->observe($credit)->status)->toBe('adopted');

    $this->dolibarr->order('2', []);
    $after = $tracer->trace('1001');
    $reviews = new InvoiceReviews(new InvoiceStore(), fn () => $tracer);

    // The kernel keeps the adopted money as it is, also when it is reported again: only a person can take it off the order.
    expect($ledger->observe($credit)->status)->toBe('unchanged')
        ->and($ledger->position($order, 'EUR')->creditMinor)->toBe(15000)
        ->and($after->review_code)->toBe(InvoiceTracer::REVIEW_UNLINKED_MONEY)
        ->and($reviews->open(1))->toHaveCount(1)
        ->and($reviews->open(1)[0]->details['invoice_ids'])->toBe('10')
        ->and(array_map(static fn ($a) => $a->key, $reviews->open(1)[0]->actions))->toBe([InvoiceReviews::MONEY_CHECKED]);

    // Read again, it stays the same review: not reopened, not closed.
    $again = $tracer->trace('1001');
    $id = $after->id . ':' . $after->review_revision;

    expect($again->review_code)->toBe(InvoiceTracer::REVIEW_UNLINKED_MONEY)->and($again->review_revision)->toBe($after->review_revision)
        ->and(fn () => $reviews->resolveWith($id, InvoiceReviews::RECHECK, 'admin', ''))->toThrow(ReviewException::class);

    $reviews->resolveWith($id, InvoiceReviews::MONEY_CHECKED, 'admin', 'credit taken off in aFina');
    $closed = (new InvoiceStore())->trace(ADOLIBARR_INV_CONN, 'live', '1001');

    // Closed by the person; the reading after it shows what Dolibarr says now (no invoice linked to a billed order).
    expect($closed->decided_by)->toBe('admin')->and($closed->decided_action)->toBe(InvoiceReviews::MONEY_CHECKED)
        ->and($closed->review_code)->toBe(InvoiceTracer::REVIEW_MISSING);

    // Never reopened by later readings of the same detach.
    $tracer->trace('1001');

    expect((new InvoiceStore())->trace(ADOLIBARR_INV_CONN, 'live', '1001')->review_code)->toBe(InvoiceTracer::REVIEW_MISSING);
})->skip(fn () => !class_exists(ExternalMoneyLedger::class), 'Needs aFina 0.1.82, which has the money ledger.');

it('opens no money review when it detaches an invoice that shows no money', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['10', '11']);
    $this->dolibarr->invoice('10', '100.00000000', ['2'], '100.00000000');
    $this->dolibarr->invoice('11', '50.00000000', ['2'], '50.00000000');
    $this->dolibarr->payments['10'] = [];
    $this->dolibarr->payments['11'] = [];
    $tracer = adolibarrTracer($this->dolibarr);
    $tracer->trace('1001');
    $this->dolibarr->order('2', ['11']);

    expect($tracer->trace('1001')->review_code)->toBeNull()
        ->and((new ExternalReferenceRepository())->find($tracer->binding('1001', '10')))->toBeNull();
})->skip(fn () => !method_exists(ExternalReferenceRepository::class, 'detach'), 'Needs aFina 0.1.84, which ends a binding.');

it('opens the money review on an aFina that cannot detach too, where the binding still counts the money', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['10', '11']);
    $this->dolibarr->invoice('10', '100.00000000', ['2'], '60.00000000');
    $this->dolibarr->invoice('11', '50.00000000', ['2'], '50.00000000');
    $this->dolibarr->payments['10'] = [['amount' => '40.00000000', 'type' => 'VIR', 'date' => 1796601600, 'ref' => 'PAY2612-0001']];
    $old = new InvoiceTracer(new SyncScope(ADOLIBARR_INV_CONN, 'live'), new InvoiceReader(adolibarrClient($this->dolibarr->http())), new ExternalReferenceRepository(),
        new InvoiceStore(), detaches: false);
    $old->trace('1001');
    $this->dolibarr->order('2', ['11']);

    expect($old->trace('1001')->review_code)->toBe(InvoiceTracer::REVIEW_UNLINKED_MONEY);
});

it('closes the money review at the reading that shows the unlinked invoice linked to the order again', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['10', '11']);
    $this->dolibarr->invoice('10', '100.00000000', ['2'], '0', 2);
    $this->dolibarr->invoice('11', '50.00000000', ['2'], '50.00000000');
    $this->dolibarr->payments['10'] = [['amount' => '100.00000000', 'type' => 'VIR', 'date' => 1796601600, 'ref' => 'PAY2612-0001']];
    $tracer = adolibarrTracer($this->dolibarr);
    $tracer->trace('1001');
    $this->dolibarr->order('2', ['11']);
    $open = $tracer->trace('1001');

    expect($open->review_code)->toBe(InvoiceTracer::REVIEW_UNLINKED_MONEY);

    $this->dolibarr->order('2', ['10', '11']);
    $closed = $tracer->trace('1001');

    expect($closed->review_code)->toBeNull()->and($closed->review_revision)->toBe($open->review_revision + 1)
        ->and($closed->decided_by)->toBeNull();
});

it('never binds an erased subject again, and detaching its binding is no error', function (bool $removed) {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['10']);
    $this->dolibarr->invoice('10', '100.00000000', ['2'], '100.00000000');
    $tracer = adolibarrTracer($this->dolibarr);
    $tracer->trace('1001');
    putenv(ErasurePepper::ENV . '=' . str_repeat('ab', 32));

    try {
        (new Erasures())->remember('erasure-1', ['1001']);
        // The erasure itself deletes the subject's references; a binding written meanwhile may still be live.
        $removed && DB::table('afina_external_refs')->where('entity_type', InvoiceTracer::ENTITY)->where('local_id', '1001')->delete();
        $references = new ExternalReferenceRepository();
        $this->dolibarr->order('2', []);
        $tracer->trace('1001');

        expect($references->find($tracer->binding('1001', '10')))->toBeNull()
            ->and($references->history($tracer->binding('1001', '10')))->toHaveCount($removed ? 0 : 1);

        $this->dolibarr->order('2', ['10']);
        $tracer->trace('1001');

        expect($references->find($tracer->binding('1001', '10')))->toBeNull()
            ->and($references->history($tracer->binding('1001', '10')))->toHaveCount($removed ? 0 : 1);
    } finally {
        putenv(ErasurePepper::ENV);
    }
})->with(['removed by the erasure' => [true], 'still live' => [false]])->skip(fn () => !method_exists(ExternalReferenceRepository::class, 'detach'), 'Needs aFina 0.1.84, which ends a binding.');

it('reads an order again at the next interval, not after stale_days, when an invoice could not be bound', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['10']);
    $this->dolibarr->invoice('10', '100.00000000', ['2'], '0', 2);
    $this->dolibarr->payments['10'] = [['amount' => '100.00000000', 'type' => 'VIR', 'date' => 1796601600, 'ref' => 'PAY2612-0001']];
    $tracer = adolibarrTracer($this->dolibarr);
    // The binding is taken by another invoice, so aFina refuses the attach.
    (new ExternalReferenceRepository())->attach(new ReferenceBinding($tracer->binding('1001', '10'), '99', ['link' => 'linked']));
    $next = fn () => substr((string) DB::table(InvoiceStore::TRACES)->value('next_check_at'), 0, 16);

    expect($tracer->trace('1001')->state)->toBe(InvoiceTracer::LINKED)
        ->and($next())->toBe('2026-12-23 10:00');

    // Bound at the next reading, the settled order waits for stale_days again.
    DB::table('afina_external_refs')->where('entity_type', InvoiceTracer::ENTITY)->delete();
    $tracer->trace('1001');

    expect($next())->toBe('2026-12-29 10:00');
});

it('makes the credit of an invoice unknown when a credit note has no status or one it does not know', function (array $status) {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['10']);
    $this->dolibarr->invoice('10', '100.00000000', ['2'], '80.00000000');
    $this->dolibarr->invoice('12', '20.00000000', [], '0', 1, ['type' => '2', 'fk_facture_source' => '10', 'total_ttc' => '-20.00000000']);
    // Drafts and abandoned credit notes lower nothing and keep the credit known.
    $this->dolibarr->invoice('13', '5.00000000', [], '0', 0, ['type' => '2', 'fk_facture_source' => '10', 'total_ttc' => '-5.00000000']);
    $this->dolibarr->invoice('14', '5.00000000', [], '0', 3, ['type' => '2', 'fk_facture_source' => '10', 'total_ttc' => '-5.00000000']);
    $this->dolibarr->invoice('15', '7.00000000', [], '0', 1, ['type' => '2', 'fk_facture_source' => '10', 'total_ttc' => '-7.00000000']);
    unset($this->dolibarr->invoices['15']['status']);
    $this->dolibarr->invoices['15'] += $status;
    $tracer = adolibarrTracer($this->dolibarr);
    $tracer->trace('1001');
    $view = $tracer->view('1001');

    expect($view['invoices'][0]['credit']['status'])->toBe('unknown')
        ->and($view['invoices'][0]['credit']['credited_minor'])->toBeNull()
        ->and($view['balance']['credited_minor'])->toBeNull();

    // Without the unknown one, the issued credit note alone is the known credit.
    unset($this->dolibarr->invoices['15']);
    Carbon::setTestNow('2026-12-23 10:00:00');
    $tracer->trace('1001');

    expect($tracer->view('1001')['invoices'][0]['credit']['credited_minor'])->toBe(2000);
})->with([
    'no status' => [[]],
    'an unknown status' => [['status' => '9']],
    'an empty status' => [['status' => '']],
]);

it('lists credit notes by page number when Dolibarr refuses t.rowid in sqlfilters, and counts each page', function (int $status) {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['20']);
    $this->dolibarr->invoice('20', '100.00000000', ['2'], '100.00000000');

    for ($i = 0; $i < 120; $i++) {
        $this->dolibarr->invoice((string) (500 + $i), '1.00000000', [], '0', 1, ['type' => '2', 'fk_facture_source' => '20', 'total_ttc' => '-1.00000000']);
    }

    $this->dolibarr->refuseRowid = $status;
    $tracer = adolibarrTracer($this->dolibarr);
    $tracer->trace('1001');

    // The first 50 came after the sort; the refused request made the reader start the pages over without counting a credit note twice.
    expect($this->dolibarr->lists)->toHaveCount(5)
        ->and(array_map(static fn (string $l) => substr($l, -2), $this->dolibarr->lists))->toBe(['|0', '|0', '|0', '|1', '|2'])
        ->and($this->dolibarr->lists[2])->not->toContain('t.rowid')
        ->and($tracer->view('1001')['invoices'][0]['credit'])->toMatchArray(['status' => 'full', 'credited_minor' => 12000]);
})->with([400, 403, 500]);

it('goes on by page number across runs once Dolibarr refused the sort', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['20']);
    $this->dolibarr->invoice('20', '100.00000000', ['2'], '100.00000000');

    for ($i = 0; $i < 120; $i++) {
        $this->dolibarr->invoice((string) (500 + $i), '1.00000000', [], '0', 1, ['type' => '2', 'fk_facture_source' => '20', 'total_ttc' => '-1.00000000']);
    }

    $this->dolibarr->refuseList = null;
    $this->dolibarr->refuseSort = 400;
    $tracer = adolibarrTracer($this->dolibarr);
    $tracer->poll(10, 5);

    $kept = json_decode((string) DB::table(InvoiceStore::TRACES)->value('resume_progress'), true);

    expect($kept)->toMatchArray(['mode' => 'page', 'page' => 1])->and($kept['notes'])->toHaveCount(50);

    $tracer->poll(10, 100);

    expect($tracer->view('1001')['invoices'][0]['credit'])->toMatchArray(['status' => 'full', 'credited_minor' => 12000])
        ->and(DB::table(InvoiceStore::TRACES)->value('state'))->toBe(InvoiceTracer::LINKED);
});

it('keeps the credit unknown when Dolibarr refuses the page-number request as well', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['20']);
    $this->dolibarr->invoice('20', '100.00000000', ['2'], '100.00000000');
    $this->dolibarr->refuseList = 500;

    $tracer = adolibarrTracer($this->dolibarr);
    $tracer->trace('1001');

    // One request in each form, then it gives up: no loop, no zero.
    expect($this->dolibarr->lists)->toHaveCount(2)
        ->and($tracer->view('1001')['invoices'][0]['credit']['status'])->toBe('unknown');
});

function adolibarrLedgerReader(int $asks, bool $swallow = false): PostingReader
{
    return new class ($asks, $swallow) implements PostingReader {
        public function __construct(private int $asks, private bool $swallow)
        {
        }

        public function posting(DolibarrClient $client, array $invoice): array
        {
            try {
                for ($i = 1; $i <= $this->asks; $i++) {
                    $client->get("accountancy/bookkeeping/{$invoice['id']}", ['page' => $i]);
                }
            } catch (Throwable $e) {
                if (!$this->swallow) {
                    throw $e;
                }

                return ['status' => 'not_posted'];
            }

            return ['status' => 'posted', 'at' => '2026-12-20T09:00:00Z'];
        }
    };
}

it('counts the requests of a ledger reader against the bound of a run, and goes on where it stopped', function (bool $swallow) {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['10']);
    $this->dolibarr->invoice('10', '100.00000000', ['2'], '100.00000000');
    $tracer = adolibarrTracer($this->dolibarr, posting: adolibarrLedgerReader(3, $swallow));

    // The order, the invoice, its payments and credit notes are 4 requests: the bound of 6 leaves the ledger reader 2 of its 3.
    $tracer->poll(10, 6);

    expect($this->dolibarr->requests)->toBe(['orders/2', 'invoices/10', 'invoices/10/payments', 'invoices', 'accountancy/bookkeeping/10', 'accountancy/bookkeeping/10'])
        ->and(DB::table(InvoiceStore::TRACES)->first())->state->toBe('pending')->resume_invoice_id->toBe('10')
        ->and(DB::table(InvoiceStore::LINKS)->count())->toBe(0);

    // The run after reads neither the payments nor the credit notes again, and the posting is what the reader says.
    $this->dolibarr->requests = [];
    $tracer->poll(10, 100);

    expect($this->dolibarr->requests)->toBe(['orders/2', 'invoices/10', ...array_fill(0, 3, 'accountancy/bookkeeping/10')])
        ->and($tracer->view('1001')['invoices'][0]['posting'])->toBe(['status' => 'posted', 'posted_at' => '2026-12-20T09:00:00Z', 'reason' => null]);
})->with([[false], [true]]);

it('stops a run at the bound even when the ledger reader catches the exception that stops it', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['10']);
    $this->dolibarr->invoice('10', '100.00000000', ['2'], '100.00000000');
    $tracer = adolibarrTracer($this->dolibarr, posting: adolibarrLedgerReader(50, true));

    $tracer->poll(10, 10);

    // Never a posting status taken from a reader that was cut off.
    expect(count($this->dolibarr->requests))->toBe(10)
        ->and(DB::table(InvoiceStore::LINKS)->count())->toBe(0);
});

it('keeps the credit unknown when a later page of credit notes repeats the one before', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['20']);
    $this->dolibarr->invoice('20', '100.00000000', ['2'], '100.00000000');

    for ($i = 0; $i < 120; $i++) {
        $this->dolibarr->invoice((string) (500 + $i), '1.00000000', [], '0', 1, ['type' => '2', 'fk_facture_source' => '20', 'total_ttc' => '-1.00000000']);
    }

    [$this->dolibarr->refuseSort, $this->dolibarr->ignorePage] = [400, true];
    $tracer = adolibarrTracer($this->dolibarr);
    $tracer->trace('1001');

    // Page 0, then page 1 which is page 0 again: two requests in that form, not an endless list, and not 50 of 120 taken for all.
    expect(array_map(static fn (string $l) => substr($l, -2), $this->dolibarr->lists))->toBe(['|0', '|0', '|1'])
        ->and($tracer->view('1001')['invoices'][0]['credit'])->toMatchArray(['status' => 'unknown', 'credited_minor' => null])
        ->and($tracer->view('1001')['balance']['credited_minor'])->toBeNull();
});

it('sees a repeated page of credit notes across runs as well', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['20']);
    $this->dolibarr->invoice('20', '100.00000000', ['2'], '100.00000000');

    for ($i = 0; $i < 120; $i++) {
        $this->dolibarr->invoice((string) (500 + $i), '1.00000000', [], '0', 1, ['type' => '2', 'fk_facture_source' => '20', 'total_ttc' => '-1.00000000']);
    }

    [$this->dolibarr->refuseSort, $this->dolibarr->ignorePage] = [400, true];
    $tracer = adolibarrTracer($this->dolibarr);
    $tracer->poll(10, 5);

    expect(json_decode((string) DB::table(InvoiceStore::TRACES)->value('resume_progress'), true))->toMatchArray(['mode' => 'page', 'page' => 1]);

    // The next run asks page 1 alone and gets page 0 again.
    $tracer->poll(10, 100);

    expect($tracer->view('1001')['invoices'][0]['credit'])->toMatchArray(['status' => 'unknown', 'credited_minor' => null]);
});

it('keeps the failed page of credit notes as the next one when the run stops after the repeat is seen', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['20']);
    $this->dolibarr->invoice('20', '100.00000000', ['2'], '100.00000000');

    for ($i = 0; $i < 120; $i++) {
        $this->dolibarr->invoice((string) (500 + $i), '1.00000000', [], '0', 1, ['type' => '2', 'fk_facture_source' => '20', 'total_ttc' => '-1.00000000']);
    }

    [$this->dolibarr->refuseSort, $this->dolibarr->ignorePage] = [400, true];
    $tracer = adolibarrTracer($this->dolibarr, posting: adolibarrLedgerReader(1));
    // Order, invoice, payments, the refused sort, pages 0 and 1: the ledger reader's request is the seventh.
    $tracer->poll(10, 6);

    // Page 1 failed: a later run must ask it again, not start at page 2 and call the credit complete.
    expect(json_decode((string) DB::table(InvoiceStore::TRACES)->value('resume_progress'), true))->toMatchArray(['mode' => 'page', 'page' => 1]);

    $this->dolibarr->ignorePage = false;
    $tracer->poll(10, 100);

    expect($tracer->view('1001')['invoices'][0]['credit'])->toMatchArray(['status' => 'full', 'credited_minor' => 12000]);
});

it('starts the paged scan of credit notes again when a note before the saved page was deleted between runs', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['20']);
    $this->dolibarr->invoice('20', '100.00000000', ['2'], '100.00000000');

    for ($i = 0; $i < 120; $i++) {
        $this->dolibarr->invoice((string) (500 + $i), '0.50000000', [], '0', 1, ['type' => '2', 'fk_facture_source' => '20', 'total_ttc' => $i === 50 ? '-5.00000000' : '-0.50000000']);
    }

    $this->dolibarr->refuseSort = 400;
    $tracer = adolibarrTracer($this->dolibarr);
    // Order, invoice, payments, the refused sort and page 0 are 5 requests: the run stops with page 1 next.
    $tracer->poll(10, 5);

    expect(json_decode((string) DB::table(InvoiceStore::TRACES)->value('resume_progress'), true))->toMatchArray(['mode' => 'page', 'page' => 1, 'page_last' => '549']);

    // The first note goes: every later note moves one place up, so page 1 would skip note 550.
    unset($this->dolibarr->invoices['500']);
    $tracer->poll(10, 100);

    // 119 notes of 0.50 and the one of 5.00 in place of its 0.50: 64.00. Reading on from page 1 would miss the 5.00 and show 59.50.
    expect($tracer->view('1001')['invoices'][0]['credit'])->toMatchArray(['credited_minor' => 6400]);
});

it('remembers a refused binding across the runs of one cycle', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['10', '11']);

    foreach (['10', '11'] as $id) {
        $this->dolibarr->invoice($id, '100.00000000', ['2'], '0', 2);
        $this->dolibarr->payments[$id] = [['amount' => '100.00000000', 'type' => 'VIR', 'date' => 1796601600, 'ref' => 'PAY2612-000' . $id]];
    }

    $tracer = adolibarrTracer($this->dolibarr);
    (new ExternalReferenceRepository())->attach(new ReferenceBinding($tracer->binding('1001', '10'), '99', ['link' => 'linked']));
    // Invoice 10 is read and refused in the first run; the bound stops the run before invoice 11.
    $tracer->poll(10, 6);

    expect(DB::table(InvoiceStore::TRACES)->value('resume_invoice_id'))->toBe('11');

    $tracer->poll(10, 100);

    expect(DB::table(InvoiceStore::TRACES)->value('state'))->toBe(InvoiceTracer::LINKED)
        ->and(substr((string) DB::table(InvoiceStore::TRACES)->value('next_check_at'), 0, 16))->toBe('2026-12-23 10:00');

    // Once the binding is free, the skipped invoice is bound by the next cycle's reading and the order settles.
    DB::table('afina_external_refs')->where('entity_type', InvoiceTracer::ENTITY)->delete();
    $tracer->trace('1001');

    expect(substr((string) DB::table(InvoiceStore::TRACES)->value('next_check_at'), 0, 16))->toBe('2026-12-29 10:00');
});

it('reads an order again soon when the detach of an unlinked invoice did not apply', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['10', '11']);

    foreach (['10', '11'] as $id) {
        $this->dolibarr->invoice($id, '100.00000000', ['2'], '0', 2);
        $this->dolibarr->payments[$id] = [['amount' => '100.00000000', 'type' => 'VIR', 'date' => 1796601600, 'ref' => 'PAY2612-000' . $id]];
    }

    $tracer = adolibarrTracer($this->dolibarr);
    $tracer->trace('1001');
    $this->dolibarr->order('2', ['11']);

    // Another worker touches the binding right after the tracer read it, so the detach finds a newer revision and ends nothing.
    $armed = true;
    DB::listen(function ($query) use (&$armed) {
        if ($armed && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'afina_external_refs') && in_array('invoice', $query->bindings, true) && in_array('10', $query->bindings, true)) {
            $armed = false;
            DB::table('afina_external_refs')->where('entity_type', InvoiceTracer::ENTITY)->where('external_id', '10')->increment('revision');
        }
    });
    $tracer->trace('1001');

    $references = new ExternalReferenceRepository();

    expect($references->find($tracer->binding('1001', '10')))->not->toBeNull()
        ->and(substr((string) DB::table(InvoiceStore::TRACES)->value('next_check_at'), 0, 16))->toBe('2026-12-23 10:00');

    // The next reading detaches it, and the settled order waits for stale_days.
    $tracer->trace('1001');

    expect($references->find($tracer->binding('1001', '10')))->toBeNull()
        ->and(substr((string) DB::table(InvoiceStore::TRACES)->value('next_check_at'), 0, 16))->toBe('2026-12-29 10:00');
})->skip(fn () => !method_exists(ExternalReferenceRepository::class, 'detach'), 'Needs aFina 0.1.84, which ends a binding.');
