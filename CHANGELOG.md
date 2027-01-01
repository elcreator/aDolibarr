# Changelog

All notable changes to this package are recorded here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

Changes since 0.1.10. The number in brackets is the pull request.

### Upgrade notes

- Update aFina first. aDolibarr now needs aFina 0.1.81 or newer (#23). aFina 0.1.84 or newer is needed to detach an invoice that Dolibarr unlinked, and to find every old export (#27). aFina 0.1.86 or newer, with its migrations run, is needed to settle the money of such an invoice in aFina.
- Run `php artisan migrate`: aDolibarr now has database tables of its own (#24). Stop queue workers during the update, so that none sends or reports a day the old way.
- Set the new connection field `time_zone` to the time zone your Dolibarr server works in. Until then the connection is `degraded`: a connection you already have becomes so at its next check, such as "Test connection". Orders, payments and invoices go on as before. The check names the reason, and it clears once the time zone is saved and the connection is checked. See [Time zone of Dolibarr](docs/configuration.md#time-zone-of-dolibarr).
- With `invoices.report_money` on and aFina 0.1.87 or newer, a payment date that Dolibarr gives as a number is now a day in that time zone. Set `time_zone` before the first run. Each payment already counted with another day opens an `EXTERNAL_MONEY_CASH_REDATED` review for a person. A payment with the same day opens none, and the day in Finance never changes by itself. See [Money in the ledger](docs/export.md#money-in-the-ledger).
- Run `php artisan migrate` right after this update too: the invoice reviews keep the invoices they show in new columns. Until then no invoice reading completes.
- *Link an invoice* on an `INVOICE_LINK_MISSING` review now needs the `afina_capture` permission. aFina gives it to nobody by itself, not even to administrators: grant it to the managers who link invoices.
- The site needs its `schedule:run` cron line. The new command `adolibarr:recheck` runs every 15 minutes and reads exported orders and their invoices again (#23, #24).
- The first runs read the orders exported earlier, a part in each run, and open a review for every order that was changed in Dolibarr. To start later, set `recheck.interval_minutes` to `0` (#23).
- New settings under `recheck` (#23) and `invoices` (#24) work with their defaults. See [Configuration](docs/configuration.md).
- Gift cards by treatment need aFina 0.1.85 or newer and an aVoucher that sends the treatment; with older ones a card is a plain payment as before. With aFina 0.1.85 a gift card payment with no readable event (for example one from before the connection) waits, whatever the aVoucher, until a `voucher_treatment` mapping with its payment id is saved. Before updating those, map `voucher_use` for single-purpose and promotional cards, and add the three `/treatment/` members to your own minimisation policy if you have one: otherwise the orders wait. See [Gift cards used to pay](docs/export.md#gift-cards-used-to-pay).
- Some orders that passed before now stop: a draft that has a discount, an NPR flag or another VAT code in Dolibarr is not validated (#22), and a cancellation does not go through when the order was changed in Dolibarr (#23).

### Added

- Orders already exported are compared with Dolibarr again. A change or a deletion opens a review in aFina; aDolibarr never recreates, repairs or cancels an order because of it (#23).
- The MCP tool `adolibarr.order.recheck` compares one exported order right away (#23).
- aDolibarr follows the invoices that Dolibarr links to an exported order: whether it is invoiced, paid or credited. It only reads Dolibarr and creates no invoice. What Dolibarr does not tell is shown as unknown, never as zero (#24). The Dolibarr field names are assumed from Dolibarr 20.0 and not yet confirmed against recorded answers (#25).
- A review opens when Dolibarr says an order is invoiced but links no invoice, or when an order whose documents aFina gave to another service also has an invoice in Dolibarr (#24).
- When Dolibarr unlinks an invoice from an order, the invoice is taken off the order in aFina. If it may carry money, a review asks you to check what aFina already counted (#27).
- With aFina 0.1.86 or newer, aFina settles the money of an unlinked invoice itself: credits are taken off the order, and aFina asks you about each payment. aDolibarr then opens no money review of its own, and hands those still open over to aFina at the next reading of the order. An invoice whose money you already checked is not handed over.
- With aFina 0.1.86 or newer, a review opens when aFina keeps an invoice of an order under another invoice id. A binding that other workers were changing is tried again in the next run.
- Gift cards used to pay are booked by their treatment: the part a single-purpose card paid is not taxed again, a promotional card is a discount, and a card of unknown treatment holds the export until a person decides. aDolibarr books nothing for expired cards.
- aFina's capability overview shows what aDolibarr can do with a Dolibarr connection (#26).
- The payments and credit notes on the invoices of an order can count for the order in aFina. This is off: switch on `invoices.report_money` only where customers pay into Dolibarr directly. It needs aFina 0.1.82 or newer and `php artisan migrate`. See [Money in the ledger](docs/export.md#money-in-the-ledger).
- The command `adolibarr:order-days` lists exported orders whose day in Dolibarr is not the day kept with them, and names the time zone of that day. It changes nothing.
- An `INVOICE_OTHER_ISSUER` review can be accepted with a reason, for example for a proforma. It counts for the invoices shown; another one opens the review again. Nothing is sent to Dolibarr and no issuer rule changes. See [Accepting an invoice](docs/export.md#accepting-an-invoice-of-another-issuers-order).
- After a switch between test and live, an invoice review of the other environment can be closed with a reason. Nothing is read, and no money is checked or changed. The review opens again after switching back if its cause still stands.
- aFina's capability overview also shows gift cards used to pay (aFina 0.1.85 or newer).

### Changed

- *I checked the money*, *Link an invoice*, *Accept these invoices* and *Close without checking* are for people. An agent is refused.
- The time zone of Dolibarr is chosen from a list in the connection form instead of typed.
- The connection form shows the API path, timeouts and retries that apply (`/api/index.php`, 20 s, 5 s, 2 retries, or those of your config file) instead of empty optional fields. Saving the form stores what it shows. A connection without values of its own keeps following the config file until then.
- With an aFina that has the setting *Time zone of the business*, a new order is dated in that time zone. While it is not set, the time zone of the website counts. The day is kept with the order, so a later change of either setting moves no order that was sent or prepared. aFina's setup check of that setting shows the time zone orders are dated in. See [The day of an order](docs/export.md#the-day-of-an-order).
- An aFina that can keep the time zone of a service with outside money is told the `time_zone` of the connection with each payment and credit note. Those recorded before keep the zone they have. A payment dated today is reported once the day has begun where Dolibarr works, no longer on the website.
- An order has the same day in Dolibarr as in the shop. Before, an order placed near midnight could get the day before or after. Orders exported earlier are not changed: `adolibarr:order-days` lists them.
- With `invoices.report_money` on and aFina 0.1.87 or newer, a credit note is reported with the day Dolibarr shows. Before, a website west of Dolibarr recorded the day before. No review opens for a credit note already counted: it keeps its day, and the right one is noted beside it.
- Before an order is validated, every line is compared with what was sent: product, quantity, price, VAT rate and code, discount, NPR flag and net amount. A difference names the line and the field (#22).
- With `invoices.report_money` on and aFina 0.1.87 or newer, its migrations run, the day of a payment is reported as a day, whatever form Dolibarr gives it in. Before, a website west of UTC recorded the day before. A payment dated on a day that has not begun on the website waits for it, without a review.
- Payments that aFina 0.1.87 recorded a day early on such a website are not changed silently. For each one already counted, aFina opens an `EXTERNAL_MONEY_CASH_REDATED` review that names both days, and Finance keeps the day it has. A payment that still waits in a review takes the right day, with an event in its history. See [Money in the ledger](docs/export.md#money-in-the-ledger).
- A cancelled shop order cancels its Dolibarr order only when that still has the exported customer and lines and was not changed. Otherwise a person decides, or the cancellation is tried again (#23).

### Fixed

- An open review about unlinked money changes when one more invoice waits, so an answer no longer counts for an invoice the person did not see.
- The invoice reviews show the ids of their invoices in aFina. Before, the details left them out.
- An answer given while the order was being read is no longer written over by that reading.

## 0.1.10 and earlier

See the [tags on GitHub](https://github.com/elcreator/aDolibarr/tags).
