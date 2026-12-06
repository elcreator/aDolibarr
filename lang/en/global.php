<?php

/**
 * English source messages. The only locale edited by hand; other locales are
 * produced from it by a translator.
 */
return [
    'module_name' => 'aDolibarr',
    'connector_dolibarr' => 'Dolibarr ERP',

    'field_label' => 'Display name',
    'field_base_url' => 'Dolibarr URL',
    'field_api_path' => 'API path',
    'field_verify_tls' => 'Verify the TLS certificate',
    'field_allow_http' => 'Allow plain HTTP (demo only)',
    'field_timeout' => 'Request timeout, seconds',
    'field_connect_timeout' => 'Connect timeout, seconds',
    'field_read_retries' => 'Retries for read requests',
    'field_api_key' => 'API key',

    'health_ok' => 'Connected to Dolibarr :version.',
    'health_settings' => 'Connection settings',
    'health_status' => 'Dolibarr status',
    'health_probe' => 'Access to :domain',
    'health_skipped' => 'Skipped: the time budget is used up.',

    'error_settings_invalid' => 'The connection settings are invalid.',
    'error_connection_unreachable' => 'Dolibarr cannot be reached.',
    'error_tls_error' => 'The TLS handshake with Dolibarr failed.',
    'error_timeout' => 'Dolibarr did not answer in time.',
    'error_auth_invalid' => 'Dolibarr rejected the API key.',
    'error_permission_denied' => 'The API user has no right for this resource.',
    'error_module_disabled' => 'The Dolibarr module for this resource is not enabled.',
    'error_not_found' => 'Dolibarr does not have this resource.',
    'error_validation' => 'Dolibarr rejected the request.',
    'error_conflict' => 'Dolibarr reports a conflict.',
    'error_rate_limited' => 'Dolibarr is rate limiting requests.',
    'error_server_error' => 'Dolibarr failed to process the request.',
    'error_invalid_response' => 'Dolibarr sent a response that is not valid JSON.',
    'error_redirect_refused' => 'Dolibarr redirected the request to another host.',
    'error_customer_ambiguous' => 'More than one Dolibarr thirdparty matches this customer. Link the right one by hand.',
    'error_customer_identity_missing' => 'The customer has no user id and no guest identity.',
    'error_operation_unknown' => 'The thirdparty creation has no confirmed outcome yet. It will be checked again.',
    'error_operation_failed' => 'Dolibarr rejected the thirdparty creation.',
    'error_unmapped_product' => 'No Dolibarr product is mapped to this SKU. Add the mapping and retry.',
    'error_sku_duplicate_local' => 'Several shop products share this SKU. Make the SKU unique.',
    'error_product_sku_missing' => 'The order line has no SKU.',
    'error_version_unsupported' => 'Dolibarr :version is older than the supported 18.0.',
];
