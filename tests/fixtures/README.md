# Fixtures

`dolibarr/<major.minor>/*.json` are recorded from a real Dolibarr container by
`tests/record-fixtures.php` against the stand in `tests/docker/compose.yml`
(image `adolibarr-dolibarr:20`, built from `dolibarr/dolibarr:20.0.4`).
Each file records the version, date, request and status; the body is sanitized
(key-like fields redacted, host rewritten, Restler debug traces removed). All
data is demo data created by the script. No file is hand-written.

Re-record:

    docker compose -f tests/docker/compose.yml up -d --build
    # create a throwaway API key for the admin user inside the stand
    DOLIBARR_URL=http://127.0.0.1:18080 DOLIBARR_KEY=<key> php tests/record-fixtures.php

## Section 4.2 results (Dolibarr 20.0.4)

1. `/status` needs `DOLAPIKEY`: without it, HTTP 401 (`status-without-key`). The client always sends the key.
2. `stock_warehouses` entries hold `real` and `id` (`product-stock`); `detail_batch` appears only for batch products (not recorded, no batch demo data).
3. `/stockmovements` rows expose `product_id` and `warehouse_id` (`fk_product`/`fk_entrepot` are null); `datem` and `tms` are unix integers.
4. `t.tms` is accepted in `sqlfilters` on `/shipments`, `/products` and `/orders` (`*-sqlfilter-tms`). The JSON field `tms` is null on these objects; `date_modification` is present on products, thirdparties and orders but not on shipments.
5. A shipment exposes `origin_id`, `origin_type` (`commande`), `tracking_number`, `tracking_url` (equal to the number when no URL template) and lines with `origin_line_id` and `fk_elementdet` (`shipment-one`).
6. `pagination_data` wraps the result (`data` + `pagination{total,page,page_count,limit}`) on `/products` only; thirdparties, orders, shipments, warehouses and stockmovements ignore it and return a plain list. The client accepts either shape.
7. Order lines: `price_base_type: "TTC"` is ignored on `POST /orders` lines, `subprice` is taken as excl. tax (`order-lines`: 15.00 gives total_ttc 36.00 for qty 2 at 20 %). `multicurrency_subprice` and `multicurrency_code` are accepted, but with main currency equal to the order currency this cannot show how they convert.
8. Empty list: `/thirdparties` answers 404 "Thirdparties not found" (also past the last page), while `/orders`, `/products`, `/shipments` answer 200 `[]`. Both mean the end of the list.
9. `code_client` stays null when omitted (default numbering module); no auto-numbering through the API.
10. Shipping contact: `POST /orders/{id}/contact/{contactid}/SHIPPING` works (source defaults to external); a `/external` suffix is not a route (404). The order then lists the contact in `contacts_ids`.
11. Trigger codes `SHIPPING_CLOSED`, `STOCK_MOVEMENT` and `RECEPTION_CLOSED` exist in the 20.0.4 source; no webhook delivery was recorded.
12. Not verified: Multicompany is not installed on the stand.
13. Not verified: the interventions module is not enabled on the stand.

Further observations used by the client and the health check:

- A disabled or unauthorized module answers 403 `Forbidden` (`probe-supplierorders-module-off`), indistinguishable from a missing right.
- `sqlfilters` values cannot contain a single quote: backslash and doubled-quote forms match nothing, a double-quoted value is rejected by Dolibarr's injection guard. `in` takes `'a','b'` without parentheses (`products-sqlfilter-in`, `-bad-syntax`).
- Errors use `{"error":{"code","message"}}`; creating an order without `socid` is 400.

Sales order export (`order-export-*`, `orders-by-ref-ext-*`):

- `GET /orders/ref_ext/{ref_ext}` with colons in the value (`evo:default:order:1001`), raw or percent-encoded, is refused with 403 by the SQL/script injection guard (`order-by-ref-ext-colon-refused`). The exporter looks the order up with `sqlfilters` on `t.ref_ext` instead; no match is 200 `[]`.
- `POST /orders` returns the new id as a bare integer. Line `ref_ext`, `label` and `desc` are stored; `date` is truncated to the day. The sent ranks 1, 2, 3 were stored as 5, 6, 3 (`order-export-readback`): `Commande::addline` shifts the lines already inserted whenever a rank is not above the current line count. Since D07 the builder sends ranks from count + 1, which are kept; `order-export-create` was recorded before that change and the test re-ranks it. Re-record to confirm.
- `POST /orders/{id}/validate` returns the validated order (final `ref`, `statut` 1); validating again answers 304 with an empty body (`order-export-validate-again`).
- `setup/conf/MAIN_MONNAIE` returns the main currency as a JSON string.
- The create body in `order-export-create` is the one OrderLineBuilder builds for the test order 1001; `tests/Unit/OrderExportTest.php` checks that they stay equal.
- Line defaults: what the create body leaves out is returned as `remise_percent` `"0"`, `info_bits` `"0"`, `localtax1_tx`/`localtax2_tx` `"0.0000"` and `vat_src_code` `""`; `total_ht` is the net after the discount (`order-lines`: 7.00 at 10 % gives 6.30).
- Not recorded: a line with a non-empty `vat_src_code`. `Commande::create()` of Dolibarr 16.0.5, 20.0.4 and 22.0.0 stores the sent code (varchar(10)) and returns it; the tests set it on the recorded read-back. The same code takes `product_type` from a linked product. When no local tax rate is sent, 16.0.5 and 20.0.4 on PHP 8 may apply the seller's own local taxes (`price2num(null) < 0`). Record a create with a VAT code on the next run.

Rechecks of completed exports use three forms of `GET /orders` that are not recorded; the tests answer them with fakes. Record them on the next run:

- `sqlfilters` with `(t.tms:>:'...') and (t.rowid:>:n)`, sorted by `t.rowid` ascending (`t.tms` alone is recorded);
- `(t.ref_ext:like:'evo:default:order:%')` with `limit=1`;
- sorted by `t.rowid` descending with `limit=1`.

Invoices of orders (`invoice-*`, ACC-09f): the recorder creates the demo orders `demo-invoice-order-1..4` and invoices
`demo-invoice-a`, `-b`, `-d1`, `-d2` and the credit note `demo-credit-note-a` (found again by `ref_ext`),. A part payment goes through
`POST invoices/paymentsdistributed`, since `POST invoices/{id}/payments` pays the whole rest (both from the 20.0.4 source,
not recorded). The stand has no bank module, so no account is seeded (Dolibarr asks for one only when the module is on). Order 1 is on invoice A (part payment, credit note); orders 2 and 3 are on
the consolidated invoice B (no payments); order 4 is on invoices D1 and D2. The credit-note lists are recorded with the
queries `InvoiceReader` sends. These files are not recorded yet: `tests/Unit/InvoiceRecordedTest.php` skips until they
exist, then it checks the field names, the `t.rowid` filter and sort, and the traced states. Record, then note here what
Dolibarr answered (field names, `t.rowid`, the payments of an invoice without any).
