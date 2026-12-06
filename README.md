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

## Retries

A refused write (400, 401, 403) is reported with its Dolibarr code and can be repeated after the
cause is fixed: the delivery fails and is redelivered. An order that changes, or a second payment,
while the create is unresolved waits for that attempt, then Dolibarr is asked by `ref_ext` and the
current order is exported or adopted and verified.

## Tests

```
AFINA_PATH_TEST=<aFina checkout> EVO_CORE_PATH_TEST=<EVO core> php vendor/bin/pest --no-coverage
```
