<?php

use Carbon\Carbon;
use Elcreator\aDolibarr\Invoices\InvoiceReader;
use Elcreator\aDolibarr\Invoices\InvoiceStore;
use Elcreator\aDolibarr\Invoices\InvoiceTracer;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;

/**
 * The invoice reader against Dolibarr 20.0.4 answers recorded by tests/record-fixtures.php (`invoice-*` files). Until the
 * recorder has run on the stand the files do not exist and these tests skip: nothing here is hand-written.
 */

/** A Dolibarr that answers only what was recorded: a request no fixture matches (method, path, query) fails the test. */
final class AdolibarrRecordedDolibarr
{
    /** @var list<string> */
    public array $requests = [];

    public function __construct(private string $directory)
    {
    }

    public static function recorded(): bool
    {
        return is_file(adolibarrPath('tests/fixtures/dolibarr/20.0/invoice-partly-paid.json'));
    }

    public function http(): Factory
    {
        $files = glob($this->directory . '/invoice*.json') ?: [];

        return adolibarrHttp(['*' => function (Request $request) use ($files) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $this->requests[] = substr($path, strlen('/api/index.php/')) . ($query === [] ? '' : '?' . http_build_query($query));

            foreach ($files as $file) {
                $fixture = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);

                if ($fixture['request']['method'] === $request->method() && $fixture['request']['path'] === $path && self::same($fixture['request']['query'] ?? [], $query)) {
                    return Factory::response(json_encode($fixture['body']), $fixture['status'], ['Content-Type' => 'application/json']);
                }
            }

            throw new RuntimeException("No recorded answer for {$request->method()} {$path}?" . http_build_query($query));
        }]);
    }

    /** Query values compare as strings: the recorder wrote integers, the client sends text. */
    private static function same(array $recorded, array $sent): bool
    {
        ksort($recorded);
        ksort($sent);

        return array_map('strval', $recorded) === array_map('strval', $sent);
    }
}

function adolibarrRecorded(string $name): array
{
    return adolibarrFixture($name);
}

/** The Dolibarr id in the path of a recorded request: `orders/12` gives 12. */
function adolibarrRecordedId(string $name): string
{
    return basename((string) adolibarrRecorded($name)['request']['path']);
}

beforeEach(function () {
    $this->app = adolibarrBoot();
    Carbon::setTestNow('2026-12-22 10:00:00');
    $this->recorded = new AdolibarrRecordedDolibarr(adolibarrPath('tests/fixtures/dolibarr/20.0'));
});

afterEach(fn () => Carbon::setTestNow());

function adolibarrRecordedTracer(AdolibarrRecordedDolibarr $dolibarr): InvoiceTracer
{
    return new InvoiceTracer(new Elcreator\aDolibarr\Sync\SyncScope(ADOLIBARR_INV_CONN, 'live'), new InvoiceReader(adolibarrClient($dolibarr->http())),
        new ExternalReferenceRepository(), new InvoiceStore());
}

it('has the field names the reader reads in Dolibarr 20.0.4', function () {
    $order = adolibarrRecorded('invoice-order-one-invoice')['body'];
    $invoice = adolibarrRecorded('invoice-partly-paid')['body'];
    $payment = adolibarrRecorded('invoice-partly-paid-payments')['body'][0];
    $note = adolibarrRecorded('invoice-credit-notes-first')['body'][0];

    expect($order)->toHaveKeys(['id', 'socid', 'billed', 'linkedObjectsIds'])
        ->and(array_map('strval', $order['linkedObjectsIds']['facture']))->toContain(adolibarrRecordedId('invoice-partly-paid'))
        ->and($invoice)->toHaveKeys(['id', 'ref', 'type', 'socid', 'status', 'total_ttc', 'remaintopay', 'date', 'multicurrency_code', 'linkedObjectsIds'])
        ->and(array_map('strval', $invoice['linkedObjectsIds']['commande']))->toContain(adolibarrRecordedId('invoice-order-one-invoice'))
        ->and($payment)->toHaveKeys(['ref', 'amount', 'date', 'type'])
        ->and($note)->toHaveKeys(['id', 'ref', 'status', 'total_ttc', 'date', 'type', 'fk_facture_source'])
        ->and((int) $note['type'])->toBe(2)
        ->and((string) $note['fk_facture_source'])->toBe(adolibarrRecordedId('invoice-partly-paid'))
        ->and((string) $note['id'])->toBe(adolibarrRecordedId('invoice-credit-note'));
})->skip(fn () => !AdolibarrRecordedDolibarr::recorded(), 'Run tests/record-fixtures.php on the Dolibarr stand first.');

it('is answered with t.rowid in sqlfilters and in the sort, the form the reader resumes with', function () {
    $first = adolibarrRecorded('invoice-credit-notes-first');
    $after = adolibarrRecorded('invoice-credit-notes-after-source');

    expect($first['status'])->toBe(200)->and($first['request']['query'])->toMatchArray(['sortfield' => 't.rowid', 'sortorder' => 'ASC'])
        ->and($after['status'])->toBe(200)->and($after['request']['query']['sqlfilters'])->toContain('t.rowid:>:')
        ->and($after['body'])->not->toBe([])
        ->and(adolibarrRecorded('invoice-credit-notes-after-last')['status'])->toBe(404);
})->skip(fn () => !AdolibarrRecordedDolibarr::recorded(), 'Run tests/record-fixtures.php on the Dolibarr stand first.');

it('reads one order on one invoice with a part payment and a credit note from the recorded answers', function () {
    adolibarrInvoiceExport('1001', adolibarrRecordedId('invoice-order-one-invoice'));
    $tracer = adolibarrRecordedTracer($this->recorded);

    expect($tracer->trace('1001')->state)->toBe(InvoiceTracer::LINKED);

    $invoice = $tracer->view('1001')['invoices'][0];
    $recorded = adolibarrRecorded('invoice-partly-paid')['body'];
    $payments = adolibarrRecorded('invoice-partly-paid-payments')['body'];

    expect($invoice)->toMatchArray(['id' => adolibarrRecordedId('invoice-partly-paid'), 'link' => 'linked', 'status' => 'validated',
        'total_minor' => (int) round((float) $recorded['total_ttc'] * 100), 'remaining_minor' => (int) round((float) $recorded['remaintopay'] * 100)])
        ->and(array_column($invoice['payment']['payments'], 'ref'))->toBe(array_column($payments, 'ref'))
        ->and($invoice['payment']['status'])->not->toBe('unknown')
        ->and($invoice['credit']['credited_minor'])->toBe((int) round(abs((float) adolibarrRecorded('invoice-credit-notes-first')['body'][0]['total_ttc']) * 100));
})->skip(fn () => !AdolibarrRecordedDolibarr::recorded(), 'Run tests/record-fixtures.php on the Dolibarr stand first.');

it('reads one invoice of two orders and one without payments from the recorded answers', function () {
    adolibarrInvoiceExport('1001', adolibarrRecordedId('invoice-order-consolidated-first'));
    adolibarrInvoiceExport('1002', adolibarrRecordedId('invoice-order-consolidated-second'));
    $tracer = adolibarrRecordedTracer($this->recorded);

    expect($tracer->trace('1001')->state)->toBe(InvoiceTracer::LINKED)->and($tracer->trace('1002')->state)->toBe(InvoiceTracer::LINKED);

    $invoice = $tracer->view('1001')['invoices'][0];

    expect($invoice)->toMatchArray(['id' => adolibarrRecordedId('invoice-consolidated'), 'orders_on_invoice' => 2])
        ->and($invoice['payment'])->toMatchArray(['status' => 'none', 'paid_minor' => 0, 'payments' => []])
        ->and($tracer->view('1002')['invoices'][0]['id'])->toBe($invoice['id']);
})->skip(fn () => !AdolibarrRecordedDolibarr::recorded(), 'Run tests/record-fixtures.php on the Dolibarr stand first.');

it('reads one order on two invoices from the recorded answers', function () {
    adolibarrInvoiceExport('1001', adolibarrRecordedId('invoice-order-two-invoices'));
    $tracer = adolibarrRecordedTracer($this->recorded);

    expect($tracer->trace('1001')->state)->toBe(InvoiceTracer::LINKED);

    $ids = array_column($tracer->view('1001')['invoices'], 'id');
    sort($ids);

    expect($ids)->toBe([adolibarrRecordedId('invoice-two-first'), adolibarrRecordedId('invoice-two-second')])
        ->and($tracer->view('1001')['invoices'][0]['orders_on_invoice'])->toBe(1);
})->skip(fn () => !AdolibarrRecordedDolibarr::recorded(), 'Run tests/record-fixtures.php on the Dolibarr stand first.');
