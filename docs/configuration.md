# Configuration

Back to the [README](../README.md). How orders are exported: [Order export](export.md).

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

## Mapping values

The aFina manager form, `afina.mapping.save` and `adolibarr.mapping.save` all check a value with
the same rules before saving it (aFina's `MappingValueValidator`). A product, voucher product or
warehouse needs the id of one that exists in Dolibarr, and a payment or shipping method needs an
id from Dolibarr's dictionary. Typing a product ref, a dictionary code or a warehouse ref instead
is refused, with the matching id as `suggested_value`. Tax values are checked for shape only. If
the check fails nothing is saved: `afina.mapping_unchecked` with reason `unavailable` (Dolibarr
down), `permission_denied` (key rejected, missing right or disabled module) or `failed`.
