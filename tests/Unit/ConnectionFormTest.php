<?php

use Elcreator\aFina\Connections\ConnectorConnectionSource;
use Elcreator\aFina\Connectors\ConnectorManifest;
use Elcreator\aDolibarr\Connection\DolibarrConnector;

/** The connection form of Dolibarr: what it takes, and what it refuses before anything is stored. */
beforeEach(function () {
    $this->schema = ConnectorConnectionSource::schemaOf(DolibarrConnector::manifest());
    $this->accepts = fn (string $key, array $values) => array_map($this->schema->field($key)->accepts(...), $values);
});

it('asks for a short account name', function () {
    expect(array_map($this->schema->acceptsAccount(...), ['main', 'Shop_1.eu-2', '', 'my shop', '-x', str_repeat('a', 65)]))
        ->toBe([true, true, false, false, false, false])
        ->and($this->schema->accountHelp)->toBe('aDolibarr::global.field_account_help');
})->skip(!property_exists(ConnectorManifest::class, 'accountPattern'), 'Needs aFina 0.1.72.');

it('takes a web address for Dolibarr and nothing its client would refuse', function () {
    expect(($this->accepts)('base_url', ['https://erp.example.test', 'http://localhost:8080/dolibarr', 'HTTPS://erp.example.test/']))->toBe([true, true, true])
        ->and(($this->accepts)('base_url', ['erp.example.test', 'ftp://erp.example.test', 'https://user@erp.example.test', 'https://erp.example.test/?a=1', 'https://erp example']))
        ->toBe([false, false, false, false, false]);
})->skip(!property_exists(ConnectorManifest::class, 'accountPattern'), 'Needs aFina 0.1.72.');

it('refuses plain http without the demo switch before anything is stored', function () {
    expect(DolibarrConnector::validateSettings(['base_url' => 'http://erp.example.test'], 'live')['base_url'] ?? '')->toContain('Allow plain HTTP')
        ->and(DolibarrConnector::validateSettings(['base_url' => 'https://'], 'live')['base_url'] ?? '')->toContain('malformed')->not->toContain('Allow plain HTTP')
        ->and(DolibarrConnector::validateSettings(['base_url' => 'http://erp.example.test', 'allow_http' => true], 'live'))->toBe([])
        ->and(DolibarrConnector::validateSettings(['base_url' => 'https://erp.example.test'], 'live'))->toBe([]);
});

it('requires the API key and starts with the TLS check on', function () {
    expect($this->schema->requiredSecretKeys())->toBe(['api_key'])
        ->and($this->schema->field('verify_tls')->default)->toBeTrue();
})->skip(!property_exists(ConnectorManifest::class, 'accountPattern'), 'Needs aFina 0.1.72.');

it('offers the time zones as a list and leaves the choice open', function () {
    $zone = $this->schema->field('time_zone');

    expect($zone->type)->toBe('enum')->and($zone->required)->toBeFalse()->and($zone->default)->toBeNull()
        ->and($zone->options)->toBe(DateTimeZone::listIdentifiers());
});

it('starts with the limits that apply, those of the config file when it names others', function () {
    $defaults = static fn (array $client) => array_map(
        static fn (string $key) => ConnectorConnectionSource::schemaOf(DolibarrConnector::manifest($client))->field($key)->default,
        ['api_path', 'timeout', 'connect_timeout', 'read_retries', 'verify_tls'],
    );

    expect($defaults([]))->toBe(['/api/index.php', 20, 5, 2, true])
        ->and($defaults((require dirname(__DIR__, 2) . '/config/aDolibarr.php')['client']))->toBe(['/api/index.php', 20, 5, 2, true])
        // As the client reads them: 99 retries are 5.
        ->and($defaults(['api_path' => 'rest', 'timeout' => '30', 'read_retries' => 99, 'verify_tls' => false]))->toBe(['/rest', 30, 5, 5, false]);
});

it('has an English text for every field and its help', function () {
    $lang = require dirname(__DIR__, 2) . '/lang/en/global.php';

    foreach ([$this->schema->accountHelp, ...array_column(array_map(static fn ($f) => $f->toArray(), $this->schema->fields), 'help')] as $key) {
        if ($key !== '') {
            expect($lang)->toHaveKey(str_replace('aDolibarr::global.', '', $key));
        }
    }
});
