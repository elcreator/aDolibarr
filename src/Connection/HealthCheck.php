<?php

namespace Elcreator\aDolibarr\Connection;

use Elcreator\aDolibarr\Dolibarr\DolibarrClient;
use Elcreator\aDolibarr\Dolibarr\DolibarrException;
use Elcreator\aDolibarr\Dolibarr\DolibarrVersion;
use Elcreator\aDolibarr\Dolibarr\Features;
use Illuminate\Http\Client\Factory;

/**
 * "Test connection": validates settings, reads `/status` for the version and
 * runs one `limit=1` read per enabled domain. All reads; one budget for the
 * whole run (each request's timeout is capped by what is left of it).
 */
final class HealthCheck
{
    /** Domain => read endpoints probed with `limit=1`. */
    public const PROBES = [
        'customer' => ['thirdparties'],
        'product' => ['products'],
        'stock' => ['warehouses', 'products/{product}/stock'],
        'sales_order' => ['orders'],
        'shipment' => ['shipments'],
        'supplier' => ['thirdparties?mode=4'],
        'purchase_order' => ['supplierorders'],
        'invoice_ref' => ['invoices'],
        'intervention' => ['interventions'],
    ];

    /** @var \Closure(): float */
    private \Closure $clock;

    /** @param ?callable(): float $clock seconds, replaceable in tests */
    public function __construct(private Factory $http, private int $budgetSeconds = 5, ?callable $clock = null)
    {
        $this->clock = $clock !== null ? \Closure::fromCallable($clock) : static fn (): float => microtime(true);
    }

    /**
     * @param array<string, mixed> $config connection config
     * @param array<string, mixed> $defaults client defaults from configuration
     * @param list<string> $domains enabled domains
     */
    public function run(array $config, string $apiKey, array $domains, array $defaults = []): HealthReport
    {
        $start = ($this->clock)();
        $steps = [];
        $version = null;
        $features = [];

        try {
            $settings = ConnectionSettings::fromArray($config, $defaults);

            if ($apiKey === '') {
                throw new DolibarrException('SETTINGS_INVALID', 'The API key is missing.');
            }
            $steps[] = $this->step('settings', 'ok');
        } catch (DolibarrException $e) {
            $steps[] = $this->step('settings', 'fail', $e);

            return $this->report($steps, $version, $features, $start);
        }

        try {
            $status = $this->client($settings, $apiKey, $start)->get('status')->data;
            $version = DolibarrVersion::tryParse((string) ($status['success']['dolibarr_version'] ?? ''));

            if ($version === null) {
                throw new DolibarrException('INVALID_RESPONSE', 'Dolibarr did not report its version.');
            }

            $features = Features::for($version);

            if (!$features['supported']) {
                $steps[] = $this->step('status', 'fail', new DolibarrException('VERSION_UNSUPPORTED', 'Unsupported version.'), ['version' => (string) $version]);
            } elseif ((string) ($status['success']['access_locked'] ?? '0') !== '0') {
                $steps[] = $this->step('status', 'warn', null, ['version' => (string) $version], 'ACCESS_LOCKED');
            } else {
                $steps[] = $this->step('status', 'ok', null, ['version' => (string) $version]);
            }
        } catch (DolibarrException $e) {
            $steps[] = $this->step('status', 'fail', $e);

            return $this->report($steps, null, [], $start);
        }

        if (!$features['supported']) {
            return $this->report($steps, (string) $version, $features, $start);
        }

        $productId = null;

        foreach ($domains as $domain) {
            foreach (self::PROBES[$domain] ?? [] as $probe) {
                $id = 'probe:' . $domain . ':' . $probe;

                if (($this->clock)() - $start >= $this->budgetSeconds) {
                    $steps[] = $this->step($id, 'warn', null, ['domain' => $domain], 'BUDGET_EXHAUSTED', 'aDolibarr::global.health_skipped');
                    continue;
                }

                try {
                    if (str_contains($probe, '{product}')) {
                        $productId ??= $this->read($settings, $apiKey, $start, 'products')[0]['id'] ?? null;

                        if ($productId === null) {
                            continue; // no product to read stock for
                        }
                        $probe = str_replace('{product}', (string) $productId, $probe);
                    }

                    $data = $this->read($settings, $apiKey, $start, $probe);
                    $productId ??= $domain === 'product' ? ($data[0]['id'] ?? null) : null;
                    $steps[] = $this->step($id, 'ok', null, ['domain' => $domain]);
                } catch (DolibarrException $e) {
                    // Some lists answer 404 when empty: the module is there.
                    $steps[] = $e->errorCode === 'NOT_FOUND'
                        ? $this->step($id, 'ok', null, ['domain' => $domain])
                        : $this->step($id, 'fail', $e, ['domain' => $domain]);
                }
            }
        }

        return $this->report($steps, (string) $version, $features, $start);
    }

    /** @return mixed decoded list */
    private function read(ConnectionSettings $settings, string $apiKey, float $start, string $probe): mixed
    {
        $query = ['limit' => 1];

        if (str_contains($probe, '?')) {
            [$probe, $extra] = explode('?', $probe, 2);
            parse_str($extra, $parsed);
            $query += $parsed;
        }

        // The stock endpoint takes no `limit`.
        if (str_ends_with($probe, '/stock')) {
            $query = [];
        }

        return $this->client($settings, $apiKey, $start)->get($probe, $query)->data;
    }

    /** One attempt per request, with a timeout that fits the remaining budget. */
    private function client(ConnectionSettings $settings, string $apiKey, float $start): DolibarrClient
    {
        $left = max(1, (int) ceil($this->budgetSeconds - (($this->clock)() - $start)));

        return new DolibarrClient($settings->with(min($settings->timeout, $left), min($settings->connectTimeout, $left), 0), $apiKey, $this->http);
    }

    /** @param array<string, string> $replace */
    private function step(string $id, string $status, ?DolibarrException $e = null, array $replace = [], ?string $code = null, ?string $key = null): array
    {
        $family = explode(':', $id)[0];

        return [
            'id' => $id,
            'status' => $status,
            'code' => $e?->errorCode ?? $code,
            'message_key' => $key ?? ($e?->messageKey() ?? 'aDolibarr::global.health_' . $family),
            'replace' => $replace,
        ];
    }

    private function report(array $steps, ?string $version, array $features, float $start): HealthReport
    {
        return new HealthReport($steps, $version, $features, (int) ((($this->clock)() - $start) * 1000));
    }
}
