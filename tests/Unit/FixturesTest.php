<?php

/**
 * Shape assertions for the recorded fixtures: the resolved items of the
 * "to verify" list. See tests/fixtures/README.md for the observations.
 */

it('records the version of every fixture and keeps secrets out', function () {
    $files = glob(adolibarrPath('tests/fixtures/dolibarr/20.0/*.json'));

    expect(count($files))->toBeGreaterThan(30);

    foreach ($files as $file) {
        $raw = (string) file_get_contents($file);
        $fixture = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        expect($fixture)->toHaveKeys(['dolibarr_version', 'recorded_at', 'request', 'status', 'body'])
            ->and($fixture['dolibarr_version'])->toStartWith('20.0.')
            ->and($raw)->not->toMatch('/"debug"|demo-admin|demo-db|\/var\/www|localhost:18080/')
            ->and($raw)->not->toMatch('/"[a-z_]*(api_?key|pass(word)?|token|secret)[a-z_]*": "(?!REDACTED)[^"]+"/i');
    }
});

it('4.2-1: /status needs the API key', function () {
    expect(adolibarrFixture('status-without-key')['status'])->toBe(401)
        ->and(adolibarrFixture('status')['body']['success'])->toHaveKeys(['dolibarr_version', 'access_locked']);
});

it('4.2-2: stock_warehouses entries hold real and id', function () {
    $stock = adolibarrFixture('product-stock')['body']['stock_warehouses'];

    expect($stock)->not->toBe([])->and(array_values($stock)[0])->toHaveKeys(['real', 'id']);
});

it('4.2-3: stock movements expose product_id and warehouse_id', function () {
    expect(adolibarrFixture('stockmovements-list')['body'][0])->toHaveKeys(['product_id', 'warehouse_id', 'qty', 'tms']);
});

it('4.2-4: t.tms is accepted on shipments, products and orders', function (string $list) {
    $fixture = adolibarrFixture("{$list}-sqlfilter-tms");

    expect($fixture['status'])->toBe(200)->and($fixture['request']['query']['sqlfilters'])->toContain('t.tms')
        ->and($fixture['body'])->not->toBe([]);
})->with(['shipments', 'products', 'orders']);

it('4.2-5: the shipment exposes origin, tracking and line origin ids', function () {
    $shipment = adolibarrFixture('shipment-one')['body'];

    expect($shipment)->toHaveKeys(['origin_id', 'origin_type', 'tracking_number', 'tracking_url', 'statut'])
        ->and($shipment['lines'][0])->toHaveKeys(['origin_line_id', 'fk_elementdet', 'qty', 'entrepot_id']);
});

it('4.2-6: pagination_data wraps /products only on 20.0', function () {
    expect(adolibarrFixture('products-pagination-data')['body'])->toHaveKeys(['data', 'pagination']);

    foreach (['thirdparties', 'orders', 'shipments', 'warehouses', 'stockmovements'] as $list) {
        expect(array_is_list(adolibarrFixture("{$list}-pagination-data")['body']))->toBeTrue($list);
    }
});

it('4.2-7: order lines ignore price_base_type TTC and carry multicurrency fields', function () {
    $line = adolibarrFixture('order-lines')['body'][0];

    // Requested subprice 15.00 TTC for qty 2: the API took it as excl. tax.
    expect((float) $line['total_ht'])->toBe(30.0)->and((float) $line['total_ttc'])->toBe(36.0)
        ->and($line)->toHaveKeys(['multicurrency_subprice', 'multicurrency_total_ttc', 'fk_product', 'qty']);
});

it('4.2-8: an empty list is 404 for thirdparties and 200 [] for orders', function () {
    expect(adolibarrFixture('thirdparties-list-empty')['status'])->toBe(404)
        ->and(adolibarrFixture('orders-list-empty'))->status->toBe(200)->body->toBe([]);
});

it('4.2-9: code_client stays empty when omitted', function () {
    expect(adolibarrFixture('thirdparties-list')['body'][0]['code_client'])->toBeNull();
});

it('4.2-10: the SHIPPING contact is linked to the order', function () {
    $order = adolibarrFixture('order-contacts-shipping')['body'];

    expect($order['contacts_ids'])->not->toBe([])->and($order['linkedObjectsIds'])->toHaveKey('shipping');
});

it('records sqlfilters behaviour: no quote escaping, bad IN syntax', function () {
    expect(adolibarrFixture('products-sqlfilter-quote-control')['body'])->not->toBe([])
        ->and(adolibarrFixture('products-sqlfilter-quote-backslash')['body'])->toBe([])
        ->and(adolibarrFixture('products-sqlfilter-quote-doubled')['body'])->toBe([])
        ->and(adolibarrFixture('products-sqlfilter-bad-syntax')['status'])->toBe(400)
        ->and(adolibarrFixture('products-sqlfilter-in')['body'])->toHaveCount(2);
});
