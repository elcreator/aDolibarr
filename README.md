# aDolibarr

Dolibarr ERP connector for Evolution CMS, built on the aFina integration kernel. It exports paid
shop orders to Dolibarr sales orders. aSync is not required.

It needs an aFina with K37 (the kernel binds `OrderProviderInterface`) and K39 (the read APIs for
deliveries, pauses, references and payments). aFina has no release tags yet, so composer cannot enforce
this. On an older aFina, aDolibarr registers no consumer and logs one error that says what is missing.
"Test connection" fails with `AFINA_TOO_OLD`, and `adolibarr.status` shows the same under `kernel`.

## Connection

Create one connection of the `dolibarr` connector per Dolibarr instance and environment (`live` or
`test`). aFina offers four ways, described under "Creating connections" in its README: the manager
(Modules > aFina > Connections > *Add connection*), the site config (`cms.settings.aFina.connections`,
applied by `php artisan afina:connections:sync`, with the API key named by environment variable), the
console (`afina:connection:create dolibarr ...`, the key through `afina:connection:credentials --stdin`)
and its agent tool `afina.connection.save`. Each checks the settings below against the connector's schema
and runs "Test connection" after a change.

| Setting | Meaning |
| --- | --- |
| `base_url` | Dolibarr URL. Must be https; `allow_http` permits plain http for demos only. |
| `api_path` | REST path, `/api/index.php` by default. |
| `api_key` | Dolibarr API key of a dedicated API user. Stored encrypted with the connection. |
| `api_key_env` | Alternative to `api_key`: the name of an environment variable that holds the key. |
| `timeout`, `connect_timeout`, `read_retries`, `verify_tls` | Client limits, defaults in `config/aDolibarr.php`. |
| `site` | Shop identifier inside `ref_ext` values (`evo:<site>:order:<id>`), `default` unless set. |
| `sales_order`, `tax`, `currency`, `stock` | Optional per-connection override of the same config sections. |

Use "Test connection" to check the status and the access to each Dolibarr domain. Never put an API key
into a config file.

Every connection in status `active` or `degraded` gets one consumer of `PaymentCaptured` events, with
the id `adolibarr/<connection id>/<environment>/orders.v1`. Without a connection nothing is registered
and the kernel runs as before. Registration needs the kernel tables; on a fresh install it does nothing.
Orders are read from the order source aFina binds as `OrderProviderInterface` (sCommerce through aFina's
adapter); without one a delivery fails with `ORDER_SOURCE_MISSING` until a source is installed and the
delivery is redelivered.

## Minimisation policy

The consumer installs its own allowlist policy for its id under
`cms.settings.aFina.minimisation.recipients`, unless one for that id is already configured. It keeps
only the order link of each allocation (`commerce_source`, `order_local_id`), `ledger_kind`,
`method_code` and `environment`. Amounts, provider references and the execution context never reach
the consumer; the order itself is read from the shop at export time.

To change the policy, set the same consumer id in your own config (`core/custom/config/cms/settings/aFina.php`).
Without the order link a delivery fails with `MINIMISATION_POLICY_MISSING`.

## Currency

Orders are exported only in the Dolibarr main currency. Reading it from Dolibarr
(`setup/conf/MAIN_MONNAIE`) needs an API user with admin rights. To keep the API key unprivileged,
set the currency in config instead:

```php
// core/custom/config/cms/settings/aDolibarr.php
return ['currency' => ['main' => 'EUR']];
```

## Order lines

The Dolibarr order lists the lines in the shop's order: items, then price adjustment lines if the
total disagrees, then the shipping line last. `ref_client` ("Ref. customer") is the shop's order
number from the order snapshot (`reference`, for example `DEMO-1001`), or the order id when the shop
stored none; the `{reference}` note placeholder uses it too. The shop order id stays in
`ref_ext` (`evo:<site>:order:<id>`), and only `ref_ext` is used to find an order that was already
exported, so repeating an export never creates a second order.

Before validating, aDolibarr reads the Dolibarr order back and compares its `ref_ext`, thirdparty
and lines with what it sends. This also applies to an order it adopted by `ref_ext` or found after
a lost answer. A difference stops the export with `ORDER_STATE_CONFLICT` and the draft is not
validated. Adjust the order in Dolibarr and redeliver: the next attempt compares again and validates it.

## Taxes

aDolibarr does not compute taxes. It sends the rate and code the shop stored, or the rate you mapped:

| Line | Rate sent to Dolibarr (`tva_tx`) |
| --- | --- |
| Item with a shop tax code | the `tax_code` mapping of the code: a rate (`10`) or `{"rate": 10, "vat_src_code": "RED"}`. `vat_src_code` is the Dolibarr VAT code. Without a mapping, the shop rate is sent without a VAT code; without a rate either, `UNMAPPED_TAX_CODE`. |
| Item with a shop rate only | that rate, `0` included |
| Item without tax data | the order rate: `tax_rate` mapping of the delivery country (ISO2), then `*` |
| Price adjustment | the rate and price basis of the items it adjusts. Items at several rates (or bases) get one adjustment line per rate (and VAT code and basis), the difference split by the items' line totals in each; gift cards and shipping do not count. Without items, the order rate and the order's `prices_include_tax`. |
| Shipping | the shop's shipping tax rate, else the order rate |
| Gift card (see below) | `0`, with the VAT code of its `voucher_product` mapping |

The net price is the shop price divided by `1 + rate/100` when the price includes tax. A line can
say whether its price includes tax; otherwise `tax.prices_include_tax` applies. With
`tax.mode = none` every line is sent at 0 % and the checks below are skipped. The order `total`
must be on the same basis as the lines' `line_total` (both with tax, or both without), since the
adjustment is their difference.

When the shop stored the tax of a line or its order totals, aDolibarr compares them with the
tax Dolibarr will compute from the lines it sends. A difference larger than rounding (one cent
per line, at least `sales_order.total_tolerance`) stops the export: `ORDER_TAX_MISMATCH` for a
tax amount, `ORDER_TOTAL_MISMATCH` for the grand total. Price adjustment lines never cover it.
Fix the mapping or the order, then redeliver.

Line tax data (`tax_rate`, `tax_code`, `tax_amount`, `prices_include_tax`), the order totals and
the order number come from the aFina order snapshot (aFina "Order snapshot fields"). A line or
order without them falls back as in the table. The snapshot has no voucher flag, so gift cards
are configured by SKU (below). A site can override any part by binding an
`Elcreator\aDolibarr\Orders\OrderDetailsReader` in the container: every part it returns
replaces the snapshot's, and the voucher line indexes it returns add to `voucher_skus`.

## Gift cards (multi-purpose vouchers)

A multi-purpose voucher (a gift card usable for any goods) is a means of payment. In the EU, VAT
is due when it is redeemed, not when it is sold. Its sale is money the shop owes the holder, a
liability, not revenue. aDolibarr does not decide which cards are multi-purpose vouchers.
You configure it:

- `sales_order.voucher_skus`: SKUs of voucher products, a trailing `*` matches a prefix
  (`['GIFT-*']`).
- `voucher_product` mapping: voucher SKU (or `*`) to the id of a Dolibarr service set up as
  a voucher liability, for example `12` or `{"id": 12, "vat_src_code": "MPV"}` for a VAT
  exemption code. Without it the export waits with `UNMAPPED_VOUCHER_PRODUCT`.

A voucher line goes to that product at 0 % VAT, at the price paid. If the shop charged VAT on the
card (a line rate above 0 or a tax amount), the export stops with `ORDER_TAX_MISMATCH`. The
accountant sets the product's accounting account (for example a customer advances or
other liabilities account) in Dolibarr. Single-purpose vouchers (one kind of goods, VAT known at
sale) are ordinary products: leave them out of `voucher_skus`.

Paying an order with a gift card is a payment of that order, not a discount. The gift card is an
aFina internal payment source: its captures are `PaymentCaptured` events with `provider` set to
the source id, no provider account and no connection, and the method code `giftcard`. Map that
method code like any other payment method, a `payment_method` mapping `giftcard` to a Dolibarr
payment type id (for example a "Gift card" entry you add to the payment types dictionary).
Without it the export waits with `UNMAPPED_PAYMENT_METHOD`. The VAT on the goods is on their own
lines, as usual.

## Paid orders only

An order is exported only once it is fully paid: its payment status in the snapshot is one of
`sales_order.paid_statuses` (sCommerce `3`, paid). A capture that leaves it partly paid, such as a
gift card covering part of the total, succeeds without an export (receipt `skipped:
awaiting_full_payment`) and makes no Dolibarr call. The capture that completes the payment exports
the order, with that capture's payment method as the Dolibarr payment type.

The shop learns about a capture from the same event, through aFina's sCommerce ledger consumer.
While that consumer has not recorded the capture yet, the order still looks unpaid, so aDolibarr
parks the delivery (aFina `DeliveryOutcome::park`, code `AWAITING_PAYMENT_RECORD`) instead of
skipping it. A parked delivery uses up no attempts and never pauses the consumer; only later events
of the same payment wait behind it. It waits on the shop order (`scommerce/order/<id>`): recording
the capture changes the order's payment status, so aFina's order ingest publishes an
`OrderUpdated` of that order, and that event wakes the delivery at once. aFina also checks it again
after 1 minute, then 2, 4 and so on up to `delivery.park.recheck_max_minutes`, which covers a
capture that leaves the payment status as it was. The deadline is aFina's default
(`delivery.park.max_days`, 90 days); after it the delivery goes dead with `PARKED_EXPIRED`.

A dead ledger delivery has not recorded the capture either, so the export stays parked with a
reason and a park remedy that say so (aFina's deliveries list shows the remedy; `adolibarr.order`
follows the ledger delivery as it is now): fix the ledger consumer and
redeliver its delivery (consumer `afina/scommerce/ledger.v1`). The order update it makes wakes the
aDolibarr delivery; it needs no redelivery of its own. To run a parked delivery by hand, use aFina's
retry-now (`afina.delivery.retry_now`, `afina:deliveries retry-now`) or wake its subject
(`afina.deliveries.wake`, `--subject=scommerce:order:<id>`).
An empty `paid_statuses` exports on every qualifying capture, as before.

If the Dolibarr order of an export was cancelled in Dolibarr before the export validated it, the
export stops with `DOLIBARR_ORDER_CANCELLED` (permanent) and does not validate it or report it as
exported. Reopen the order in Dolibarr and redeliver, or ignore the delivery if it should stay
cancelled.

## Cancelled and refunded orders

When the shop order is cancelled and fully refunded (an aFina `OrderUpdated` whose status is one of
`sales_order.cancel_statuses` and whose payment status is one of `sales_order.refunded_statuses`;
sCommerce `9` canceled and `6` refunded), the exported Dolibarr order is cancelled. The order is read
from the shop again first. Only the order this export created or adopted (its `ref_ext`) is touched,
and only while it is validated, not invoiced and without shipments; otherwise the delivery fails
with `ORDER_CANCEL_BLOCKED` and the operator cancels or credits it in Dolibarr. Replays are no-ops.

A cancellation that arrives while the export of the order has created the Dolibarr draft but not
validated it yet does not fail: the export might still validate the draft and overwrite the
cancellation. It parks (`AWAITING_ORDER_EXPORT`, no attempts used) until the export finishes. No
event follows an export, so aDolibarr wakes it itself when an export of the order ends
(`adolibarr/order_export/<connection>:<environment>:<order>`); a newer change of the shop order
wakes it too, and aFina's recheck covers a wake that came while it was running. It then cancels the
validated order, or finds the export marked cancelled. If the export delivery is dead, fix and
redeliver it; otherwise the cancellation waits up to aFina's park deadline. A draft that the export
left on purpose (skip status, below), a draft without `auto_validate`, a foreign `ref_ext` and an
order in conflict stay `ORDER_CANCEL_BLOCKED`.

An export also reads the shop order again right before it validates the Dolibarr draft, since the
order may have been cancelled while the draft was being created. If it is now cancelled and fully
refunded, the draft is not validated and the export is marked cancelled (receipt outcome
`cancelled_before_validation`); delete the draft in Dolibarr if it is not needed. If it is now
deleted, in one of `sales_order.skip_statuses` or no longer in `sales_order.paid_statuses`, the
draft stays unvalidated (receipt `skipped: order_status`, `order_deleted` or
`awaiting_full_payment`). Once the order is no longer skipped, its next capture or a redelivery
validates it; such a resumed export clears the skip before validating, so a cancellation meanwhile
waits for it.

Dolibarr's REST API has no cancel call, so the status is written with `PUT orders/{id}` and read
back (`ORDER_CANCEL_FAILED` if Dolibarr did not keep it). This skips Dolibarr's `ORDER_CANCEL`
trigger. An order whose validation moved stock (`STOCK_CALCULATE_ON_VALIDATE_ORDER`) is never
cancelled this way (`ORDER_CANCEL_STOCK`): only Dolibarr's own Cancel returns the stock. Turn it off
with `sales_order.cancel_on_refund = false`. An operator minimisation policy for this consumer that does
not let `/status` and `/payment_status` through turns it off as well: order events are not
subscribed or are skipped, and `adolibarr.status` says "cancellation off: minimisation policy lacks
status fields".

## Mapping values

The aFina manager form, `afina.mapping.save` and `adolibarr.mapping.save` all check a value with
the same rules before saving it (aFina's `MappingValueValidator`). A product, voucher product or
warehouse needs the id of one that exists in Dolibarr, and a payment or shipping method needs an
id from Dolibarr's dictionary. Typing a product ref, a dictionary code or a warehouse ref instead
is refused, with the matching id as `suggested_value`. Tax values are checked for shape only. If
the check fails nothing is saved: `afina.mapping_unchecked` with reason `unavailable` (Dolibarr
down), `permission_denied` (key rejected, missing right or disabled module) or `failed`.

## Retries

A refused write (400, 401, 403) is reported with its Dolibarr code and can be repeated after the
cause is fixed: the delivery fails and is redelivered. An order that changes, or a second payment,
while the create is unresolved waits for that attempt, then Dolibarr is asked by `ref_ext` and the
current order is exported or adopted and verified.

## Dolibarr outages

When Dolibarr itself is down, the delivery throws aFina's `ServiceUnavailableException`: it waits
without using up an attempt and the consumer pauses at once. aFina then sends one probe delivery
every `delivery.pause.probe_minutes` (5 by default) and lifts the pause on the first success, or at
once on a Resume in the aFina Consumers tab. Dolibarr counts as down when it cannot be reached
(`CONNECTION_UNREACHABLE`), does not answer in time (`TIMEOUT`), a proxy or Dolibarr answers 502, 503
or 504 (`SERVER_ERROR`), or it limits the rate with a `Retry-After` (`RATE_LIMITED`). A write that
was cut off by the outage (`OPERATION_UNKNOWN`) waits the same way and is proven by `ref_ext` once
Dolibarr is back.

A timeout alone does not prove an outage: Dolibarr may be up and stuck on this one order, which
would otherwise keep the consumer paused for good, since an outage wait never uses up an attempt.
So before a `TIMEOUT`, or an `OPERATION_UNKNOWN` cut off by one, pauses the consumer, aDolibarr
sends Dolibarr the `GET /status` of "Test connection" once, with `health.liveness_timeout`
(5 seconds) and no retry. If Dolibarr answers, even with an error such as 401 or a bare 500, the
timeout is an error of this order: a plain retry that uses up an attempt and goes dead with its
code in the end, while the next attempt still adopts an order that was stored by `ref_ext`. If it
does not answer, or answers 502, 503 or 504, the consumer pauses as above. By default every such
timeout gets its own check (`health.liveness_ttl` is 0), so an outage that starts right after a
good answer still pauses without using up an attempt. A positive `health.liveness_ttl` reuses the
answer for that many seconds and saves requests, at the cost that a timeout inside that window
uses up an attempt.
Connection failures, 502, 503, 504 and a `Retry-After` pause without this check.

Errors of one order stay plain retries that use up attempts, so they never stop other orders:
`UNMAPPED_*`, `INVALID_RESPONSE`, a `RATE_LIMITED` without `Retry-After` and a bare 500, which
Dolibarr answers for one order it cannot store. Waiting for the shop (`AWAITING_PAYMENT_RECORD`) or
for an export (`AWAITING_ORDER_EXPORT`) is a park, which uses up nothing.

## MCP tools

With eMCP (`evolution-cms/emcp`) installed, aDolibarr offers `adolibarr.*` tools to AI agents on
aFina's eMCP server (`cms.settings.aFina.mcp.server`, `content` by default; `mcp.server` in the
aDolibarr config overrides it, `mcp.enabled = false` turns them off). Without eMCP no MCP class is
loaded. The tools act as the manager who owns the eMCP token and use the aFina permissions:

| Tool | Kind | What it does |
| --- | --- | --- |
| `adolibarr.status` | read, `afina_view` | The connection, a live Dolibarr check (version, features, API access per domain with its error code), the export consumer's pause (paused while Dolibarr is down, reason, next probe) and deliveries by every aFina status (parked included), and the export settings |
| `adolibarr.unmapped` | read, `afina_view` | Mappings the export waits for (products, gift cards, payment and shipping methods, taxes, warehouse) with counts, sample order ids and the lookup type |
| `adolibarr.lookup` | read, `afina_view` | Up to 10 Dolibarr products, thirdparties, bank accounts, payment types, shipping methods or warehouses: id, ref and label |
| `adolibarr.order` | read, `afina_view` | Where a shop order stands: exported, cancelled, conflict, failed, paused (Dolibarr down, with the next probe), retrying, pending, `awaiting_full_payment`, `awaiting_payment_record` (parked until the shop records the payment), parked or not seen, with the Dolibarr id, ref, live status and totals, and the error code and remedy of its export and cancel deliveries (`kind`), with aFina's park (code, reason, subjects, since, until) and the next check of a parked one |
| `adolibarr.mapping.save` | write, `afina_manage` | Saves a mapping through aFina (revision check, audit); dead deliveries that failed on that key are redelivered |
| `adolibarr.export.retry` | write, `afina_manage` | Redelivers the order's latest dead delivery; anything else is answered as it is |

Writes need eMCP write tools enabled, the `mcp:write` scope and a `reason`, kept in the audit
trail. A connection argument is needed only with several Dolibarr connections. Answers never
contain the API key, connection settings, Dolibarr response bodies, delivery error texts or
customer data: a thirdparty created from a shop customer, or a private person, is listed without
its name. Failures are told by their code and the translated remedy. The one text passed on is the
reason of a parked delivery, which aDolibarr writes without customer data and aFina masks. The agent skill is in
`skills/adolibarr/SKILL.md`.

## Tests

```
AFINA_PATH_TEST=<aFina checkout> EVO_CORE_PATH_TEST=<EVO core> php vendor/bin/pest --no-coverage
```
