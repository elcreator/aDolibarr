<?php

/**
 * Test bootstrap: stubs what the CMS would define at boot instead of booting
 * it. The database is in-memory SQLite built by aFina's real migrations.
 */

require __DIR__ . '/autoload.php';

$root = str_replace('\\', '/', sys_get_temp_dir()) . '/adolibarr-tests-' . getmypid();
@mkdir($root . '/core/custom', 0775, true);
@mkdir($root . '/storage', 0775, true);

define('ADOLIBARR_TEST_ROOT', $root);
define('EVO_BASE_PATH', $root . '/');
define('EVO_CORE_PATH', $root . '/core/');
define('EVO_STORAGE_PATH', $root . '/storage');

define('IN_MANAGER_MODE', false);
define('IN_INSTALL_MODE', false);
define('EVO_API_MODE', false);

/** Stands in for `EvolutionCMS\Core` so `evo()` resolves (`EVO_CLASS` is the documented seam). */
final class AdolibarrTestCore
{
    public static ?AdolibarrTestCore $instance = null;

    public static array $config = [];

    public function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function bound(string $abstract): bool
    {
        return \Illuminate\Container\Container::getInstance()->bound($abstract);
    }

    public function make(string $abstract, array $parameters = [])
    {
        return \Illuminate\Container\Container::getInstance()->make($abstract, $parameters);
    }

    public function getConfig(string $key, $default = null)
    {
        return self::$config[$key] ?? $default;
    }

    /** The manager eMCP would run a tool call as; 0 is nobody. */
    public static int $loginUserId = 0;

    /** @var list<string> permissions of that manager's session */
    public static array $permissions = [];

    public function getLoginUserID(string $context = ''): int
    {
        return self::$loginUserId;
    }

    public function hasPermission($pm, $context = ''): int
    {
        return (int) in_array($pm, self::$permissions, true);
    }
}

define('EVO_CLASS', AdolibarrTestCore::class);

if (!function_exists('__')) {
    function __($key = null, $replace = [], $locale = null)
    {
        $text = (string) $key;

        foreach ((array) $replace as $search => $value) {
            $text = str_replace(':' . $search, (string) $value, $text);
        }

        return $text;
    }
}

require __DIR__ . '/helpers.php';

register_shutdown_function(static function () use ($root) {
    adolibarrRemoveTree($root);
});
