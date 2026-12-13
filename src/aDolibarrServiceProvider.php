<?php

namespace Elcreator\aDolibarr;

use Elcreator\aDolibarr\Connection\DolibarrConnector;
use Elcreator\aDolibarr\Connection\Liveness;
use Elcreator\aDolibarr\Orders\ADolibarrSubscriber;
use Elcreator\aDolibarr\Orders\OrderDetailsReader;
use Elcreator\aDolibarr\Orders\OrderExporter;
use Elcreator\aDolibarr\Orders\OrderExportSettings;
use Elcreator\aDolibarr\Orders\OrderLineBuilder;
use Elcreator\aDolibarr\Sync\CustomerSync;
use Elcreator\aDolibarr\Sync\ProductIdentity;
use Elcreator\aDolibarr\Sync\SyncFailure;
use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Commerce\ProductProviderInterface;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Delivery\DeliveryOperations;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\References\ExternalReferenceRepository;
use EvolutionCMS\ServiceProvider;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Client\Factory;

/**
 * Registers the Dolibarr connector with the aFina kernel. The package depends
 * on the kernel only.
 */
class aDolibarrServiceProvider extends ServiceProvider
{
    /**
     * Manager icon: a Tabler name for 3.6 (check the installed blade-tabler-icons has it: `svg()` throws on one it
     * lacks) and Font Awesome 5 for 3.5. No menu entry uses it yet.
     */
    public const MODULE_ICON = 'tabler-building-factory-2';
    public const MODULE_ICON_FALLBACK = 'fa fa-industry';

    /**
     * aFina's sCommerce adapter, the order source of an aFina from before it bound OrderProviderInterface (K37).
     * This fallback goes once composer requires an aFina release with that binding.
     */
    private const SCOMMERCE_ADAPTER = 'Elcreator\aFina\SCommerce\SCommerceAdapter';

    /** Translation namespace, and the config key under `cms.settings`. */
    public const NAME = 'aDolibarr';
    public const VERSION = '0.1.0';

    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__) . '/config/aDolibarr.php', 'cms.settings.' . self::NAME);

        // Off: nothing is registered with the kernel. The package keeps no data-subject listeners.
        if (!$this->enabled()) {
            return;
        }

        $this->app->singleton(DolibarrConnector::class, function ($app) {
            $config = (array) $app['config']->get('cms.settings.' . self::NAME);

            return new DolibarrConnector(
                $app->make(ConnectionRepository::class),
                $app->make(Factory::class),
                (array) ($config['client'] ?? []),
                (int) ($config['health']['budget'] ?? 5),
                max(1, (int) ($config['health']['liveness_timeout'] ?? 5)),
                KernelSupport::of($app),
            );
        });

        // The manifest is trusted code, registered once whenever the kernel registry appears.
        $register = static function (ConnectorRegistry $registry): void {
            if (!$registry->has(DolibarrConnector::ID)) {
                $registry->register(DolibarrConnector::manifest());
            }
        };

        if ($this->app->resolved(ConnectorRegistry::class)) {
            $register($this->app->make(ConnectorRegistry::class));
        } else {
            $this->app->afterResolving(ConnectorRegistry::class, $register);
        }

        // Subscribers go in when the registry appears: before the delivery worker reads the
        // minimisation policy, and never while the provider registers.
        $subscribe = fn (SubscriptionRegistry $registry, Container $app) => $this->subscribe($registry, $app);

        if ($this->app->resolved(SubscriptionRegistry::class)) {
            $subscribe($this->app->make(SubscriptionRegistry::class), $this->app);
        } else {
            $this->app->afterResolving(SubscriptionRegistry::class, $subscribe);
        }
    }

    /** One order-export subscriber per active Dolibarr connection; a site without any changes nothing. */
    private function subscribe(SubscriptionRegistry $registry, Container $app): void
    {
        $kernel = KernelSupport::of($app);

        if (!$kernel->supported()) {
            self::logError($app, $kernel->message());

            return;
        }

        try {
            // A fresh install has no kernel tables yet.
            if (!ConnectionRepository::installed()) {
                return;
            }

            $connections = array_filter(
                $app->make(ConnectionRepository::class)->list(DolibarrConnector::ID),
                static fn (Connection $c) => in_array($c->status(), ['active', 'degraded'], true),
            );

            foreach ($connections as $connection) {
                $subscriber = $this->subscriber($connection, $app);
                $subscriber->register($registry, $app['config']);
                $subscriber->requeueOnMapping($app->make(MappingRepository::class), $app->make(DeliveryOperations::class));
            }
        } catch (\Throwable $e) {
            // The site keeps working without the integration; the operator sees the error in the log.
            if (function_exists('report')) {
                report($e);
            }
        }
    }

    private static function logError(Container $app, string $message): void
    {
        if ($app->bound('log')) {
            $app->make('log')->error($message);
        } elseif (function_exists('report')) {
            report(new \RuntimeException($message));
        }
    }

    /** Everything that needs the API key or the shop is built on first use, not at registration. */
    private function subscriber(Connection $connection, Container $app): ADolibarrSubscriber
    {
        $config = (array) $app['config']->get('cms.settings.' . self::NAME);
        $scope = SyncScope::forConnection($connection, $config);
        $settings = OrderExportSettings::forConnection($config, $connection->config());

        $exporter = static function () use ($app, $connection, $config, $scope, $settings): OrderExporter {
            // The bound interface wins; an older aFina binds only the concrete adapter, and only with sCommerce.
            $shopId = match (true) {
                $app->bound(OrderProviderInterface::class) => OrderProviderInterface::class,
                $app->bound(self::SCOMMERCE_ADAPTER) => self::SCOMMERCE_ADAPTER,
                default => null,
            };

            if ($shopId === null) {
                throw new SyncFailure('ORDER_SOURCE_MISSING', 'No order source is available. Install or enable an order source such as sCommerce, then redeliver.');
            }

            $client = $app->make(DolibarrConnector::class)->client($connection);
            $shop = $app->make($shopId);
            $products = $app->bound(ProductProviderInterface::class) ? $app->make(ProductProviderInterface::class) : $shop;
            $references = $app->make(ExternalReferenceRepository::class);
            $mappings = $app->make(MappingRepository::class);
            $runner = $app->make(OperationRunner::class);
            $hmacKey = (string) ($config['identity']['hmac_key'] ?? '');
            $customers = new CustomerSync($client, $references, $runner, $scope, $hmacKey !== '' ? $hmacKey : hash('sha256', 'adolibarr/guest/' . $scope->connectionId));
            $details = $app->bound(OrderDetailsReader::class) ? $app->make(OrderDetailsReader::class) : null;
            $builder = new OrderLineBuilder(new ProductIdentity($client, $references, $mappings, $products, $scope), $mappings, $scope, $settings, $details);

            return new OrderExporter($client, $shop, $customers, $builder, $references, $runner, $scope, $settings);
        };

        $health = (array) ($config['health'] ?? []);
        $liveness = new Liveness(
            static fn () => $app->make(DolibarrConnector::class)->client($connection, max(1, (int) ($health['liveness_timeout'] ?? 5))),
            max(0, (int) ($health['liveness_ttl'] ?? 0)),
        );

        return new ADolibarrSubscriber($exporter, $scope, $settings, $liveness, $app->bound(Parking::class) ? $app->make(Parking::class) : null);
    }

    private function enabled(): bool
    {
        return (bool) $this->app['config']->get('cms.settings.' . self::NAME . '.enabled', true);
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);

        if (!$this->enabled()) {
            return;
        }

        $this->registerMcpTools();
    }

    /**
     * Offers the `adolibarr.*` tools to AI agents when eMCP (evolution-cms/emcp) is installed. A soft
     * dependency: the tool classes extend Laravel MCP's Tool, which exists only alongside eMCP.
     */
    private function registerMcpTools(): void
    {
        $registry = 'EvolutionCMS\eMCP\Services\ToolRegistry';

        if (!(bool) $this->app['config']->get('cms.settings.' . self::NAME . '.mcp.enabled', true)
            || !interface_exists('EvolutionCMS\eMCP\Contracts\ToolProvider') || !class_exists($registry)) {
            return;
        }

        \Elcreator\aFina\Mcp\Compat::ensure();
        $this->app->make($registry)->register(new Mcp\ToolProvider());
    }
}
