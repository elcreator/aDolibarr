<?php

namespace Elcreator\aDolibarr\Dolibarr;

use Elcreator\aDolibarr\Connection\ConnectionSettings;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;

/**
 * Dolibarr REST client: HTTPS only, `DOLAPIKEY` header, bounded timeouts.
 *
 * Only GET is retried (transport errors, 502/503/504); writes are never
 * retried here, the kernel's operation runner owns write recovery. Redirects
 * are followed for GET within the same origin only: the API key is never
 * sent to another host.
 */
final class DolibarrClient
{
    private const MAX_REDIRECTS = 3;
    private const RETRY_STATUSES = [502, 503, 504];

    /** @var \Closure(int): void */
    private \Closure $sleep;
    /** @var \Closure(): void|null runs before every HTTP request of a counting copy, retries and redirects included; it throws to stop it */
    private ?\Closure $beforeRequest = null;

    /** @param ?callable(int): void $sleep microsecond sleeper, replaceable in tests */
    public function __construct(
        private ConnectionSettings $settings,
        private string $apiKey,
        private Factory $http,
        ?callable $sleep = null,
    ) {
        $this->sleep = $sleep !== null ? \Closure::fromCallable($sleep) : static function (int $us): void {
            usleep($us);
        };
    }

    /** A copy that calls `$before` ahead of every request it sends, so a bound can stop what a third-party reader asks. */
    public function counting(\Closure $before): self
    {
        $copy = clone $this;
        $copy->beforeRequest = $before;

        return $copy;
    }

    /** @param array<string, scalar|null> $query */
    public function get(string $path, array $query = []): DolibarrResponse
    {
        return $this->request('GET', $path, $query);
    }

    /** @param array<string, scalar|null> $query */
    public function request(string $method, string $path, array $query = [], ?array $json = null): DolibarrResponse
    {
        $method = strtoupper($method);
        $url = $this->settings->apiBase() . '/' . ltrim($path, '/');
        $attempts = $method === 'GET' ? $this->settings->readRetries + 1 : 1;
        $started = hrtime(true);

        for ($attempt = 1; ; $attempt++) {
            try {
                $response = $this->send($method, $url, $query, $json);
                $retryable = in_array($response->status(), self::RETRY_STATUSES, true);
            } catch (DolibarrException $e) {
                if ($attempt >= $attempts || !in_array($e->errorCode, ['CONNECTION_UNREACHABLE', 'TIMEOUT'], true)) {
                    throw $e;
                }
                $response = null;
                $retryable = true;
            }

            if ($response !== null && !$retryable) {
                return $this->interpret($method, $path, $response, $started);
            }

            if ($attempt >= $attempts) {
                return $this->interpret($method, $path, $response, $started);
            }

            // Jittered backoff, 0.5 s growing to 2 s.
            $base = min(2_000_000, 500_000 * (2 ** ($attempt - 1)));
            ($this->sleep)($base + random_int(0, (int) ($base / 4)));
        }
    }

    /**
     * Every row of a list endpoint. Paging ends on an empty page, a short page
     * or a 404 (Dolibarr answers 404 for some empty lists); a `pagination_data`
     * wrapper is understood when the endpoint returns one.
     *
     * @param array<string, scalar|null> $query
     * @return \Generator<int, array<string, mixed>>
     */
    public function paginate(string $path, array $query = [], int $limit = 100, bool $paginationData = false): \Generator
    {
        for ($page = 0; ; $page++) {
            $params = $query + ['limit' => $limit, 'page' => $page];

            if ($paginationData) {
                $params['pagination_data'] = 'true';
            }

            try {
                $data = $this->get($path, $params)->data;
            } catch (DolibarrException $e) {
                if ($e->errorCode === 'NOT_FOUND') {
                    return;
                }
                throw $e;
            }

            $last = false;

            if (is_array($data) && array_key_exists('data', $data) && isset($data['pagination'])) {
                $last = $page + 1 >= (int) ($data['pagination']['page_count'] ?? 0);
                $data = $data['data'];
            }

            $rows = is_array($data) ? array_values($data) : [];

            foreach ($rows as $row) {
                yield $row;
            }

            if ($rows === [] || $last || count($rows) < $limit) {
                return;
            }
        }
    }

    /** @param array<string, scalar|null> $query */
    private function send(string $method, string $url, array $query, ?array $json): Response
    {
        $origin = $this->origin($url);

        for ($hop = 0; ; $hop++) {
            // Every attempt and redirect hop is a request of its own to a bound.
            if ($this->beforeRequest !== null) {
                ($this->beforeRequest)();
            }

            try {
                $response = $this->http
                    ->withHeaders(['DOLAPIKEY' => $this->apiKey, 'Accept' => 'application/json'])
                    ->timeout($this->settings->timeout)
                    ->connectTimeout($this->settings->connectTimeout)
                    ->withOptions(['allow_redirects' => false, 'verify' => $this->settings->verifyTls])
                    ->send($method, $url, array_filter([
                        'query' => $query === [] ? null : $query,
                        'json' => $json,
                    ], static fn ($v) => $v !== null));
            } catch (ConnectionException $e) {
                throw $this->transportError($e->getMessage());
            }

            // 304 is an answer, not a redirect: Dolibarr sends it for an order that is already validated.
            if ($response->status() < 300 || $response->status() >= 400 || $response->status() === 304) {
                return $response;
            }

            $target = $this->resolve($url, (string) $response->header('Location'));

            if ($method !== 'GET' || $hop >= self::MAX_REDIRECTS || $target === null || $this->origin($target) !== $origin) {
                throw new DolibarrException('REDIRECT_REFUSED', 'Dolibarr redirected the request to another origin; not followed.', $response->status());
            }

            // The target carries its own query string.
            $url = $target;
            $query = [];
        }
    }

    private function interpret(string $method, string $path, ?Response $response, int $started): DolibarrResponse
    {
        $ms = (int) ((hrtime(true) - $started) / 1_000_000);

        if ($response === null) {
            throw new DolibarrException('CONNECTION_UNREACHABLE', 'Dolibarr cannot be reached.');
        }

        $status = $response->status();

        if ($status >= 200 && $status < 300) {
            $data = json_decode($response->body(), true);

            if ($data === null && strtolower(trim($response->body())) !== 'null') {
                throw new DolibarrException('INVALID_RESPONSE', "{$method} {$path}: the response is not valid JSON.", $status);
            }

            return new DolibarrResponse($status, $data, $ms);
        }

        throw new DolibarrException($this->codeFor($status), $this->scrub("{$method} {$path}: HTTP {$status}" . $this->detail($response)), $status,
            in_array($status, [429, 503], true) ? self::retryAfter($response->header('Retry-After')) : null);
    }

    /** Seconds from a Retry-After header (seconds or an HTTP date), at most a day; null without a usable one. */
    private static function retryAfter(string $header): ?int
    {
        $header = trim($header);

        if ($header === '') {
            return null;
        }

        $seconds = ctype_digit($header) ? (int) $header : (($at = strtotime($header)) === false ? null : $at - time());

        return $seconds === null ? null : max(0, min(86400, $seconds));
    }

    private function codeFor(int $status): string
    {
        return match (true) {
            $status === 400, $status === 422 => 'VALIDATION',
            $status === 401 => 'AUTH_INVALID',
            $status === 403 => 'PERMISSION_DENIED',
            $status === 404 => 'NOT_FOUND',
            $status === 304 => 'NOT_MODIFIED',
            $status === 409 => 'CONFLICT',
            $status === 429 => 'RATE_LIMITED',
            $status === 501 => 'MODULE_DISABLED',
            default => 'SERVER_ERROR',
        };
    }

    /** Dolibarr's own error text, when the body is its JSON error envelope. */
    private function detail(Response $response): string
    {
        $message = json_decode($response->body(), true)['error']['message'] ?? null;

        return is_string($message) && $message !== '' ? ': ' . mb_substr($message, 0, 200) : '';
    }

    private function transportError(string $message): DolibarrException
    {
        $code = match (true) {
            (bool) preg_match('/cURL error (28)\b|timed out|timeout/i', $message) => 'TIMEOUT',
            (bool) preg_match('/cURL error (35|51|58|59|60|77|83)\b|ssl|certificate|tls/i', $message) => 'TLS_ERROR',
            default => 'CONNECTION_UNREACHABLE',
        };

        // The transport message is not forwarded: it can echo request details.
        return new DolibarrException($code, match ($code) {
            'TIMEOUT' => 'Dolibarr did not answer in time.',
            'TLS_ERROR' => 'The TLS handshake with Dolibarr failed.',
            default => 'Dolibarr cannot be reached.',
        });
    }

    private function scrub(string $text): string
    {
        return SecretMask::scrub($text, [$this->apiKey]);
    }

    private function origin(string $url): string
    {
        $p = parse_url($url) ?: [];
        $scheme = strtolower((string) ($p['scheme'] ?? ''));
        $port = $p['port'] ?? ($scheme === 'https' ? 443 : 80);

        return $scheme . '://' . strtolower((string) ($p['host'] ?? '')) . ':' . $port;
    }

    /** Absolute target of a `Location` header, or null when it is empty. */
    private function resolve(string $base, string $location): ?string
    {
        if ($location === '') {
            return null;
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $location)) {
            return $location;
        }

        $p = parse_url($base);
        $root = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');

        return str_starts_with($location, '/') ? $root . $location : null;
    }
}
