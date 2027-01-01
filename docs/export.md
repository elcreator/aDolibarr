# Order export

Back to the [README](../README.md). Connection and mappings: [Configuration](configuration.md). All options: [Configuration reference](configuration.md#reference).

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

### How lines are compared

The lines are compared as a set: their order does not matter, their number does, and the fields of a
line belong together. Numbers are equal in any notation (`7`, `7.00000000`). The error names the
first lines and fields that differ, for example
`evo:line:0:MUG-1 vat_code REVERSE instead of EXPORT`.
When fields are missing from the answer and several pairings are possible, the one with the most lines free of
differences is taken.

| Field | Dolibarr field | Compared with |
| --- | --- | --- |
| `product` | `fk_product`, for a free-text line `label` or `desc` | as sent. `fk_product: null` or `0` is a free-text line; a missing or empty `fk_product` leaves the product `unverified`, also when the text is the same. `label: null` is a line without a label, whose text is `desc`; an answer without `label` confirms a text by an equal `desc`, but a different, empty or missing one leaves it `unverified` |
| `qty`, `unit_price`, `vat_rate` | `qty`, `subprice`, `tva_tx` | as sent |
| `vat_code` | `vat_src_code` | the code sent; none if none was sent |
| `discount` | `remise_percent` | `0`, aDolibarr sends none |
| `vat_npr` | `info_bits` (bit 1) | `0`, aDolibarr sends none |
| `local_tax1`, `local_tax2` | `localtax1_tx`, `localtax2_tx` | any rate is `unverified`: aDolibarr sends none, but Dolibarr may add the seller's local taxes itself |
| `line_type` | `product_type` | as sent, free-text lines only: Dolibarr takes it from a linked product |
| `tax_base` | `total_ht` | quantity × price less discount. Half a cent is rounding; up to 0.50 is `unverified`, since Dolibarr's rounding settings (`MAIN_MAX_DECIMALS_TOT`, `MAIN_ROUNDING_RULE_TOT`) may explain it; more is a difference |

A field that Dolibarr's answer does not contain, or returns as `null` or, for a number, as an empty
string, is `unverified`, not a difference. An empty `vat_src_code` means that the line has no code. The export
goes on and lists it in its receipt, unless it is the product, quantity, price or VAT rate, or a VAT code that
was sent: then the order is not validated and the delivery is tried again (`INVALID_RESPONSE`).

What was sent is stored with the order's reference. Orders exported by aDolibarr up to 0.1.10 have
only a hash of product, quantity, price and VAT rate. They are still compared by it, once the answer has all four for every line, and a discount or
NPR flag is a difference, since those versions never sent one. The other fields are reported as
`unverified`; what Dolibarr holds now is never taken as what was sent.

`adolibarr.order` ([MCP tools](mcp.md)) runs the same comparison on completed exports and only reports
it; [completed exports](#completed-exports) are also compared on a schedule. In code: `LineBaseline::fromMetadata($reference->metadata)?->compare($order['lines'])` returns a
`LineComparison` with `conflicts`, `unverified`, `unconfirmed` (fields an order must not be validated
without) and `matches()`, which is true only without conflicts and unconfirmed fields. It is null for
a reference without a stored baseline: nothing can be said then.

## The day of an order

Dolibarr keeps only the day of an order. The order date is the day the order was placed on in the time zone of the business: *Time zone of
the business*, in **Setting history** of the aFina module. While that is not set, and with an aFina that does not have it,
the time zone of the website counts (the EVO setting *Site timezone*). An order placed on 1 January at 08:30 in Bratislava is of
31 December for a business in California, and of 1 January while no time zone of the business is set.

aDolibarr sends 11:30 UTC of that day, so Dolibarr shows the same one. When 11:30 UTC is another day in the
[time zone of Dolibarr](configuration.md#time-zone-of-dolibarr), noon there is sent. The time zone of Dolibarr never decides
which day it is. It is the only date aDolibarr sends.

The day and its time zone are kept in `adolibarr_order_days` before the order is sent. An export that is tried again sends the
same day, also after either setting changed. A change counts for orders exported for the first time afterwards. Before `php artisan
migrate` made that table no day can be kept, and the time zone of the website counts.

aFina's setup check of the time zone of the business has a line for each Dolibarr connection, with the time zone its orders
are dated in. That check comes with the setting.

Versions up to 0.1.10 sent the time of the order, and Dolibarr cut the day in the time zone of its server: an order placed near
midnight may have the day before or after. aDolibarr changes no such order. This lists them from what was read so far, without
a request:

```sh
php artisan adolibarr:order-days main
```

An older order appears once its [invoices are followed](#invoices-and-payments), so `invoices.trace` must be on. Its day is
taken in the present time zone of the website, never in that of the business, and marked as assumed. Correct the date in Dolibarr where it matters; the order
leaves the list when it is read again (`php artisan adolibarr:recheck main --order=1001` reads it at once). An order whose
date was changed in Dolibarr on purpose is listed too.

## Customer

A shop customer becomes one Dolibarr thirdparty, created with the first exported order: name, email, phone and
country. The country is the one of the billing address, else of the contact, else of the delivery, when the shop
stored it as an ISO code. A thirdparty that already exists is never changed, so fill in there what is missing.

## Taxes

aDolibarr does not compute taxes. It sends the rate and code the shop stored, or the rate you mapped:

| Line | Rate sent to Dolibarr (`tva_tx`) |
| --- | --- |
| Item with a shop tax code | the `tax_code` mapping of the code: a rate (`10`) or `{"rate": 10, "vat_src_code": "RED"}`. `vat_src_code` is the Dolibarr VAT code. Without a mapping, the shop rate is sent without a VAT code; without a rate either, `UNMAPPED_TAX_CODE`. |
| Item with a shop rate only | that rate, `0` included |
| Item without tax data | the order rate: `tax_rate` mapping of the delivery country (ISO2), then `*` |
| Price adjustment | the rate and price basis of the items it adjusts. Items at several rates (or bases) get one adjustment line per rate (and VAT code and basis), the difference split by the items' line totals in each; gift cards and shipping do not count. Without items, the order rate and the order's `prices_include_tax`. |
| Shipping | the shop's shipping tax rate, else the order rate |
| Gift card sold (see below) | `0`, with the VAT code of its `voucher_product` mapping |
| Lines of a gift card used to pay | see [Gift cards used to pay](#gift-cards-used-to-pay); they are added after the checks below |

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

## Gift cards sold

A multi-purpose voucher (a gift card usable for any goods) is a means of payment. In the EU, VAT
is due when it is redeemed, not when it is sold
([LB-VOUCHER-MPV](legal-basis.md#lb-voucher-mpv-multi-purpose-voucher)). Its sale is money the shop owes the holder, a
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
sale) are ordinary products, taxed when they are sold: leave them out of `voucher_skus`.

## Gift cards used to pay

The gift card package (aVoucher) says with each payment how the card is treated, and aFina 0.1.85 or later carries
it. aDolibarr reads it for every gift card payment of the order, also when another payment completes the order, and
books it like this:

| Treatment | In the Dolibarr order |
| --- | --- |
| `multi_purpose`, `customer_credit` | A payment. The goods keep their VAT; no line is added. |
| `single_purpose` | A payment, and the part it paid is not taxed again ([LB-VOUCHER-SPV](legal-basis.md#lb-voucher-spv-single-purpose-voucher), unverified): one line takes that amount off at the rate of the goods, one puts it back at 0 %. The order total stays, its VAT falls. |
| `promotional` | A discount, not a payment: a negative line at the rate of the goods, one per VAT rate, split by the gross at each rate. The total and the VAT fall ([LB-DISCOUNT-BASE](legal-basis.md#lb-discount-base-a-discount-lowers-the-taxable-amount), unverified). |
| `unknown` | Nothing is exported: `VOUCHER_TREATMENT_UNKNOWN` (see below). |
| none given (older aVoucher or aFina) | A payment, as before. |

An order of 43.20 with 7.20 VAT at 20 %, of which a card paid 24.00:

| Card | Lines added | Net | VAT | Total |
| --- | --- | --- | --- | --- |
| multi-purpose | none | 36.00 | 7.20 | 43.20 |
| single-purpose | −20.00 at 20 %, +24.00 at 0 % | 40.00 | 3.20 | 43.20 |
| promotional | −20.00 at 20 % | 16.00 | 3.20 | 19.20 |

**Set up.** Ask your accountant which accounts to use, then save these mappings:

- `payment_method` `giftcard`: a Dolibarr payment type id, for example a "Gift card" entry you add to the payment types
  dictionary. Without it the export waits with `UNMAPPED_PAYMENT_METHOD`. When a promotional card completes the
  order, the payment type is the one of the newest real payment whose method is known; an order paid by promotional cards
  alone gets none. If aDolibarr has no event of any real payment (for example one from before the connection), the export
  waits with `UNMAPPED_PAYMENT_METHOD` and the aFina payment id: save a `payment_method` mapping with that id as the key. A
  `payment_method` `*` mapping, if you have one, is used instead of waiting.
- `voucher_use` `single_purpose`: the Dolibarr service of both lines, `31` or
  `{"id": 31, "vat_src_code": "SPV", "rate": 20}`. `vat_src_code` is the VAT code of the 0 % line. `rate` is the rate the
  card was sold at: it is needed when the order has several VAT rates or codes. Sold card, both lines and
  the gift card payment type balance when they use the same liability account. Lines at one rate with different VAT
  codes cannot be told apart by `rate`; enter such an order by hand.
- `voucher_use` `promotional`: the Dolibarr service of the discount.

Without the `voucher_use` mapping an order that needs it waits with `UNMAPPED_VOUCHER_USE`. The line labels are
`sales_order.single_purpose_label` and `sales_order.promotional_label`.

These bookings are tested against a simulated Dolibarr only. That Dolibarr 20 stores, validates and invoices an order
with these negative lines is not recorded yet, so check the first such order in your Dolibarr.

**When a person decides.** aDolibarr never guesses a treatment. An export that waits is an ordinary failed delivery in
aFina, shown like an unmapped product, and saving the named mapping redelivers it:

- `VOUCHER_TREATMENT_UNKNOWN`: the card has no treatment yet, or aDolibarr has no event of the payment (for example one from
  before the connection), or [your own minimisation policy](configuration.md#minimisation-policy) hides the treatment. Classifying the card in aVoucher later does not change
  a payment already made. Save the accountant's decision as a `voucher_treatment` mapping: the key is the aFina payment id from the error, the value
  `single_purpose`, `multi_purpose`, `promotional`, `customer_credit`, or `returned` when the money went back onto the card. It counts for
  that one payment; a `*` mapping is ignored.
- `VOUCHER_USE_UNPLACED`: the order has several VAT rates and the mapping has no `rate` or one that fits none of them; the
  cards paid more than the lines they can pay (gift cards sold in the same order never count); or the payments exceed the
  order. The error names the mappings whose saving redelivers it: `voucher_treatment` of the card payments concerned and,
  for a single-purpose card in an order with VAT, `voucher_use`. aVoucher does not tell aFina about money that went back onto a card, so a card
  in such an order may no longer count: decide it with `voucher_treatment`, for example `returned`.

  One cause names no mapping and is permanent: the gift card payment is in another currency than the order (the error
  names both). No `voucher_treatment` value, not even `returned`, changes that: enter the order in Dolibarr by hand and
  ignore the delivery.

**Not booked.** aDolibarr books nothing when a card expires or is voided: the liability of an expired card
stays until a person releases it, in Dolibarr, and no income is booked by itself. A card used after the order was
exported (possible with an empty `sales_order.paid_statuses`) changes nothing in Dolibarr.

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
retry-now (`afina.delivery.retry`, `afina:deliveries retry-now`) or wake its subject
(`afina.delivery.wake`, `--subject=scommerce:order:<id>`).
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
and only while it is validated, not invoiced, without shipments and still has the customer and the lines
that were exported; otherwise the delivery fails with `ORDER_CANCEL_BLOCKED` and the operator cancels or
credits it in Dolibarr. Replays are no-ops.

The order is also compared with what aFina last agreed on ([completed exports](#completed-exports)). Any other
difference, or one a person accepted in aFina before, stops the cancellation with `ORDER_CHANGED_IN_DOLIBARR`:
a person decides in aFina's Reviews tab and cancels the order in Dolibarr. The order is read once more right
before the write. If it changed since the checks, or the answer lacks a field they need
(`ORDER_RECHECK_PENDING`, `INVALID_RESPONSE`), nothing is written and the delivery is tried again. Two workers
send one cancellation; one whose answer was lost is proven by reading the order, not sent again. After a
worker that was killed meanwhile, the next one waits up to 15 minutes and then compares the order anew.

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

## Completed exports

An order can be changed in Dolibarr after its export. aDolibarr reads exported orders again and aFina's
[reconciliation](https://github.com/elcreator/aFina/blob/main/docs/reconciliation.md) compares them with what
was sent. This only reads Dolibarr: an order is never created, validated, cancelled or repaired by it, and no
stock moves.

`adolibarr:recheck` runs every `recheck.interval_minutes` (15) through the site's `schedule:run` cron line. For
each active connection it lists the orders that changed since the last list, reads those of them that were
exported and look different, then reads what is due: orders aFina was asked to read again, earlier failures, and
orders not read for `recheck.stale_days`. Each run is bounded by `recheck.max_pages`, `recheck.max_reads` and
`recheck.max_seconds`; the next one goes on where it stopped. A repeated capture of an exported order sends no
request: it only marks the order for the next run, however often it arrives.

To check one order now, use *Read both sides again* on its review in aFina's Reviews tab, the `adolibarr.order.recheck`
tool ([MCP tools](mcp.md)) or the console:

```sh
php artisan adolibarr:recheck main --order=1001
```

### What is compared

| Compared | A difference |
| --- | --- |
| Owner (`ref_ext`), thirdparty | opens a review |
| Lines: product, quantity, price, VAT rate and code, discount, NPR flag | opens a review |
| Line details: local taxes, line type, net amount, VAT code | opens a review when they differ from Dolibarr's earlier answer |
| Reopened: the order is a draft again after it was validated | opens a review |
| Cancelled in Dolibarr but not in the shop, or the reverse | opens a review |
| Status, billed, shipped | followed without a review: shipping, invoicing and closing an order is Dolibarr's work |

| Dolibarr answers | What it means |
| --- | --- |
| 404 for the order, and the same key still sees another order of this shop | deleted: review `RECONCILE_MISSING` |
| 404, and no other order of this shop is seen | unknown: the key, entity or address may be another one. Review `RECONCILE_UNREADABLE` |
| 403 | not readable for this API user. Review `RECONCILE_UNREADABLE` |
| 401, timeout, 429, 5xx, no connection, an answer that is no order | says nothing about the order; read again later, no review |
| an order without one of the compared fields | that field is unknown, never zero or equal. Review `RECONCILE_FIELDS_UNKNOWN`; shipments that cannot be read and a missing billed flag open none |

A person either repairs the order in Dolibarr and presses *Read both sides again*, or accepts the difference with a reason.
A review closes only after a fresh reading shows that the difference is gone, never because time passed.
Accepting changes nothing in Dolibarr or in the shop.

### Exports from before this was added

The first runs take in the exports that completed under an older aDolibarr, a part in each run, as they were
when their export was verified, and then read them. An order that was changed since opens a review. Exports by
aDolibarr up to 0.1.10 kept only a hash of their lines: the review then says that the lines differ, not which
ones, and a VAT code is compared only with Dolibarr's earlier answers. From aFina 0.1.84 on, the exports are read
from aFina's references of the connection page by page, so an order deleted in Dolibarr is found as well; the last
reference read is the checkpoint, and a checkpoint of the older id scan, finished or not, is replaced by one walk. On an
older aFina the range of Dolibarr ids is taken from the receipts of the exports' deliveries and from the highest order
Dolibarr lists; an export whose delivery aFina has already pruned is found there only up to 500 ids above the highest
order left.

### Declared capabilities

On an aFina with the [capability registry](https://github.com/elcreator/aFina/blob/main/docs/accounting-capabilities.md)
aDolibarr declares, for provider `dolibarr` and simulated evidence only (`DolibarrCapabilities`): invoice/sale
`external_only` (issue the invoice in Dolibarr; aDolibarr follows it), and payment/sale and read_back `assisted`, with
the limits of this page (field names assumed, no ledger read, unknown is never zero). From aFina 0.1.85 on it also
declares voucher/sale `assisted`: [gift cards used to pay](#gift-cards-used-to-pay) are booked by the treatment they come
with, and a person decides the treatment and the mappings. Every other area stays unverified. The invoice gate reads the declared invoice level, so aFina's capability overview and `invoices.creation_refused`
agree; without the registry the gate cannot create. A declaration aFina refuses leaves the provider unverified.

### What is not covered

- A change that keeps all totals may leave the order out of Dolibarr's list of changes (MySQL keeps
  `tms` when no column of the order itself changes). It is found at the latest after `recheck.stale_days`. The
  same goes for a shipment that does not change the order's status.
- Edits of the shop order after its export, other than a full cancellation, are not compared: the order in
  Dolibarr is compared with what was sent.
- With `sales_order.cancel_on_refund = false`, an order that stays open in Dolibarr after the shop cancelled it
  is not reported.
- Exports that did not finish (a draft in conflict, or left by a cancellation before validation) are not
  compared; their delivery says where they stand.
- An order moved to another Multicompany entity looks deleted to a key that cannot see that entity.
- Dolibarr has no conditional write, so a change made in the moment between the last reading and the
  cancellation is not noticed before it. The next reading reports it.
- Stock movements in Dolibarr are not read. Invoices and payments are followed apart, see [Invoices and payments](#invoices-and-payments).

## Invoices and payments

aDolibarr creates no invoice. The accountant invoices the exported order in Dolibarr, by hand or with Dolibarr's own
tools, and aDolibarr follows what Dolibarr shows. `adolibarr:recheck` reads the orders that are due after the order
comparison above, within `invoices.max_orders`, `invoices.max_reads` and what is left of `recheck.max_seconds` ([Invoice
keys](configuration.md#invoice-keys)). It only reads Dolibarr. To read one order now:

```sh
php artisan adolibarr:recheck main --order=1001
```

An export is followed from the moment it completes; an export from an older aDolibarr from the moment the order
comparison reads it. An order is read again after `invoices.interval_hours`, and one whose invoices are all paid or
abandoned after `invoices.stale_days`; either is read sooner when a payment dated ahead [waits for its day](#money-in-the-ledger).

The bounds stop a reading inside an order too. An order that does not fit in one run keeps what was read and goes on at the
invoice left, in the next run; its state and reviews change only when a whole reading is done. A review for a missing link also
stays while Dolibarr does not list the order's linked objects. An abandoned invoice does not count as another issuer's competitor:
the `INVOICE_OTHER_ISSUER` review closes once only abandoned invoices are left.

### What is read

| Read | Request | What is kept |
| --- | --- | --- |
| The invoices of the order | `GET orders/{id}`, its `linkedObjectsIds.facture` and `billed` | each invoice the order is linked to (Dolibarr's *Linked objects*) |
| Each invoice | `GET invoices/{id}` | ref, type, status (draft, validated, paid, abandoned), dates, total, `remaintopay`, and how many orders `linkedObjectsIds.commande` lists |
| Its payments | `GET invoices/{id}/payments` | each allocation to the invoice: payment ref, amount, date, payment type |
| Its credit notes | `GET invoices?sqlfilters=(t.fk_facture_source:=:{id}) and (t.type:=:2)` | each validated credit note: id, ref, amount, date |
| Its posting | a `PostingReader` the site binds | posted or not posted, and when |

Each part has its own status, with the ids and dates Dolibarr gave:

| Part | Statuses |
| --- | --- |
| Invoice | `draft`, `validated`, `paid`, `abandoned`; `gone` when Dolibarr has it no more |
| Payment allocation | `none`, `partial`, `paid` |
| Credit | `none`, `partial`, `full` |
| Posting | `posted`, `not_posted`; `unsupported` without a reader; `unknown` when the reader fails |
| Order | `pending` (not invoiced yet, or the export has not finished), `linked`, `missing_link`, `other_issuer` |

A part Dolibarr does not give, or gives in a shape aDolibarr does not expect, is `unknown`, never zero. An invoice in
another currency than Dolibarr's main one (a multicurrency rate other than 1) has unknown amounts, since its totals are
in the main currency. When the payment or credit note list cannot be read, the list of the last reading that could see
it is kept with the status `unknown`.

Two orders on one invoice (a consolidated invoice) and one order on several invoices (partial invoices) are both
followed: each invoice is bound to each of its orders in aFina's references (entity `invoice`, the invoice id as the
role), so aFina's [money ledger](https://github.com/elcreator/aFina/blob/main/docs/external-money.md) sees the binding.
An order's own balance (`invoiced_minor`, `paid_minor`, `credited_minor`, `remaining_minor`) is the sum of its invoices,
and `null` when one of them is shared with another order, since Dolibarr does not say which part is whose.

`adolibarr.order` ([MCP tools](mcp.md)) shows the stored result under `invoices`, without a request.

### Posting to the ledger

Dolibarr 20.0's REST API has no read of its general ledger (`llx_accounting_bookkeeping`); this is assumed and not
verified against the API explorer of every installation. The posting status is therefore `unsupported` until the site
binds an `Elcreator\aDolibarr\Invoices\PostingReader` in the container, for example for a module of its own that
exposes the ledger. A reader that fails makes it `unknown` for that reading.

### Reviews

Four cases can wait in aFina's Reviews tab under *Dolibarr invoices of exported orders*. Resolve and Dismiss are refused:
only an action closes them, and the actor, the action and the reason are kept with the order's trace.

| Code | What it means | Actions |
| --- | --- | --- |
| `INVOICE_LINK_MISSING` | Dolibarr says the order is invoiced (`billed`), but links no invoice to it. | *Read Dolibarr again* after the accountant linked the invoice to the order in Dolibarr. *Link an invoice* with its id: aDolibarr links it once Dolibarr shows an issued invoice (not a draft, not a credit note) of the order's thirdparty, and keeps that link. That counts the invoice's money for the order, so it needs the `afina_capture` permission, which aFina never gives by itself, not even to administrators. |
| `INVOICE_OTHER_ISSUER` | aFina gave the order's documents to another service (see aFina's [one invoicing service per order](https://github.com/elcreator/aFina/blob/main/docs/document-issuers.md)), and Dolibarr has an invoice of it too. | *Read Dolibarr again* after the accountant cancelled one of the two invoices, or after the order was given to another service in aFina. *Accept these invoices* when they are right as they are, see [below](#accepting-an-invoice-of-another-issuers-order). |
| `INVOICE_UNLINKED_MONEY` | Dolibarr unlinked an invoice from the order that may carry money (a payment, a credit note, paid or abandoned, or not fully read). It opens only when aFina's money ledger cannot be told of the unlink: before aFina 0.1.86 or its migration, or for an old export whose shop order cannot be read. The ledger then keeps what it already counted for the order on that invoice. | *I checked the money* once the accountant checked those payments, credits and write-offs in aFina and corrected what is not the order's money. The invoice ids are in the review's details. While it is open, it stands in for the order's other reviews. |
| `INVOICE_BINDING_CONFLICT` | From aFina 0.1.86: aFina's references keep an invoice of the order under another invoice id, and aFina never replaces it by itself. The invoice is not bound, so its money does not count for the order. The details list the invoice (`invoice_ids`) and the id that has its place (`bound_ids`). | *Read Dolibarr again* after the binding was corrected in aFina. |

A money review is about the unlinked invoices that may carry money and that nobody checked yet: the ids in its details.
It closes by a person's answer, or when a reading shows all of them linked to the order again. From aFina 0.1.86 the
next reading of the order also hands one that is still open over to the ledger, once, and closes it: the order's trace
keeps `handed_over` and a note with those invoice ids. An invoice whose money a person checked before is not asked about
or handed over again, unless it is linked and unlinked anew, or its binding is found still in place. Any other review closes only when a fresh reading shows the cause gone. When it is still there, the
action says so and the review stays open.

An answer counts for the invoices the review showed (`invoice_ids` in its details, eight to a line, at most 120). `more_invoices` counts
those that did not fit: the next review asks about them. When one more
invoice waits, `INVOICE_UNLINKED_MONEY` and `INVOICE_OTHER_ISSUER` get a new revision: an answer to the old one is refused and changes
nothing, so read the review again. Fewer invoices change no revision.

*I checked the money*, *Link an invoice*, *Accept these invoices* and *Close without checking* are for people: an agent (`afina.review.act`) is
refused.

#### Accepting an invoice of another issuer's order

*Accept these invoices* closes an `INVOICE_OTHER_ISSUER` review with a reason, for example when the invoice in Dolibarr is a proforma.

- It counts for exactly the invoices shown, for good: they open no such review again, also when they change, are
  validated or are unlinked and linked again. Who accepted each, when and why stays with the invoice.
- Another invoice of the order opens the review again, and it names only that one.
- It sends nothing to Dolibarr or to the other service, and cancels no invoice.
- It changes no issuer rule: the order's documents stay with the other service, its state stays `other_issuer`, and
  aDolibarr still creates no invoice.
- It does not change whether the invoice's payments count for the order ([Money in the ledger](#money-in-the-ledger)).

A review from before the update offers it after the next reading of the order.

#### After a switch between test and live

A review keeps the environment it was opened in. Once its connection works in another one, its other actions are
refused, since the order of the same id there is another order. It then offers only *Close without checking*, with a
reason. That reads nothing from Dolibarr, accepts no invoice and settles no money: for `INVOICE_UNLINKED_MONEY`, what aFina
counted for the order stays counted, and nobody checked it. When the connection works in the first environment again, the order is read in the
next run, and the review opens again if its cause still stands. Unchecked money then waits for a person again, or is
handed over to aFina's ledger from 0.1.86 on.

### Credit notes and the ledger reader

Credit notes are listed after the last id read, with `t.rowid` in `sqlfilters` and `sortfield=t.rowid`, so a run can go
on there. If Dolibarr refuses that (a bad request, a denied one or a failed query), they are listed by page number in
Dolibarr's default order (`t.rowid` ascending, from the 20.0.4 source), skipping the ones already read; a page
that starts like the one before it means Dolibarr ignores the page number, so the rest is not known and neither is the
credit. If the page-number request fails too, the credit is unknown.

The requests of a ledger reader the site bound (`PostingReader`) count against `invoices.max_reads` like the reader's
own; each retry and redirect hop of the ledger reader counts as a request of its own. Its client throws once the bound is reached, and the run stops there even if the reader catches the exception: a
posting status is never taken from a reader that was cut off. The reader is not resumable, so a run that goes on after
the payments and credit notes were read needs the order, the invoice and every request of the reader: keep
`invoices.max_reads` at least 2 above the most requests the reader sends for one invoice, retries included, or no run
ever completes it.

### Creating invoices

aDolibarr creates an invoice only when the package can (its declaration in aFina's capability registry says
`external_only` for invoice/sale, so it cannot yet), the connection allows it (`invoices.create`) and
aFina gave the order's documents to Dolibarr. An order aFina gave to another service, or to nobody yet, never gets one,
so aDolibarr never makes a competing invoice. `adolibarr.order` lists what stands in the way under
`invoices.creation_refused`: `capability`, `configuration`, `issuer_unknown` or `issuer:<service>`.

### Money in the ledger

With `invoices.report_money` on (aFina 0.1.82 or later), each reading of an invoice reports its payments and credit notes
to aFina's [money ledger](https://github.com/elcreator/aFina/blob/main/docs/external-money.md) with the source `dolibarr`.
aFina adopts each once, or asks a person in its Reviews tab. Reading the same invoice again adds nothing.

**It is off by default. Switch it on only where customers pay into Dolibarr directly.** aDolibarr exports only orders the
shop has been paid for, so a payment the accountant books in Dolibarr is mostly the shop's own money again. aFina cannot
tell the two apart, and each such payment opens an `EXTERNAL_MONEY_EXCESS` review for a person to decline. aDolibarr
exports no payment to Dolibarr, so there is none of its own to leave out.

| In Dolibarr | In the ledger |
| --- | --- |
| A payment on the invoice | kind `payment`, the payment ref as its id, the invoice id as the allocation. Rows with the same ref are one payment. |
| A validated credit note made out against the invoice | kind `credit`, the credit note id as its id, the invoice id as the allocation. It is never cash. |
| A credit note, deposit or excess received that the invoice absorbed | not reported here: Dolibarr lists it among the payments with the type `(CREDIT_NOTE)`, `(DEPOSIT)` or `(EXCESS RECEIVED)`, the only ones it lists there (20.0.4 source, not recorded). It counts where it came from: as the credit note, or as the payment of the other invoice. |
| A payment of zero or less | not reported: there is nothing to adopt. |
| A payment list in which an amount cannot be read, or a payment has no ref | none of its payments is reported at this reading: the row may be a part of any of them. |
| A payment or credit note reported before that the list no longer shows, or shows with zero or less | withdrawn: a payment as `deallocated`, a credit note as `reversed`. |

- The payment type sets the method: `VIR` bank transfer, `CB` card, `LIQ` cash, `CHQ` cheque, `PRE` direct debit. Any
  other type is `other`, never cash.
- Dolibarr gives a payment's time in the time zone of its server, which it does not name, so only the day is kept. With
  aFina 0.1.87 or later, its migrations run, it is reported as a day (`occurredOn`), so aFina records the day Dolibarr shows
  whatever the time zone of the website (the EVO setting *Site timezone*). An older aFina is told midnight UTC of that day
  and compares days in UTC. A payment date that comes
  as a number (a Unix time) is a day too, taken as that of a credit note below. Dolibarr 20.0 gives a text, so this form was not
  recorded.
- A number is read as the midnight of Dolibarr's server while the connection names no time zone. A
  number that holds a later time of the day, at or after 12:00 UTC, then gives the next day, and a payment of today waits until
  tomorrow. Enter the time zone to get the right day.
- A credit note has only a day. Dolibarr gives it as the midnight of its server, and aDolibarr turns it into the day in the
  [time zone of the connection](configuration.md#time-zone-of-dolibarr); without one, into the day that is right for a server
  between UTC-11 and UTC+12. With aFina 0.1.87 or later it is reported as that day. An older aFina is told the same time as
  before. No answer with a credit note has been recorded yet, so its form is assumed from the Dolibarr 20.0 source; a Unix time, a
  day, and a day with a time are all read. Any other form is reported without a day.
- A credit note dated ahead is reported at once: it moves no money.
- aDolibarr keeps the day, and the time zone Dolibarr worked in, with its own row of each reported payment and credit note.
  An aFina that takes it (`ExternalMovement::$dayZone`) is told that zone with the day, and keeps it with a new movement and its
  payment. A movement recorded before keeps the zone it has. While the connection names no time zone, and with an older aFina, the
  website's is kept; the day is the same. The time zone of the business is never used for money.
- Earlier versions reported the midnight of Dolibarr as a time, so aFina has the day before for a credit note on a website west of
  Dolibarr. The next reading reports the right day. No review opens for it: a credit note that counts already keeps its day, with
  the other one noted beside it and a `redated` event. One that still waits for a person takes the right day, and its review counts as a new one.
- With such an aFina, a payment dated on a day that has not begun is not reported yet, and no review opens. Whether it has begun is
  asked in the time zone aFina keeps with it: Dolibarr's or the website's, as above. For a payment aFina has already, that is the zone kept with it then; where none is kept, the day must have begun in both and in UTC. The
  order is read again then. A payment reported before and then dated ahead keeps what aFina counted.
- Earlier versions reported midnight UTC to aFina 0.1.87 too, which took it for the day before on a website west of UTC.
  aDolibarr corrects no recorded day: at the next reading aFina sees another day. For a payment it counted already,
  `EXTERNAL_MONEY_CASH_REDATED` opens with both days, and its day in Finance stays. A payment that still waits for a person
  takes the right day, with a `redated` event, and its review counts as a new one. Payments recorded east of UTC, in UTC or
  before that aFina migration have the right day, and nothing opens for them.
- The same holds for a payment whose date came as a number, which earlier versions reported as a time, and for one whose day
  changes once the time zone of Dolibarr is entered: each one counted with another day opens that review, one with the same
  day opens none, and the day in Finance never changes by itself.
- The candidates are the orders bound to the invoice, each with its shop total as what it owes. An invoice is reported
  only when every order Dolibarr lists for it is bound, so the money of a consolidated invoice is never taken for its
  first order alone. While Dolibarr does not say which orders it lists, nothing is reported. With two orders bound, a
  person chooses. An order Dolibarr unlinked from the invoice is no candidate, also before that
  order is read again; one a manager linked stays a candidate.
- Only a complete list withdraws. A list that could not be read, an amount that could not be read, a payment without its
  ref and an invoice deleted from Dolibarr (`gone`) withdraw nothing.
- What was reported is kept in `adolibarr_reported_money` until the ledger took its withdrawal. When the ledger refuses a
  report or a withdrawal, it is logged, the reading goes on, and the next reading tries again.
- Switched off again, nothing is reported or withdrawn any more; what aFina counted stays, and its open reviews can still
  be decided.
- An invoice aDolibarr no longer follows, because Dolibarr unlinked it from its last order, is not read again, so a
  payment removed from it later is not withdrawn. aFina's review of the unlinked invoice's payment covers it
  (`EXTERNAL_MONEY_UNBOUND`), or `INVOICE_UNLINKED_MONEY` on an older aFina.

### What is not covered

- The field names above are those of Dolibarr 20.0 as assumed from its source, not yet confirmed by a recording (only an
  order's empty `linkedObjectsIds`, `[]`, is in the recorded answers). `tests/record-fixtures.php` seeds and records an
  order on one invoice with a part payment and a credit note, two orders on one invoice, an invoice without payments and one
  order on two invoices (`invoice-*` in `tests/fixtures/dolibarr/20.0/`), and `tests/Unit/InvoiceRecordedTest.php` checks
  the names against them; it skips until the recorder has run on the stand. Until then check the names in the API explorer
  of your Dolibarr (`/api/index.php/explorer`) before relying on the statuses.
- An invoice that Dolibarr no longer links to the order is marked `unlinked` in the trace, which keeps it as history,
  and from aFina 0.1.84 on its binding in aFina's references is detached (reason `dolibarr_unlinked`): the invoice no
  longer binds the order, so aFina's money ledger no longer takes its new payments for money of that order. Listed again,
  the invoice is bound again. On an older aFina the binding is only marked `unlinked` and still binds the order. From
  aFina 0.1.86 on, aDolibarr tells the money ledger in the same transaction, also while `invoices.report_money` is off:
  credits counted through the invoice are taken off the order, and each payment waits for a person as
  `EXTERNAL_MONEY_UNBOUND` in aFina's external money reviews (see aFina's [An unlinked
  invoice](https://github.com/elcreator/aFina/blob/main/docs/external-money.md#an-unlinked-invoice)). Linked again, the
  money counts again at the next report, so with `invoices.report_money` off a person decides that review. Money counted
  before aFina's 0.1.86 migration has no invoice kept with it, so aFina asks a person about it whichever invoice of the
  order was unlinked. On an older
  aFina the money stays counted, and an `INVOICE_UNLINKED_MONEY` review asks a person to check it when the invoice may
  carry money. A payment Dolibarr recorded after the last reading of the invoice and before the unlink was never counted.
- When aFina refuses to bind an invoice, aFina 0.1.86 says why: a binding other workers keep changing is tried again in
  the next run, one that another invoice id holds opens `INVOICE_BINDING_CONFLICT`, and an erased subject is not bound
  again. On an older aFina any refusal but an erasure is tried again after `invoices.interval_hours`.
- `GET invoices/{id}/payments` also lists the credit notes and deposits applied to the invoice, with the credit note's ref
  (20.0.4 source, not yet recorded); the payment status counts them as payments and the credit status counts the credit
  notes made out against the invoice, so such a credit shows in both. The reports to aFina's money ledger count it once
  ([Money in the ledger](#money-in-the-ledger)). A credit note applied as a discount to another invoice, a deposit invoice and a customer's credit balance are not
  told apart: the credit status counts the credit notes made out against the invoice.
- aDolibarr records no Dolibarr invoice in aFina's document registry.
