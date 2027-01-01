# aDolibarr

aDolibarr helps Evolution CMS shop owners keep their books in Dolibarr without retyping orders by exporting every fully paid shop order as one validated Dolibarr sales order through the [aFina](https://github.com/elcreator/aFina) integration kernel.

[![Dolibarr sales order](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/37-dolibarr-sales-order.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/37-dolibarr-sales-order.mp4)

The export is idempotent (found again by `ref_ext`), keeps the shop's VAT and totals, and pauses on Dolibarr outages instead of failing. Details are in [docs/](docs/export.md).

## Features

- One validated Dolibarr sales order per fully paid shop order, found again by `ref_ext`, so a
  repeated export never creates a second order.
- Lines in the shop's order with the shop's VAT rates or your mapped rates and VAT codes; tax and
  total mismatches stop the export instead of being covered up.
- Gift cards (multi-purpose vouchers) sold are exported as a liability at 0 % VAT. A card used to pay is booked by its
  treatment: a payment, a payment not taxed again, or a discount
  ([Gift cards used to pay](docs/export.md#gift-cards-used-to-pay)).
- Cancelled and fully refunded shop orders cancel the exported Dolibarr order, while it is
  validated, not invoiced, without shipments and as it was exported.
- Orders that are changed, reopened, cancelled or deleted in Dolibarr after their export are found on a
  schedule and put before a person in aFina; nothing is overwritten.
- Dolibarr outages pause the export without using up attempts; it resumes on its own once
  Dolibarr answers again.
- Mappings checked against Dolibarr before saving, with the matching id suggested when a ref or
  code is typed instead.
- Optional MCP tools for AI agents through eMCP, with aFina's permissions and no secrets or
  customer data in answers.
- **Works with:** [aZoho](https://github.com/elcreator/aZoho), the accounting companion on the same aFina kernel.

## Requirements

- PHP 8.3+ with `ext-json`
- Evolution CMS 3.5.9+
- aFina (`elcreator/afina`)
- An order source that aFina binds as `OrderProviderInterface` (sCommerce through aFina's adapter)
- Dolibarr with the REST API enabled and an API key of a dedicated API user
- Optional: eMCP (`evolution-cms/emcp`) for the [MCP tools](docs/mcp.md)

It needs aFina 0.1.81 or newer, which composer requires. If an older aFina is still in place, aDolibarr registers
no consumer and logs one error that says what is missing.
"Test connection" fails with `AFINA_TOO_OLD`, and `adolibarr.status` shows the same under `kernel`.

## Install

aDolibarr is a Composer package that you install into an Evolution CMS core next to aFina. Its
service provider registers itself through Laravel package discovery.

```sh
cd core
php artisan package:installrequire elcreator/adolibarr "*"
php artisan migrate
```

The CMS's own command adds the package to `core/custom/composer.json` and puts the previous state back when the
installation fails.

Public defaults live in `config/aDolibarr.php`; override them in
`core/custom/config/cms/settings/aDolibarr.php`. Never put an API key into a config file.

## Quick start

1. In Dolibarr, create a dedicated API user and its API key.
2. In the EVO manager, open Modules > aFina > Connections > *Add connection*, pick `dolibarr`,
   enter a short account name (such as `main`), the `base_url` and the `api_key` and run *Create and check*. The other ways (site config,
   console, agent tool) and every setting are in [Configuration](docs/configuration.md#connection).
3. If the API user has no admin rights, set the main currency in config
   ([Currency](docs/configuration.md#currency)).
4. Map your products and payment methods to Dolibarr ids in aFina's mappings
   ([Mapping values](docs/configuration.md#mapping-values)). aFina's *Missing mappings* list and
   the `adolibarr.unmapped` tool show what the export waits for.
5. Pay an order in the shop. Once it is fully paid, it appears in Dolibarr as a validated sales
   order with the shop's order number as "Ref. customer". If it does not, aFina's deliveries list
   shows the error code and the remedy ([Retries and outages](docs/troubleshooting.md)).

## Upgrade

This version needs aFina 0.1.81 or newer, for its reconciliation of exported records. Update aFina first and run
its migrations, then update aDolibarr:

```sh
cd core
composer update elcreator/afina elcreator/adolibarr
php artisan migrate
```

`php artisan migrate` also creates the tables of aDolibarr itself. It adds the command `adolibarr:recheck` to the scheduler, so the site's
`schedule:run` cron line has to be in place. The first runs read the orders exported so far, 50 in each run, and
open a review in aFina for every one that was changed in Dolibarr since
([Completed exports](docs/export.md#completed-exports)). Cancelling an exported order now also stops when the
order was changed in Dolibarr. Set `recheck.interval_minutes` to `0` first if you want to start the checks later.

## Documentation

- [Configuration](docs/configuration.md): the connection and its settings, the minimisation
  policy, the currency and mapping values, and a [reference of every option](docs/configuration.md#reference).
- [Order export](docs/export.md): order lines, taxes, gift cards, paid orders only, cancelled and
  refunded orders, and how completed exports are checked.
- [Legal basis](docs/legal-basis.md): the laws the gift card bookings follow.
- [Retries and outages](docs/troubleshooting.md): refused writes, Dolibarr outages and timeouts.
- [MCP tools](docs/mcp.md): the `adolibarr.*` tools for AI agents.
- [Videos](docs/videos.md): the export on a real shop.
- [Changelog](CHANGELOG.md): what changed in each release.

## Videos

More clips of aDolibarr on the [evo-shop-demo](https://github.com/elcreator/evo-shop-demo) stand: [docs/videos.md](docs/videos.md).

## Turning the package off

Set `enabled` to `false` (environment `ADOLIBARR_ENABLED=false`) to switch the package off. It then
registers no connector, no order consumers, no command and no MCP tools. Migrations, the published config and
translations stay. The package stores no personal data of its own, so there are no erasure or export
listeners to keep.

Orders published while the package is off are not queued for it and do not arrive after it is switched
back on. To stop only temporarily, pause the package's consumer in aFina's Manager (Deliveries): the queue keeps growing meanwhile. For a staging
copy of a live site, set `ADOLIBARR_ENABLED=false`.

## Contributing

Bug reports and pull requests are welcome on GitHub. Run the tests with:

```
AFINA_PATH_TEST=<aFina checkout> EVO_CORE_PATH_TEST=<EVO core> php vendor/bin/pest --no-coverage
```

## Security

Please do not open a public issue for a security problem. Report it privately through GitHub's
private vulnerability reporting on this repository (Security tab, "Report a vulnerability").

## License

[GPL-3.0-or-later](LICENSE)
