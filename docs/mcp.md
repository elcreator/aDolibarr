# MCP tools

Back to the [README](../README.md).

With eMCP (`evolution-cms/emcp`) installed, aDolibarr offers `adolibarr.*` tools to AI agents on
aFina's eMCP server (`cms.settings.aFina.mcp.server`, `content` by default; `mcp.server` in the
aDolibarr config overrides it, `mcp.enabled = false` turns them off). Without eMCP no MCP class is
loaded. The tools act as the manager who owns the eMCP token and use the aFina permissions:

| Tool | Kind | What it does |
| --- | --- | --- |
| `adolibarr.status` | read, `afina_view` | The connection with its [`time_zone`](configuration.md#time-zone-of-dolibarr) (null: not set), a live Dolibarr check (version, features, API access per domain with its error code, and `time_zone_missing` with the remedy while no time zone is set), the export consumer's pause (paused while Dolibarr is down, reason, next probe) and deliveries by every aFina status (parked included), and the export settings |
| `adolibarr.unmapped` | read, `afina_view` | Mappings the export waits for (products, gift cards and their use, decisions about gift card payments, payment and shipping methods, taxes, warehouse) with counts, sample order ids and the lookup type |
| `adolibarr.lookup` | read, `afina_view` | Up to 10 Dolibarr products, thirdparties, bank accounts, payment types, shipping methods or warehouses: id, ref and label |
| `adolibarr.order` | read, `afina_view` | Where a shop order stands: exported, cancelled, conflict, failed, paused (Dolibarr down, with the next probe), retrying, pending, `awaiting_full_payment`, `awaiting_payment_record` (parked until the shop records the payment), parked or not seen, with the Dolibarr id, ref, live status and totals, `line_check` (its lines now against what was sent, also for a completed export: `matches`, `conflicts` by line and field, `unverified` fields, and `unconfirmed` ones that keep `matches` false; null when they were not compared), `reconciliation` (the last comparison of the completed export in aFina: classification, open review, fields that differ without their values, why it could not be read, when it was and will be read; null when it was never recorded), `invoices` (the Dolibarr invoices of a completed export as last read, each with its invoice, payment, credit and posting status, the order's balance, an open invoice review and `creation_refused`; null before the export is followed, see [Invoices and payments](export.md#invoices-and-payments)), and the error code and remedy of its export and cancel deliveries (`kind`), with aFina's park (code, reason, subjects, since, until) and the next check of a parked one |
| `adolibarr.mapping.save` | write, `afina_manage` | Saves a mapping through aFina (revision check, audit); dead deliveries that failed on that key are redelivered |
| `adolibarr.export.retry` | write, `afina_manage` | Redelivers the order's latest dead delivery; anything else is answered as it is |
| `adolibarr.order.recheck` | write, `afina_manage` | Reads the Dolibarr order of one completed export now and has aFina compare it ([Completed exports](export.md#completed-exports)). A difference opens a review, a repaired one closes it; nothing is written to Dolibarr |

Writes need eMCP write tools enabled, the `mcp:write` scope and a `reason`, kept in the audit
trail. `adolibarr.order.recheck` needs no reason, as it only reads Dolibarr and updates aFina's comparison. A connection argument is needed only with several Dolibarr connections. Answers never
contain the API key, connection settings, Dolibarr response bodies, delivery error texts or
customer data: a thirdparty created from a shop customer, or a private person, is listed without
its name. Failures are told by their code and the translated remedy. The one text passed on is the
reason of a parked delivery, which aDolibarr writes without customer data and aFina masks. The agent skill is in
`skills/adolibarr/SKILL.md`.
