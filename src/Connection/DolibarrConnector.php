<?php

namespace Elcreator\aDolibarr\Connection;

use Elcreator\aDolibarr\aDolibarrServiceProvider;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connectors\ConnectorInterface;
use Elcreator\aFina\Connectors\ConnectorManifest;
use Illuminate\Http\Client\Factory;

final class DolibarrConnector implements ConnectorInterface
{
    public const ID = 'dolibarr';
    public const DOMAINS = ['customer', 'product', 'stock', 'sales_order', 'shipment'];

    public function __construct(
        private ConnectionRepository $connections,
        private Factory $http,
        private array $clientDefaults = [],
        private int $budgetSeconds = 5,
    ) {
    }

    public static function manifest(): ConnectorManifest
    {
        $field = static fn (string $key, string $type, bool $required = false): array => [
            'key' => $key, 'type' => $type, 'label' => 'aDolibarr::global.field_' . $key, 'required' => $required,
        ];

        return new ConnectorManifest(
            id: self::ID,
            labelKey: 'aDolibarr::global.connector_dolibarr',
            package: 'elcreator/adolibarr',
            version: aDolibarrServiceProvider::VERSION,
            type: 'erp',
            domains: [...self::DOMAINS, 'supplier', 'purchase_order', 'invoice_ref', 'intervention'],
            publicSettings: [
                $field('label', 'string'),
                $field('base_url', 'string', true),
                $field('api_path', 'string'),
                $field('verify_tls', 'bool'),
                $field('allow_http', 'bool'),
                $field('timeout', 'int'),
                $field('connect_timeout', 'int'),
                $field('read_retries', 'int'),
            ],
            secretSettings: [$field('api_key', 'string', true)],
            operations: [],
            environments: ['live', 'test'],
            connectorClass: self::class,
        );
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
        $env = (string) ($config['api_key_env'] ?? '');
        // An env-declared key is read at call time and never stored.
        $apiKey = $env !== '' ? (string) getenv($env) : (string) ($this->connections->credentials($connection->id())['api_key'] ?? '');
        $domains = is_array($config['domains'] ?? null) ? array_values($config['domains']) : self::DOMAINS;

        return (new HealthCheck($this->http, $this->budgetSeconds))
            ->run($config, $apiKey, $domains, $this->clientDefaults)
            ->toArray();
    }
}
