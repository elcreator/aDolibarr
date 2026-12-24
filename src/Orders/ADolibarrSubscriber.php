<?php

namespace Elcreator\aDolibarr\Orders;

use Elcreator\aDolibarr\Connection\Liveness;
use Elcreator\aDolibarr\Dolibarr\DolibarrException;
use Elcreator\aDolibarr\Sync\SyncFailure;
use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aFina\Delivery\DeliveryFilter;
use Elcreator\aFina\Delivery\DeliveryOperations;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\DeliveryQueries;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Delivery\PermanentIntegrationException;
use Elcreator\aFina\Delivery\RetryableIntegrationException;
use Elcreator\aFina\Delivery\ServiceUnavailableException;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Events\EventRecord;
use Elcreator\aFina\Finance\Events\PaymentCaptured;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Mappings\MappingSaved;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as Config;

/**
 * Consumer of one Dolibarr connection and environment: a qualifying PaymentCaptured
 * exports the orders its allocations name, and an OrderUpdated reporting a cancelled and fully
 * refunded order cancels its Dolibarr order. The events only say which order; the order itself
 * is always loaded from the shop.
 */
final class ADolibarrSubscriber implements EventSubscriberInterface
{
    public const SOURCE = 'adolibarr';
    public const VERSION = 'v1';

    /** aFina's order event (OrderIngest); its `status` and `payment_status` are the source's own codes. */
    public const ORDER_UPDATED = 'OrderUpdated';

    /**
     * Minimisation policy for this consumer (K10): of a capture only the order link, the ledger
     * kind (export trigger), the method code (payment method mapping), how a gift card is treated and
     * the environment; of an order event its source, id and statuses. Amounts, provider references, the execution context
     * and the order's contact and lines stay out.
     */
    public const MINIMISATION = [
        'mode' => 'allowlist',
        'allow' => ['/allocations/*/commerce_source', '/allocations/*/order_local_id', '/ledger_kind', '/method_code', '/environment',
            '/treatment/role', '/treatment/voucher_treatment', '/treatment/movement_ref',
            '/source', '/local_id', '/status', '/payment_status'],
        'mask' => [],
    ];

    /** aFina's consumer that records captures in the sCommerce ledger, which sets the order payment status. */
    public const SHOP_LEDGER_CONSUMER = 'afina/scommerce/ledger.v1';

    /** Park code of a capture the shop has not recorded yet, so its order does not look paid. */
    public const AWAITING_PAYMENT_RECORD = 'AWAITING_PAYMENT_RECORD';

    /** Park code of a cancellation that waits for the export of its order to finish. */
    public const AWAITING_ORDER_EXPORT = 'AWAITING_ORDER_EXPORT';

    /** Entity type of the wake subject an export of this connection wakes when it finishes; no event carries it. */
    public const EXPORT_SUBJECT = 'order_export';

    /** Mapping domains whose failure items a saved mapping can unblock. */
    public const MAPPING_DOMAINS = ['product_sku', OrderLineBuilder::PAYMENT_METHOD, OrderLineBuilder::SHIPPING_METHOD, OrderLineBuilder::TAX_RATE,
        OrderLineBuilder::TAX_CODE, OrderLineBuilder::VOUCHER_PRODUCT, OrderLineBuilder::VOUCHER_USE, OrderPaymentsReader::VOUCHER_TREATMENT, OrderLineBuilder::WAREHOUSE];

    /** Why cancellation is off although configured, shown by adolibarr.status. */
    public const CANCEL_OFF_POLICY = 'cancellation off: minimisation policy lacks status fields';

    private ?OrderExporter $built = null;

    /** False once register() found an operator policy that strips the statuses cancellation reads. */
    private bool $policyCarriesStatuses = true;

    /**
     * @param OrderExporter|\Closure(): OrderExporter $exporter a closure builds it on first use
     * @param ?Liveness $liveness confirms a timeout as an outage; without it every timeout is one
     * @param ?Parking $parking wakes a cancellation parked on an export; null uses the default connection
     */
    public function __construct(
        private OrderExporter|\Closure $exporter,
        private SyncScope $scope,
        private OrderExportSettings $settings,
        private ?Liveness $liveness = null,
        private ?Parking $parking = null,
    ) {
    }

    private function exporter(): OrderExporter
    {
        return $this->exporter instanceof OrderExporter ? $this->exporter : ($this->built ??= ($this->exporter)());
    }

    public function id(): string
    {
        return self::consumerId($this->scope->connectionId, $this->scope->environment);
    }

    public static function consumerId(string $connectionId, string $environment): string
    {
        return self::SOURCE . '/' . $connectionId . '/' . $environment . '/orders.' . self::VERSION;
    }

    public function eventTypes(): array
    {
        return $this->settings->cancelOnRefund && $this->policyCarriesStatuses ? [PaymentCaptured::TYPE, self::ORDER_UPDATED] : [PaymentCaptured::TYPE];
    }

    /**
     * Subscribes this consumer for its connection and environment, and installs its
     * minimisation policy unless the operator configured one for the same id.
     */
    public function register(SubscriptionRegistry $registry, Config $config): void
    {
        $minimisation = (array) $config->get('cms.settings.aFina.minimisation', []);
        $policy = self::minimisationFor($minimisation, $this->id());

        if ($policy !== $minimisation) {
            // The whole map is written: consumer ids contain dots, which config keys would split.
            $config->set('cms.settings.aFina.minimisation.recipients', $policy['recipients']);
        }

        $this->policyCarriesStatuses = self::policyCarriesStatuses((array) $config->get('cms.settings.aFina.minimisation', []), $this->id());
        $registry->register($this, $this->scope->connectionId, $this->scope->environment);
    }

    /**
     * The minimisation config with this consumer's policy in it: the operator's for the id if configured, else
     * MINIMISATION, which register() installs.
     *
     * @param array<string, mixed> $minimisation `cms.settings.aFina.minimisation`
     * @return array<string, mixed>
     */
    public static function minimisationFor(array $minimisation, string $consumerId): array
    {
        $recipients = (array) ($minimisation['recipients'] ?? []);

        if (isset($recipients[$consumerId])) {
            return $minimisation;
        }

        $recipients[$consumerId] = self::MINIMISATION;

        return ['recipients' => $recipients] + $minimisation;
    }

    public function handle(IntegrationEvent $event): DeliveryOutcome
    {
        $payload = $event->payload;

        // Loop prevention: nothing aDolibarr caused comes back to it.
        if ($event->source !== self::SOURCE && $event->event_type === self::ORDER_UPDATED) {
            return $this->onOrderUpdated($event);
        }

        if ($event->source === self::SOURCE || $event->event_type !== PaymentCaptured::TYPE) {
            return DeliveryOutcome::succeeded(['skipped' => 'not_handled']);
        }

        if (!array_key_exists('ledger_kind', $payload)) {
            throw new PermanentIntegrationException(
                'MINIMISATION_POLICY_MISSING: the consumer received the observe-only view without the order link.',
                'aDolibarr::global.error_minimisation_policy_missing',
            );
        }

        $method = (string) ($payload['method_code'] ?? '');

        if (($payload['environment'] ?? 'live') !== $this->scope->environment
            || !in_array((string) $payload['ledger_kind'], $this->settings->exportOnKinds, true)
            || $this->settings->triggerFor($method) !== OrderExportSettings::TRIGGER_PAYMENT_CAPTURED) {
            return DeliveryOutcome::succeeded(['skipped' => 'not_a_trigger']);
        }

        $exports = [];
        $sources = [];

        foreach ((array) ($payload['allocations'] ?? []) as $allocation) {
            $orderId = is_array($allocation) ? (string) ($allocation['order_local_id'] ?? '') : '';

            if ($orderId === '') {
                continue;
            }

            $source = (string) ($allocation['commerce_source'] ?? '');

            try {
                $exports[] = $this->exporter()->export($orderId, $method, $source);
                $sources[] = $source;
            } catch (SyncFailure|DolibarrException $e) {
                throw $this->failure($e);
            } finally {
                $this->wakeCancellation($orderId);
            }
        }

        return $this->awaitingPaymentRecord($event->event_id, $exports, $sources) ?? DeliveryOutcome::succeeded(['exports' => $exports]);
    }

    /**
     * Both consumers get the same capture; until the shop ledger consumer recorded it, an order that
     * looks unpaid may be paid. The delivery parks on the shop order: recording the payment changes
     * its payment status, so aFina's order ingest publishes an `OrderUpdated` of that order, which
     * wakes it. A dead ledger delivery has not recorded it either, until the operator redelivers it.
     *
     * @param list<array<string, mixed>> $exports
     * @param list<string> $sources the commerce source of each export's allocation
     */
    private function awaitingPaymentRecord(string $eventId, array $exports, array $sources): ?DeliveryOutcome
    {
        $awaiting = array_filter($exports, static fn (array $export) => ($export['skipped'] ?? null) === OrderExporter::AWAITING_FULL_PAYMENT);
        $ledger = $awaiting === [] ? null : self::shopLedgerStatus($eventId);

        if ($ledger === null) {
            return null;
        }

        $wakeOn = [];

        foreach ($awaiting as $i => $export) {
            try {
                $wakeOn[] = Subject::of(['source' => $sources[$i] ?? '', 'entity_type' => 'order', 'entity_id' => (string) $export['order_id']])->toArray();
            } catch (\InvalidArgumentException) {
                // No source to name: the safety recheck alone wakes it.
            }
        }

        $orders = implode(', ', array_unique(array_map(static fn (array $export) => (string) $export['order_id'], $awaiting)));
        $dead = $ledger === DeliveryStatus::DEAD;
        $reason = $dead
            ? "The shop ledger delivery of this payment of order {$orders} is dead, so the shop has not recorded the payment; fix it and redeliver it (consumer "
                . self::SHOP_LEDGER_CONSUMER . '). The order update that records the payment wakes this delivery.'
            : "The shop has not recorded this payment of order {$orders} yet; the order update that records it wakes this delivery.";

        return DeliveryOutcome::park(self::AWAITING_PAYMENT_RECORD, $reason, $wakeOn,
            remedy: $dead ? 'aDolibarr::global.error_awaiting_payment_record_ledger_dead' : 'aDolibarr::global.error_awaiting_payment_record');
    }

    /**
     * Cancels the Dolibarr order when the shop order is cancelled and fully refunded. Any other
     * order change is skipped without reading the shop or Dolibarr.
     */
    private function onOrderUpdated(IntegrationEvent $event): DeliveryOutcome
    {
        $payload = $event->payload;

        // An operator policy from before D11 strips them: cancellation is off, nothing fails.
        if (!array_key_exists('status', $payload) || !array_key_exists('payment_status', $payload)) {
            return DeliveryOutcome::succeeded(['skipped' => 'cancel_off_minimisation']);
        }

        if (($payload['environment'] ?? 'live') !== $this->scope->environment) {
            return DeliveryOutcome::succeeded(['skipped' => 'other_environment']);
        }

        if (!$this->settings->cancels((int) $payload['status'], (int) $payload['payment_status'])) {
            return DeliveryOutcome::succeeded(['skipped' => 'not_cancelled']);
        }

        $orderId = (string) ($payload['local_id'] ?? $event->source_entity_id);

        try {
            $cancel = $this->exporter()->cancel($orderId, (string) ($payload['source'] ?? $event->source));
        } catch (SyncFailure|DolibarrException $e) {
            throw $this->failure($e);
        }

        if (($cancel['waiting'] ?? null) !== OrderExporter::AWAITING_EXPORT) {
            return DeliveryOutcome::succeeded(['cancel' => $cancel]);
        }

        // The export wakes it when it finishes; a newer change of the order wakes it too.
        return DeliveryOutcome::park(self::AWAITING_ORDER_EXPORT,
            "The export of order {$orderId} to Dolibarr has not finished, so its cancellation waits for it; if the export delivery is dead, fix it and redeliver it.",
            [$this->exportSubject($orderId), ['source' => $event->source, 'entity_type' => $event->source_entity_type, 'entity_id' => $event->source_entity_id]],
            remedy: 'aDolibarr::global.error_awaiting_order_export');
    }

    /** The wake subject of the export of an order on this connection and environment. */
    public function exportSubject(string $orderId): array
    {
        return ['source' => self::SOURCE, 'entity_type' => self::EXPORT_SUBJECT,
            'entity_id' => "{$this->scope->connectionId}:{$this->scope->environment}:{$orderId}"];
    }

    /** Wakes a cancellation of the order parked while this export ran; one being handled now is caught by its recheck. */
    private function wakeCancellation(string $orderId): void
    {
        if (!in_array(self::ORDER_UPDATED, $this->eventTypes(), true)) {
            return;
        }

        try {
            ($this->parking ??= new Parking())->wake($this->exportSubject($orderId), $this->id());
        } catch (\Throwable) {
            // Never fails the export: the recheck wakes it later.
        }
    }

    /**
     * Whether the consumer's minimisation policy lets the order statuses through: an OrderUpdated
     * probe is projected the way the delivery worker does it.
     *
     * @param array<string, mixed> $minimisation `cms.settings.aFina.minimisation`
     */
    public static function policyCarriesStatuses(array $minimisation, string $consumerId): bool
    {
        $probe = IntegrationEvent::fromArray([
            'event_id' => IntegrationEvent::newId(), 'event_type' => self::ORDER_UPDATED, 'schema_version' => 1, 'source' => 'scommerce',
            'source_entity_type' => 'order', 'source_entity_id' => '1', 'occurred_at' => '2026-01-01T00:00:00.000Z', 'recorded_at' => '2026-01-01T00:00:00.000Z',
            'correlation_id' => IntegrationEvent::newId(), 'payload' => ['source' => 'scommerce', 'local_id' => '1', 'environment' => 'live', 'status' => 9, 'payment_status' => 6],
        ]);

        try {
            $payload = Minimiser::fromConfig($minimisation)->project(EventRecord::forEvent($probe, 1, 'eu', 1), $consumerId)->event->payload;
        } catch (\Throwable) {
            return false;
        }

        return array_key_exists('status', $payload) && array_key_exists('payment_status', $payload);
    }

    /** A failed export or cancellation as the delivery error the kernel acts on. */
    private function failure(SyncFailure|DolibarrException $e): \RuntimeException
    {
        if ($e instanceof SyncFailure) {
            [$down, $message] = $this->outage($e->serviceDown, $e->outageCode, $e->getMessage());

            return self::integrationError($e->errorCode, $message, $e->retryable, $e->messageKey(), $e->mappingKey, $e, $down, $e->retryAfter);
        }

        [$down, $message] = $this->outage($e->serviceDown(), $e->errorCode, $e->getMessage());

        return self::integrationError($e->errorCode, $message, in_array($e->errorCode, OrderExporter::RETRYABLE, true), $e->messageKey(), null, $e,
            $down, $e->retryAfter);
    }

    /**
     * Whether a failure is Dolibarr being down. A timeout alone cannot tell a hung Dolibarr from
     * one order it cannot finish in time, and an outage wait is free forever, so such an order
     * would keep the consumer paused for good: when Dolibarr answers its status check, the
     * timeout is an error of this order and uses up an attempt (ref_ext still proves the write).
     *
     * @return array{0: bool, 1: string} whether it is an outage, and the message
     */
    private function outage(bool $serviceDown, ?string $cause, string $message): array
    {
        if (!$serviceDown || $cause !== 'TIMEOUT' || $this->liveness === null || !$this->liveness->alive()) {
            return [$serviceDown, $message];
        }

        return [false, $message . ' Dolibarr answers its status check, so only this order is retried.'];
    }

    /**
     * The status of the shop ledger delivery of this event while it has not recorded it, else null.
     * A dead one has not recorded it either: it counts until the operator redelivers it.
     */
    public static function shopLedgerStatus(string $eventId, ?DeliveryQueries $queries = null): ?string
    {
        $status = ($queries ?? self::queries())->statusOf(self::SHOP_LEDGER_CONSUMER, $eventId);

        return in_array($status, [DeliveryStatus::QUEUED, DeliveryStatus::RUNNING, DeliveryStatus::RETRY, DeliveryStatus::PARKED, DeliveryStatus::DEAD], true)
            ? $status : null;
    }

    /**
     * The kernel's delivery reads, resolved on use: resolving them while consumers register would build the kernel
     * Minimiser before every policy is installed. Neither caller reads a payload.
     */
    private static function queries(): DeliveryQueries
    {
        $app = Container::getInstance();

        return $app->bound(DeliveryQueries::class) ? $app->make(DeliveryQueries::class) : new DeliveryQueries();
    }

    /**
     * After a mapping of this connection is saved, redelivers this consumer's dead
     * deliveries that failed on exactly that mapping (or on any key of the domain when
     * the `*` fallback was saved). Deliveries still in retry run on their own backoff.
     */
    public function requeueOnMapping(MappingRepository $mappings, DeliveryOperations $operations): void
    {
        $mappings->onSaved(function (MappingSaved $event) use ($operations): void {
            if ($event->connectionId !== $this->scope->connectionId || $event->environment !== $this->scope->environment
                || !in_array($event->domain, self::MAPPING_DOMAINS, true)) {
                return;
            }

            $needle = $event->sourceKey === '*' ? "[{$event->domain}:" : "[{$event->domain}:{$event->sourceKey}]";
            // The worker stores errors redacted and records are read redacted, so a key that looks like a secret
            // (a long run of letters and digits) is found by its masked form; it may then requeue a delivery that
            // failed on another masked key of the domain, which only runs it again.
            $masked = SecretMask::redact($needle);
            $queries = self::queries();
            $ids = [];

            // Rows stored without the mask hold the key itself.
            foreach (array_unique([$masked, $needle]) as $text) {
                $filter = new DeliveryFilter(consumerId: $this->id(), statuses: [DeliveryStatus::DEAD], errorContains: $text);

                // Every page first: a redelivery leaves the dead set and would shift the offsets.
                for ($offset = 0; ; $offset += DeliveryQueries::MAX_LIMIT) {
                    $page = $queries->list($filter, DeliveryQueries::MAX_LIMIT, $offset);

                    foreach ($page as $record) {
                        // The database may match regardless of case; a mapping key does not.
                        if (str_contains($record->error, $masked)) {
                            $ids[$record->id] = $record->id;
                        }
                    }

                    if (count($page) < DeliveryQueries::MAX_LIMIT) {
                        break;
                    }
                }
            }

            foreach ($ids as $id) {
                $operations->redeliver($id, self::SOURCE, "Mapping {$event->domain}:{$event->sourceKey} saved.");
            }
        });
    }

    /**
     * `CODE: message [domain:key]`: the code leads, the mapping key lets a saved mapping find the item.
     * Dolibarr being down pauses the consumer (aFina probes until it is back) instead of spending
     * attempts; errors of this one event stay plain retryable, so they never stop the consumer.
     */
    private static function integrationError(string $code, string $message, bool $retryable, string $messageKey, ?string $mappingKey, \Throwable $previous,
        bool $serviceDown = false, ?int $retryAfter = null): \RuntimeException
    {
        $text = "{$code}: {$message}" . ($mappingKey !== null ? " [{$mappingKey}]" : '');

        return match (true) {
            $serviceDown => new ServiceUnavailableException($text, $retryAfter, $previous),
            $retryable => new RetryableIntegrationException($text, $retryAfter, $previous),
            default => new PermanentIntegrationException($text, $messageKey, $previous),
        };
    }
}
