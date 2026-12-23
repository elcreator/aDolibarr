<?php

namespace Elcreator\aDolibarr\Reconciliation;

use Elcreator\aDolibarr\Connection\DolibarrConnector;
use Elcreator\aDolibarr\Dolibarr\DolibarrException;
use Elcreator\aDolibarr\Invoices\InvoiceStore;
use Elcreator\aDolibarr\Orders\ADolibarrSubscriber;
use Elcreator\aDolibarr\Orders\OrderExporter;
use Elcreator\aDolibarr\Sync\SyncFailure;
use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Checkpoints\CheckpointScope;
use Elcreator\aFina\Delivery\DeliveryFilter;
use Elcreator\aFina\Delivery\DeliveryQueries;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Reconciliation\Classification;
use Elcreator\aFina\Reconciliation\EntityIdentity;
use Elcreator\aFina\Reconciliation\Observation;
use Elcreator\aFina\Reconciliation\ObserveResult;
use Elcreator\aFina\Reconciliation\PollResult;
use Elcreator\aFina\Reconciliation\Reconciliation;
use Elcreator\aFina\Reconciliation\ReconciliationException;
use Elcreator\aFina\Reconciliation\ReconciliationPoller;
use Elcreator\aFina\Reconciliation\ReconciliationQueries;
use Elcreator\aFina\Reconciliation\ReconciliationRecord;
use Elcreator\aFina\Reconciliation\ScanRequest;
use Elcreator\aFina\Reconciliation\Unavailable;
use Elcreator\aFina\Reconciliation\WriteTicket;
use Elcreator\aFina\References\ExternalReference;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Illuminate\Contracts\Container\Container;

/**
 * The completed exports of one connection in aFina's reconciliation: recorded when an export ends, read again on a
 * schedule or on request, and asked before a cancellation. Only OrderExporter writes to Dolibarr.
 */
final class OrderReconciliation
{
    /** Ids in Dolibarr looked up at once, and how often in one run, for exports from before aFina kept a pair. */
    private const CHUNK = 500;
    private const CHUNKS = 20;

    public function __construct(
        private Reconciliation $reconciliation,
        private ReconciliationQueries $queries,
        private ReconciliationPoller $poller,
        private ExternalReferenceRepository $references,
        private CheckpointRepository $checkpoints,
        private DeliveryQueries $deliveries,
        private OrderAccess $access,
        private ?bool $pages = null,
    ) {
        // aFina before 0.1.84 cannot list references: the old exports are found by their ids in Dolibarr there.
        $this->pages ??= method_exists($this->references, 'page');
    }

    /** null on an aFina without reconciliation. */
    public static function make(Container $app, OrderAccess $access): ?self
    {
        return $app->bound(Reconciliation::class)
            ? new self($app->make(Reconciliation::class), $app->make(ReconciliationQueries::class), $app->make(ReconciliationPoller::class), $app->make(ExternalReferenceRepository::class),
                $app->make(CheckpointRepository::class), $app->make(DeliveryQueries::class), $access)
            : null;
    }

    /** Whether the export of the reference has ended, so that the order is compared from now on. */
    public static function completed(?ExternalReference $reference): bool
    {
        $meta = (array) $reference?->metadata;

        return ($meta['verified'] ?? false) === true && in_array($meta['state'] ?? '', ['created', 'validated', 'cancelled'], true);
    }

    /**
     * Right after the read-back of an export was found to be what was sent: both sides agree on that. It never fails
     * the export; poll() takes in what is missing.
     *
     * @param array<string, mixed> $returned the order as read back
     */
    public function exported(ExternalReference $reference, array $returned): void
    {
        $this->quietly(fn () => InvoiceStore::seed($this->access->scope->connectionId, $this->access->scope->environment, $reference->local->localId,
            $reference->externalId, (string) ($reference->metadata['commerce_source'] ?? '')));
        $this->quietly(function () use ($reference, $returned): void {
            $meta = (array) $reference->metadata;
            $lines = is_array($returned['lines'] ?? null) ? $returned['lines'] : null;
            $this->reconciliation->agree($this->identity($reference), OrderFields::schema(), $this->subject($reference),
                Observation::present(OrderFields::sent($meta, $lines, false)), self::external($returned, $meta, new Unavailable()));
        });
    }

    /** Has the next poll read the order, without a request now and without failing the caller. */
    public function later(ExternalReference $reference): void
    {
        $this->quietly(function () use ($reference): void {
            $this->import($reference);
            $this->reconciliation->requestRecheck($this->identity($reference), $this->subject($reference));
        });
    }

    /**
     * To be asked before the order is read for a cancellation, and passed to beginCancel().
     *
     * @throws SyncFailure
     */
    public function token(ExternalReference $reference): int
    {
        try {
            $this->import($reference);
        } catch (ReconciliationException $e) {
            throw new SyncFailure('ORDER_RECHECK_PENDING', "Dolibarr order {$reference->externalId} cannot be compared yet: {$e->getMessage()}", true);
        }

        return $this->reconciliation->token();
    }

    /**
     * Announces the cancellation of an order that is still as it was agreed, so that no reading sees half of it.
     *
     * @param array<string, mixed> $returned the order as just read; it has no shipments
     * @param string $key idempotency key of the write
     * @throws SyncFailure when a difference waits for a person, or the order was changed or read meanwhile
     */
    public function beginCancel(ExternalReference $reference, array $returned, int $token, string $key): WriteTicket
    {
        $identity = $this->identity($reference);
        $meta = (array) $reference->metadata;
        $ref = (string) ($returned['ref'] ?? $reference->externalId);
        $lines = is_array($returned['lines'] ?? null) ? $returned['lines'] : null;

        try {
            $seen = $this->reconciliation->observe($identity, OrderFields::schema(), $this->subject($reference), Observation::present(OrderFields::sent($meta, $lines, true)),
                self::external($returned, $meta, false), $token);

            if ($seen->outcome === ObserveResult::BUSY) {
                // Another worker's, or a killed one's until its time is over. Nothing was compared, so this one writes nothing.
                throw new SyncFailure('ORDER_RECHECK_PENDING', "Dolibarr order {$ref} is being cancelled by another worker, or was when that one stopped.", true);
            }

            // An accepted difference includes an order a person left open although the shop cancelled it.
            $asked = $seen->comparison?->fields['cancelled']->classification === Classification::LOCAL_ONLY;

            if ($seen->writable() && $asked) {
                return $this->reconciliation->beginWrite($identity, $seen->record->revision, $key);
            }
        } catch (ReconciliationException $e) {
            throw new SyncFailure('ORDER_RECHECK_PENDING', "Dolibarr order {$ref} was not cancelled yet: {$e->getMessage()}", true);
        }

        if ($seen->comparison === null || $seen->record->reviewCode === Reconciliation::FIELDS_UNKNOWN) {
            throw new SyncFailure('ORDER_RECHECK_PENDING', "Dolibarr order {$ref} was not cancelled yet: it changed while it was compared, or Dolibarr does not show all of it.", true);
        }

        $fields = implode(', ', array_keys($seen->comparison->toArray()['fields']));

        throw new SyncFailure('ORDER_CHANGED_IN_DOLIBARR', "Dolibarr order {$ref} is not as it was exported" . ($fields === '' ? '' : " ({$fields})") . ', so it was not cancelled; a person has to decide.');
    }

    /** @param array<string, mixed> $returned the cancelled order as read back */
    public function finishCancel(WriteTicket $ticket, ExternalReference $reference, array $returned): void
    {
        $this->quietly(function () use ($ticket, $reference, $returned): void {
            $meta = (array) $reference->metadata;
            $lines = is_array($returned['lines'] ?? null) ? $returned['lines'] : null;
            $this->reconciliation->finishWrite($ticket, OrderFields::schema(), Observation::present(OrderFields::sent($meta, $lines, true)), self::external($returned, $meta, false));
        });
    }

    public function abandonCancel(WriteTicket $ticket, string $reason): void
    {
        $this->quietly(fn () => $this->reconciliation->abandonWrite($ticket, $reason));
    }

    /**
     * Reads what changed in Dolibarr and what is due, within the given bounds.
     *
     * @param (\Closure(): bool)|null $goOn asked before each request
     * @return PollResult|null null when the connection has no completed export
     * @throws \Throwable when the list cannot be read; what was read before is kept
     */
    public function poll(int $maxPages, int $maxReads, int $staleDays, ?\Closure $goOn = null): ?PollResult
    {
        $this->importAll($goOn);
        $scope = $this->access->scope;

        return $this->queries->existsForConnection($scope->connectionId, DolibarrConnector::ID)
            ? $this->poller->poll(new ScanRequest(DolibarrConnector::ID, $scope->environment, OrderExporter::ENTITY, $scope->connectionId), $maxPages, $maxReads, $staleDays, $goOn)
            : null;
    }

    /**
     * Reads the order of one shop order now, also when nothing is known to be wrong with it.
     *
     * @return ObserveResult|null null when the shop order has no completed export
     * @throws ReconciliationException
     */
    public function recheck(string $orderId): ?ObserveResult
    {
        $reference = $this->reference($orderId);

        if (!self::completed($reference)) {
            return null;
        }

        $this->import($reference);

        return $this->poller->recheck($this->identity($reference), $this->subject($reference));
    }

    /**
     * Where the order stands, without any value; null when it was never recorded.
     *
     * @return array<string, mixed>|null
     */
    public function view(string $orderId): ?array
    {
        $reference = $this->reference($orderId);
        $record = $reference === null ? null : $this->queries->find($this->identity($reference));

        return $record === null ? null : self::describe($record);
    }

    /** @return array<string, mixed> */
    public static function describe(ReconciliationRecord $record): array
    {
        return [
            'classification' => $record->classification,
            'review' => $record->reviewCode,
            'fields' => $record->comparison['fields'] ?? [],
            'missing' => $record->comparison['missing'] ?? [],
            'unverified' => $record->comparison['unverified'] ?? [],
            'failure' => $record->failure,
            'decision' => $record->decision['action'] ?? null,
            'checked_at' => $record->checkedAt,
            'recheck_at' => $record->recheckAt,
        ];
    }

    private function reference(string $orderId): ?ExternalReference
    {
        return $this->references->find($this->access->scope->reference(OrderExporter::ENTITY, 'order', $orderId));
    }

    private function identity(ExternalReference $reference): EntityIdentity
    {
        return new EntityIdentity(DolibarrConnector::ID, $this->access->scope->environment, OrderExporter::ENTITY, $reference->externalId, $this->access->scope->connectionId);
    }

    /** The shop order. Once recorded it stays, whatever the shop answers later. */
    private function subject(ExternalReference $reference): Subject
    {
        return $this->queries->find($this->identity($reference))?->local ?? $this->access->subject($reference);
    }

    /**
     * Records an export from before aFina kept a pair, as it was when the export verified it. Nothing happens for one
     * that was recorded or read since; false then.
     */
    private function import(ExternalReference $reference): bool
    {
        if ($this->queries->find($this->identity($reference))?->classification !== null || !self::completed($reference)) {
            return false;
        }

        [$sent, $returned] = OrderFields::verified((array) $reference->metadata);
        $this->reconciliation->agree($this->identity($reference), OrderFields::schema(), $this->subject($reference), Observation::present($sent), Observation::present($returned), imported: true);

        return true;
    }

    /**
     * Takes in the exports from before aFina kept a pair, once per connection and a part in each run: the references of
     * the connection page by page, with the last id read as the checkpoint. A checkpoint of the id scan an older aFina
     * needed, finished or not, is replaced by the first page; the scan stays for that aFina.
     *
     * @param (\Closure(): bool)|null $goOn
     */
    private function importAll(?\Closure $goOn): void
    {
        $scope = $this->access->scope;
        $checkpoint = new CheckpointScope('adolibarr.reconciliation', 'import', $scope->connectionId, '', $scope->environment);
        $cursor = $this->checkpoints->get($checkpoint)->cursor ?? [];

        // A finished id scan may have missed exports whose delivery was pruned: the paging walks once all the same.
        $paged = $this->pages && array_key_exists('after', $cursor);

        if ((($cursor['done'] ?? false) === true && ($paged || !$this->pages)) || ($goOn !== null && !$goOn())) {
            return;
        }

        if ($this->pages) {
            $this->importPages($paged ? (string) $cursor['after'] : '', $checkpoint, $goOn);

            return;
        }

        if (!isset($cursor['to'])) {
            $cursor = $this->bound($cursor, $goOn);
            $this->checkpoints->locked($checkpoint, static fn () => $cursor);

            if (!isset($cursor['to'])) {
                return;
            }
        }

        $at = (int) ($cursor['id'] ?? 0);
        $to = (int) $cursor['to'];

        for ($chunk = 0, $imported = 0; $chunk < self::CHUNKS && $imported < self::CHUNK && $at < $to; $chunk++) {
            $ids = array_map('strval', range($at + 1, $at + self::CHUNK));

            foreach ($this->references->reverseMany(DolibarrConnector::ID, OrderExporter::ENTITY, $ids, $scope->connectionId, $scope->environment) as $reference) {
                try {
                    $this->import($reference);
                } catch (ReconciliationException $e) {
                    // aFina refuses this one, such as an order linked to another shop order before; the others go on.
                    $this->quietly(static fn () => throw $e);
                }

                $imported++;
            }

            $at += self::CHUNK;
        }

        $this->checkpoints->locked($checkpoint, static fn () => ['id' => $at, 'to' => $to, 'done' => $at >= $to]);
    }

    /**
     * Pages of the connection's live order references after $after, until CHUNK were taken in or $goOn says stop.
     * Ids are random, so an export attached during the walk may land behind the cursor: it records itself when it
     * completes, so nothing depends on the walk seeing it.
     *
     * @param (\Closure(): bool)|null $goOn
     */
    private function importPages(string $after, CheckpointScope $checkpoint, ?\Closure $goOn): void
    {
        $scope = $this->access->scope;
        $done = false;

        for ($page = 0, $imported = 0; $page < self::CHUNKS && $imported < self::CHUNK; $page++) {
            if ($page > 0 && $goOn !== null && !$goOn()) {
                break;
            }

            $references = $this->references->page(DolibarrConnector::ID, OrderExporter::ENTITY, $scope->connectionId, $scope->environment, $after, self::CHUNK);

            foreach ($references as $reference) {
                try {
                    $imported += $this->import($reference) ? 1 : 0;
                } catch (ReconciliationException $e) {
                    // aFina refuses this one, such as an order linked to another shop order before; the others go on.
                    $this->quietly(static fn () => throw $e);
                }

                $after = $reference->id;
            }

            if (count($references) < self::CHUNK) {
                $done = true;

                break;
            }
        }

        $this->checkpoints->locked($checkpoint, static fn () => ['after' => $after, 'done' => $done]);
    }

    /**
     * Finds the highest Dolibarr id the exports of this connection ever had, also of an order deleted in Dolibarr since,
     * which the list of orders does not show. aFina cannot list references, so the receipts of the exports' deliveries
     * are read, a part in each run; the cursor keeps the place.
     *
     * @param array<string, mixed> $cursor
     * @param (\Closure(): bool)|null $goOn
     * @return array<string, mixed> the cursor with `to` once all deliveries were read
     */
    private function bound(array $cursor, ?\Closure $goOn): array
    {
        $filter = new DeliveryFilter(ADolibarrSubscriber::consumerId($this->access->scope->connectionId, $this->access->scope->environment));
        $offset = (int) ($cursor['offset'] ?? 0);
        $top = (int) ($cursor['top'] ?? 0);

        for ($page = 0; $page < self::CHUNKS; $page++) {
            if ($page > 0 && $goOn !== null && !$goOn()) {
                return ['offset' => $offset, 'top' => $top];
            }

            $rows = $this->deliveries->list($filter, DeliveryQueries::MAX_LIMIT, $offset);

            foreach ($rows as $row) {
                $top = max($top, (int) ($row->receipt['dolibarr_order_id'] ?? 0));
            }

            $offset += count($rows);

            if (count($rows) < DeliveryQueries::MAX_LIMIT) {
                return ['id' => 0, 'to' => max($top, $this->highestId()) + self::CHUNK];
            }
        }

        return ['offset' => $offset, 'top' => $top];
    }

    /** The highest order id Dolibarr lists, or 0 without orders. */
    private function highestId(): int
    {
        try {
            $rows = $this->access->client()->get('orders', ['sortfield' => 't.rowid', 'sortorder' => 'DESC', 'limit' => 1])->data;
        } catch (DolibarrException $e) {
            if ($e->errorCode !== 'NOT_FOUND') {
                throw $e;
            }

            $rows = []; // an empty list in older versions; the list that follows tells it from a missing API
        }

        return match (true) {
            $rows === [] => 0,
            is_array($rows) && is_numeric($rows[0]['id'] ?? null) => (int) $rows[0]['id'],
            default => throw new DolibarrException('INVALID_RESPONSE', 'GET orders: the answer is not a list of orders.'),
        };
    }

    /**
     * @param array<string, mixed> $order
     * @param array<string, mixed> $meta
     */
    private static function external(array $order, array $meta, bool|Unavailable $shipments): Observation
    {
        return Observation::present(OrderFields::returned($order, $meta, $shipments), OrderFields::revision($order));
    }

    private function quietly(\Closure $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            if (function_exists('report')) {
                report($e);
            }
        }
    }
}
