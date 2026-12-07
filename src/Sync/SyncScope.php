<?php

namespace Elcreator\aDolibarr\Sync;

use Elcreator\aDolibarr\Connection\DolibarrConnector;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\References\ReferenceQuery;

/** Where a sync runs: one connection and environment of one shop (`site`). */
final readonly class SyncScope
{
    public function __construct(
        public string $connectionId,
        public string $environment = 'live',
        public string $site = 'default',
    ) {
    }

    /** @param array<string, mixed> $config `cms.settings.aDolibarr`; the connection's own `site` wins */
    public static function forConnection(Connection $connection, array $config): self
    {
        return new self($connection->id(), $connection->environment(), (string) ($connection->config()['site'] ?? $config['site'] ?? 'default'));
    }

    public function reference(string $entityType, string $localType, string $localId): ReferenceQuery
    {
        return new ReferenceQuery(DolibarrConnector::ID, $entityType, $localType, $localId, $this->connectionId, $this->environment);
    }
}
