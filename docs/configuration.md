# Configuration

Back to the [README](../README.md). How orders are exported: [Order export](export.md).
Every option of this package is listed in the [Reference](#reference) at the end. Options of the aFina
kernel are in [aFina's configuration reference](https://github.com/elcreator/aFina/blob/main/docs/configuration.md).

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
| `time_zone` | The time zone the Dolibarr server works in. See [Time zone of Dolibarr](#time-zone-of-dolibarr). |
| `timeout`, `connect_timeout`, `read_retries`, `verify_tls` | Client limits. The form starts with the defaults of `config/aDolibarr.php` (20 s, 5 s, 2 retries, on) and saves what it shows; a later change of the config file does not change a saved value. |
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

## Time zone of Dolibarr

Dolibarr keeps only the day of an order, an invoice or a credit note. It cuts that day in the time zone of its server, and
its API does not name that zone. Choose it as `time_zone` of the connection from the list in the form; elsewhere enter an IANA name such as `Europe/Bratislava` or
`America/Chicago`. An offset such as `+02:00` and a short name such as `CET` are refused. Ask whoever runs the Dolibarr
server: it is normally PHP's `date.timezone` there, and it may differ from the time zone of the website.

The setting belongs to the connection, since each Dolibarr may run elsewhere. The config file has no default for it, and
the time zone of the website is never used in its place.

While it is not set, aDolibarr reads the days as right for a server between UTC-11 and UTC+12. For a server further east,
such as one in New Zealand in summer, they may be wrong by a day. The connection is then `degraded`: "Test connection" names
the missing time zone, also beside other problems, aFina's readiness page (*Time zone of Dolibarr*) shows it, and
`adolibarr.status` gives it with its remedy. Nothing stops: orders, payments and invoices go on as over an active connection.

aFina checks a connection when it is saved, on "Test connection" (`afina:connection:test`), and when its config file changes;
there is no check on a schedule. A connection made before this setting becomes `degraded` at its next check. Saving the time
zone in the manager checks at once, and the connection is active again when nothing else is wrong.

It does not decide the date of an order: that is the day in the time zone of the business, else of the website. It only makes
Dolibarr show that same day.

What it changes: how [the day of an order](export.md#the-day-of-an-order) is sent, and [the day of a payment or credit note](export.md#money-in-the-ledger).

## Minimisation policy

The consumer installs its own allowlist policy for its id under
`cms.settings.aFina.minimisation.recipients`, unless one for that id is already configured. It keeps
only the order link of each allocation (`commerce_source`, `order_local_id`), `ledger_kind`,
`method_code`, `environment` and how a gift card payment is treated (`/treatment/role`, `/treatment/voucher_treatment`,
`/treatment/movement_ref`). Amounts, provider references and the execution context never reach
the consumer through the event; the order is read from the shop at export time, and the amounts of its payments from aFina.

To change the policy, set the same consumer id in your own config (`core/custom/config/cms/settings/aFina.php`).
Without the order link a delivery fails with `MINIMISATION_POLICY_MISSING`. Without the three `/treatment/` members an
order paid with a classified gift card waits with `VOUCHER_TREATMENT_UNKNOWN`: add them, then redeliver.

## Currency

Orders are exported only in the Dolibarr main currency. Reading it from Dolibarr
(`setup/conf/MAIN_MONNAIE`) needs an API user with admin rights. To keep the API key unprivileged,
set the currency in config instead:

```php
// core/custom/config/cms/settings/aDolibarr.php
return ['currency' => ['main' => 'EUR']];
```

## Mapping values

The aFina manager form, `afina.mapping.save` and `adolibarr.mapping.save` all check a value with
the same rules before saving it (aFina's `MappingValueValidator`). A product, voucher product (`voucher_product`, `voucher_use`) or
warehouse needs the id of one that exists in Dolibarr, and a payment or shipping method needs an
id from Dolibarr's dictionary. Typing a product ref, a dictionary code or a warehouse ref instead
is refused, with the matching id as `suggested_value`. Tax values are checked for shape only. A `voucher_treatment` is one of
`single_purpose`, `multi_purpose`, `promotional`, `customer_credit`, `returned`
([Gift cards used to pay](export.md#gift-cards-used-to-pay)). If
the check fails nothing is saved: `afina.mapping_unchecked` with reason `unavailable` (Dolibarr
down), `permission_denied` (key rejected, missing right or disabled module) or `failed`.

## Reference

All options of this package in one place. The column "Set in" says where an option lives:

- **Config file**: `core/custom/config/cms/settings/aDolibarr.php`. It is merged over the package defaults
  in `config/aDolibarr.php` by top-level key only: a section you return (for example `sales_order`)
  replaces the whole default section. Copy the whole section and change the keys you need. Keys are
  written as dot keys below.
- **Environment**: an environment variable that the default config reads.
- **Connection**: a setting stored with one connection. [Connection](#connection) lists the four ways to
  set it. "Manager" means the connection form in Modules > aFina > Connections.

The manager has no tab of its own for aDolibarr. The package registers no snippets, plugins, permissions or
system settings. The `adolibarr.*` MCP tools use aFina's permissions.

### Precedence

- A connection setting wins over the same key in the config file. This holds for `site`, the `client`
  keys (`api_path`, `timeout`, `connect_timeout`, `read_retries`, `verify_tls`) and the sections
  `sales_order`, `tax`, `currency` and `stock`. Sections are merged key by key with
  `array_replace_recursive()`.
- A list in a connection section replaces the config file's items by position and cannot remove items.
  For example, `paid_statuses: []` on a connection keeps the config file's `[3]`, and `[5]` over `[3, 4]`
  gives `[5, 4]`. To give one connection a shorter or empty list, put that list in the config file and
  set the longer lists on the connections that need them.
- `api_key_env` wins over a stored `api_key`.
- An environment variable only fills the default of its config key. A value written in the config file
  replaces it.
- With `identity.hmac_key` empty, the key is derived from the connection id.

### Restart

The config file and the list of connections are read when the application boots. After changing either,
restart queue workers and other long-running PHP processes, and clear the config cache if you use one. A
changed environment variable also needs a restart of the process that reads it.

### Switches and environment

| Option | Set in | Type, default | Meaning |
| --- | --- | --- | --- |
| `enabled` | Config file; environment `ADOLIBARR_ENABLED` | bool, `true` | `false` switches the package off: it registers no connector, order consumers or MCP tools. Migrations, config and translations stay. See [Turning the package off](../README.md#turning-the-package-off). |
| `identity.hmac_key` | Config file; environment `ADOLIBARR_HMAC_KEY` | string, empty | Key of the guest customer `ref_ext` HMAC. See [Order export](export.md). |
| `mcp.enabled` | Config file; environment `ADOLIBARR_MCP_ENABLE` | bool, `true` | Offers the `adolibarr.*` tools when eMCP is installed. See [MCP tools](mcp.md). |
| `mcp.server` | Config file | string, empty | eMCP server handle. Empty uses aFina's `cms.settings.aFina.mcp.server`. |

### Connection fields

| Field | Set in | Type, default | Meaning |
| --- | --- | --- | --- |
| Account | Connection (manager, console, site config as `account_key`) | string, required | Your short name for this Dolibarr, such as `main`: letters, digits, dots, dashes or underscores, at most 64. Fixed once created. |
| `label` | Connection (manager, console, site config) | string | Display name. |
| `base_url` | Connection (manager, console, site config) | string, required | Dolibarr URL. https only unless `allow_http`. |
| `api_key` | Connection (manager, console credentials) | secret string, required | API key, stored encrypted. Not needed with `api_key_env`. |
| `api_key_env` | Connection (site config, console, agent tool; not in the manager form) | string | Name of an environment variable that holds the API key. |
| `allow_http` | Connection (manager, console, site config) | bool, `false` | Permits plain http. Demos only. |
| `api_path` | Connection; default `client.api_path` | string, `/api/index.php` | Dolibarr REST path. |
| `time_zone` | Connection (manager, console, site config, agent tool) | string, empty | IANA name of the time zone Dolibarr works in, such as `America/Chicago`. It has no default in the config file. See [Time zone of Dolibarr](#time-zone-of-dolibarr). |
| `verify_tls` | Connection; default `client.verify_tls` | bool, `true` | Verify the TLS certificate. |
| `timeout` | Connection; default `client.timeout` | int seconds, `20` | Request timeout. |
| `connect_timeout` | Connection; default `client.connect_timeout` | int seconds, `5` | Connect timeout. |
| `read_retries` | Connection; default `client.read_retries` | int, `2` | Retries of read requests. |
| `site` | Connection (not in the manager form); default `site` | string, `default` | Shop identifier in `ref_ext` (`evo:<site>:order:<id>`). |

### Config file keys

| Key | Type, default | Meaning |
| --- | --- | --- |
| `site` | string, `default` | Default of the connection's `site`. |
| `client.api_path` | string, `/api/index.php` | Default of the connection's `api_path`. |
| `client.timeout` | int, `20` | Default of the connection's `timeout`, seconds. |
| `client.connect_timeout` | int, `5` | Default of the connection's `connect_timeout`, seconds. |
| `client.read_retries` | int, `2` | Default of the connection's `read_retries`. |
| `client.verify_tls` | bool, `true` | Default of the connection's `verify_tls`. |
| `health.budget` | int, `5` | Whole "Test connection" budget, seconds. |
| `health.liveness_timeout` | int, `5` | Timeout of the `GET /status` check that runs before a timeout pauses the export, seconds. See [Retries and outages](troubleshooting.md). |
| `health.liveness_ttl` | int, `0` | How long a worker reuses that answer, seconds. `0` checks every time. |
| `currency.mode` | string, `main_only` | The order currency must be Dolibarr's main currency. See [Currency](#currency). |
| `currency.main` | string, empty | Main currency code. Empty reads it from Dolibarr. |
| `stock.default_warehouse` | string, `default` | Key of the warehouse mapping used to validate orders. |
| `tax.prices_include_tax` | bool, `true` | Shop prices include tax. |
| `tax.mode` | string, `mapping` | `mapping` uses each line's rate and code, else the `tax_rate` mapping. `none` uses 0 %. |

### Recheck keys

The schedule and bounds of `adolibarr:recheck` ([Completed exports](export.md#completed-exports)). The
bounds apply to each connection.

| Key | Type, default | Meaning |
| --- | --- | --- |
| `recheck.interval_minutes` | int, `15` | How often the scheduler runs it, 1 to 60 minutes. `0` leaves it out. |
| `recheck.max_pages` | int, `20` | Pages of 50 changed orders listed in one run. |
| `recheck.max_reads` | int, `50` | Orders read by their id in one run, up to three requests each. |
| `recheck.max_seconds` | int, `45` | No further request starts after so many seconds. |
| `recheck.stale_days` | int, `7` | An order is read after so many days although Dolibarr listed no change of it. `0`: never. |
| `recheck.overlap_hours` | int, `14` | How far each list goes back before the last one. It covers the time zone of Dolibarr's database, which the API does not tell; do not go below 13. |

### Invoice keys

How `adolibarr:recheck` follows the invoices of exported orders ([Invoices and payments](export.md#invoices-and-payments)).
The bounds apply to each connection; `recheck.max_seconds` bounds this step too, counted from the start of the
connection's run.

| Key | Type, default | Meaning |
| --- | --- | --- |
| `invoices.trace` | bool, `true` | Follow the invoices Dolibarr links to exported orders. Only GET requests. |
| `invoices.max_orders` | int, `20` | Orders traced in one run. |
| `invoices.max_reads` | int, `80` (at least `4`) | Requests in one run: the order, then for each invoice the invoice, its payments and each page of 50 of its credit notes. The bound holds inside an order: one with more invoices is read over several runs, each going on at the invoice the last one left, and inside that invoice after the payments and credit notes already read. The requests of a ledger reader count too (each retry and redirect hop apart), and it is not resumable: keep the bound at least 2 above its most requests for one invoice. |
| `invoices.interval_hours` | int, `24` | An order is read again after so many hours. |
| `invoices.stale_days` | int, `7` | An order whose invoices are all paid or abandoned is read again after so many days. |
| `invoices.report_money` | bool, `false` | Report the payments and credit notes of the invoices to aFina's money ledger (aFina 0.1.82 or later). Switch it on only where customers pay into Dolibarr directly: elsewhere nearly every payment booked in Dolibarr is the shop's own money again and opens an `EXTERNAL_MONEY_EXCESS` review. See [Money in the ledger](export.md#money-in-the-ledger). |
| `invoices.create` | bool, `false` | Let aDolibarr create invoices in Dolibarr. aDolibarr has no such code yet, so nothing is created either way. |

### Order export keys

The `sales_order.*` keys can also be set per connection. What each one does is in [Order export](export.md).

| Key | Type, default | Meaning |
| --- | --- | --- |
| `sales_order.export_on` | string, `payment_captured` | Export trigger: `payment_captured`, `order_created` or `manual`. Only `payment_captured` is handled so far. |
| `sales_order.export_on_by_payment_method` | map, `[]` | Payment method code => trigger. |
| `sales_order.export_on_kinds` | list, `deposit`, `final`, `manual` | Ledger kinds of `PaymentCaptured` that export the order. |
| `sales_order.skip_statuses` | list, `0`, `9`, `13` | Order statuses never exported. |
| `sales_order.paid_statuses` | list, `3` | Payment statuses of a fully paid order. Empty exports on every qualifying capture. |
| `sales_order.cancel_on_refund` | bool, `true` | Cancel the Dolibarr order when the shop order is cancelled and fully refunded. |
| `sales_order.cancel_statuses` | list, `9` | Order statuses that count as cancelled. |
| `sales_order.refunded_statuses` | list, `6` | Payment statuses that count as refunded. |
| `sales_order.unmapped_line` | string, `fail` | `fail` blocks the export on an unlinked SKU. `free_text` makes a line without product. |
| `sales_order.voucher_skus` | list, `[]` | SKUs of gift cards. A trailing `*` matches a prefix. |
| `sales_order.single_purpose_label` | string, `Single-purpose gift card, taxed when sold (EVO)` | Label of the two lines a single-purpose gift card adds. |
| `sales_order.promotional_label` | string, `Promotional gift card (EVO)` | Label of the discount line of a promotional gift card. |
| `sales_order.shipping_product_ref` | string, `SHIPPING` | Dolibarr product ref of the shipping line. |
| `sales_order.adjustment_product_ref` | string, `ADJUSTMENT` | Dolibarr product ref of the adjustment line. |
| `sales_order.adjustment_label` | string, `Price adjustment (EVO)` | Label of the adjustment line. |
| `sales_order.total_tolerance` | string, `0.01` | Allowed difference between order total and lines. |
| `sales_order.total_mismatch` | string, `adjustment_line` | `adjustment_line` or `fail`. |
| `sales_order.auto_validate` | bool, `true` | Validate the order in Dolibarr after creating it. |
| `sales_order.note_public_template` | string | Public note. Placeholders: `{delivery.<key>}`, `{user.<key>}`, `{reference}`, `{id}`, `{payment_method}`. |
| `sales_order.note_private_template` | string | Private note, same placeholders. |

### aFina options

The consumer's minimisation policy lives in aFina's config, `cms.settings.aFina.minimisation.recipients`
(see [Minimisation policy](#minimisation-policy)). Everything else about connections, mappings, delivery
and retries is set in aFina: see its
[configuration reference](https://github.com/elcreator/aFina/blob/main/docs/configuration.md).
