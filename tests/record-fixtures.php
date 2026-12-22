<?php

/**
 * Seeds demo data into a throwaway Dolibarr stand and records sanitized API
 * responses into tests/fixtures/dolibarr/<major.minor>/.
 *
 *     DOLIBARR_URL=http://127.0.0.1:18080 DOLIBARR_KEY=<throwaway key> php tests/record-fixtures.php
 *
 * The stand is tests/docker/compose.yml. The key is generated inside the stand
 * and never stored in the repository. Fixtures carry no secrets: key-like
 * fields are redacted, the host is rewritten and debug traces are dropped.
 * Plain HTTP is accepted here because the stand is local; the client itself
 * refuses it.
 */

const BASE_HOST_PLACEHOLDER = 'https://dolibarr.example.test';

$url = rtrim((string) getenv('DOLIBARR_URL'), '/');
$key = (string) getenv('DOLIBARR_KEY');

if ($url === '' || $key === '') {
    fwrite(STDERR, "Set DOLIBARR_URL and DOLIBARR_KEY.\n");
    exit(1);
}

/** @return array{status:int, body:mixed, raw:string} */
function call(string $method, string $path, array $query = [], ?array $json = null): array
{
    global $url, $key;

    $target = $url . '/api/index.php/' . ltrim($path, '/') . ($query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
    $ch = curl_init($target);
    $headers = ['Accept: application/json', 'DOLAPIKEY: ' . $key];

    if ($json !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json, JSON_THROW_ON_ERROR));
    }

    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    $raw = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    return ['status' => $status, 'body' => json_decode($raw, true), 'raw' => $raw];
}

function must(array $response, string $what): mixed
{
    if ($response['status'] < 200 || $response['status'] >= 300) {
        fwrite(STDERR, "{$what} failed: HTTP {$response['status']} " . substr($response['raw'], 0, 300) . "\n");
        exit(1);
    }

    return $response['body'];
}

/** Id of the first row of a list matching a sqlfilter, or null (an empty list is a 404 on Dolibarr 20). */
function findId(string $path, string $filter): ?int
{
    $r = call('GET', $path, ['sqlfilters' => $filter, 'limit' => 1]);

    return $r['status'] === 200 && isset($r['body'][0]['id']) ? (int) $r['body'][0]['id'] : null;
}

const SENSITIVE_KEY = '/api_?key|pass(word)?$|token|secret|signature|^pass_crypted$|^pass_indatabase/i';

function sanitize(mixed $value, string $field): mixed
{
    if (is_array($value)) {
        $out = [];

        foreach ($value as $k => $v) {
            if ($k === 'debug') {
                continue; // Restler traces: server paths and stack stages
            }
            $out[$k] = sanitize($v, (string) $k);
        }

        return $out;
    }

    if (is_string($value)) {
        if (preg_match(SENSITIVE_KEY, $field) && $value !== '') {
            return 'REDACTED';
        }

        global $url;

        $value = str_replace([$url, 'localhost:18080'], [BASE_HOST_PLACEHOLDER, 'dolibarr.example.test'], $value);

        // Error pages echo the client address; keep it out of the fixtures (documentation range).
        return (string) preg_replace('/\b\d{1,3}(?:\.\d{1,3}){3}\b/', '192.0.2.1', $value);
    }

    return $value;
}

$fixtureKey = $key; // for the leak check
$version = call('GET', 'status');
$full = (string) ($version['body']['success']['dolibarr_version'] ?? '');

if (!preg_match('/^(\d+)\.(\d+)/', $full, $m)) {
    fwrite(STDERR, "Cannot read the Dolibarr version from /status.\n");
    exit(1);
}

$dir = __DIR__ . "/fixtures/dolibarr/{$m[1]}.{$m[2]}";
@mkdir($dir, 0775, true);

/** Writes one fixture; the response is stored as received apart from sanitizing. */
function record(string $name, string $method, string $path, array $query, array $response, ?array $body = null): void
{
    global $dir, $full, $fixtureKey;

    $data = [
        'dolibarr_version' => $full,
        'recorded_at' => gmdate('Y-m-d'),
        'request' => ['method' => $method, 'path' => '/api/index.php/' . ltrim($path, '/'), 'query' => $query] + ($body === null ? [] : ['body' => $body]),
        'status' => $response['status'],
        'body' => sanitize($response['body'] ?? $response['raw'], ''),
    ];
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

    if (str_contains($json, $fixtureKey)) {
        fwrite(STDERR, "Refusing to write {$name}: the API key leaked into the fixture.\n");
        exit(1);
    }

    file_put_contents("{$dir}/{$name}.json", $json);
    echo "recorded {$name} ({$response['status']})\n";
}

function get(string $name, string $path, array $query = []): array
{
    $r = call('GET', $path, $query);
    record($name, 'GET', $path, $query, $r);

    return $r;
}

// ---------------------------------------------------------------- seed (idempotent by ref)

$wh1 = findId('warehouses', "(t.ref:=:'Main warehouse')") ?? (int) must(call('POST', 'warehouses', [], ['label' => 'Main warehouse', 'statut' => 1]), 'warehouse 1');
$wh2 = findId('warehouses', "(t.ref:=:'Second warehouse')") ?? (int) must(call('POST', 'warehouses', [], ['label' => 'Second warehouse', 'statut' => 1]), 'warehouse 2');

$products = [];

foreach ([['DEMO-SKU-1', 'Demo mug', 12.5], ['DEMO-SKU-2', 'Demo poster', 7.0], ['DEMO-SKU-3', "Demo O'Brien tee", 20.0]] as [$ref, $label, $price]) {
    $id = findId('products', "(t.ref:=:'{$ref}')");

    if ($id === null) {
        $id = (int) must(call('POST', 'products', [], [
            'ref' => $ref, 'label' => $label, 'price' => $price, 'price_base_type' => 'HT', 'tva_tx' => 20,
            'status' => 1, 'status_buy' => 1, 'type' => 0,
        ]), "product {$ref}");
        must(call('POST', 'stockmovements', [], ['product_id' => $id, 'warehouse_id' => $wh1, 'qty' => 50, 'type' => 0, 'movementcode' => 'DEMO', 'label' => 'Demo stock']), 'stock 1');
        must(call('POST', 'stockmovements', [], ['product_id' => $id, 'warehouse_id' => $wh2, 'qty' => 10, 'type' => 0, 'movementcode' => 'DEMO', 'label' => 'Demo stock']), 'stock 2');
    }

    $products[$ref] = $id;
}

$socid = findId('thirdparties', "(t.email:=:'jane.demo@example.test')");

if ($socid === null) {
    // `code_client` is omitted on purpose: it records the auto-numbering behaviour (§4.2-9).
    $socid = (int) must(call('POST', 'thirdparties', [], [
        'name' => 'Demo Customer s.r.o.', 'email' => 'jane.demo@example.test', 'client' => 1, 'country_code' => 'SK',
        'address' => 'Demo street 1', 'zip' => '81101', 'town' => 'Bratislava',
    ]), 'thirdparty');
}

// Customer sync (D02): a twin-email pair for the ambiguity case, and a thirdparty created the way aDolibarr creates one.
foreach (['Twin Customer A', 'Twin Customer B'] as $twin) {
    findId('thirdparties', "(t.nom:=:'{$twin}')") ?? must(call('POST', 'thirdparties', [], ['name' => $twin, 'email' => 'twin.demo@example.test', 'client' => 1]), $twin);
}

$webCustomer = findId('thirdparties', "(t.ref_ext:=:'evo:default:user:77')");

if ($webCustomer === null) {
    $payload = ['name' => 'Web Customer', 'email' => 'web.demo@example.test', 'phone' => '+421900000000', 'client' => 1, 'ref_ext' => 'evo:default:user:77'];
    $created = call('POST', 'thirdparties', [], $payload);
    $webCustomer = (int) must($created, 'web customer');
    record('thirdparty-create', 'POST', 'thirdparties', [], $created);
}

$contactId = findId('contacts', "(t.email:=:'contact.demo@example.test')");
$contactId ??= (int) must(call('POST', 'contacts', [], ['socid' => $socid, 'firstname' => 'Demo', 'lastname' => 'Recipient', 'email' => 'contact.demo@example.test']), 'contact');

$orderId = findId('orders', "(t.ref_ext:=:'demo-order-1')");

if ($orderId === null) {
    $orderId = (int) must(call('POST', 'orders', [], [
        'socid' => $socid, 'date' => time(), 'ref_ext' => 'demo-order-1', 'multicurrency_code' => 'EUR',
        'lines' => [
            // price_base_type TTC and the multicurrency fields are the §4.2-7 probes.
            ['fk_product' => $products['DEMO-SKU-1'], 'qty' => 2, 'subprice' => 15.0, 'price_base_type' => 'TTC', 'tva_tx' => 20, 'multicurrency_subprice' => 15.0],
            ['fk_product' => $products['DEMO-SKU-2'], 'qty' => 1, 'subprice' => 7.0, 'tva_tx' => 20, 'remise_percent' => 10],
            ['desc' => 'Shipping', 'qty' => 1, 'subprice' => 4.0, 'tva_tx' => 20, 'product_type' => 1],
        ],
    ]), 'order');
    must(call('POST', "orders/{$orderId}/validate", [], ['idwarehouse' => $wh1]), 'order validate');
    // Source defaults to `external`; a `/external` suffix is not a route (§4.2-10).
    must(call('POST', "orders/{$orderId}/contact/{$contactId}/SHIPPING", [], []), 'order contact');
}

$shipId = findId('shipments', "(t.ref_customer:=:'demo-ship-1')");

if ($shipId === null) {
    $orderLines = must(call('GET', "orders/{$orderId}/lines"), 'order lines');
    $lines = [];

    foreach ($orderLines as $line) {
        if (!empty($line['fk_product'])) {
            $lines[] = ['origin_line_id' => (int) $line['id'], 'qty' => 1, 'entrepot_id' => $wh1];
        }
    }

    $shipId = (int) must(call('POST', 'shipments', [], [
        'socid' => $socid, 'origin_id' => $orderId, 'origin_type' => 'commande', 'origin' => 'commande', 'ref_customer' => 'demo-ship-1',
        'tracking_number' => 'TRK-DEMO-1', 'shipping_method_id' => 1, 'weight' => 1, 'sizeW' => 1, 'sizeH' => 1, 'sizeS' => 1, 'lines' => $lines,
    ]), 'shipment');
}

// Draft -> validated -> closed, resuming wherever an earlier run stopped.
$state = (int) must(call('GET', "shipments/{$shipId}"), 'shipment')['status'];

if ($state === 0) {
    must(call('POST', "shipments/{$shipId}/validate", [], ['notrigger' => 0]), 'shipment validate');
    $state = 1;
}

if ($state === 1) {
    must(call('POST', "shipments/{$shipId}/close", [], ['notrigger' => 0]), 'shipment close');
}

// ---------------------------------------------------------------- record

get('status', 'status');

$noKey = curl_init($url . '/api/index.php/status');
curl_setopt_array($noKey, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Accept: application/json']]);
$raw = (string) curl_exec($noKey);
record('status-without-key', 'GET', 'status', [], ['status' => (int) curl_getinfo($noKey, CURLINFO_RESPONSE_CODE), 'body' => json_decode($raw, true), 'raw' => $raw]);

get('thirdparties-list', 'thirdparties', ['limit' => 2]);
get('products-list', 'products', ['limit' => 2]);
get('products-list-includestock', 'products', ['limit' => 1, 'includestockdata' => 1]);
get('warehouses-list', 'warehouses', ['limit' => 2]);
get('orders-list', 'orders', ['limit' => 2]);
get('shipments-list', 'shipments', ['limit' => 2]);
get('stockmovements-list', 'stockmovements', ['limit' => 3]);

// Lists past the last page and filters that match nothing (§4.2-8).
get('thirdparties-list-empty', 'thirdparties', ['sqlfilters' => "(t.nom:=:'no-such-company')"]);
get('orders-list-empty', 'orders', ['sqlfilters' => "(t.ref_ext:=:'no-such-order')"]);
get('orders-list-page-beyond', 'orders', ['page' => 50, 'limit' => 100]);

// pagination_data (§4.2-6) on each list the slice pages through.
foreach (['thirdparties', 'products', 'orders', 'shipments', 'warehouses', 'stockmovements'] as $list) {
    get("{$list}-pagination-data", $list, ['limit' => 1, 'pagination_data' => 'true']);
}

// t.tms filtering (§4.2-4) and quote escaping in sqlfilters.
foreach (['shipments', 'products', 'orders'] as $list) {
    get("{$list}-sqlfilter-tms", $list, ['sqlfilters' => "(t.tms:>:'2000-01-01 00:00:00')", 'limit' => 1]);
}
// A value cannot carry a single quote: every escape form matches nothing, so the client refuses such values.
get('products-sqlfilter-quote-control', 'products', ['sqlfilters' => "(t.label:like:'%O%Brien%')", 'limit' => 5]);
get('products-sqlfilter-quote-backslash', 'products', ['sqlfilters' => "(t.label:like:'%O\'Brien%')", 'limit' => 5]);
get('products-sqlfilter-quote-doubled', 'products', ['sqlfilters' => "(t.label:like:'%O''Brien%')", 'limit' => 5]);
get('products-sqlfilter-bad-syntax', 'products', ['sqlfilters' => '(t.ref:in:(DEMO-SKU-1,DEMO-SKU-2))', 'limit' => 5]);
get('products-sqlfilter-in', 'products', ['sqlfilters' => "(t.ref:in:'DEMO-SKU-1','DEMO-SKU-2')", 'limit' => 5]);

$sku1 = $products['DEMO-SKU-1'];
get('product-stock', "products/{$sku1}/stock");
get('product-by-ref', 'products/ref/DEMO-SKU-1');
get('order-by-ref-ext', 'orders/ref_ext/demo-order-1');
get('order-lines', "orders/{$orderId}/lines");
get('order-shipments', "orders/{$orderId}/shipment");
get('shipments-list-by-ref-customer', 'shipments', ['sqlfilters' => "(t.ref_customer:=:'demo-ship-1')", 'limit' => 1]);
get('order-contacts-shipping', "orders/{$orderId}", ['contact_list' => 1]);

get('shipment-one', "shipments/{$shipId}");

get('setup-shipping-methods', 'setup/dictionary/shipping_methods');
get('setup-currencies', 'setup/dictionary/currencies', ['limit' => 3]);
get('setup-company', 'setup/company');

// Probes for modules that are not enabled on the stand.
get('probe-supplierorders-module-off', 'supplierorders', ['limit' => 1]);
get('probe-interventions-module-off', 'interventions', ['limit' => 1]);

// Customer and product identity lookups (D02).
get('thirdparties-by-ref-ext', 'thirdparties', ['sqlfilters' => "(t.ref_ext:=:'evo:default:user:77')", 'limit' => 2]);
get('thirdparties-by-email-single', 'thirdparties', ['sqlfilters' => "(t.email:=:'jane.demo@example.test')", 'limit' => 2]);
get('thirdparties-by-email-twin', 'thirdparties', ['sqlfilters' => "(t.email:=:'twin.demo@example.test')", 'limit' => 2]);
get('product-by-ref-not-found', 'products/ref/NO-SUCH-SKU');

// Sales order export (D03). The body is what OrderLineBuilder builds for the test order 1001
// (tests/Unit/OrderExportTest.php compares the two), so the replay matches a real round trip.
$shippingProduct = findId('products', "(t.ref:=:'SHIPPING')") ?? (int) must(call('POST', 'products', [], [
    'ref' => 'SHIPPING', 'label' => 'Shipping', 'price' => 0, 'price_base_type' => 'HT', 'tva_tx' => 20, 'status' => 1, 'status_buy' => 0, 'type' => 1,
]), 'shipping product');
get('product-by-ref-demo-sku-2', 'products/ref/DEMO-SKU-2');
get('product-by-ref-shipping', 'products/ref/SHIPPING');
get('setup-conf-main-currency', 'setup/conf/MAIN_MONNAIE');
get('setup-payment-types', 'setup/dictionary/payment_types', ['limit' => 20]);
// A ref_ext with colons in the URL path trips Dolibarr's injection guard (403), so lookups use sqlfilters.
get('order-by-ref-ext-colon-refused', 'orders/ref_ext/evo:default:order:1001');
get('orders-by-ref-ext-absent', 'orders', ['sqlfilters' => "(t.ref_ext:=:'evo:default:order:999999')", 'limit' => 2]);

$exportId = findId('orders', "(t.ref_ext:=:'evo:default:order:1001')");

if ($exportId === null) {
    $body = [
        'socid' => $webCustomer,
        'date' => 1796551200,
        'ref_client' => '1001',
        'ref_ext' => 'evo:default:order:1001',
        'mode_reglement_id' => 6,
        'shipping_method_id' => 2,
        'warehouse_id' => $wh1,
        'note_public' => "Courier\nWeb Customer\nDemo street 1\n81101 Bratislava\nSK",
        'note_private' => "EVO order 1001 (#1001)\nPayment method: card",
        'lines' => [
            ['fk_product' => $products['DEMO-SKU-1'], 'product_type' => 0, 'qty' => 2, 'subprice' => 12.5, 'tva_tx' => 20, 'desc' => 'Demo mug', 'label' => 'Demo mug', 'ref_ext' => 'evo:line:0:DEMO-SKU-1', 'rang' => 1],
            ['fk_product' => $products['DEMO-SKU-2'], 'product_type' => 0, 'qty' => 1, 'subprice' => 7, 'tva_tx' => 20, 'desc' => 'Demo poster', 'label' => 'Demo poster', 'ref_ext' => 'evo:line:1:DEMO-SKU-2', 'rang' => 2],
            ['fk_product' => $shippingProduct, 'product_type' => 1, 'qty' => 1, 'subprice' => 4, 'tva_tx' => 20, 'desc' => 'Courier', 'label' => 'Courier', 'ref_ext' => 'evo:line:shipping', 'rang' => 3],
        ],
    ];
    $created = call('POST', 'orders', [], $body);
    $exportId = (int) must($created, 'export order');
    record('order-export-create', 'POST', 'orders', [], $created, $body);

    $validate = ['idwarehouse' => $wh1, 'notrigger' => 0];
    $validated = call('POST', "orders/{$exportId}/validate", [], $validate);
    must($validated, 'export validate');
    record('order-export-validate', 'POST', "orders/{$exportId}/validate", [], $validated, $validate);
    // Validating again answers 304 with an empty body.
    record('order-export-validate-again', 'POST', "orders/{$exportId}/validate", [], call('POST', "orders/{$exportId}/validate", [], $validate), $validate);
}

get('orders-by-ref-ext-found', 'orders', ['sqlfilters' => "(t.ref_ext:=:'evo:default:order:1001')", 'limit' => 2]);
get('order-export-readback', "orders/{$exportId}");

// Invoices of orders (ACC-09f). Demo orders and invoices are found again by `ref_ext`, so a second run records the same objects.
// Scenarios: order 1 on one invoice, partly paid, with a validated credit note; orders 2 and 3 on one consolidated invoice without
// payments; order 4 on two invoices. The reader's own queries are recorded as it sends them (tests/Unit/InvoiceRecordedTest.php compares them).
function demoOrder(string $refExt, int $socid, int $product, int $wh): int
{
    $id = findId('orders', "(t.ref_ext:=:'{$refExt}')");

    if ($id === null) {
        $id = (int) must(call('POST', 'orders', [], ['socid' => $socid, 'date' => time(), 'ref_ext' => $refExt, 'lines' => [
            ['fk_product' => $product, 'qty' => 2, 'subprice' => 12.5, 'tva_tx' => 20, 'product_type' => 0],
        ]]), "order {$refExt}");
        must(call('POST', "orders/{$id}/validate", [], ['idwarehouse' => $wh]), "validate {$refExt}");
    }

    return $id;
}

/** @param list<int> $orders Dolibarr order ids the invoice is linked to (`linked_objects` of Facture::create) */
function demoInvoice(string $refExt, int $socid, float $net, array $orders, int $type = 0, ?int $source = null): int
{
    $id = findId('invoices', "(t.ref_ext:=:'{$refExt}')");

    if ($id === null) {
        $body = ['socid' => $socid, 'date' => time(), 'type' => $type, 'ref_ext' => $refExt, 'lines' => [
            ['desc' => 'Demo goods', 'qty' => 1, 'subprice' => $net, 'tva_tx' => 20, 'product_type' => 0],
        ]];

        if ($orders !== []) {
            $body['linked_objects'] = ['commande' => $orders];
        }

        if ($source !== null) {
            $body['fk_facture_source'] = $source;
        }

        $id = (int) must(call('POST', 'invoices', [], $body), "invoice {$refExt}");
        must(call('POST', "invoices/{$id}/validate", [], ['idwarehouse' => 0, 'notrigger' => 0]), "validate {$refExt}");
    }

    return $id;
}

$bank = findId('bankaccounts', "(t.ref:=:'DEMO-BANK')");

if ($bank === null) {
    $country = must(call('GET', 'setup/dictionary/countries', ['sqlfilters' => "(t.code:=:'SK')", 'limit' => 1]), 'country')[0]['id'] ?? 0;
    $bank = (int) must(call('POST', 'bankaccounts', [], [
        'ref' => 'DEMO-BANK', 'label' => 'Demo bank', 'type' => 1, 'courant' => 1, 'currency_code' => 'EUR', 'country_id' => (int) $country, 'date_solde' => time(), 'solde' => 0,
    ]), 'bank account');
}

// `POST invoices/{id}/payments` pays what is left in full; a part goes through `paymentsdistributed`.
$pay = function (int $invoice, float $amount, string $number) use ($bank): void {
    must(call('POST', 'invoices/paymentsdistributed', [], [
        'arrayofamounts' => [(string) $invoice => ['amount' => $amount, 'multicurrency_amount' => '']],
        'datepaye' => time(), 'paymentid' => 6, 'closepaidinvoices' => 'no', 'accountid' => $bank, 'num_payment' => $number, 'comment' => 'Demo payment',
    ]), "payment {$number}");
};

$invOrder = [];

foreach ([1, 2, 3, 4] as $n) {
    $invOrder[$n] = demoOrder("demo-invoice-order-{$n}", $socid, $products['DEMO-SKU-1'], $wh1);
}

$invA = demoInvoice('demo-invoice-a', $socid, 100.0, [$invOrder[1]]);
$invB = demoInvoice('demo-invoice-b', $socid, 150.0, [$invOrder[2], $invOrder[3]]);
$invD1 = demoInvoice('demo-invoice-d1', $socid, 40.0, [$invOrder[4]]);
$invD2 = demoInvoice('demo-invoice-d2', $socid, 60.0, [$invOrder[4]]);
$credit = demoInvoice('demo-credit-note-a', $socid, -20.0, [], 2, $invA);

if (($call = call('GET', "invoices/{$invA}/payments"))['status'] !== 200 || $call['body'] === []) {
    $pay($invA, 50.0, 'DEMO-PAY-1');
    $pay($invD1, 10.0, 'DEMO-PAY-2');
}

$reader = static fn (int $source, ?int $after = null): array => ['sqlfilters' => "(t.fk_facture_source:=:{$source}) and (t.type:=:2)" . ($after === null ? '' : " and (t.rowid:>:{$after})"),
    'sortfield' => 't.rowid', 'sortorder' => 'ASC', 'limit' => 50, 'page' => 0];

get('invoice-order-one-invoice', "orders/{$invOrder[1]}");
get('invoice-order-consolidated-first', "orders/{$invOrder[2]}");
get('invoice-order-consolidated-second', "orders/{$invOrder[3]}");
get('invoice-order-two-invoices', "orders/{$invOrder[4]}");
get('invoice-partly-paid', "invoices/{$invA}");
get('invoice-partly-paid-payments', "invoices/{$invA}/payments");
get('invoice-credit-note', "invoices/{$credit}");
get('invoice-credit-notes-first', 'invoices', $reader($invA));
get('invoice-credit-notes-after-source', 'invoices', $reader($invA, $invA));
get('invoice-credit-notes-after-last', 'invoices', $reader($invA, $credit));
get('invoice-consolidated', "invoices/{$invB}");
get('invoice-consolidated-payments', "invoices/{$invB}/payments");
get('invoice-consolidated-credit-notes', 'invoices', $reader($invB));
get('invoice-two-first', "invoices/{$invD1}");
get('invoice-two-first-payments', "invoices/{$invD1}/payments");
get('invoice-two-second', "invoices/{$invD2}");
get('invoice-two-second-payments', "invoices/{$invD2}/payments");
get('invoice-credit-notes-two-first', 'invoices', $reader($invD1));
get('invoice-credit-notes-two-second', 'invoices', $reader($invD2));
get('invoices-sorted-by-rowid', 'invoices', ['sortfield' => 't.rowid', 'sortorder' => 'ASC', 'limit' => 5, 'page' => 0]);
get('invoices-rowid-filter-alone', 'invoices', ['sqlfilters' => "(t.rowid:>:{$invA})", 'limit' => 5]);

// Error shapes.
$bad = call('GET', 'orders/999999');
record('order-not-found', 'GET', 'orders/999999', [], $bad);
$bad = call('POST', 'orders', [], ['date' => time()]);
record('order-create-missing-socid', 'POST', 'orders', [], $bad);

echo "Done: {$dir}\n";
