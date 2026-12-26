<?php

namespace Elcreator\aDolibarr\Orders;

use Elcreator\aDolibarr\Dolibarr\DolibarrClient;
use Elcreator\aDolibarr\Dolibarr\DolibarrException;
use Elcreator\aDolibarr\Dolibarr\Sqlfilter;
use Elcreator\aDolibarr\Invoices\InvoiceFacts;
use Elcreator\aDolibarr\Reconciliation\OrderFields;
use Elcreator\aDolibarr\Reconciliation\OrderReconciliation;
use Elcreator\aDolibarr\Sync\CustomerSync;
use Elcreator\aDolibarr\Sync\SyncFailure;
use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aFina\Commerce\CustomerSnapshot;
use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationConflictException;
use Elcreator\aFina\Operations\OperationNotSentException;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationResult;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\Operations\RecoveryStrategy;
use Elcreator\aFina\References\ExternalReference;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceQuery;

/**
 * Exports one commerce order to a Dolibarr sales order: create (or adopt the order
 * that already carries our `ref_ext`), verify, validate, read back. Each step has its own
 * idempotency key, so a retry continues from the last completed step and a crash
 * between the POST and the local write is healed by the `ref_ext` lookup instead
 * of a second order.
 *
 * The export state lives in the kernel reference of the order (`sales_order`
 * entity): `created`, `validated`, `conflict` or `cancelled`, with the Dolibarr ref and the lines
 * as sent (LineBaseline).
 */
final class OrderExporter
{
    public const ENTITY = 'sales_order';
    public const SCOPE = 'erp.order.create';

    /** Skip reason of an order that is not fully paid yet: the capture that completes it exports it. */
    public const AWAITING_FULL_PAYMENT = 'awaiting_full_payment';

    /** Wait reason of a cancellation while the export of the order has not finished. */
    public const AWAITING_EXPORT = 'awaiting_export';

    /** Client codes a later attempt can get past; everything else needs an operator. */
    public const RETRYABLE = ['CONNECTION_UNREACHABLE', 'TIMEOUT', 'RATE_LIMITED', 'SERVER_ERROR', 'INVALID_RESPONSE'];

    /** Dolibarr sales order statuses (Commande::STATUS_*). */
    private const STATUSES = [-1 => 'cancelled', 0 => 'a draft', 1 => 'validated', 2 => 'being shipped', 3 => 'closed'];

    private ?string $mainCurrency = null;

    public function __construct(
        private DolibarrClient $client,
        private OrderProviderInterface $orders,
        private CustomerSync $customers,
        private OrderLineBuilder $builder,
        private ExternalReferenceRepository $references,
        private OperationRunner $runner,
        private SyncScope $scope,
        private OrderExportSettings $settings,
        private ?OrderReconciliation $reconciliation = null,
        private OrderDays $days = new OrderDays(),
    ) {
    }

    /**
     * @param string $commerceSource the source the payment allocation names; '' accepts any
     * @return array<string, mixed> receipt: state, Dolibarr id and ref
     * @throws SyncFailure
     */
    public function export(string $orderId, string $paymentMethod, string $commerceSource = ''): array
    {
        $local = $this->scope->reference(self::ENTITY, 'order', $orderId);
        $binding = $this->references->find($local);

        if ($binding !== null && $this->done($binding)) {
            // No request here: the next scheduled check reads the order.
            $this->reconciliation?->later($binding);

            return $this->receipt($orderId, $binding, 'unchanged');
        }

        if ($binding === null) {
            // Always the current order: events arrive in any order and their payload is a view.
            $order = $this->load($orderId);

            $skip = match (true) {
                $order->deleted => 'order_deleted',
                in_array($order->status, $this->settings->skipStatuses, true) => 'order_status',
                $order->environment !== $this->scope->environment => 'other_environment',
                $commerceSource !== '' && $commerceSource !== $order->source => 'other_source',
                $this->settings->paidStatuses !== [] && !in_array($order->paymentStatus, $this->settings->paidStatuses, true) => self::AWAITING_FULL_PAYMENT,
                default => null,
            };

            if ($skip !== null) {
                return ['order_id' => $orderId, 'state' => 'skipped', 'skipped' => $skip];
            }

            $this->checkCurrency($order);
            $draft = $this->builder->build($order, $this->customers->resolve($this->customer($order), self::country($order)), $paymentMethod,
                $this->days->keep($this->scope, $orderId, $order->createdAt));
            $created = $this->create($orderId, $draft);
            $binding = $this->references->attach(new ReferenceBinding($local, (string) $created['id'], [
                'ref_ext' => $draft->refExt(),
                'socid' => $draft->socid(),
                'commerce_source' => $order->source,
                'state' => 'created',
                'lines_hash' => $draft->linesHash(),
                'lines' => $draft->lineBaseline()->toMetadata(),
                'warehouse_id' => $draft->warehouseId,
                'adopted' => (bool) $created['adopted'],
            ]));
        }

        $id = (int) $binding->externalId;
        $meta = (array) $binding->metadata;
        $stopped = isset($meta['skipped']) || ($meta['state'] ?? '') !== 'created';
        // A flagged conflict is read back again: once the operator adjusted the order, it clears; so does a skip.
        unset($meta['conflict'], $meta['skipped'], $meta['unverified']);

        // Verified before validation, whether created, adopted or recovered: a different order is never validated.
        $remote = $this->readBack($local, $id, $meta);
        $this->refuseCancelled($id, $remote);

        if ($this->settings->autoValidate && (int) ($remote['statut'] ?? 0) === 0) {
            if ($stopped) {
                // Stored first: a cancellation reads the binding and must wait for this export, not take the draft as left.
                $this->references->attach(new ReferenceBinding($local, (string) $id, ['state' => 'created'] + $meta));
            }

            $stop = $this->recheck($orderId, $local, $id, $meta, (string) ($remote['ref'] ?? ''));

            if ($stop !== null) {
                return $stop;
            }

            $this->validate($orderId, $id, (int) ($meta['warehouse_id'] ?? 0));
            $remote = $this->readBack($local, $id, $meta);
            $this->refuseCancelled($id, $remote);
        }

        if ($this->settings->autoValidate && ($status = (int) ($remote['statut'] ?? 0)) < 1) {
            throw new SyncFailure('INVALID_RESPONSE', "Dolibarr order {$id} is " . (self::STATUSES[$status] ?? "in status {$status}") . ', not validated.', true);
        }

        $state = $this->settings->autoValidate ? 'validated' : 'created';
        $binding = $this->references->attach(new ReferenceBinding($local, (string) $id, ['state' => $state, 'ref' => (string) ($remote['ref'] ?? ''), 'verified' => true] + $meta));
        $this->days->seen($this->scope, $orderId, (string) $id, InvoiceFacts::date($remote['date'] ?? null));
        $unverified = $binding->metadata['unverified'] ?? [];
        $this->reconciliation?->exported($binding, $remote);

        return $this->receipt($orderId, $binding, (bool) ($meta['adopted'] ?? false) ? 'adopted' : 'exported')
            + ($unverified === [] ? [] : ['unverified' => $unverified]);
    }

    /**
     * Cancels the Dolibarr order of a shop order that is cancelled and fully refunded. Only the
     * order this export created or adopted (its reference and `ref_ext`), and only while it is
     * validated, not invoiced, not shipped and still for the same thirdparty with the same lines;
     * anything else is left to the operator with a code. What cannot be read is tried again, never taken as none.
     * While the export has a draft it has not finished validating, the receipt says `waiting`.
     *
     * @return array<string, mixed> receipt
     * @throws SyncFailure
     */
    public function cancel(string $orderId, string $commerceSource = ''): array
    {
        $local = $this->scope->reference(self::ENTITY, 'order', $orderId);
        $binding = $this->references->find($local);

        if ($binding === null) {
            return ['order_id' => $orderId, 'state' => 'skipped', 'skipped' => 'not_exported'];
        }

        $meta = (array) $binding->metadata;

        if (($meta['state'] ?? '') === 'cancelled') {
            return $this->receipt($orderId, $binding, 'unchanged');
        }

        // The event is a view of one moment; the shop decides now.
        $order = $this->load($orderId);

        if ($order->environment !== $this->scope->environment || ($commerceSource !== '' && $commerceSource !== $order->source)
            || !$this->settings->cancels($order->status, $order->paymentStatus)) {
            return ['order_id' => $orderId, 'state' => 'skipped', 'skipped' => 'not_cancelled'];
        }

        $id = (int) $binding->externalId;
        $compared = OrderReconciliation::completed($binding) ? $this->reconciliation : null;
        $token = $compared?->token($binding) ?? 0;
        $remote = $this->client->get("orders/{$id}")->data;

        if (!is_array($remote) || !is_numeric($remote['statut'] ?? null)) {
            throw new SyncFailure('INVALID_RESPONSE', "Dolibarr order {$id} has an unexpected shape.", true);
        }

        $ref = (string) ($remote['ref'] ?? $id);

        if (($meta['ref_ext'] ?? '') === '' || (string) ($remote['ref_ext'] ?? '') !== (string) $meta['ref_ext']) {
            throw new SyncFailure('ORDER_CANCEL_BLOCKED', "Dolibarr order {$ref} does not carry the ref_ext of this order, so it was not cancelled.");
        }

        $status = (int) $remote['statut'];

        if ($status !== -1) {
            // The export may still validate it and would then overwrite the cancelled binding.
            if ($this->exporting($binding)) {
                return ['order_id' => $orderId, 'state' => 'waiting', 'waiting' => self::AWAITING_EXPORT, 'dolibarr_order_id' => $id, 'ref' => $ref];
            }

            $blocked = match (true) {
                $status !== 1 => 'is ' . (self::STATUSES[$status] ?? "in status {$status}"),
                !is_numeric($remote['billed'] ?? null) => throw new SyncFailure('INVALID_RESPONSE', "Dolibarr does not say whether order {$id} is invoiced.", true),
                (int) $remote['billed'] === 1 => 'is invoiced',
                default => $this->changed($id, $remote, $meta) ?? ($this->hasShipments($id) ? 'has shipments' : null),
            };

            if ($blocked !== null) {
                $compared?->later($binding);

                throw new SyncFailure('ORDER_CANCEL_BLOCKED', "Dolibarr order {$ref} {$blocked}, so it was not cancelled; cancel or credit it in Dolibarr.");
            }

            if ($this->stockMovesOnValidation()) {
                throw new SyncFailure('ORDER_CANCEL_STOCK', "Validating Dolibarr order {$ref} moved stock, which only Dolibarr's own Cancel returns; cancel it in Dolibarr.");
            }

            $ticket = $compared?->beginCancel($binding, $remote, $token, $this->cancelKey($orderId));

            try {
                $remote = $this->markCancelled($orderId, $id, OrderFields::revision($remote));
            } catch (\Throwable $e) {
                if ($ticket !== null) {
                    $compared->abandonCancel($ticket, 'The cancellation has no confirmed outcome.');
                }

                throw $e;
            }
        }

        $binding = $this->references->attach(new ReferenceBinding($local, (string) $id, ['state' => 'cancelled', 'ref' => $ref] + $meta));
        isset($ticket) ? $compared->finishCancel($ticket, $binding, $remote) : $compared?->later($binding);

        return $this->receipt($orderId, $binding, $status === -1 ? 'already_cancelled' : 'cancelled');
    }

    private function cancelKey(string $orderId): string
    {
        return "adolibarr/{$this->scope->connectionId}/order/cancel/{$orderId}";
    }

    /**
     * Why the order is no longer the one that was sent, or null.
     *
     * @param array<string, mixed> $remote
     * @param array<string, mixed> $meta
     * @throws SyncFailure when the answer does not show enough to tell
     */
    private function changed(int $id, array $remote, array $meta): ?string
    {
        if (!is_numeric($remote['socid'] ?? null) || !is_array($remote['lines'] ?? null)) {
            throw new SyncFailure('INVALID_RESPONSE', "Dolibarr order {$id} has an unexpected shape.", true);
        }

        $lines = LineBaseline::fromMetadata($meta)?->compare($remote['lines']);

        if ((int) $remote['socid'] !== (int) ($meta['socid'] ?? 0)) {
            return 'belongs to another thirdparty now';
        }

        if ($lines === null || $lines->hasConflicts()) {
            return 'has other lines than the ones that were sent';
        }

        return $lines->unconfirmed === [] ? null
            : throw new SyncFailure('INVALID_RESPONSE', "Dolibarr order {$id} does not show " . implode(', ', $lines->unconfirmed) . ' of its lines.', true);
    }

    private function hasShipments(int $id): bool
    {
        try {
            $rows = $this->client->get("orders/{$id}/shipment")->data;
        } catch (DolibarrException $e) {
            if ($e->errorCode === 'NOT_FOUND') { // Dolibarr's answer for none
                return false;
            }

            throw $e;
        }

        return is_array($rows) ? $rows !== []
            : throw new SyncFailure('INVALID_RESPONSE', "The shipments of Dolibarr order {$id} have an unexpected shape.", true);
    }

    /** Whether Dolibarr takes stock out when an order is validated; an unset constant is answered 400. */
    private function stockMovesOnValidation(): bool
    {
        try {
            return trim((string) $this->client->get('setup/conf/STOCK_CALCULATE_ON_VALIDATE_ORDER')->data) === '1';
        } catch (DolibarrException $e) {
            if (in_array($e->errorCode, ['VALIDATION', 'NOT_FOUND'], true)) {
                return false;
            }

            throw $e;
        }
    }

    /**
     * Dolibarr's REST API has no cancel call (up to its develop branch), so the status is written
     * with `PUT orders/{id}` and read back. Unlike Commande::cancel() this runs no ORDER_CANCEL
     * trigger; stock is safe because an order whose validation moved stock is refused before.
     *
     * @param string $revision of the order that was checked; another one is not cancelled
     * @return array<string, mixed> the order as read back
     */
    private function markCancelled(string $orderId, int $id, string $revision): array
    {
        $failure = null;
        $outage = null;
        $changed = false;
        $request = new OperationRequest(
            idempotencyKey: $this->cancelKey($orderId),
            class: OperationClass::NORMAL_WRITE,
            body: ['statut' => -1],
            scope: self::SCOPE,
            connectionId: $this->scope->connectionId,
            environment: $this->scope->environment,
            target: "dolibarr_order:{$id}",
            recovery: RecoveryStrategy::QUERY,
        );

        $result = $this->run($request, function () use ($id, $revision, &$failure, &$outage, &$changed): array {
            // The checks took several requests; Dolibarr has no conditional update, so the order is read once more.
            try {
                $changed = OrderFields::revision((array) $this->client->get("orders/{$id}")->data) !== $revision;
            } catch (DolibarrException $e) {
                $failure = $e;

                throw new OperationNotSentException($e->getMessage(), 0, $e);
            }

            if ($changed) {
                throw new OperationNotSentException('The order changed while it was checked.');
            }

            try {
                $this->client->request('PUT', "orders/{$id}", [], ['statut' => -1, 'status' => -1]);
            } catch (DolibarrException $e) {
                throw $this->classify($e, $failure, $outage);
            }

            return ['id' => $id];
        }, function () use ($id, &$outage): Recovery {
            try {
                $status = OrderFields::status((array) $this->client->get("orders/{$id}")->data);
            } catch (\Throwable $e) {
                $outage = self::outage($e) ?? $outage;

                return Recovery::inconclusive($e->getMessage());
            }

            return match ($status) {
                null => Recovery::inconclusive('Dolibarr does not show the status of the order.'),
                -1 => Recovery::found(['id' => $id]),
                default => Recovery::absent(),
            };
        });

        if ($changed) {
            throw new SyncFailure('ORDER_RECHECK_PENDING', "Dolibarr order {$id} changed while it was checked, so it was not cancelled yet.", true);
        }

        $this->settle($result, $failure, $outage, 'The order cancellation');

        $order = (array) $this->client->get("orders/{$id}")->data;
        $status = OrderFields::status($order) ?? throw new SyncFailure('INVALID_RESPONSE', "Dolibarr does not show the status of order {$id}.", true);

        if ($status !== -1) {
            throw new SyncFailure('ORDER_CANCEL_FAILED', "Dolibarr order {$id} is still " . (self::STATUSES[$status] ?? "in status {$status}") . ' after the update; cancel it in Dolibarr.');
        }

        return $order;
    }

    /**
     * Reads the shop order again right before validation: another worker may have handled its
     * cancellation while the draft was being created, when there was no binding to cancel yet.
     * A cancelled and refunded order marks the binding cancelled; a skipped status or an order no
     * longer fully paid leaves the draft, also one retained earlier that skipped the first checks.
     *
     * @param array<string, mixed> $meta
     * @return array<string, mixed>|null the receipt when the draft is not validated
     */
    private function recheck(string $orderId, ReferenceQuery $local, int $id, array $meta, string $ref): ?array
    {
        $order = $this->load($orderId);

        if ($this->settings->cancels($order->status, $order->paymentStatus)) {
            $binding = $this->references->attach(new ReferenceBinding($local, (string) $id, ['state' => 'cancelled', 'ref' => $ref] + $meta));

            return $this->receipt($orderId, $binding, 'cancelled_before_validation');
        }

        $skip = match (true) {
            $order->deleted => 'order_deleted',
            in_array($order->status, $this->settings->skipStatuses, true) => 'order_status',
            $this->settings->paidStatuses !== [] && !in_array($order->paymentStatus, $this->settings->paidStatuses, true) => self::AWAITING_FULL_PAYMENT,
            default => null,
        };

        if ($skip === null) {
            return null;
        }

        // Flagged so a cancellation does not wait for an export that stopped here.
        $this->references->attach(new ReferenceBinding($local, (string) $id, ['state' => 'created', 'ref' => $ref, 'skipped' => $skip] + $meta));

        return ['order_id' => $orderId, 'state' => 'skipped', 'skipped' => $skip, 'dolibarr_order_id' => $id, 'ref' => $ref];
    }

    /**
     * A Dolibarr order cancelled in Dolibarr is never validated or reported as exported; the binding
     * stays as it is, so the export continues once the operator reopens the order.
     *
     * @param array<string, mixed> $remote
     */
    private function refuseCancelled(int $id, array $remote): void
    {
        if ((int) ($remote['statut'] ?? 0) === -1) {
            $ref = (string) ($remote['ref'] ?? '') ?: (string) $id;

            throw new SyncFailure('DOLIBARR_ORDER_CANCELLED', "Dolibarr order {$ref} is cancelled in Dolibarr, so it was not validated; reopen it there or ignore this delivery.");
        }
    }

    /** Whether the export has created the draft but not finished validating it, and has not stopped on its own. */
    private function exporting(ExternalReference $binding): bool
    {
        $meta = (array) $binding->metadata;

        // A verified draft was finished while auto_validate was off.
        return $this->settings->autoValidate && ($meta['state'] ?? '') === 'created' && ($meta['verified'] ?? false) !== true && !isset($meta['skipped']);
    }

    private function done(ExternalReference $binding): bool
    {
        // A cancelled order is final, and so is a draft that was the whole export while auto_validate was off: a
        // replayed capture validates neither.
        return ($binding->metadata['state'] ?? '') === 'cancelled' || OrderReconciliation::completed($binding);
    }

    private function load(string $orderId): OrderSnapshot
    {
        try {
            return $this->orders->get($orderId);
        } catch (NotFoundException) {
            throw new SyncFailure('NOT_FOUND', "Order {$orderId} does not exist in the shop.");
        }
    }

    private function customer(OrderSnapshot $order): CustomerSnapshot
    {
        $c = $order->contact;
        $name = trim((string) ($c['name'] ?? trim(($c['first_name'] ?? '') . ' ' . ($c['last_name'] ?? ''))));

        return new CustomerSnapshot($order->source, $order->customerId, $order->guestIdentity, $name, (string) ($c['email'] ?? ''), (string) ($c['phone'] ?? ''));
    }

    /** The buyer's own country first: the parcel may go somewhere else. */
    private static function country(OrderSnapshot $order): ?string
    {
        foreach ([$order->billingAddress?->country, $order->contact['country'] ?? null, $order->shipping['country'] ?? null] as $value) {
            $code = is_string($value) ? strtoupper(trim($value)) : '';

            if (preg_match('/\A[A-Z]{2}\z/', $code) === 1) {
                return $code;
            }
        }

        return null;
    }

    private function checkCurrency(OrderSnapshot $order): void
    {
        $main = $this->settings->mainCurrency ?? ($this->mainCurrency ??= strtoupper(trim((string) $this->client->get('setup/conf/MAIN_MONNAIE')->data)));

        if ($order->currency !== $main) {
            throw new SyncFailure('CURRENCY_UNSUPPORTED', "The order currency {$order->currency} is not the Dolibarr main currency {$main}.");
        }
    }

    /** @return array{id: int, statut: int, adopted: bool} */
    private function create(string $orderId, DolibarrOrderDraft $draft): array
    {
        $failure = null;
        $outage = null;
        $request = new OperationRequest(
            idempotencyKey: "adolibarr/{$this->scope->connectionId}/order/create/{$orderId}",
            class: OperationClass::NORMAL_WRITE,
            // The order itself stays out of the request hash: a changed order or a second payment
            // reuses the key, waits for an unresolved attempt and then exports the current order.
            body: ['order_id' => $orderId, 'ref_ext' => $draft->refExt()],
            scope: self::SCOPE,
            connectionId: $this->scope->connectionId,
            environment: $this->scope->environment,
            target: "order:{$orderId}",
            recovery: RecoveryStrategy::QUERY,
        );

        $result = $this->run($request, function () use ($draft, &$failure, &$outage): array {
            // Adopt before creating: the order may exist from an attempt whose outcome was lost.
            try {
                $existing = $this->findByRefExt($draft->refExt());
            } catch (DolibarrException $e) {
                $failure = $e;

                throw new OperationNotSentException($e->getMessage(), 0, $e);
            }

            if ($existing !== null) {
                return $existing + ['adopted' => true];
            }

            try {
                return ['id' => (int) $this->client->request('POST', 'orders', [], $draft->body())->data, 'statut' => 0, 'adopted' => false];
            } catch (DolibarrException $e) {
                throw $this->classify($e, $failure, $outage);
            }
        }, function () use ($draft, &$outage): Recovery {
            try {
                $found = $this->findByRefExt($draft->refExt());
            } catch (\Throwable $e) {
                $outage = self::outage($e) ?? $outage;

                return Recovery::inconclusive($e->getMessage());
            }

            return $found === null ? Recovery::absent() : Recovery::found($found + ['adopted' => false]);
        });

        return $this->settle($result, $failure, $outage, 'The order creation') + ['statut' => 0, 'adopted' => false];
    }

    private function validate(string $orderId, int $id, int $warehouseId): void
    {
        $failure = null;
        $outage = null;
        $body = ['idwarehouse' => $warehouseId, 'notrigger' => 0];
        $request = new OperationRequest(
            idempotencyKey: "adolibarr/{$this->scope->connectionId}/order/validate/{$orderId}",
            class: OperationClass::NORMAL_WRITE,
            body: $body,
            scope: self::SCOPE,
            connectionId: $this->scope->connectionId,
            environment: $this->scope->environment,
            target: "dolibarr_order:{$id}",
            recovery: RecoveryStrategy::QUERY,
        );

        $result = $this->run($request, function () use ($id, $body, &$failure, &$outage): array {
            try {
                $this->client->request('POST', "orders/{$id}/validate", [], $body);
            } catch (DolibarrException $e) {
                if ($e->errorCode !== 'NOT_MODIFIED') { // already validated
                    throw $this->classify($e, $failure, $outage);
                }
            }

            return ['id' => $id];
        }, function () use ($id, &$outage): Recovery {
            try {
                $status = (int) ($this->client->get("orders/{$id}")->data['statut'] ?? -1);
            } catch (\Throwable $e) {
                $outage = self::outage($e) ?? $outage;

                return Recovery::inconclusive($e->getMessage());
            }

            return match (true) {
                $status >= 1 => Recovery::found(['id' => $id]),
                $status === 0 => Recovery::absent(),
                default => Recovery::inconclusive("Unexpected order status {$status}."),
            };
        });

        $this->settle($result, $failure, $outage, 'The order validation');
    }

    /**
     * Compares what Dolibarr holds with what was sent. A difference is never repaired
     * automatically: the order is flagged and an operator adjusts it. Line fields that could not
     * be compared are left in $meta as `unverified`.
     *
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function readBack(ReferenceQuery $local, int $id, array &$meta): array
    {
        $remote = $this->client->get("orders/{$id}")->data;

        if (!is_array($remote) || !isset($remote['ref_ext'], $remote['socid'], $remote['lines']) || !is_array($remote['lines']) || !is_numeric($remote['statut'] ?? null)) {
            throw new SyncFailure('INVALID_RESPONSE', "The read-back of Dolibarr order {$id} has an unexpected shape.", true);
        }

        unset($meta['unverified']);
        $lines = LineBaseline::fromMetadata($meta)?->compare($remote['lines']);
        $mismatch = match (true) {
            (string) $remote['ref_ext'] !== (string) ($meta['ref_ext'] ?? '') => 'ref_ext',
            (int) $remote['socid'] !== (int) ($meta['socid'] ?? 0) => 'thirdparty',
            $lines === null || $lines->hasConflicts() => 'lines',
            default => null,
        };

        if ($mismatch !== null) {
            // Kept linked, so no replay creates a second order.
            $this->references->attach(new ReferenceBinding($local, (string) $id, ['state' => 'conflict', 'conflict' => $mismatch] + $meta));

            $detail = $mismatch === 'lines' ? ($lines === null ? 'no record of the lines that were sent is left' : $lines->describe()) : '';

            throw new SyncFailure('ORDER_STATE_CONFLICT', "Dolibarr order {$id} differs from the EVO order ({$mismatch})"
                . ($detail === '' ? '' : ": {$detail}") . '; adjust it in Dolibarr.');
        }

        if ($lines->unconfirmed !== []) {
            throw new SyncFailure('INVALID_RESPONSE', "The read-back of Dolibarr order {$id} does not show " . implode(', ', $lines->unconfirmed) . ' of its lines.', true);
        }

        if ($lines->unverified !== []) {
            $meta['unverified'] = $lines->unverified;
        }

        return $remote;
    }

    /**
     * The single order carrying this `ref_ext`. Looked up with sqlfilters: Dolibarr's
     * injection guard refuses a `ref_ext` with colons in the `/orders/ref_ext/` path.
     *
     * @return array{id: int, statut: int}|null
     * @throws DolibarrException also CONFLICT when several orders carry it
     */
    private function findByRefExt(string $refExt): ?array
    {
        try {
            $rows = $this->client->get('orders', ['sqlfilters' => Sqlfilter::criterion('t.ref_ext', '=', $refExt), 'limit' => 2])->data;
        } catch (DolibarrException $e) {
            if ($e->errorCode === 'NOT_FOUND') {
                return null;
            }

            throw $e;
        }

        $rows = is_array($rows) ? array_values(array_filter($rows, static fn ($row) => is_array($row) && ($row['ref_ext'] ?? null) === $refExt)) : [];

        if (count($rows) > 1) {
            throw new DolibarrException('CONFLICT', "Several Dolibarr orders carry ref_ext {$refExt}.");
        }

        return $rows === [] ? null : ['id' => (int) $rows[0]['id'], 'statut' => (int) ($rows[0]['statut'] ?? 0)];
    }

    /**
     * Maps a failed write to what the runner records. A definite refusal is recorded as
     * not sent, so the step runs again once the operator fixed the cause; its code
     * (kept in $failure) decides whether the delivery retries or waits for the operator.
     * Anything else may have reached Dolibarr and is left unknown for the ref_ext lookup;
     * if it was an outage, $outage keeps it so the delivery waits for the service.
     */
    private function classify(DolibarrException $e, ?DolibarrException &$failure, ?DolibarrException &$outage): \Throwable
    {
        if (in_array($e->errorCode, ['RATE_LIMITED', 'VALIDATION', 'AUTH_INVALID', 'PERMISSION_DENIED', 'MODULE_DISABLED', 'NOT_FOUND'], true)) {
            $failure = $e;

            return new OperationNotSentException($e->getMessage(), 0, $e);
        }

        $outage = self::outage($e) ?? $outage;

        return $e;
    }

    /** The Dolibarr outage behind a failed call, or null when Dolibarr answered. */
    private static function outage(\Throwable $e): ?DolibarrException
    {
        return $e instanceof DolibarrException && $e->serviceDown() ? $e : null;
    }

    private function run(OperationRequest $request, callable $effect, callable $recover): OperationResult
    {
        try {
            return $this->runner->run($request, $effect, $recover);
        } catch (OperationConflictException $e) {
            throw new SyncFailure('IDEMPOTENCY_MISMATCH', $e->getMessage());
        }
    }

    /** @return array<string, mixed> */
    private function settle(OperationResult $result, ?DolibarrException $failure, ?DolibarrException $outage, string $what): array
    {
        if ($result->succeeded()) {
            return (array) $result->result;
        }

        if ($failure !== null && $result->state === OperationState::PENDING) {
            throw SyncFailure::fromDolibarr($failure, in_array($failure->errorCode, self::RETRYABLE, true));
        }

        if ($result->needsRecovery() || $result->retryable()) {
            throw SyncFailure::unknown($what, $outage);
        }

        throw new SyncFailure('OPERATION_FAILED', "{$what} was rejected: " . ($result->error ?? 'no detail'));
    }

    /** @return array<string, mixed> */
    private function receipt(string $orderId, ExternalReference $binding, string $outcome): array
    {
        return [
            'order_id' => $orderId,
            'state' => (string) ($binding->metadata['state'] ?? ''),
            'outcome' => $outcome,
            'dolibarr_order_id' => (int) $binding->externalId,
            'ref' => (string) ($binding->metadata['ref'] ?? ''),
        ];
    }
}
