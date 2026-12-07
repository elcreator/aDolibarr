<?php

namespace Elcreator\aDolibarr;

use Elcreator\aDolibarr\Connection\DolibarrConnector;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use EvolutionCMS\ServiceProvider;
use Illuminate\Http\Client\Factory;

/**
 * Registers the Dolibarr connector with the aFina kernel. The package depends
 * on the kernel only.
 */
class aDolibarrServiceProvider extends ServiceProvider
{
    /** Translation namespace, and the config key under `cms.settings`. */
    public const NAME = 'aDolibarr';
    public const VERSION = '0.1.0';

    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__) . '/config/aDolibarr.php', 'cms.settings.' . self::NAME);

        $this->app->singleton(DolibarrConnector::class, function ($app) {
            $config = (array) $app['config']->get('cms.settings.' . self::NAME);

            return new DolibarrConnector(
                $app->make(ConnectionRepository::class),
                $app->make(Factory::class),
                (array) ($config['client'] ?? []),
                (int) ($config['health']['budget'] ?? 5),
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
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);
    }
}
