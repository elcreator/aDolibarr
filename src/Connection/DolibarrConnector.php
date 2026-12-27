<?php

namespace Elcreator\aDolibarr\Connection;

use Elcreator\aDolibarr\aDolibarrServiceProvider;
use Elcreator\aDolibarr\Dolibarr\DolibarrClient;
use Elcreator\aDolibarr\Dolibarr\DolibarrException;
use Elcreator\aDolibarr\KernelSupport;
use Elcreator\aDolibarr\Support\DolibarrDay;
use Elcreator\aDolibarr\Sync\MappingValueCheck;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connectors\ConnectorInterface;
use Elcreator\aFina\Connectors\ConnectorManifest;
use Elcreator\aFina\Connectors\MappingCheck;
use Elcreator\aFina\Connectors\MappingCheckFailed;
use Elcreator\aFina\Connectors\MappingValueValidator;
use Illuminate\Http\Client\Factory;

final class DolibarrConnector implements ConnectorInterface, MappingValueValidator
{
    public const ID = 'dolibarr';
    /** The owner's short name for the connection; Dolibarr itself knows no account. */
    public const ACCOUNT_PATTERN = '[A-Za-z0-9][A-Za-z0-9_.\-]{0,63}';
    private const URL_PATTERN = '[Hh][Tt][Tt][Pp][Ss]?://[^\s?#@]+';
    public const DOMAINS = ['customer', 'product', 'stock', 'sales_order', 'shipment'];

    public function __construct(
        private ConnectionRepository $connections,
        private Factory $http,
        private array $clientDefaults = [],
        private int $budgetSeconds = 5,
        private int $checkTimeout = 5,
        private ?KernelSupport $kernel = null,
    ) {
    }

    /** @param array<string, mixed> $client `cms.settings.aDolibarr.client`: what applies while a connection names no value of its own */
    public static function manifest(array $client = []): ConnectorManifest
    {
        $defaults = ConnectionSettings::defaults($client);
        $field = static fn (string $key, string $type, bool $required = false, array $more = []): array => $more + [
            'key' => $key, 'type' => $type, 'label' => 'aDolibarr::global.field_' . $key, 'required' => $required,
        ];
        $help = static fn (string $key): array => ['help' => 'aDolibarr::global.field_' . $key . '_help'];

        return new ConnectorManifest(
            // aFina before 0.1.72 takes no account form.
            ...(property_exists(ConnectorManifest::class, 'accountPattern')
                ? ['accountPattern' => self::ACCOUNT_PATTERN, 'accountHelp' => 'aDolibarr::global.field_account_help'] : []),
            id: self::ID,
            labelKey: 'aDolibarr::global.connector_dolibarr',
            package: 'elcreator/adolibarr',
            version: aDolibarrServiceProvider::VERSION,
            type: 'erp',
            domains: [...self::DOMAINS, 'supplier', 'purchase_order', 'invoice_ref', 'intervention'],
            publicSettings: [
                $field('label', 'string'),
                $field('base_url', 'string', true, ['pattern' => self::URL_PATTERN] + $help('base_url')),
                $field('api_path', 'string', false, ['default' => $defaults->apiPath] + $help('api_path')),
                $field(DolibarrDay::FIELD, 'select', false, ['options' => \DateTimeZone::listIdentifiers()] + $help(DolibarrDay::FIELD)),
                $field('verify_tls', 'bool', false, ['default' => $defaults->verifyTls]),
                $field('allow_http', 'bool'),
                $field('timeout', 'int', false, ['default' => $defaults->timeout]),
                $field('connect_timeout', 'int', false, ['default' => $defaults->connectTimeout]),
                $field('read_retries', 'int', false, ['default' => $defaults->readRetries]),
            ],
            secretSettings: [$field('api_key', 'string', true, $help('api_key'))],
            operations: [],
            environments: ['live', 'test'],
            connectorClass: self::class,
        );
    }

    /**
     * Asked by aFina (0.1.72) before the settings are stored.
     *
     * @param array<string, mixed> $fields
     * @return array<string, string>
     */
    public static function validateSettings(array $fields, string $environment): array
    {
        $errors = [];
        $zone = trim((string) ($fields[DolibarrDay::FIELD] ?? ''));

        if ($zone !== '' && !DolibarrDay::isZone($zone)) {
            $errors[DolibarrDay::FIELD] = 'Enter the name of a time zone, such as Europe/Bratislava or America/Chicago; an offset such as +02:00 is none.';
        }

        try {
            ConnectionSettings::fromArray($fields);
        } catch (DolibarrException $e) {
            // Only the address can be refused there; the numbers are clamped.
            $http = stripos(trim((string) ($fields['base_url'] ?? '')), 'http://') === 0;

            $errors['base_url'] = $e->getMessage() . ($http ? ' Plain http:// needs "Allow plain HTTP".' : '');
        }

        return $errors;
    }

    public function capabilities(ConnectionInterface $connection): array
    {
        return $connection->capabilities();
    }

    /** @return array<string, mixed> */
    public function health(ConnectionInterface $connection): array
    {
        if (!$connection instanceof Connection) {
            $connection = $this->connections->get($connection->id());
        }

        $config = $connection->config();
        $domains = is_array($config['domains'] ?? null) ? array_values($config['domains']) : self::DOMAINS;

        $report = (new HealthCheck($this->http, $this->budgetSeconds))->run($config, $this->apiKey($connection), $domains, $this->clientDefaults);
        $kernel = $this->kernel ?? new KernelSupport();

        if (DolibarrDay::zone($config) === null) {
            // A warning degrades the connection and stops nothing. First, as aFina cuts a long message at its end.
            $report = new HealthReport([['id' => DolibarrDay::FIELD, 'status' => 'warn', 'code' => 'TIME_ZONE_NOT_SET', 'message_key' => 'aDolibarr::global.health_time_zone',
                'replace' => []], ...$report->steps], $report->version, $report->features, $report->durationMs);
        }

        if (!$kernel->supported()) {
            // Dolibarr may answer, but without the kernel APIs nothing is exported.
            $report = new HealthReport([['id' => 'kernel', 'status' => 'fail', 'code' => 'AFINA_TOO_OLD', 'message_key' => 'aDolibarr::global.error_afina_too_old',
                'replace' => ['missing' => implode(', ', $kernel->missing())]], ...$report->steps], $report->version, $report->features, $report->durationMs);
        }

        return $report->toArray();
    }

    /** aFina K28: the mapping value check of the manager form and the mapping tools. */
    public function validateMapping(ConnectionInterface $connection, string $domain, string $siteValue, mixed $serviceValue): MappingCheck
    {
        if (!$connection instanceof Connection) {
            $connection = $this->connections->get($connection->id());
        }

        try {
            return (new MappingValueCheck(fn () => $this->client($connection, $this->checkTimeout)))->check($domain, $serviceValue);
        } catch (DolibarrException $e) {
            throw new MappingCheckFailed(match (true) {
                $e->serviceDown() => MappingCheckFailed::UNAVAILABLE,
                in_array($e->errorCode, ['AUTH_INVALID', 'PERMISSION_DENIED', 'MODULE_DISABLED'], true) => MappingCheckFailed::PERMISSION_DENIED,
                default => MappingCheckFailed::FAILED,
            }, $e->errorCode, $e);
        }
    }

    /**
     * A client of the connection with its stored (or env-declared) API key. With $timeout it is
     * for one quick read: both timeouts are capped by it and nothing is retried.
     */
    public function client(Connection $connection, ?int $timeout = null): DolibarrClient
    {
        $settings = ConnectionSettings::fromArray($connection->config(), $this->clientDefaults);

        if ($timeout !== null) {
            $settings = $settings->with(min($settings->timeout, $timeout), min($settings->connectTimeout, $timeout), 0);
        }

        return new DolibarrClient($settings, $this->apiKey($connection), $this->http);
    }

    private function apiKey(Connection $connection): string
    {
        $env = (string) ($connection->config()['api_key_env'] ?? '');

        // An env-declared key is read at call time and never stored.
        return $env !== '' ? (string) getenv($env) : (string) ($this->connections->credentials($connection->id())['api_key'] ?? '');
    }
}
