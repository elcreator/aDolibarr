# Retries and outages

Back to the [README](../README.md).

## Retries

A refused write (400, 401, 403) is reported with its Dolibarr code and can be repeated after the
cause is fixed: the delivery fails and is redelivered. An order that changes, or a second payment,
while the create is unresolved waits for that attempt, then Dolibarr is asked by `ref_ext` and the
current order is exported or adopted and verified.

## Dolibarr outages

When Dolibarr itself is down, the delivery throws aFina's `ServiceUnavailableException`: it waits
without using up an attempt and the consumer pauses at once. aFina then sends one probe delivery
every `delivery.pause.probe_minutes` (5 by default) and lifts the pause on the first success, or at
once on a Resume in the aFina Consumers tab. Dolibarr counts as down when it cannot be reached
(`CONNECTION_UNREACHABLE`), does not answer in time (`TIMEOUT`), a proxy or Dolibarr answers 502, 503
or 504 (`SERVER_ERROR`), or it limits the rate with a `Retry-After` (`RATE_LIMITED`). A write that
was cut off by the outage (`OPERATION_UNKNOWN`) waits the same way and is proven by `ref_ext` once
Dolibarr is back.

A timeout alone does not prove an outage: Dolibarr may be up and stuck on this one order, which
would otherwise keep the consumer paused for good, since an outage wait never uses up an attempt.
So before a `TIMEOUT`, or an `OPERATION_UNKNOWN` cut off by one, pauses the consumer, aDolibarr
sends Dolibarr the `GET /status` of "Test connection" once, with `health.liveness_timeout`
(5 seconds) and no retry. If Dolibarr answers, even with an error such as 401 or a bare 500, the
timeout is an error of this order: a plain retry that uses up an attempt and goes dead with its
code in the end, while the next attempt still adopts an order that was stored by `ref_ext`. If it
does not answer, or answers 502, 503 or 504, the consumer pauses as above. By default every such
timeout gets its own check (`health.liveness_ttl` is 0), so an outage that starts right after a
good answer still pauses without using up an attempt. A positive `health.liveness_ttl` reuses the
answer for that many seconds and saves requests, at the cost that a timeout inside that window
uses up an attempt.
Connection failures, 502, 503, 504 and a `Retry-After` pause without this check.

Errors of one order stay plain retries that use up attempts, so they never stop other orders:
`UNMAPPED_*`, `INVALID_RESPONSE`, a `RATE_LIMITED` without `Retry-After` and a bare 500, which
Dolibarr answers for one order it cannot store. Waiting for the shop (`AWAITING_PAYMENT_RECORD`) or
for an export (`AWAITING_ORDER_EXPORT`) is a park, which uses up nothing.
