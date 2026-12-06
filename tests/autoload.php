<?php

/**
 * Borrowed-core autoloading for the Pest bootstrap.
 *
 * aDolibarr has no vendor directory of its own in this checkout: the suite
 * borrows an Evolution CMS core's autoloader (Illuminate, Pest) from
 * `EVO_CORE_PATH_TEST` and loads the aFina kernel from source, from
 * `AFINA_PATH_TEST` or the sibling `aFina/` checkout.
 */

$core = getenv('EVO_CORE_PATH_TEST') ?: dirname(__DIR__, 2) . '/evolution/core';
$core = rtrim(str_replace('\\', '/', $core), '/');

if (!is_file($core . '/vendor/autoload.php')) {
    fwrite(STDERR, "aDolibarr tests need an Evolution CMS core to borrow an autoloader from.\n"
        . "Looked in: {$core}\n"
        . "Set EVO_CORE_PATH_TEST to point at one.\n");
    exit(1);
}

$afina = getenv('AFINA_PATH_TEST') ?: dirname(__DIR__) . '/../aFina';
$afina = rtrim(str_replace('\\', '/', $afina), '/');

if (!is_dir($afina . '/src')) {
    fwrite(STDERR, "aDolibarr tests need the aFina kernel source.\nLooked in: {$afina}\nSet AFINA_PATH_TEST to point at it.\n");
    exit(1);
}

define('ADOLIBARR_AFINA_PATH', $afina);

require $core . '/vendor/autoload.php';

foreach (['Elcreator\\aFina\\' => $afina . '/src/', 'Elcreator\\aDolibarr\\' => dirname(__DIR__) . '/src/'] as $prefix => $base) {
    spl_autoload_register(static function (string $class) use ($prefix, $base): void {
        if (!str_starts_with($class, $prefix)) {
            return;
        }

        $path = $base . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

        if (is_file($path)) {
            require $path;
        }
    });
}
