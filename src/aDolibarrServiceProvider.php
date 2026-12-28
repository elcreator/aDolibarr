<?php

namespace Elcreator\aDolibarr;

use Elcreator\aDolibarr\Capabilities\DolibarrCapabilities;
use Elcreator\aDolibarr\Connection\DolibarrConnector;
use Elcreator\aDolibarr\Connection\Liveness;
use Elcreator\aDolibarr\Connection\TimeZoneCheck;
use Elcreator\aDolibarr\Console\OrderDaysCommand;
use Elcreator\aDolibarr\Console\RecheckCommand;
use Elcreator\aDolibarr\Invoices\InvoiceReviews;
use Elcreator\aDolibarr\Invoices\InvoiceStore;
use Elcreator\aDolibarr\Invoices\InvoiceTracer;
use Elcreator\aDolibarr\Invoices\MoneyReporter;
use Elcreator\aDolibarr\Orders\ADolibarrSubscriber;
use Elcreator\aDolibarr\Orders\OrderDays;
use Elcreator\aDolibarr\Orders\OrderDetailsReader;
use Elcreator\aDolibarr\Orders\OrderExporter;
use Elcreator\aDolibarr\Orders\OrderLineBuilder;
use Elcreator\aDolibarr\Orders\OrderPaymentsReader;
use Elcreator\aDolibarr\Reconciliation\OrderAccess;
use Elcreator\aDolibarr\Reconciliation\OrderReconciliation;
use Elcreator\aDolibarr\Reconciliation\OrderReconciliationSource;
use Elcreator\aDolibarr\Sync\CustomerSync;
use Elcreator\aDolibarr\Sync\ProductIdentity;
use Elcreator\aFina\Capabilities\CapabilityRegistry;
use Elcreator\aFina\Commerce\ProductProviderInterface;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Console\Schedules;
use Elcreator\aFina\Delivery\DeliveryOperations;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Reconciliation\ReconciliationQueries;
use Elcreator\aFina\Reconciliation\ReconciliationSources;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aFina\Setup\PackageSetup;
use Elcreator\aFina\Setup\SetupCheck;
use Elcreator\aFina\Setup\SetupChecks;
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
        $register = function (ConnectorRegistry $registry): void {
            if (!$registry->has(DolibarrConnector::ID)) {
                $registry->register(DolibarrConnector::manifest((array) $this->app['config']->get('cms.settings.' . self::NAME . '.client', [])));
            }
        };

        if ($this->app->resolved(ConnectorRegistry::class)) {
            $register($this->app->make(ConnectorRegistry::class));
        } else {
            $this->app->afterResolving(ConnectorRegistry::class, $register);
        }

        // The capabilities, once aFina's registry appears; an older aFina has none and never calls this.
        if (DolibarrCapabilities::available()) {
            $capabilities = static function (CapabilityRegistry $registry): void {
                DolibarrCapabilities::register($registry);
            };

            if ($this->app->resolved(CapabilityRegistry::class)) {
                $capabilities($this->app->make(CapabilityRegistry::class));
            } else {
                $this->app->afterResolving(CapabilityRegistry::class, $capabilities);
            }
        }

        // Subscribers go in when the registry appears: before the delivery worker reads the
        // minimisation policy, and never while the provider registers.
        $subscribe = fn (SubscriptionRegistry $registry, Container $app) => $this->subscribe($registry, $app);

        if ($this->app->resolved(SubscriptionRegistry::class)) {
            $subscribe($this->app->make(SubscriptionRegistry::class), $this->app);
        } else {
            $this->app->afterResolving(SubscriptionRegistry::class, $subscribe);
        }

        // How aFina reads the exported orders again, also for its Reviews tab.
        $compare = static function (ReconciliationSources $sources, Container $app): void {
            if ($sources->get(DolibarrConnector::ID) === null) {
                $config = (array) $app['config']->get('cms.settings.' . self::NAME);
                $sources->add(new OrderReconciliationSource(static fn (string $id) => OrderAccess::of($id, $app, $config), $app->make(ExternalReferenceRepository::class),
                    $app->make(ReconciliationQueries::class), max(1, (int) ($config['recheck']['overlap_hours'] ?? 14))));
            }
        };

        if ($this->app->resolved(ReconciliationSources::class)) {
            $compare($this->app->make(ReconciliationSources::class), $this->app);
        } else {
            $this->app->afterResolving(ReconciliationSources::class, $compare);
        }

        // Whether the time zone of each Dolibarr is set, on aFina's readiness page.
        if (interface_exists(SetupCheck::class)) {
            $check = static function (SetupChecks $checks, Container $app): void {
                $checks->get(TimeZoneCheck::KEY) === null && $checks->add(new TimeZoneCheck(static fn () => $app->make(ConnectionRepository::class)));

                // The zone orders are dated in, which aFina compares with that of the business. Not that of the Dolibarr server.
                if (property_exists(PackageSetup::class, 'booksZone') && !in_array(DolibarrConnector::ID, $checks->describedProviders(), true)) {
                    $checks->describe(DolibarrConnector::ID, static fn (): PackageSetup => new PackageSetup(booksZone: OrderDays::zone()));
                }
            };

            if ($this->app->resolved(SetupChecks::class)) {
                $check($this->app->make(SetupChecks::class), $this->app);
            } else {
                $this->app->afterResolving(SetupChecks::class, $check);
            }
        }

        // The source of money adopted from Dolibarr invoices. Registered with the reports off too: a person may still
        // decide on what was reported before.
        if (MoneyReporter::supported()) {
            $source = static function (ProviderRegistry $providers): void {
                $providers->hasInternalSource(MoneyReporter::SOURCE) || $providers->registerInternalSource(MoneyReporter::SOURCE);
            };

            if ($this->app->resolved(ProviderRegistry::class)) {
                $source($this->app->make(ProviderRegistry::class));
            } else {
                $this->app->afterResolving(ProviderRegistry::class, $source);
            }
        }

        // The invoice reviews: a missing link to an invoice, or an invoice of an order another service issues for.
        $reviews = static function (ReviewSources $sources, Container $app): void {
            if ($sources->get(InvoiceReviews::KEY) === null) {
                $sources->add(new InvoiceReviews(new InvoiceStore(), static fn (string $connectionId) => InvoiceTracer::make(
                    OrderAccess::of($connectionId, $app, (array) $app['config']->get('cms.settings.' . self::NAME)), $app, (array) $app['config']->get('cms.settings.' . self::NAME)),
                    $app->bound('translator') ? $app->make('translator') : null));
            }
        };

        if ($this->app->resolved(ReviewSources::class)) {
            $reviews($this->app->make(ReviewSources::class), $this->app);
        } else {
            $this->app->afterResolving(ReviewSources::class, $reviews);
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
                static fn (Connection $c) => in_array($c->status(), OrderAccess::ACTIVE, true),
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
        $access = OrderAccess::forConnection($connection, $app, $config);
        [$scope, $settings] = [$access->scope, $access->settings];

        $exporter = static function () use ($app, $connection, $config, $access, $scope, $settings): OrderExporter {
            $shop = $access->shop();
            $client = $app->make(DolibarrConnector::class)->client($connection);
            $products = $app->bound(ProductProviderInterface::class) ? $app->make(ProductProviderInterface::class) : $shop;
            $references = $app->make(ExternalReferenceRepository::class);
            $mappings = $app->make(MappingRepository::class);
            $runner = $app->make(OperationRunner::class);
            $hmacKey = (string) ($config['identity']['hmac_key'] ?? '');
            $customers = new CustomerSync($client, $references, $runner, $scope, $hmacKey !== '' ? $hmacKey : hash('sha256', 'adolibarr/guest/' . $scope->connectionId));
            $details = $app->bound(OrderDetailsReader::class) ? $app->make(OrderDetailsReader::class) : null;
            $builder = new OrderLineBuilder(new ProductIdentity($client, $references, $mappings, $products, $scope), $mappings, $scope, $settings, $details,
                new OrderPaymentsReader($mappings, $scope));

            return new OrderExporter($client, $shop, $customers, $builder, $references, $runner, $scope, $settings, OrderReconciliation::make($app, $access));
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
        $this->loadMigrationsFrom(dirname(__DIR__) . '/database/migrations');

        if (!$this->enabled()) {
            return;
        }

        $this->commands([RecheckCommand::class, OrderDaysCommand::class]);
        $minutes = (int) $this->app['config']->get('cms.settings.' . self::NAME . '.recheck.interval_minutes', 15);

        if ($minutes > 0 && class_exists(Schedules::class)) {
            Schedules::every($this->app, RecheckCommand::NAME, $minutes);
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
