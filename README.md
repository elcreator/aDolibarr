# aDolibarr

Dolibarr ERP connector for Evolution CMS, built on the aFina integration kernel. It exports paid
shop orders to Dolibarr sales orders. aSync is not required.

## Connection

Create a connection of the `dolibarr` connector in aFina, one per Dolibarr instance and environment
(`live` or `test`).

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

The Dolibarr order lists the lines in the shop's order: items, then a price adjustment line if the
total disagrees, then the shipping line last. `ref_client` ("Ref. customer") is the shop's order
number, for example `DEMO-1001`, when it is known (see the end of [Taxes](#taxes)); the `{reference}`
note placeholder uses it too. The shop order id stays in
`ref_ext` (`evo:<site>:order:<id>`), and only `ref_ext` is used to find an order that was already
exported, so repeating an export never creates a second order.

## Taxes

aDolibarr does not compute taxes. It sends the rate and code the shop stored, or the rate you mapped:

| Line | Rate sent to Dolibarr (`tva_tx`) |
| --- | --- |
| Item with a shop tax code | the `tax_code` mapping of the code: a rate (`10`) or `{"rate": 10, "vat_src_code": "RED"}`. `vat_src_code` is the Dolibarr VAT code. Without a mapping, the shop rate is sent without a VAT code; without a rate either, `UNMAPPED_TAX_CODE`. |
| Item with a shop rate only | that rate, `0` included |
| Item without tax data, adjustment | the order rate: `tax_rate` mapping of the delivery country (ISO2), then `*` |
| Shipping | the shop's shipping tax rate, else the order rate |
| Gift card (see below) | `0`, with the VAT code of its `voucher_product` mapping |

The net price is the shop price divided by `1 + rate/100` when the price includes tax. A line can
say whether its price includes tax; otherwise `tax.prices_include_tax` applies. With
`tax.mode = none` every line is sent at 0 % and the checks below are skipped.

When the shop stored the tax of a line or its order totals, aDolibarr compares them with the
tax Dolibarr will compute from the lines it sends. A difference larger than rounding (one cent
per line, at least `sales_order.total_tolerance`) stops the export: `ORDER_TAX_MISMATCH` for a
tax amount, `ORDER_TOTAL_MISMATCH` for the grand total. The price adjustment line never covers it.
Fix the mapping or the order, then redeliver.

Line tax data, order totals, the order number and the voucher flag are not yet part of the
aFina order snapshot. Until they are, every line uses the order rate, totals are not checked
and `ref_client` is the order id. A site can provide them by binding an
`Elcreator\aDolibarr\Orders\OrderDetailsReader` in the container.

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

Paying an order with a gift card is a payment of that order, not a discount. aVoucher's payment
method is named `giftcard`. Map the method code its captures carry like any other payment method,
for example a `payment_method` mapping `giftcard` to a Dolibarr payment type (for example a "Gift card" entry in the payment types
dictionary). The VAT on the goods is on their own lines, as usual.

## Retries

A refused write (400, 401, 403) is reported with its Dolibarr code and can be repeated after the
cause is fixed: the delivery fails and is redelivered. An order that changes, or a second payment,
while the create is unresolved waits for that attempt, then Dolibarr is asked by `ref_ext` and the
current order is exported or adopted and verified.

## Tests

```
AFINA_PATH_TEST=<aFina checkout> EVO_CORE_PATH_TEST=<EVO core> php vendor/bin/pest --no-coverage
```
