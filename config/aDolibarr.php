<?php

/**
 * aDolibarr configuration, merged under `cms.settings.aDolibarr`.
 *
 * Override any key from `core/custom/config/cms/settings/aDolibarr.php`.
 * API keys never belong here: they are stored encrypted with the connection.
 */
return [
    'enable' => (bool) env('ADOLIBARR_ENABLE', true),

    // Defaults for a connection's settings; a connection may override each one.
    'client' => [
        'api_path' => '/api/index.php',
        'timeout' => 20,
        'connect_timeout' => 5,
        'read_retries' => 2,
        'verify_tls' => true,
    ],

    'health' => [
        // Whole "Test connection" budget, in seconds.
        'budget' => 5,
    ],
];
