<?php

namespace Elcreator\aDolibarr\Reconciliation;

use Elcreator\aDolibarr\Connection\DolibarrConnector;
use Elcreator\aDolibarr\Dolibarr\DolibarrClient;
use Elcreator\aDolibarr\Orders\OrderExportSettings;
use Elcreator\aDolibarr\Sync\SyncFailure;
use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\References\ExternalReference;
use Illuminate\Contracts\Container\Container;

/** One connection's Dolibarr and the shop it exports. Both are asked for on first use only. */
final readonly class OrderAccess
{
    /** Connections in these statuses are exported and checked. */
    public const ACTIVE = ['active', 'degraded'];

    /** Seconds one reading may take; it is not repeated, the next run reads again. */
    private const TIMEOUT = 20;

    /** Source of a shop order whose export did not keep it and which the shop no longer has. */
    private const SOURCE = 'scommerce';

    /**
     * aFina's sCommerce adapter, the order source of an aFina from before it bound OrderProviderInterface (K37).
     */
    private const SCOMMERCE_ADAPTER = 'Elcreator\aFina\SCommerce\SCommerceAdapter';

    /**
     * @param \Closure(): DolibarrClient $client
     * @param \Closure(): OrderProviderInterface $shop
     */
    public function __construct(public SyncScope $scope, public OrderExportSettings $settings, private \Closure $client, private \Closure $shop)
    {
    }

    /** @param array<string, mixed> $config `cms.settings.aDolibarr` */
    public static function forConnection(Connection $connection, Container $app, array $config): self
    {
        return new self(
            SyncScope::forConnection($connection, $config),
            OrderExportSettings::forConnection($config, $connection->config()),
            static fn () => $app->make(DolibarrConnector::class)->client($connection, self::TIMEOUT),
            static fn () => self::orders($app),
        );
    }

    /**
     * The access of a connection that is in use.
     *
     * @param array<string, mixed> $config `cms.settings.aDolibarr`
     * @throws SyncFailure for a connection that is paused, disabled or of another provider
     */
    public static function of(string $connectionId, Container $app, array $config): self
    {
        $connection = $app->make(ConnectionRepository::class)->get($connectionId);

        if ($connection->provider() !== DolibarrConnector::ID || !in_array($connection->status(), self::ACTIVE, true)) {
            throw new SyncFailure('SETTINGS_INVALID', 'The Dolibarr connection is not active.');
        }

        return self::forConnection($connection, $app, $config);
    }

    /** @throws SyncFailure ORDER_SOURCE_MISSING */
    public static function orders(Container $app): OrderProviderInterface
    {
        // The bound interface wins; an older aFina binds only the concrete adapter, and only with sCommerce.
        return $app->make(match (true) {
            $app->bound(OrderProviderInterface::class) => OrderProviderInterface::class,
            $app->bound(self::SCOMMERCE_ADAPTER) => self::SCOMMERCE_ADAPTER,
            default => throw new SyncFailure('ORDER_SOURCE_MISSING', 'No order source is available. Install or enable an order source such as sCommerce, then redeliver.'),
        });
    }

    /** The shop order of an export, as aFina names it. */
    public function subject(ExternalReference $reference): Subject
    {
        $orderId = $reference->local->localId;
        $source = $reference->metadata['commerce_source'] ?? null;

        try {
            $source ??= $this->shop()->get($orderId)->source;
        } catch (\Throwable) {
            // Gone from the shop, or there is none: the order in Dolibarr is compared all the same.
        }

        return Subject::of(['source' => $source ?? self::SOURCE, 'entity_type' => 'order', 'entity_id' => $orderId]);
    }

    public function client(): DolibarrClient
    {
        return ($this->client)();
    }

    public function shop(): OrderProviderInterface
    {
        return ($this->shop)();
    }
}
