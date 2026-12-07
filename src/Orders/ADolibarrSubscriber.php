<?php

namespace Elcreator\aDolibarr\Orders;

use Elcreator\aDolibarr\Connection\Liveness;
use Elcreator\aDolibarr\Dolibarr\DolibarrException;
use Elcreator\aDolibarr\Sync\SyncFailure;
use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aFina\Delivery\DeliveryOperations;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Delivery\PermanentIntegrationException;
use Elcreator\aFina\Delivery\RetryableIntegrationException;
use Elcreator\aFina\Delivery\ServiceUnavailableException;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\Events\PaymentCaptured;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Mappings\MappingSaved;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Facades\DB;

/**
 * Consumer of one Dolibarr connection and environment: a qualifying PaymentCaptured
 * exports the orders its allocations name. The payment event only says which order;
 * the order itself is always loaded from the shop.
 */
final class ADolibarrSubscriber implements EventSubscriberInterface
{
    public const SOURCE = 'adolibarr';
    public const VERSION = 'v1';

    /**
     * Minimisation policy for this consumer (K10): only the order link, the ledger
     * kind (export trigger), the method code (payment method mapping) and the
     * environment. Amounts, provider references and the execution context stay out.
     */
    public const MINIMISATION = [
        'mode' => 'allowlist',
        'allow' => ['/allocations/*/commerce_source', '/allocations/*/order_local_id', '/ledger_kind', '/method_code', '/environment'],
        'mask' => [],
    ];

    /** aFina's consumer that records captures in the sCommerce ledger, which sets the order payment status. */
    public const SHOP_LEDGER_CONSUMER = 'afina/scommerce/ledger.v1';

    /** Mapping domains whose failure items a saved mapping can unblock. */
    public const MAPPING_DOMAINS = ['product_sku', OrderLineBuilder::PAYMENT_METHOD, OrderLineBuilder::SHIPPING_METHOD, OrderLineBuilder::TAX_RATE,
        OrderLineBuilder::TAX_CODE, OrderLineBuilder::VOUCHER_PRODUCT, OrderLineBuilder::WAREHOUSE];

    private ?OrderExporter $built = null;

    /**
     * @param OrderExporter|\Closure(): OrderExporter $exporter a closure builds it on first use
     * @param ?Liveness $liveness confirms a timeout as an outage; without it every timeout is one
     */
    public function __construct(
        private OrderExporter|\Closure $exporter,
        private SyncScope $scope,
        private OrderExportSettings $settings,
        private ?Liveness $liveness = null,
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
        return [PaymentCaptured::TYPE];
    }

    /**
     * Subscribes this consumer for its connection and environment, and installs its
     * minimisation policy unless the operator configured one for the same id.
     */
    public function register(SubscriptionRegistry $registry, Config $config): void
    {
        // The whole map is written: consumer ids contain dots, which config keys would split.
        $recipients = (array) $config->get('cms.settings.aFina.minimisation.recipients', []);

        if (!isset($recipients[$this->id()])) {
            $recipients[$this->id()] = self::MINIMISATION;
            $config->set('cms.settings.aFina.minimisation.recipients', $recipients);
        }

        $registry->register($this, $this->scope->connectionId, $this->scope->environment);
    }

    public function handle(IntegrationEvent $event): DeliveryOutcome
    {
        $payload = $event->payload;

        // Loop prevention: nothing aDolibarr caused comes back to it.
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

        foreach ((array) ($payload['allocations'] ?? []) as $allocation) {
            $orderId = is_array($allocation) ? (string) ($allocation['order_local_id'] ?? '') : '';

            if ($orderId === '') {
                continue;
            }

            try {
                $exports[] = $this->exporter()->export($orderId, $method, (string) ($allocation['commerce_source'] ?? ''));
            } catch (SyncFailure $e) {
                [$down, $message] = $this->outage($e->serviceDown, $e->outageCode, $e->getMessage());

                throw self::integrationError($e->errorCode, $message, $e->retryable, $e->messageKey(), $e->mappingKey, $e, $down, $e->retryAfter);
            } catch (DolibarrException $e) {
                [$down, $message] = $this->outage($e->serviceDown(), $e->errorCode, $e->getMessage());

                throw self::integrationError($e->errorCode, $message, in_array($e->errorCode, OrderExporter::RETRYABLE, true), $e->messageKey(), null, $e,
                    $down, $e->retryAfter);
            }
        }

        foreach ($exports as $export) {
            // Both consumers get the same capture; until the shop recorded it, the order cannot look paid.
            if (($export['skipped'] ?? null) === OrderExporter::AWAITING_FULL_PAYMENT && $this->shopRecording($event->event_id)) {
                throw new RetryableIntegrationException("AWAITING_PAYMENT_RECORD: the shop has not recorded this payment of order {$export['order_id']} yet.");
            }
        }

        return DeliveryOutcome::succeeded(['exports' => $exports]);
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

    /** Whether the shop ledger consumer still has this event to record. */
    private function shopRecording(string $eventId): bool
    {
        return DB::table('afina_deliveries')
            ->where('event_id', $eventId)
            ->where('consumer_id', self::SHOP_LEDGER_CONSUMER)
            ->whereIn('status', [DeliveryStatus::QUEUED, DeliveryStatus::RUNNING, DeliveryStatus::RETRY])
            ->exists();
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
            $dead = DB::table('afina_deliveries')
                ->where('consumer_id', $this->id())
                ->where('status', DeliveryStatus::DEAD)
                ->get(['id', 'last_error']);

            foreach ($dead as $row) {
                if (str_contains((string) $row->last_error, $needle)) {
                    $operations->redeliver((string) $row->id, self::SOURCE, "Mapping {$event->domain}:{$event->sourceKey} saved.");
                }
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
