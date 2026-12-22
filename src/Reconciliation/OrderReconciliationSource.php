<?php

namespace Elcreator\aDolibarr\Reconciliation;

use Carbon\Carbon;
use Elcreator\aDolibarr\Connection\DolibarrConnector;
use Elcreator\aDolibarr\Dolibarr\DolibarrClient;
use Elcreator\aDolibarr\Dolibarr\DolibarrException;
use Elcreator\aDolibarr\Dolibarr\Sqlfilter;
use Elcreator\aDolibarr\Invoices\InvoiceStore;
use Elcreator\aDolibarr\Orders\OrderExporter;
use Elcreator\aDolibarr\Orders\OrderLineBuilder;
use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Reconciliation\DeletionEvidence;
use Elcreator\aFina\Reconciliation\EntityIdentity;
use Elcreator\aFina\Reconciliation\EntitySchema;
use Elcreator\aFina\Reconciliation\Observation;
use Elcreator\aFina\Reconciliation\ReconciliationQueries;
use Elcreator\aFina\Reconciliation\ReconciliationSource;
use Elcreator\aFina\Reconciliation\ScanPage;
use Elcreator\aFina\Reconciliation\ScanRequest;
use Elcreator\aFina\Reconciliation\Unavailable;
use Elcreator\aFina\References\ExternalReferenceRepository;

/**
 * How aFina reads the exported orders of every Dolibarr connection. It sends GET requests only and changes nothing,
 * here or there; an order is linked once its export is completed.
 */
final class OrderReconciliationSource implements ReconciliationSource
{
    private const PAGE_SIZE = 50;

    private const DATE = 'Y-m-d H:i:s';

    /** @var array<string, array<mixed>> lines last returned by entity; an export that kept only a hash is told by them */
    private array $lines = [];

    /**
     * @param \Closure(string): OrderAccess $access by connection id
     * @param int $overlapHours how far a list goes back before the start of the last one
     */
    public function __construct(
        private \Closure $access,
        private ExternalReferenceRepository $references,
        private ReconciliationQueries $queries,
        private int $overlapHours = 14,
    ) {
    }

    public function provider(): string
    {
        return DolibarrConnector::ID;
    }

    public function schema(string $entityType): EntitySchema
    {
        return $entityType === OrderExporter::ENTITY ? OrderFields::schema()
            : throw new \InvalidArgumentException("aDolibarr does not compare {$entityType}.");
    }

    /**
     * The orders changed since the start of the last list. Rows come by id, each page from the last id on, so an order
     * changed meanwhile shifts nothing. `t.tms` is in the time zone of Dolibarr's database, which the API does not
     * tell: the overlap covers it. The list is over with an empty page, as Dolibarr leaves out rows it cannot load.
     *
     * A row only says that the order changed; the order is then read by its id, with its shipments.
     */
    public function scan(ScanRequest $request): ScanPage
    {
        $this->schema($request->entityType);
        $client = $this->access($request->connectionId, $request->environment)->client();
        $before = Carbon::now('UTC')->subHours($this->overlapHours)->format(self::DATE);
        $cursor = $request->cursor + ['from' => $before, 'next' => $before, 'id' => 0];
        $this->lines = [];

        try {
            $rows = $client->get('orders', [
                'sqlfilters' => Sqlfilter::criterion('t.tms', '>', (string) $cursor['from']) . ' and ' . Sqlfilter::criterion('t.rowid', '>', (int) $cursor['id']),
                'sortfield' => 't.rowid',
                'sortorder' => 'ASC',
                'limit' => self::PAGE_SIZE,
            ])->data;
        } catch (DolibarrException $e) {
            if ($e->errorCode !== 'NOT_FOUND') {
                throw $e;
            }

            // Older versions answer an empty list with 404, and so does a server without the API.
            $client->get('status');
            $rows = [];
        }

        if (!is_array($rows) || !array_is_list($rows)) {
            throw new DolibarrException('INVALID_RESPONSE', 'GET orders: the answer is not a list.');
        }

        $entities = [];
        $last = (int) $cursor['id'];

        foreach ($rows as $row) {
            $id = is_array($row) && is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0;

            if ($id <= $last) {
                // Without an id, or out of order: going on from here could leave orders out.
                throw new DolibarrException('INVALID_RESPONSE', 'GET orders: the list is not in the order of its ids.');
            }

            $last = $id;
            $entities[$id] = Observation::present([], OrderFields::revision($row));
            $this->remember($request->identity((string) $id), $row);
        }

        return $rows === []
            ? new ScanPage([], ['from' => $cursor['next']], false)
            : new ScanPage($entities, ['from' => $cursor['from'], 'next' => $cursor['next'], 'id' => $last], true);
    }

    public function links(array $identities): array
    {
        $links = $open = [];

        foreach ($identities as $identity) {
            $local = $this->queries->find($identity)?->local;
            $local === null ? $open[$identity->stableId] = $identity : $links[$identity->stableId] = $local;
        }

        if ($open === []) {
            return $links;
        }

        // Completed, but not recorded yet.
        $one = reset($open);
        $access = $this->access($one->connectionId, $one->environment);

        foreach ($this->references->reverseMany(DolibarrConnector::ID, OrderExporter::ENTITY, array_map('strval', array_keys($open)), $one->connectionId, $one->environment) as $reference) {
            if (OrderReconciliation::completed($reference)) {
                $links[$reference->externalId] ??= $access->subject($reference);
            }
        }

        return $links;
    }

    public function readExternal(EntityIdentity $identity): Observation
    {
        $access = $this->access($identity->connectionId, $identity->environment);
        $client = $access->client();
        $this->lines = [];

        try {
            $order = $client->get("orders/{$identity->stableId}")->data;
        } catch (DolibarrException $e) {
            return $e->errorCode === 'NOT_FOUND' ? $this->notFound($client, $access, $identity) : Observation::unavailable(self::reason($e));
        }

        if (!is_array($order) || (string) ($order['id'] ?? '') !== $identity->stableId) {
            return Observation::unavailable(Unavailable::INVALID_ANSWER);
        }

        $this->remember($identity, $order);

        return Observation::present(OrderFields::returned($order, $this->metadata($identity), $this->shipments($client, $order, $identity->stableId)), OrderFields::revision($order));
    }

    /** What was sent, as the reference keeps it; of the shop order only whether it is cancelled or gone. */
    public function readLocal(Subject $local, EntityIdentity $identity): Observation
    {
        $access = $this->access($identity->connectionId, $identity->environment);
        $reference = $this->references->find($access->scope->reference(OrderExporter::ENTITY, 'order', $local->entityId));

        if ($reference === null || $reference->externalId !== $identity->stableId) {
            return Observation::unavailable(Unavailable::INVALID_ANSWER);
        }

        try {
            $order = $access->shop()->get($local->entityId);
        } catch (NotFoundException) {
            $order = null;
        }

        if ($order === null || $order->deleted) {
            return Observation::deleted(DeletionEvidence::localRecord("The shop has no order {$local->entityId}."));
        }

        $meta = (array) $reference->metadata;
        // Every export the reconciliation reads, older ones included, has its invoices followed too.
        try {
            InvoiceStore::seed($identity->connectionId, $identity->environment, $local->entityId, $reference->externalId, (string) ($meta['commerce_source'] ?? $local->source));
        } catch (\Throwable $e) {
            function_exists('report') && report($e);
        }
        $cancelled = ($meta['state'] ?? '') === 'cancelled' || $access->settings->cancelledInShop($order->status, $order->paymentStatus);

        return Observation::present(OrderFields::sent($meta, $this->lines[$identity->hash()] ?? null, $cancelled));
    }

    private function access(string $connectionId, string $environment): OrderAccess
    {
        $access = ($this->access)($connectionId);

        return $access->scope->environment === $environment ? $access : throw new \InvalidArgumentException('The connection belongs to another environment.');
    }

    /** @param array<string, mixed> $order */
    private function remember(EntityIdentity $identity, array $order): void
    {
        if (is_array($order['lines'] ?? null)) {
            $this->lines[$identity->hash()] = $order['lines'];
        }
    }

    /** @return array<string, mixed> */
    private function metadata(EntityIdentity $identity): array
    {
        return (array) ($this->references->reverseMany(DolibarrConnector::ID, OrderExporter::ENTITY, [$identity->stableId], $identity->connectionId, $identity->environment)[0] ?? null)?->metadata;
    }

    /** @param array<string, mixed> $order */
    private function shipments(DolibarrClient $client, array $order, string $id): bool|Unavailable
    {
        if (OrderFields::status($order) === 2) {
            return true;
        }

        try {
            $rows = $client->get("orders/{$id}/shipment")->data;
        } catch (DolibarrException $e) {
            // The order was just read, so this is Dolibarr's answer for none.
            return $e->errorCode === 'NOT_FOUND' ? false : new Unavailable(self::reason($e));
        }

        return is_array($rows) ? $rows !== [] : new Unavailable(Unavailable::INVALID_ANSWER);
    }

    /**
     * Dolibarr has no order with this id. It is deleted only when the same key still sees another order of this shop:
     * a connection moved to another Dolibarr, entity or path does not know the id either.
     */
    private function notFound(DolibarrClient $client, OrderAccess $access, EntityIdentity $identity): Observation
    {
        $prefix = OrderLineBuilder::refExt($access->scope, '');

        try {
            $rows = $client->get('orders', ['sqlfilters' => Sqlfilter::criterion('t.ref_ext', 'like', $prefix . '%'), 'limit' => 1])->data;
        } catch (DolibarrException $e) {
            return Observation::unavailable($e->errorCode === 'NOT_FOUND' ? Unavailable::NOT_FOUND : self::reason($e));
        }

        $row = is_array($rows) ? ($rows[0] ?? null) : null;
        $seen = is_array($row) && str_starts_with((string) ($row['ref_ext'] ?? ''), $prefix) && is_numeric($row['id'] ?? null) && (string) $row['id'] !== $identity->stableId;

        return $seen ? Observation::deleted(DeletionEvidence::notFoundById("GET orders showed order {$row['id']} of this shop"))
            : Observation::unavailable(Unavailable::NOT_FOUND);
    }

    private static function reason(DolibarrException $e): string
    {
        return match ($e->errorCode) {
            'PERMISSION_DENIED' => Unavailable::FORBIDDEN,
            'TIMEOUT' => Unavailable::TIMEOUT,
            'CONNECTION_UNREACHABLE' => Unavailable::OUTAGE,
            'RATE_LIMITED' => Unavailable::RATE_LIMITED,
            'INVALID_RESPONSE' => Unavailable::INVALID_ANSWER,
            // A 502 to 504 is an outage; a rejected key or a switched-off module says nothing about one order.
            default => $e->serviceDown() ? Unavailable::OUTAGE : Unavailable::ERROR,
        };
    }
}
