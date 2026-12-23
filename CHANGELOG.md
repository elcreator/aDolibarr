# Changelog

All notable changes to this package are recorded here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

Changes since 0.1.10. The number in brackets is the pull request.

### Upgrade notes

- Update aFina first. aDolibarr now needs aFina 0.1.81 or newer (#23). aFina 0.1.84 or newer is needed to detach an invoice that Dolibarr unlinked, and to find every old export (#27).
- Run `php artisan migrate`: aDolibarr now has database tables of its own (#24).
- The site needs its `schedule:run` cron line. The new command `adolibarr:recheck` runs every 15 minutes and reads exported orders and their invoices again (#23, #24).
- The first runs read the orders exported earlier, a part in each run, and open a review for every order that was changed in Dolibarr. To start later, set `recheck.interval_minutes` to `0` (#23).
- New settings under `recheck` (#23) and `invoices` (#24) work with their defaults. See [Configuration](docs/configuration.md).
- Some orders that passed before now stop: a draft that has a discount, an NPR flag or another VAT code in Dolibarr is not validated (#22), and a cancellation does not go through when the order was changed in Dolibarr (#23).

### Added

- Orders already exported are compared with Dolibarr again. A change or a deletion opens a review in aFina; aDolibarr never recreates, repairs or cancels an order because of it (#23).
- The MCP tool `adolibarr.order.recheck` compares one exported order right away (#23).
- aDolibarr follows the invoices that Dolibarr links to an exported order: whether it is invoiced, paid or credited. It only reads Dolibarr and creates no invoice. What Dolibarr does not tell is shown as unknown, never as zero (#24). The Dolibarr field names are assumed from Dolibarr 20.0 and not yet confirmed against recorded answers (#25).
- A review opens when Dolibarr says an order is invoiced but links no invoice, or when an order whose documents aFina gave to another service also has an invoice in Dolibarr (#24).
- When Dolibarr unlinks an invoice from an order, the invoice is taken off the order in aFina. If it may carry money, a review asks you to check what aFina already counted (#27).
- aFina's capability overview shows what aDolibarr can do with a Dolibarr connection (#26).
- The payments and credit notes on the invoices of an order can count for the order in aFina. This is off: switch on `invoices.report_money` only where customers pay into Dolibarr directly. It needs aFina 0.1.82 or newer and `php artisan migrate`. See [Money in the ledger](docs/export.md#money-in-the-ledger).

### Changed

- Before an order is validated, every line is compared with what was sent: product, quantity, price, VAT rate and code, discount, NPR flag and net amount. A difference names the line and the field (#22).
- A cancelled shop order cancels its Dolibarr order only when that still has the exported customer and lines and was not changed. Otherwise a person decides, or the cancellation is tried again (#23).

## 0.1.10 and earlier

See the [tags on GitHub](https://github.com/elcreator/aDolibarr/tags).
