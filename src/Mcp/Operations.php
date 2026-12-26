<?php

namespace Elcreator\aDolibarr\Mcp;

use Elcreator\aDolibarr\aDolibarrServiceProvider;
use Elcreator\aDolibarr\Connection\DolibarrConnector;
use Elcreator\aDolibarr\Dolibarr\DolibarrClient;
use Elcreator\aDolibarr\Dolibarr\DolibarrException;
use Elcreator\aDolibarr\Dolibarr\Sqlfilter;
use Elcreator\aDolibarr\KernelSupport;
use Elcreator\aDolibarr\Orders\ADolibarrSubscriber;
use Elcreator\aDolibarr\Orders\LineBaseline;
use Elcreator\aDolibarr\Orders\OrderExporter;
use Elcreator\aDolibarr\Orders\OrderExportSettings;
use Elcreator\aDolibarr\Capabilities\DolibarrCapabilities;
use Elcreator\aDolibarr\Invoices\InvoiceGate;
use Elcreator\aDolibarr\Invoices\InvoiceStore;
use Elcreator\aDolibarr\Invoices\InvoiceTracer;
use Elcreator\aDolibarr\Reconciliation\OrderAccess;
use Elcreator\aDolibarr\Reconciliation\OrderReconciliation;
use Elcreator\aDolibarr\Sync\MappingValueCheck;
use Elcreator\aDolibarr\Support\DolibarrDay;
use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aFina\Capabilities\CapabilityRegistry;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Delivery\DeliveryException;
use Elcreator\aFina\Delivery\DeliveryFilter;
use Elcreator\aFina\Delivery\DeliveryOperations;
use Elcreator\aFina\Delivery\DeliveryPark;
use Elcreator\aFina\Delivery\DeliveryQueries;
use Elcreator\aFina\Delivery\DeliveryRecord;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Delivery\Remedy;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\Events\PaymentCaptured;
use Elcreator\aFina\Finance\Payments\PaymentQueries;
use Elcreator\aFina\Finance\Payments\PaymentRecord;
use Elcreator\aFina\Mappings\MappingQuery;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\Operations as AfinaOperations;
use Elcreator\aFina\Admin\WriteGate;
use Elcreator\aFina\Reconciliation\ReconciliationException;
use Elcreator\aFina\References\ExternalReference;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Container\Container;

/**
 * What every aDolibarr MCP tool does, as plain methods, following aFina's Admin\Operations: free of
 * Laravel MCP and eMCP, so permissions, limits and the shape of every answer run in the ordinary
 * test suite. Every method checks the manager's aFina permission itself and answers from an
 * allowlist: no API key, connection config, raw Dolibarr bodies, delivery error texts, receipts
 * or customer data. A failure is told by its code and the translated remedy; only the reason of a
 * parked delivery, which aDolibarr writes without customer data, is passed on as aFina shows it.
 */
final class Operations
{
    public const LOOKUP_LIMIT = 10;

    public const LOOKUP_TYPES = ['product', 'thirdparty', 'bank_account', 'payment_type', 'shipping_method', 'warehouse'];

    /** The Dolibarr list each mapping domain takes its value from (adolibarr.lookup type); null: none, a number or a treatment. */
    public const DOMAIN_LOOKUP = MappingValueCheck::DOMAIN_LOOKUP;

    /** Dolibarr sales order statuses (Commande::STATUS_*). */
    private const ORDER_STATUSES = [-1 => 'canceled', 0 => 'draft', 1 => 'validated', 2 => 'shipment_in_progress', 3 => 'closed'];

    /** `[domain:key]` that the subscriber appends when a mapping is missing. */
    private const MAPPING_KEY = '/\[([a-z][a-z0-9_]{0,63}):([^\]\s]{1,191})\]/';

    private const ORDER_ID = '/^[A-Za-z0-9_-]{1,64}$/D';

    /** @param WriteGate|null $gate the channel's extra condition for changes (the eMCP write gate for the tools) */
    public function __construct(private Container $app, private Access $access, private ?WriteGate $gate = null)
    {
    }

    /** Changes with the package version, so connected clients re-read the tool definitions after an update. */
    public static function revision(): string
    {
        return 'adolibarr-' . aDolibarrServiceProvider::VERSION;
    }

    // ---------------------------------------------------------------- reads

    /** @param array<string, mixed> $a */
    public function status(array $a): array
    {
        $this->access->require(Permissions::VIEW);
        $connection = $this->connection($a);
        $consumer = ADolibarrSubscriber::consumerId($connection->id(), $connection->environment());
        $settings = $this->settings($connection);
        $kernel = KernelSupport::of($this->app);
        $supported = $kernel->supported();

        return [
            'kernel' => ['supported' => $supported, 'minimum' => KernelSupport::MINIMUM, 'missing' => $kernel->missing()],
            'connection' => $this->connectionView($connection) + [
                'key_source' => ($connection->config()['api_key_env'] ?? '') !== '' ? 'environment' : 'stored',
                'site' => SyncScope::forConnection($connection, $this->config())->site,
                // Null: not set, see docs/configuration.md#time-zone-of-dolibarr.
                'time_zone' => DolibarrDay::zone($connection->config()),
            ],
            'dolibarr' => $this->health($connection),
            'consumer' => [
                'id' => $consumer,
                'registered' => in_array($consumer, $this->app->make(SubscriptionRegistry::class)->consumers(), true),
                // An aFina too old for the read APIs has none of this to tell.
                'pause' => $supported ? $this->pause($consumer) : null,
                'deliveries' => $supported ? $this->deliveries($consumer)->statusCounts($consumer) : null,
            ],
            'export' => [
                'export_on' => $settings->exportOn,
                'export_on_kinds' => $settings->exportOnKinds,
                'paid_statuses' => $settings->paidStatuses,
                'auto_validate' => $settings->autoValidate,
                'unmapped_line' => $settings->unmappedLine,
                'total_mismatch' => $settings->totalMismatch,
                'tax_mode' => $settings->taxMode,
                'prices_include_tax' => $settings->pricesIncludeTax,
                'currency' => $settings->mainCurrency ?? 'read from Dolibarr',
                'voucher_skus' => $settings->voucherSkus,
                'cancel_on_refund' => $this->cancellation($settings, $consumer),
            ],
        ];
    }

    /** @param array<string, mixed> $a */
    public function unmapped(array $a): array
    {
        $this->access->require(Permissions::VIEW);
        $this->requireKernel();
        $connection = $this->connection($a);
        $mappings = $this->app->make(MappingRepository::class);
        $consumer = ADolibarrSubscriber::consumerId($connection->id(), $connection->environment());
        $rows = $this->deliveries($consumer)->list(new DeliveryFilter(consumerId: $consumer, statuses: [DeliveryStatus::DEAD, DeliveryStatus::RETRY],
            errorContains: '[', withPayload: true), DeliveryQueries::MAX_LIMIT);
        $missing = [];

        foreach ($rows as $row) {
            if (preg_match_all(self::MAPPING_KEY, $row->error, $m, PREG_SET_ORDER) < 1) {
                continue;
            }

            foreach ($m as [, $domain, $key]) {
                if (!array_key_exists($domain, self::DOMAIN_LOOKUP)) {
                    continue;
                }

                $slot = $domain . ':' . $key;
                $missing[$slot] ??= [
                    'domain' => $domain,
                    'key' => $key,
                    'error_code' => $row->errorCode,
                    'lookup' => self::DOMAIN_LOOKUP[$domain],
                    'mapped_now' => $mappings->resolve(new MappingQuery($domain, $key, $connection->id(), $connection->environment())) !== null,
                    'deliveries' => ['dead' => 0, 'retry' => 0],
                    'orders' => [],
                    'sample_deliveries' => [],
                ];
                $missing[$slot]['deliveries'][$row->status === DeliveryStatus::DEAD ? 'dead' : 'retry']++;
                $missing[$slot]['orders'] = array_slice(array_values(array_unique([...$missing[$slot]['orders'], ...self::orders($row->payload)])), 0, 5);

                if (count($missing[$slot]['sample_deliveries']) < 5) {
                    $missing[$slot]['sample_deliveries'][] = $row->id;
                }
            }
        }

        return [
            'connection_id' => $connection->id(),
            'environment' => $connection->environment(),
            'missing' => array_values($missing),
            'hint' => $missing === [] ? 'No delivery of this connection waits for a mapping.'
                : 'Find the Dolibarr value with adolibarr.lookup (type as in lookup), ask the owner to confirm it, then adolibarr.mapping.save.',
        ];
    }

    /** @param array<string, mixed> $a */
    public function lookup(array $a): array
    {
        $this->access->require(Permissions::VIEW);
        $type = $this->required($a, 'type', 32);

        if (!in_array($type, self::LOOKUP_TYPES, true)) {
            throw AdminFailure::invalid('type', 'The type is one of ' . implode(', ', self::LOOKUP_TYPES) . '.');
        }

        $query = $this->text($a, 'query', 64);

        if (preg_match('/[\'"\\\\\x00-\x1f%]/', $query) === 1) {
            throw AdminFailure::invalid('query', 'The query cannot contain quotes, backslashes, % or control characters.');
        }

        $limit = $this->int($a, 'limit', self::LOOKUP_LIMIT, 1, self::LOOKUP_LIMIT);
        $connection = $this->connection($a);
        $client = $this->client($connection);

        try {
            $rows = match ($type) {
                'product' => $this->search($client, 'products', ['t.ref', 't.label'], $query, $limit),
                'thirdparty' => $this->search($client, 'thirdparties', ['t.nom', 't.code_client'], $query, $limit),
                'bank_account' => $this->search($client, 'bankaccounts', ['t.ref', 't.label'], $query, $limit),
                'warehouse' => $this->search($client, 'warehouses', ['t.ref'], $query, $limit),
                'payment_type' => $this->dictionary($client, 'setup/dictionary/payment_types', $query),
                'shipping_method' => $this->dictionary($client, 'setup/dictionary/shipping_methods', $query),
            };
        } catch (DolibarrException $e) {
            throw $this->dolibarrFailure($e);
        }

        $rows = array_slice(array_values(array_filter($rows, static fn ($row) => is_array($row) && is_numeric($row['id'] ?? null))), 0, $limit);
        $customers = $type === 'thirdparty' ? $this->shopCustomers($connection, array_map(static fn (array $row) => (string) (int) $row['id'], $rows)) : [];
        $items = array_map(static fn (array $row) => self::item($type, $row, in_array((string) (int) $row['id'], $customers, true)), $rows);

        return ['connection_id' => $connection->id(), 'type' => $type, 'query' => $query, 'items' => $items, 'limit' => $limit];
    }

    /** @param array<string, mixed> $a */
    public function order(array $a): array
    {
        $this->access->require(Permissions::VIEW);
        $this->requireKernel();
        $orderId = $this->orderId($a);
        $connection = $this->connection($a);
        $scope = SyncScope::forConnection($connection, $this->config());
        $binding = $this->app->make(ExternalReferenceRepository::class)->find($scope->reference(OrderExporter::ENTITY, 'order', $orderId));
        $consumer = ADolibarrSubscriber::consumerId($connection->id(), $connection->environment());
        $deliveries = array_map(fn (DeliveryRecord $row) => $this->deliveryView($row, $orderId), $this->orderDeliveries($connection, $orderId, 10));
        $pause = $this->pause($consumer);
        $export = null;
        $remote = null;
        $lineCheck = null;

        if ($binding !== null) {
            $meta = (array) $binding->metadata;
            $export = [
                'dolibarr_order_id' => (int) $binding->externalId,
                'ref' => (string) ($meta['ref'] ?? '') ?: null,
                'state' => (string) ($meta['state'] ?? ''),
                'conflict' => isset($meta['conflict']) ? (string) $meta['conflict'] : null,
                'verified' => ($meta['verified'] ?? false) === true,
                'adopted' => ($meta['adopted'] ?? false) === true,
            ];

            if (!array_key_exists('remote', $a) || filter_var($a['remote'], FILTER_VALIDATE_BOOLEAN)) {
                [$remote, $lines] = $this->remoteOrder($connection, (int) $binding->externalId);
                // Also for a completed export, which a replay never reads again.
                $lineCheck = $lines === null ? null : LineBaseline::fromMetadata($meta)?->compare($lines)->toArray();
            }
        }

        return [
            'order' => $orderId,
            'connection_id' => $connection->id(),
            'state' => self::summary($export, $deliveries, $pause['paused']),
            // While paused, the next probe decides when the export runs, not the delivery's own next_at.
            'pause' => $pause['paused'] ? $pause : null,
            'export' => $export,
            'dolibarr' => $remote,
            'line_check' => $lineCheck,
            'reconciliation' => $this->reconciliation($connection)?->view($orderId),
            'invoices' => $this->invoices($connection, $orderId, (string) ($binding?->metadata['commerce_source'] ?? '')),
            'deliveries' => $deliveries,
        ];
    }

    /**
     * Reads the Dolibarr order of one completed export now and has aFina compare it, also when nothing is known to be
     * wrong. Nothing is written to Dolibarr; a difference opens a review in aFina, and a repaired one closes it.
     *
     * @param array<string, mixed> $a
     */
    public function orderRecheck(array $a): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $this->requireKernel();
        $orderId = $this->orderId($a);
        $connection = $this->connection($a);

        if (!in_array($connection->status(), OrderAccess::ACTIVE, true)) {
            throw AdminFailure::conflict('The Dolibarr connection is not active, so its orders are not read.');
        }

        try {
            $result = $this->reconciliation($connection)?->recheck($orderId);
        } catch (ReconciliationException $e) {
            throw AdminFailure::conflict($e->getMessage());
        }

        if ($result === null) {
            throw AdminFailure::notFound("Order {$orderId} has no completed export on this connection.");
        }

        return ['order' => $orderId, 'connection_id' => $connection->id(), 'outcome' => $result->outcome, 'reconciliation' => OrderReconciliation::describe($result->record)];
    }

    // ---------------------------------------------------------------- writes

    /**
     * Saves a mapping of a Dolibarr connection through aFina (revision check, audit, requeue): the
     * connection's consumer redelivers its dead deliveries that failed on exactly this key.
     *
     * @param array<string, mixed> $a
     */
    public function mappingSave(array $a): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $connection = $this->connection($a);
        $domain = $this->required($a, 'domain', 64);

        if (!array_key_exists($domain, self::DOMAIN_LOOKUP)) {
            throw AdminFailure::invalid('domain', 'aDolibarr reads the mapping domains ' . implode(', ', array_keys(self::DOMAIN_LOOKUP)) . '.');
        }

        // aFina checks the value with DolibarrConnector::validateMapping(), as for the manager form.
        $saved = (new AfinaOperations($this->app, $this->access, $this->gate))->mappingSave([
            'connection' => $connection->id(),
            'domain' => $domain,
            'key' => $a['key'] ?? null,
            'value' => $a['value'] ?? null,
            'json' => filter_var($a['json'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'expected_revision' => $a['expected_revision'] ?? null,
            'reason' => $a['reason'] ?? null,
        ]);

        return ['connection_id' => $connection->id()] + $saved;
    }

    /**
     * Redelivers the latest dead delivery of an order to this connection's consumer. Anything
     * else (waiting, exported, awaiting payment) is answered as it is, without acting.
     *
     * @param array<string, mixed> $a
     */
    public function exportRetry(array $a): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $this->requireKernel();
        $orderId = $this->orderId($a);
        $connection = $this->connection($a);
        $reason = $this->text($a, 'reason', 500);

        if ($reason === '') {
            throw AdminFailure::invalid('reason', 'A reason is required: say why, in the owner\'s words; it is kept in the audit trail.');
        }

        // Only the export is retried here; a cancellation is left to the operator.
        $rows = $this->orderDeliveries($connection, $orderId, 50, false);

        if ($rows === []) {
            throw AdminFailure::notFound("No payment of order {$orderId} has reached aDolibarr on this connection.");
        }

        $dead = array_values(array_filter($rows, static fn (DeliveryRecord $row) => $row->status === DeliveryStatus::DEAD));

        if ($dead === []) {
            $latest = $this->deliveryView($rows[0], $orderId);

            throw AdminFailure::conflict("Order {$orderId} has no dead delivery to retry; the latest is {$latest['status']}.", ['delivery' => $latest]);
        }

        $id = $dead[0]->id;

        try {
            $this->app->make(DeliveryOperations::class)->redeliver($id, $this->access->actorId(), $reason);
        } catch (DeliveryException $e) {
            throw AdminFailure::conflict($e->getMessage());
        } catch (\InvalidArgumentException $e) {
            throw AdminFailure::invalid('reason', $e->getMessage());
        }

        return ['order' => $orderId, 'connection_id' => $connection->id(), 'delivery' => $id, 'previous_error_code' => $dead[0]->errorCode,
            'status' => DeliveryStatus::QUEUED];
    }

    // ---------------------------------------------------------------- helpers

    /** The Dolibarr connection named by `connection`, or the only one. */
    private function connection(array $a): Connection
    {
        $repository = $this->app->make(ConnectionRepository::class);
        $reference = $this->text($a, 'connection', 64);
        $all = $repository->list(DolibarrConnector::ID);
        $candidates = static fn () => array_map(static fn (Connection $c) => ['id' => $c->id(), 'title' => 'dolibarr ' . $c->environment() . ' ' . $c->accountKey()], array_slice($all, 0, 10));

        if ($reference === '') {
            return match (count($all)) {
                0 => throw AdminFailure::notFound('No Dolibarr connection is set up; the owner creates one on the aFina connections page.'),
                1 => $all[0],
                default => throw new AdminFailure('ambiguous', 'Several Dolibarr connections exist; pass connection.', 409, ['candidates' => $candidates()]),
            };
        }

        try {
            $connection = $repository->get($reference);
        } catch (ConnectionException) {
            try {
                $connection = $repository->getByPublicId($reference);
            } catch (ConnectionException) {
                $connection = null;
            }
        }

        if ($connection === null || $connection->provider() !== DolibarrConnector::ID) {
            throw AdminFailure::notFound('No Dolibarr connection has this id.', ['candidates' => $candidates()]);
        }

        return $connection;
    }

    /** @return array<string, mixed> */
    private function connectionView(Connection $connection): array
    {
        return [
            'id' => $connection->id(),
            'environment' => $connection->environment(),
            'account' => $connection->accountKey(),
            'status' => $connection->status(),
            'has_credentials' => $connection->hasCredentials() || ($connection->config()['api_key_env'] ?? '') !== '',
        ];
    }

    /** "Test connection", reduced to version, features and the access per domain. */
    private function health(Connection $connection): array
    {
        try {
            $report = $this->app->make(DolibarrConnector::class)->health($connection);
        } catch (\Throwable $e) {
            return ['reachable' => false, 'error' => (new \ReflectionClass($e))->getShortName()];
        }

        $status = null;
        $access = [];
        $settings = null;
        $zone = null;

        foreach ((array) ($report['steps'] ?? []) as $step) {
            $view = ['status' => (string) $step['status'], 'code' => $step['code'] ?? null, 'remedy' => self::remedy($step['code'] ?? null)];

            if ($step['id'] === 'settings') {
                $settings = $view;
            } elseif ($step['id'] === 'status') {
                $status = $view;
            } elseif ($step['id'] === DolibarrDay::FIELD) {
                $zone = ['remedy' => Remedy::text('aDolibarr::global.health_time_zone')] + $view;
            } elseif (str_starts_with((string) $step['id'], 'probe:')) {
                $domain = (string) ($step['replace']['domain'] ?? explode(':', (string) $step['id'])[1]);
                // A domain fails when any of its probes fails.
                $access[$domain] = ($access[$domain]['status'] ?? 'ok') === 'fail' ? $access[$domain] : $view;
            }
        }

        return [
            'status' => (string) ($report['status'] ?? 'error'),
            'reachable' => $status !== null && $status['code'] !== 'CONNECTION_UNREACHABLE' && $status['code'] !== 'TIMEOUT' && $status['code'] !== 'TLS_ERROR',
            'version' => $report['dolibarr_version'] ?? null,
            'features' => array_filter((array) ($report['features'] ?? []), 'is_bool'),
            'settings' => $settings,
            // Null when the time zone of Dolibarr is set.
            'time_zone_missing' => $zone,
            'api' => $status,
            'access' => $access,
            'duration_ms' => (int) ($report['duration_ms'] ?? 0),
        ];
    }

    /**
     * Up to $limit rows whose fields contain the query. Dolibarr answers an empty list with 404.
     *
     * @param list<string> $fields
     * @return list<mixed>
     */
    private function search(DolibarrClient $client, string $path, array $fields, string $query, int $limit): array
    {
        $params = ['limit' => $limit];

        if ($query !== '') {
            $params['sqlfilters'] = implode(' or ', array_map(static fn (string $f) => Sqlfilter::criterion($f, 'like', '%' . $query . '%'), $fields));
        }

        try {
            $data = $client->get($path, $params)->data;
        } catch (DolibarrException $e) {
            if ($e->errorCode === 'NOT_FOUND') {
                return [];
            }

            throw $e;
        }

        return is_array($data) ? array_values($data) : [];
    }

    /** @return list<mixed> dictionary entries whose code or label contains the query */
    private function dictionary(DolibarrClient $client, string $path, string $query): array
    {
        try {
            $data = $client->get($path, ['limit' => 100])->data;
        } catch (DolibarrException $e) {
            if ($e->errorCode === 'NOT_FOUND') {
                return [];
            }

            throw $e;
        }

        return array_values(array_filter(is_array($data) ? $data : [], static fn ($row) => is_array($row)
            && ($query === '' || stripos((string) ($row['code'] ?? ''), $query) !== false || stripos((string) ($row['label'] ?? ''), $query) !== false)));
    }

    /**
     * Thirdparties of this connection that stand for a shop customer: created or adopted by the
     * customer sync. An adopted one carries no `evo:` ref_ext in Dolibarr.
     *
     * @param list<string> $ids
     * @return list<string>
     */
    private function shopCustomers(Connection $connection, array $ids): array
    {
        return $ids === [] ? [] : array_map(static fn (ExternalReference $ref) => $ref->externalId, $this->app->make(ExternalReferenceRepository::class)
            ->reverseMany(DolibarrConnector::ID, 'customer', $ids, $connection->id(), $connection->environment()));
    }

    /**
     * id, ref and label only. A thirdparty that stands for a shop customer, or a private person,
     * keeps its name back: it is customer data.
     *
     * @param array<string, mixed> $row
     */
    private static function item(string $type, array $row, bool $shopCustomer = false): array
    {
        $item = ['id' => (int) $row['id'], 'ref' => null, 'label' => null];

        switch ($type) {
            case 'thirdparty':
                $private = $shopCustomer || str_starts_with((string) ($row['ref_ext'] ?? ''), 'evo:') || (string) ($row['typent_code'] ?? '') === 'TE_PRIVATE';
                $item['ref'] = self::scalar($row['code_client'] ?? null);
                $item['label'] = $private ? null : self::scalar($row['name'] ?? null);
                $item['private'] = $private;
                break;
            case 'payment_type':
            case 'shipping_method':
                $item['ref'] = self::scalar($row['code'] ?? null);
                $item['label'] = self::scalar($row['label'] ?? null);
                break;
            default:
                $item['ref'] = self::scalar($row['ref'] ?? null);
                $item['label'] = self::scalar($row['label'] ?? null);
        }

        return $item;
    }

    /**
     * Status, ref and totals of the Dolibarr order, nothing about the customer; and its lines for
     * the comparison, null when it was not read.
     *
     * @return array{array<string, mixed>, ?array<mixed>}
     */
    private function remoteOrder(Connection $connection, int $id): array
    {
        try {
            $order = $this->client($connection)->get("orders/{$id}")->data;
        } catch (DolibarrException $e) {
            return [['error_code' => $e->errorCode, 'remedy' => self::remedy($e->errorCode)], null];
        }

        if (!is_array($order)) {
            return [['error_code' => 'INVALID_RESPONSE', 'remedy' => self::remedy('INVALID_RESPONSE')], null];
        }

        $status = (int) ($order['statut'] ?? $order['status'] ?? 0);
        $lines = is_array($order['lines'] ?? null) ? $order['lines'] : null;

        return [[
            'id' => $id,
            'ref' => self::scalar($order['ref'] ?? null),
            'status' => $status,
            'status_label' => self::ORDER_STATUSES[$status] ?? 'unknown',
            'total_ht' => self::scalar($order['total_ht'] ?? null),
            'total_tva' => self::scalar($order['total_tva'] ?? null),
            'total_ttc' => self::scalar($order['total_ttc'] ?? null),
            'lines' => $lines === null ? null : count($lines),
        ], $lines];
    }

    /**
     * This consumer's deliveries of an order, newest first: the captures of its payments (export)
     * and, with $cancels, its OrderUpdated events (cancellation). Captures are found through the
     * order's payments, as afina.delivery.list does, and kept when their allocations name the order.
     *
     * @return list<DeliveryRecord>
     */
    private function orderDeliveries(Connection $connection, string $orderId, int $limit, bool $cancels = true): array
    {
        $consumer = ADolibarrSubscriber::consumerId($connection->id(), $connection->environment());
        $deliveries = $this->deliveries($consumer);
        $payments = $this->paymentIds($orderId, $connection->environment());
        $rows = [];

        if ($payments !== []) {
            $captures = $deliveries->list(new DeliveryFilter(consumerId: $consumer, eventType: PaymentCaptured::TYPE, entityType: PaymentCaptured::ENTITY,
                entityIds: $payments, withPayload: true), 200);
            // Already matched through the order's payments: one whose payload names no order (a policy without the
            // order link, an unreadable event) stays, so its failure is seen.
            $rows = array_values(array_filter($captures, static fn (DeliveryRecord $row) => ($orders = self::orders($row->payload)) === []
                || in_array($orderId, $orders, true)));
        }

        if ($cancels) {
            // An order event names the shop order itself as its source entity.
            $rows = [...$rows, ...$deliveries->list(new DeliveryFilter(consumerId: $consumer, eventType: ADolibarrSubscriber::ORDER_UPDATED,
                exceptSource: ADolibarrSubscriber::SOURCE, entityType: 'order', entityIds: [$orderId]), $limit)];
            $at = static fn (DeliveryRecord $row) => [$row->updatedAt?->format('Y-m-d H:i:s.u') ?? '', $row->createdAt?->format('Y-m-d H:i:s.u') ?? ''];
            usort($rows, static fn (DeliveryRecord $a, DeliveryRecord $b) => $at($b) <=> $at($a));
        }

        return array_slice($rows, 0, $limit);
    }

    /** @return list<string> the ids of the order's payments in the environment, the subject of their captures */
    private function paymentIds(string $orderId, string $environment): array
    {
        $queries = $this->app->make(PaymentQueries::class);
        $ids = [];

        for ($offset = 0; ; $offset += PaymentQueries::MAX_LIMIT) {
            $page = $queries->forOrder($orderId, $environment, limit: PaymentQueries::MAX_LIMIT, offset: $offset);
            $ids = [...$ids, ...array_map(static fn (PaymentRecord $payment) => $payment->id, $page)];

            if (count($page) < PaymentQueries::MAX_LIMIT) {
                return $ids;
            }
        }
    }

    /**
     * The kernel's delivery reads, with payloads as this consumer gets them. The container's Minimiser may have
     * been built before this consumer's policy was installed, or the connection is not registered now (paused),
     * so the policy is taken from the config as register() leaves it.
     */
    private function deliveries(string $consumer): DeliveryQueries
    {
        $minimisation = $this->app->bound('config') ? (array) $this->app['config']->get('cms.settings.aFina.minimisation', []) : [];

        return new DeliveryQueries(Minimiser::fromConfig(ADolibarrSubscriber::minimisationFor($minimisation, $consumer)));
    }

    /**
     * One delivery: status, error code, translated remedy and the mapping it waits for, and aFina's
     * park of a parked one; never the error text.
     */
    private function deliveryView(DeliveryRecord $row, string $orderId): array
    {
        $code = $row->errorCode;
        $remedy = $row->remedy !== '' ? Remedy::text($row->remedy) : (self::remedy($code) ?? '');

        // One park code for both; the remedy follows the shop ledger delivery as it is now, not as it was when parked.
        if ($row->status === DeliveryStatus::PARKED && $code === ADolibarrSubscriber::AWAITING_PAYMENT_RECORD) {
            $dead = ADolibarrSubscriber::shopLedgerStatus($row->eventId, $this->deliveries($row->consumerId)) === DeliveryStatus::DEAD;
            $remedy = self::remedy($dead ? 'AWAITING_PAYMENT_RECORD_LEDGER_DEAD' : ADolibarrSubscriber::AWAITING_PAYMENT_RECORD) ?? $remedy;
        }

        $receipt = $row->receipt;
        $outcome = null;

        foreach ([...(array) ($receipt['exports'] ?? []), $receipt['cancel'] ?? null] as $export) {
            if (is_array($export) && (string) ($export['order_id'] ?? '') === $orderId) {
                $outcome = array_intersect_key($export, array_flip(['state', 'outcome', 'skipped', 'dolibarr_order_id', 'ref']));
            }
        }

        // A skipped order change (not a cancellation) says so without an order id.
        if ($outcome === null && is_array($receipt) && isset($receipt['skipped']) && is_string($receipt['skipped'])) {
            $outcome = ['skipped' => $receipt['skipped']];
        }

        return [
            'id' => $row->id,
            'event' => $row->eventId,
            'kind' => $row->eventType === ADolibarrSubscriber::ORDER_UPDATED ? 'cancel' : 'export',
            'status' => $row->status,
            'attempts' => $row->attempts,
            'error_code' => $row->status === DeliveryStatus::SUCCEEDED ? null : $code,
            'mapping' => preg_match(self::MAPPING_KEY, $row->error, $m) === 1 ? ['domain' => $m[1], 'key' => $m[2]] : null,
            'remedy' => $remedy === '' || Remedy::isKey($remedy) ? null : $remedy,
            'outcome' => $outcome,
            // For a parked delivery: its next check, sooner when an awaited event wakes it.
            'next_at' => self::time($row->nextAt),
            // Kept on one that went dead as PARKED_EXPIRED too.
            'park' => $row->park !== null && ($row->status === DeliveryStatus::PARKED || $code === 'PARKED_EXPIRED') ? self::parkView($row->park) : null,
        ];
    }

    /**
     * What aFina shows of a park: code, reason, subjects (`source/entity_type/entity_id`), since, until and rechecks.
     *
     * @return array{code: string, reason: string, waits_for: list<string>, since: ?string, until: ?string, rechecks: int}
     */
    private static function parkView(DeliveryPark $park): array
    {
        return [
            'code' => $park->code,
            'reason' => $park->reason,
            'waits_for' => array_map(static fn (Subject $subject) => $subject->key(), $park->waitsFor),
            'since' => self::time($park->since),
            'until' => self::time($park->until),
            'rechecks' => $park->rechecks,
        ];
    }

    /**
     * Pause state of the consumer: paused while aFina found Dolibarr down, with the reason code,
     * since when, the next probe and the waits in a row. No error text.
     *
     * @return array{paused: bool, reason: string|null, paused_at: string|null, next_probe_at: string|null, waits: int}
     */
    private function pause(string $consumer): array
    {
        $pause = $this->deliveries($consumer)->pause($consumer);

        return [
            'paused' => $pause->paused,
            'reason' => $pause->reason,
            'paused_at' => self::time($pause->pausedAt),
            'next_probe_at' => self::time($pause->nextProbeAt),
            'waits' => $pause->waits,
        ];
    }

    /** UTC with milliseconds, as aFina's tools show times. */
    private static function time(?\DateTimeImmutable $time): ?string
    {
        return $time?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    /** @param list<array<string, mixed>> $deliveries newest first */
    private static function summary(?array $export, array $deliveries, bool $paused = false): string
    {
        if ($export !== null && $export['state'] === 'conflict') {
            return 'conflict';
        }

        if ($export !== null && $export['state'] === 'cancelled') {
            return 'cancelled';
        }

        if ($export !== null && $export['verified']) {
            return 'exported';
        }

        // A newer order change that is no cancellation says nothing about where the order stands.
        $telling = array_values(array_filter($deliveries, static fn (array $d) => !($d['kind'] === 'cancel' && $d['status'] === DeliveryStatus::SUCCEEDED
            && isset($d['outcome']['skipped']) && !isset($d['outcome']['state']))));
        $latest = $telling[0] ?? $deliveries[0] ?? null;

        return match (true) {
            $latest === null => $export === null ? 'not_seen' : 'exporting',
            // A park waits for the shop, not for Dolibarr, whether or not the consumer is paused.
            $latest['status'] === DeliveryStatus::PARKED => $latest['error_code'] === ADolibarrSubscriber::AWAITING_PAYMENT_RECORD ? 'awaiting_payment_record' : 'parked',
            $paused && in_array($latest['status'], DeliveryStatus::DUE, true) => 'paused',
            in_array($latest['status'], [DeliveryStatus::DEAD, DeliveryStatus::RETRY], true) => $latest['status'] === DeliveryStatus::DEAD ? 'failed' : 'retrying',
            in_array($latest['status'], [DeliveryStatus::QUEUED, DeliveryStatus::RUNNING], true) => 'pending',
            ($latest['outcome']['skipped'] ?? null) === OrderExporter::AWAITING_FULL_PAYMENT => OrderExporter::AWAITING_FULL_PAYMENT,
            ($latest['outcome']['state'] ?? null) === 'skipped' => 'skipped',
            default => $latest['status'],
        };
    }

    /**
     * @param array<string, mixed>|null $payload a PaymentCaptured payload as the consumer's policy shows it
     * @return list<string> order ids its allocations name
     */
    private static function orders(?array $payload): array
    {
        return array_values(array_unique(array_filter(array_map(
            static fn ($a) => is_array($a) ? (string) ($a['order_local_id'] ?? '') : '',
            is_array($payload['allocations'] ?? null) ? $payload['allocations'] : [],
        ), static fn (string $id) => $id !== '')));
    }

    /** The translated operator message of an aDolibarr error code; null when there is none. */
    private static function remedy(?string $code): ?string
    {
        if ($code === null || $code === '') {
            return null;
        }

        $key = 'aDolibarr::global.error_' . strtolower($code);
        $text = Remedy::text($key);

        return $text === $key ? null : $text;
    }

    /** Whether the export cancels refunded orders, and why not when it does not. */
    private function cancellation(OrderExportSettings $settings, string $consumer): array
    {
        $minimisation = $this->app->bound('config') ? (array) $this->app['config']->get('cms.settings.aFina.minimisation', []) : [];
        $off = match (true) {
            !$settings->cancelOnRefund => 'cancellation off: sales_order.cancel_on_refund is false',
            !ADolibarrSubscriber::policyCarriesStatuses($minimisation, $consumer) => ADolibarrSubscriber::CANCEL_OFF_POLICY,
            default => null,
        };

        return ['enabled' => $off === null, 'off_reason' => $off, 'cancel_statuses' => $settings->cancelStatuses, 'refunded_statuses' => $settings->refundedStatuses];
    }

    private function dolibarrFailure(DolibarrException $e): AdminFailure
    {
        return new AdminFailure('adolibarr.dolibarr_error', "Dolibarr refused the lookup ({$e->errorCode}).", 502,
            ['dolibarr_code' => $e->errorCode, 'remedy' => self::remedy($e->errorCode)]);
    }

    /**
     * The invoices found for the order as stored (no request), and why aDolibarr would not create one: it never does
     * for an order aFina gave to another service. null before the first trace.
     *
     * @return array<string, mixed>|null
     */
    private function invoices(Connection $connection, string $orderId, string $source): ?array
    {
        if (!InvoiceStore::installed()) {
            return null;
        }

        $view = (new InvoiceStore())->view($connection->id(), $connection->environment(), $orderId);
        $gate = InvoiceGate::declared(
            DolibarrCapabilities::available() && $this->app->bound(CapabilityRegistry::class) ? $this->app->make(CapabilityRegistry::class) : null,
            ($this->config()['invoices']['create'] ?? false) === true,
            InvoiceTracer::issuer($this->app),
        );

        return $view === null ? null : $view + ['creation_refused' => $gate->refusals($connection->environment(), $source, $orderId)];
    }

    /** null on an aFina without reconciliation. */
    private function reconciliation(Connection $connection): ?OrderReconciliation
    {
        return OrderReconciliation::make($this->app, OrderAccess::forConnection($connection, $this->app, $this->config()));
    }

    private function client(Connection $connection): DolibarrClient
    {
        return $this->app->make(DolibarrConnector::class)->client($connection);
    }

    private function settings(Connection $connection): OrderExportSettings
    {
        return OrderExportSettings::forConnection($this->config(), $connection->config());
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        return $this->app->bound('config') ? (array) $this->app['config']->get('cms.settings.' . aDolibarrServiceProvider::NAME, []) : [];
    }

    /** Refuses with what is missing when the installed aFina lacks the kernel APIs these reads call. */
    private function requireKernel(): void
    {
        $kernel = KernelSupport::of($this->app);

        if (!$kernel->supported()) {
            throw new AdminFailure('adolibarr.afina_too_old', $kernel->message(), 503, ['minimum' => KernelSupport::MINIMUM, 'missing' => $kernel->missing()]);
        }
    }

    /** The channel's own gate for changes (the tools refuse writes their eMCP cannot gate). */
    private function writeGate(): void
    {
        $this->gate?->check(false);
    }

    private function orderId(array $a): string
    {
        $id = $this->required($a, 'order', 64);

        if (preg_match(self::ORDER_ID, $id) !== 1) {
            throw AdminFailure::invalid('order', 'order is the shop order id, such as 1001.');
        }

        return $id;
    }

    private static function scalar(mixed $value): ?string
    {
        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    private function int(array $a, string $key, int $default, int $min, int $max): int
    {
        $value = $a[$key] ?? null;

        if ($value === null || $value === '') {
            return $default;
        }

        if (!is_numeric($value)) {
            throw AdminFailure::invalid($key, "{$key} is a number.");
        }

        return max($min, min($max, (int) $value));
    }

    private function text(array $a, string $key, int $max): string
    {
        $value = $a[$key] ?? '';
        $value = is_scalar($value) ? trim((string) $value) : '';

        if (strlen($value) > $max) {
            throw AdminFailure::invalid($key, "{$key} is at most {$max} bytes.");
        }

        return $value;
    }

    private function required(array $a, string $key, int $max): string
    {
        $value = $this->text($a, $key, $max);

        if ($value === '') {
            throw AdminFailure::invalid($key, "{$key} is required.");
        }

        return $value;
    }
}
