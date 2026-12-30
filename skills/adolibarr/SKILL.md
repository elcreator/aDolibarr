---
name: adolibarr
description: Finds out why a paid Evolution CMS shop order is missing in Dolibarr and fixes the mapping that blocks it, through aDolibarr eMCP tools. Use when the owner says an order is not in Dolibarr, Dolibarr shows an error, or asks which products, payment methods or taxes still need a Dolibarr counterpart. Do NOT use for editing orders, products or Dolibarr data.
version: "1.0.0"
license: MIT
compatibility: Evolution CMS 3.5.2+ with evolution-cms/emcp, elcreator/afina and elcreator/adolibarr installed; an MCP client connected to the site's eMCP server
metadata:
  tags:
    - evolution-cms
    - mcp
    - dolibarr
    - erp
  package: elcreator/adolibarr
---

# aDolibarr via eMCP

## Purpose

aDolibarr exports paid shop orders to Dolibarr sales orders. An order is exported
when its payment is captured and the order is fully paid. The export stops when
Dolibarr is unreachable, a value has no Dolibarr counterpart (a product SKU, a
payment method, a shipping method, a tax code), or the Dolibarr order was changed
by hand. The tools show where an order stands and what blocks it, find the Dolibarr
value, save the mapping and send the export again. They act as the manager who owns
the eMCP token.

## When to Use

Use when the owner says an order is paid but not in Dolibarr, asks what Dolibarr
still needs to be mapped, or wants to check the Dolibarr connection.

Do NOT use for creating products, thirdparties or payment types in Dolibarr (the
owner does that in Dolibarr), for editing shop orders, or for entering the API key
(the owner does that on the aFina connection page; it never goes through MCP).

## Prerequisites

- `tools/list` contains `adolibarr.*` tools. Otherwise eMCP or aDolibarr is missing,
  or the manager lacks `afina_view`.
- Reading needs `afina_view`. Changes need `afina_manage`, eMCP write tools enabled
  and the `mcp:write` scope.
- The aFina skill and its `afina.*` tools cover deliveries and workers in general.
- When only `evo.tools.*` are listed, the connection is compact (`/mcp/compact`): the tools
  named here are operations. `evo.tools.search` with `{"package": "adolibarr", "detail": "names"}` lists
  them, with `{"names": ["<operation>"]}` it gives the schema; call each through the `gateway` it
  names, with the arguments shown here.

## Instructions

1. **The order first: `adolibarr.order`** `{"order": "1001"}`. Read `state`:
   - `exported`: it is in Dolibarr; `dolibarr.ref` and `status_label` say where.
   - `awaiting_full_payment`: only part is paid (for example a gift card); the
     payment that completes it exports it. Nothing to fix.
   - `pending`: queued; check again in a minute. If it stays, `afina.health` shows
     whether the delivery worker runs.
   - `paused`: Dolibarr is down (`pause.reason`, `deliveries[0].error_code` such as
     `CONNECTION_UNREACHABLE` or `TIMEOUT`). No attempts are used up; aFina probes
     Dolibarr at `pause.next_probe_at` and exports by itself once it answers. Tell the
     owner to bring Dolibarr back; nothing to map or retry. A `TIMEOUT` or
     `OPERATION_UNKNOWN` while Dolibarr still answers its status check is no pause:
     it is `retrying` or `failed` for that one order.
   - `awaiting_payment_record`: the shop has not recorded the payment yet, so the
     order does not look paid. Normal right after a payment: the delivery waits
     without using up attempts and exports the order once the shop order is updated.
     `deliveries[0].park` says since when, `next_at` the next check. If the remedy
     says the shop ledger delivery is dead, the owner fixes its cause and redelivers
     that delivery (aFina tools); the order update then wakes this one.
   - `parked`: another wait for a known condition, such as a cancellation waiting
     for the export (`AWAITING_ORDER_EXPORT`). Quote `deliveries[0].park.reason` and
     the remedy; nothing to retry unless the remedy says so.
   - `retrying` or `failed`: read `deliveries[0]`: `error_code`, `mapping` and the
     translated `remedy`. Quote the remedy to the owner.
   - `conflict`: the Dolibarr order differs from the shop order (`export.conflict`:
     `lines`, `thirdparty`, `ref_ext`). For `lines`, `line_check.conflicts` names each
     line and field with the sent and the current value. The owner adjusts it in
     Dolibarr, then step 5.
   - `exported` with `line_check.conflicts`: the order was changed in Dolibarr after
     the export. Tell the owner which lines and fields; a retry changes nothing.
   - `exported` with `reconciliation.review`: aFina asks a person about the order
     (`fields` that differ, `missing` when it was deleted, `failure` when it cannot be
     read, which says nothing about the order). The owner repairs it in Dolibarr, then
     `adolibarr.order.recheck` closes the review, or accepts the difference in aFina's
     Reviews tab.
   - `not_seen`: no payment of the order reached aDolibarr: it is unpaid, or
     `afina.delivery.list` `{"order": "1001"}` shows why.
2. **A missing mapping** (`UNMAPPED_*`, `mapping` set): `adolibarr.unmapped` lists
   every key the export waits for, with sample orders and the `lookup` type.
   - `VOUCHER_TREATMENT_UNKNOWN`: how a gift card payment is treated is not known.
     Ask the owner or accountant, then save `voucher_treatment` with the aFina
     payment id from the error as the key (step 4; no lookup). If the `remedy` points
     to the owner's minimisation policy hiding the treatment, they allow `/treatment`
     in it instead, then step 5.
   - `VOUCHER_USE_UNPLACED` with a `mapping`: a gift card payment does not fit the
     order lines. `mapping` shows only the first key the error names;
     `adolibarr.unmapped` lists them all. Depending on the cause, save the `rate`
     the card was sold at in `voucher_use` `single_purpose` (`json=true`; it exists
     already, so with `expected_revision`), or the decision about the payment in
     `voucher_treatment`, for example `returned` when the money went back onto the
     card. If neither is true, the owner enters the order in Dolibarr by hand.
   - `VOUCHER_USE_UNPLACED` without a `mapping`: the gift card payment is in another
     currency than the order. No mapping or retry helps: the owner enters the order
     in Dolibarr by hand and ignores the delivery in aFina.
3. **Find the Dolibarr value: `adolibarr.lookup`** with that type and part of the
   SKU, code or name. At most 10 results, each `id`, `ref`, `label`. Show them to the
   owner and let them choose; never guess between similar products.
4. **Save it: `adolibarr.mapping.save`** with `domain`, `key`, `value` (the Dolibarr
   `id`) and `reason`. Dead deliveries that failed on this key are sent again by
   themselves (`requeued`). Replacing a mapping needs `expected_revision` from
   `afina.mapping.list`.
5. **Other causes, once fixed: `adolibarr.export.retry`** `{"order": "1001",
   "reason": "..."}` sends the order's dead delivery again. It never creates a second
   Dolibarr order. A delivery that is still retrying runs on its own schedule.
6. **Check: `adolibarr.order`** again after a minute.
7. **Every change needs `reason`** (a recheck needs none): the owner's words, kept in the audit trail.
8. **Do not ask for secrets.** Never ask for the API key; never put one in a mapping
   or reason. Answers never contain customer names, e-mails or addresses.

## Mapping values

| Domain | Key | Value |
|---|---|---|
| `product_sku` | shop SKU | Dolibarr product id (`lookup` `product`) |
| `voucher_product` | gift card SKU or `*` | Dolibarr service id, or `{"id": 12, "vat_src_code": "MPV"}` with `json=true` |
| `voucher_use` | `single_purpose` or `promotional` | Dolibarr service id of the lines a used card adds, or `{"id": 31, "vat_src_code": "SPV", "rate": 20}` with `json=true` |
| `voucher_treatment` | aFina payment id from the error | `single_purpose`, `multi_purpose`, `promotional`, `customer_credit` or `returned`; only as the owner or accountant decided, never your guess |
| `payment_method` | method code (`card`, `giftcard`, ...), or the aFina payment id when the error names one | Dolibarr payment type id (`lookup` `payment_type`) |
| `shipping_method` | shop delivery method | Dolibarr shipping method id (`lookup` `shipping_method`) |
| `warehouse` | `default` | Dolibarr warehouse id (`lookup` `warehouse`) |
| `tax_rate` | country ISO2 or `*` | percent, such as `20` |
| `tax_code` | shop tax code | percent, or `{"rate": 10, "vat_src_code": "RED"}` with `json=true` |

The shipping and adjustment lines use products by ref (`SHIPPING`, `ADJUSTMENT` by
default): map them in `product_sku` with that ref as key.

## Typical case: "The order is paid but not in Dolibarr"

1. `adolibarr.order` `{"order": "1001"}`: `failed`, `UNMAPPED_PRODUCT`,
   `mapping` `{"domain": "product_sku", "key": "MUG-RED"}`.
2. `adolibarr.lookup` `{"type": "product", "query": "MUG"}`: the owner picks
   `{"id": 17, "ref": "MUG-RED", "label": "Red mug"}`.
3. `adolibarr.mapping.save` `{"domain": "product_sku", "key": "MUG-RED",
   "value": "17", "reason": "Red mug is product 17 in Dolibarr"}`: `requeued: 1`.
4. A minute later `adolibarr.order` `{"order": "1001"}`: `exported`.

## Tools

| Tool | Kind | Key arguments |
|---|---|---|
| `adolibarr.status` | read | `connection` |
| `adolibarr.unmapped` | read | `connection` |
| `adolibarr.lookup` | read | `type`*, `query`, `limit` (max 10), `connection` |
| `adolibarr.order` | read | `order`*, `remote`, `connection` |
| `adolibarr.mapping.save` | write | `domain`*, `key`*, `value`*, `json`, `expected_revision`, `reason`*, `connection` |
| `adolibarr.export.retry` | write | `order`*, `reason`*, `connection` |
| `adolibarr.order.recheck` | write (aFina only) | `order`*, `connection` |

`*` required. `connection` is needed only when the site has several Dolibarr
connections; the answer then lists them.

## Troubleshooting

| Symptom | Cause | Fix |
|---|---|---|
| No `adolibarr.*` tools | eMCP or aDolibarr missing, or no `afina_view` | Install, grant the permission |
| `forbidden` | No `afina_manage`, or no manager identity | Ask the owner to grant it |
| `adolibarr.status` `access.<domain>` `PERMISSION_DENIED` | The Dolibarr API user lacks that right | The owner grants it in Dolibarr |
| `adolibarr.status` `consumer.pause.paused` true | Dolibarr was down at the last attempt | Bring Dolibarr back; the next probe resumes the export (or Resume in the aFina Consumers tab) |
| One order `failed` with `TIMEOUT` or `OPERATION_UNKNOWN`, others export | Dolibarr is up but did not finish this order in time | The owner checks the order and the Dolibarr server load, then step 5; an order Dolibarr did store is adopted, not created twice |
| `adolibarr.dolibarr_error` | Dolibarr refused the lookup (`dolibarr_code`) | Follow `remedy` |
| `afina.conflict` on `mapping.save` | The mapping exists | Re-read `afina.mapping.list`, pass `expected_revision` |
| `afina.mapping_invalid` on `mapping.save` | No such Dolibarr id, or a ref or code typed instead (`suggested_value`) | Confirm the suggested id with the owner, save it |
| `afina.mapping_unchecked` on `mapping.save` | The check failed; nothing saved. `reason` `unavailable`: Dolibarr down; `permission_denied`: key or API user rights | Retry once Dolibarr is back, or the owner fixes the API user's rights |
| `adolibarr.status` `export.cancel_on_refund.enabled` false | `off_reason` says why (setting off, or the minimisation policy lacks status fields) | The owner changes the setting or adds `/status`, `/payment_status`, `/local_id`, `/source` to the policy |
| Delivery `DOLIBARR_ORDER_CANCELLED` | The Dolibarr order was cancelled in Dolibarr before the export validated it | The owner reopens it in Dolibarr, then step 5; or the delivery is ignored if it should stay cancelled |
| Delivery `ORDER_CANCEL_BLOCKED` / `ORDER_CANCEL_STOCK` | The shop order was cancelled and refunded, but the Dolibarr order is invoiced, shipped, has another customer or other lines, or moved stock | The owner cancels or credits it in Dolibarr, then the delivery is closed |
| Delivery `ORDER_CHANGED_IN_DOLIBARR` | The shop order was cancelled and refunded, but the Dolibarr order is not as it was exported | The owner decides in aFina's Reviews tab and cancels the order in Dolibarr, then step 5 |
| Delivery `ORDER_RECHECK_PENDING` | The Dolibarr order changed or was being read while it was to be cancelled | Nothing; it is tried again |
| `not_found` on `order.recheck` | The order has no completed export on this connection | `adolibarr.order` shows its state |
| `afina.conflict` on `export.retry` | Nothing dead to retry | Read `delivery` in the answer; wait or fix first |
