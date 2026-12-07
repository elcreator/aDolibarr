<?php

/**
 * Boots the aDolibarr provider on a bare container without eMCP, in a fresh process, and prints
 * the declared classes of the MCP layers (aDolibarr, aFina, Laravel MCP, eMCP) as JSON (expected: `[]`).
 */

require dirname(__DIR__) . '/autoload.php';

use Elcreator\aDolibarr\aDolibarrServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;

$app = new Container();
Container::setInstance($app);
$app->instance('config', new Repository());
$app->instance('events', new Dispatcher($app));

$provider = new aDolibarrServiceProvider($app);
$provider->register();
$provider->boot();

echo json_encode(array_values(array_filter([...get_declared_classes(), ...get_declared_interfaces()],
    static fn (string $class) => str_contains($class, 'aDolibarr\\Mcp\\') || str_contains($class, 'aFina\\Mcp\\')
        || str_starts_with($class, 'Laravel\\Mcp\\') || str_starts_with($class, 'EvolutionCMS\\eMCP\\'))));
