<?php

/** Keeps docs/configuration.md complete: every config key and environment variable must be listed. */

/** @return list<string> dot keys of the config; lists and empty arrays are leaves */
function adolibarrFlattenKeys(array $config, string $prefix = ''): array
{
    $keys = [];
    foreach ($config as $key => $value) {
        $path = $prefix . $key;
        if (is_array($value) && $value !== [] && !array_is_list($value)) {
            $keys = [...$keys, ...adolibarrFlattenKeys($value, $path . '.')];
        } else {
            $keys[] = $path;
        }
    }

    return $keys;
}

function adolibarrConfigurationDoc(): string
{
    return (string) file_get_contents(adolibarrPath('docs/configuration.md'));
}

it('lists every config key in docs/configuration.md', function () {
    $config = require adolibarrPath('config/aDolibarr.php');
    $doc = adolibarrConfigurationDoc();
    $keys = adolibarrFlattenKeys($config);

    expect($keys)->not->toBeEmpty();
    $missing = array_values(array_filter($keys, static fn (string $key) => !str_contains($doc, '`' . $key . '`')));
    expect($missing)->toBe([]);
});

it('lists every environment variable read by the package in docs/configuration.md', function () {
    $names = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(adolibarrPath('src')));
    $files = [...iterator_to_array($files), ...glob(adolibarrPath('config/*.php'))];
    foreach ($files as $file) {
        $path = is_string($file) ? $file : $file->getPathname();
        if (!str_ends_with($path, '.php')) {
            continue;
        }
        preg_match_all('/\b(?:env|getenv)\(\s*[\'"]([A-Z][A-Z0-9_]*)[\'"]/', (string) file_get_contents($path), $found);
        $names = [...$names, ...$found[1]];
    }

    expect($names)->not->toBeEmpty();
    $doc = adolibarrConfigurationDoc();
    $missing = array_values(array_filter(array_unique($names), static fn (string $name) => !str_contains($doc, '`' . $name . '`')));
    expect($missing)->toBe([]);
});

it('lists every connection field of the connector manifest', function () {
    $manifest = \Elcreator\aDolibarr\Connection\DolibarrConnector::manifest();
    $doc = adolibarrConfigurationDoc();
    $fields = array_map(static fn (array $f) => $f['key'], [...$manifest->publicSettings, ...$manifest->secretSettings]);

    $missing = array_values(array_filter($fields, static fn (string $key) => !str_contains($doc, '`' . $key . '`')));
    expect($missing)->toBe([]);
});
