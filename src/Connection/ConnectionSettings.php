<?php

namespace Elcreator\aDolibarr\Connection;

use Elcreator\aDolibarr\Dolibarr\DolibarrException;

/** Validated non-secret settings of one Dolibarr connection. */
final class ConnectionSettings
{
    private function __construct(
        public readonly string $baseUrl,
        public readonly string $apiPath,
        public readonly bool $verifyTls,
        public readonly bool $allowHttp,
        public readonly int $timeout,
        public readonly int $connectTimeout,
        public readonly int $readRetries,
    ) {
    }

    /**
     * @param array<string, mixed> $config connection config
     * @param array<string, mixed> $defaults `cms.settings.aDolibarr.client`
     * @throws DolibarrException SETTINGS_INVALID
     */
    public static function fromArray(array $config, array $defaults = []): self
    {
        $get = static fn (string $key, mixed $fallback) => $config[$key] ?? $defaults[$key] ?? $fallback;
        $baseUrl = rtrim(trim((string) ($config['base_url'] ?? '')), '/');
        $allowHttp = filter_var($config['allow_http'] ?? false, FILTER_VALIDATE_BOOL);
        $parts = parse_url($baseUrl);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        if ($baseUrl === '' || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            throw new DolibarrException('SETTINGS_INVALID', 'The Dolibarr base URL is missing or malformed.');
        }

        if ($scheme !== 'https' && !($scheme === 'http' && $allowHttp)) {
            throw new DolibarrException('SETTINGS_INVALID', 'The Dolibarr base URL must use https.');
        }

        $apiPath = '/' . trim((string) $get('api_path', '/api/index.php'), '/');

        return new self(
            $baseUrl,
            $apiPath,
            filter_var($get('verify_tls', true), FILTER_VALIDATE_BOOL),
            $allowHttp,
            max(1, min(120, (int) $get('timeout', 20))),
            max(1, min(30, (int) $get('connect_timeout', 5))),
            max(0, min(5, (int) $get('read_retries', 2))),
        );
    }

    /** What applies where a connection names nothing; the address is only a stand-in. */
    public static function defaults(array $client): self
    {
        return self::fromArray(['base_url' => 'https://dolibarr.invalid'], $client);
    }

    public function with(?int $timeout = null, ?int $connectTimeout = null, ?int $readRetries = null): self
    {
        return new self(
            $this->baseUrl, $this->apiPath, $this->verifyTls, $this->allowHttp,
            $timeout ?? $this->timeout, $connectTimeout ?? $this->connectTimeout, $readRetries ?? $this->readRetries,
        );
    }

    public function apiBase(): string
    {
        return $this->baseUrl . $this->apiPath;
    }
}
