<?php

use Carbon\Carbon;
use Elcreator\aDolibarr\Dolibarr\DolibarrClient;
use Elcreator\aDolibarr\Invoices\InvoiceGate;
use Elcreator\aDolibarr\Invoices\InvoiceReader;
use Elcreator\aDolibarr\Invoices\InvoiceReviews;
use Elcreator\aDolibarr\Invoices\InvoiceStore;
use Elcreator\aDolibarr\Invoices\InvoiceTracer;
use Elcreator\aDolibarr\Invoices\MoneyReporter;
use Elcreator\aDolibarr\Invoices\PostingReader;
use Elcreator\aDolibarr\Orders\OrderExporter;
use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aFina\References\ExternalIdentity;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;

// Hand-written answers in the shape Dolibarr 20.0 is assumed to give (see InvoiceReader); not recorded fixtures.

const ADOLIBARR_INV_CONN = '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e09';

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
                $notes = array_values(array_filter($this->invoices, static fn (array $i) => (string) ($i['fk_facture_source'] ?? '') === $m[1] && (int) $i['type'] === 2));

                return $notes === [] ? $missing : $json($notes);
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

function adolibarrInvoiceExport(string $orderId, string $dolibarrId, string $connection = ADOLIBARR_INV_CONN, string $environment = 'live', array $meta = []): void
{
    (new ExternalReferenceRepository())->attach(new ReferenceBinding((new SyncScope($connection, $environment))->reference(OrderExporter::ENTITY, 'order', $orderId), $dolibarrId,
        $meta + ['state' => 'validated', 'verified' => true, 'ref' => 'CO-' . $dolibarrId, 'commerce_source' => 'scommerce']));

    // As the export does once it completes.
    if (($meta['verified'] ?? true) === true) {
        InvoiceStore::seed($connection, $environment, $orderId, $dolibarrId, 'scommerce');
    }
}

function adolibarrTracer(AdolibarrFakeInvoices $dolibarr, ?Closure $issuer = null, ?PostingReader $posting = null, ?MoneyReporter $money = null,
    string $connection = ADOLIBARR_INV_CONN, string $environment = 'live'): InvoiceTracer
{
    return new InvoiceTracer(new SyncScope($connection, $environment), new InvoiceReader(adolibarrClient($dolibarr->http()), $posting), new ExternalReferenceRepository(),
        new InvoiceStore(), $issuer, $money);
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
        ->and($first['payment'])->toBe(['status' => 'partial', 'paid_minor' => 4000,
            'payments' => [['ref' => 'PAY2612-0001', 'amount_minor' => 4000, 'date' => '2026-12-07T00:00:00Z', 'type' => 'VIR']]])
        ->and($first['credit'])->toBe(['status' => 'none', 'credited_minor' => 0, 'credit_notes' => []])
        ->and($second['payment']['status'])->toBe('none')
        ->and($second['credit'])->toBe(['status' => 'partial', 'credited_minor' => 2000,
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
        ->and(array_map(static fn ($a) => $a->key, (new InvoiceReviews(new InvoiceStore(), fn () => $tracer))->open(1)[0]->actions))->toBe(['recheck']);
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
        ->and(InvoiceGate::CREATES_INVOICES)->toBeFalse();
});

it('works without the money ledger of a newer aFina', function () {
    expect(MoneyReporter::supported('Elcreator\aFina\Finance\External\NoSuchLedger'))->toBeFalse()
        ->and(MoneyReporter::supported())->toBe(class_exists('Elcreator\aFina\Finance\External\ExternalMoneyLedger'));
});

/** The tracer with money reports, as InvoiceTracer::make() builds it when `invoices.report_money` is on. */
function adolibarrMoneyTracer(Illuminate\Container\Container $app, AdolibarrFakeInvoices $dolibarr, array $due): InvoiceTracer
{
    $app->singleton(Elcreator\aFina\Finance\ProviderRegistry::class);
    $app->singleton(Elcreator\aFina\Events\SubscriptionRegistry::class);
    $app->singleton(Elcreator\aFina\Events\EventPublisher::class, static fn ($app) => new Elcreator\aFina\Outbox\OutboxPublisher(
        $app->make(Elcreator\aFina\Events\SubscriptionRegistry::class), 'eu'));
    $app->make(Elcreator\aFina\Finance\ProviderRegistry::class)->registerInternalSource(MoneyReporter::SOURCE);
    $money = new MoneyReporter($app->make(Elcreator\aFina\Finance\External\ExternalMoneyLedger::class), new ExternalReferenceRepository(),
        static fn (string $orderId) => $due[$orderId] ?? null);

    return adolibarrTracer($dolibarr, money: $money);
}

function adolibarrMovements(): array
{
    return DB::table('afina_finance_external_money')->orderBy('id')->get(['kind', 'remote_id', 'allocation_id', 'amount_minor', 'state', 'code', 'source'])
        ->map(static fn ($row) => (array) $row)->all();
}

it('reports a partial payment and a credit note of an invoice to the money ledger once, and withdraws what Dolibarr no longer lists', function () {
    adolibarrInvoiceExport('1001', '2');
    $this->dolibarr->order('2', ['10']);
    $this->dolibarr->invoice('10', '100.00000000', ['2'], '40.00000000');
    $this->dolibarr->invoice('12', '20.00000000', [], '0', 1, ['type' => '2', 'fk_facture_source' => '10', 'total_ttc' => '-20.00000000']);
    $this->dolibarr->payments['10'] = [
        ['amount' => '40.00000000', 'type' => 'VIR', 'date' => 1796601600, 'ref' => 'PAY2612-0001'],
        // Without its ref a payment has no identity to adopt it by.
        ['amount' => '1.00000000', 'type' => 'LIQ', 'date' => 1796601600],
    ];
    $tracer = adolibarrMoneyTracer($this->app, $this->dolibarr, ['1001' => 10000]);

    $tracer->trace('1001');
    $first = adolibarrMovements();

    expect($first)->toHaveCount(2)
        ->and($first[0])->toMatchArray(['kind' => 'payment', 'remote_id' => 'PAY2612-0001', 'allocation_id' => '10', 'amount_minor' => 4000, 'state' => 'review',
            'code' => 'EXTERNAL_MONEY_PARTIAL', 'source' => 'dolibarr'])
        ->and($first[1])->toMatchArray(['kind' => 'credit', 'remote_id' => '12', 'allocation_id' => '10', 'amount_minor' => 2000]);

    // The same reading again adds nothing.
    $events = DB::table('afina_finance_external_money_events')->count();
    $tracer->trace('1001');
    expect(adolibarrMovements())->toBe($first)->and(DB::table('afina_finance_external_money_events')->count())->toBe($events);

    // A payment list that cannot be read says nothing about the payments.
    $this->dolibarr->payments['10'] = 500;
    $tracer->trace('1001');
    expect(adolibarrMovements()[0]['state'])->toBe('review');

    // The accountant removed the payment and abandoned the credit note.
    $this->dolibarr->payments['10'] = [];
    $this->dolibarr->invoices['12']['status'] = '3';
    $tracer->trace('1001');

    expect(array_column(adolibarrMovements(), 'state'))->toBe(['deallocated', 'reversed']);
});

it('reports a payment of an invoice of two orders with both orders as candidates, for a person to choose', function () {
    adolibarrInvoiceExport('1001', '2');
    adolibarrInvoiceExport('1002', '3');
    $this->dolibarr->order('2', ['10']);
    $this->dolibarr->order('3', ['10']);
    $this->dolibarr->invoice('10', '150.00000000', ['2', '3'], '0', 2);
    $this->dolibarr->payments['10'] = [['amount' => '150.00000000', 'type' => 'VIR', 'date' => 1796601600, 'ref' => 'PAY2612-0007']];
    $tracer = adolibarrMoneyTracer($this->app, $this->dolibarr, ['1001' => 10000, '1002' => 5000]);

    $tracer->trace('1001');
    $tracer->trace('1002');
    $row = DB::table('afina_finance_external_money')->first();
    $candidates = array_column(json_decode($row->candidates, true), 'id');
    sort($candidates);

    expect(DB::table('afina_finance_external_money')->count())->toBe(1)
        ->and($row->state)->toBe('review')
        ->and($candidates)->toBe(['1001', '1002']);
});
