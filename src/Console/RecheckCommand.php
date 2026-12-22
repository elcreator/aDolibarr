<?php

namespace Elcreator\aDolibarr\Console;

use Elcreator\aDolibarr\aDolibarrServiceProvider;
use Elcreator\aDolibarr\Connection\DolibarrConnector;
use Elcreator\aDolibarr\Invoices\InvoiceStore;
use Elcreator\aDolibarr\Invoices\InvoiceTracer;
use Elcreator\aDolibarr\KernelSupport;
use Elcreator\aDolibarr\Reconciliation\OrderAccess;
use Elcreator\aDolibarr\Reconciliation\OrderReconciliation;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Reconciliation\ObserveResult;
use Elcreator\aFina\Reconciliation\ReconciliationException;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Console\Command;
use Illuminate\Contracts\Container\Container;

/** Reads completed exports again and has aFina compare them. The scheduler runs it every `recheck.interval_minutes`; it never writes to Dolibarr. */
class RecheckCommand extends Command
{
    public const NAME = 'adolibarr:recheck';

    protected $signature = self::NAME . ' {connection? : Connection id or account; every active Dolibarr connection when omitted} {--order= : Shop order id: read only this one, now}';

    protected $description = 'Read exported orders in Dolibarr again and compare them with what was sent; only reads Dolibarr.';

    public function handle(Container $app): int
    {
        $kernel = KernelSupport::of($app);

        if (!$kernel->supported()) {
            $this->error($kernel->message());

            return self::FAILURE;
        }

        $wanted = (string) ($this->argument('connection') ?? '');
        $orderId = (string) ($this->option('order') ?? '');
        $connections = !ConnectionRepository::installed() ? [] : array_filter(
            $app->make(ConnectionRepository::class)->list(DolibarrConnector::ID),
            static fn (Connection $c) => in_array($c->status(), OrderAccess::ACTIVE, true) && ($wanted === '' || in_array($wanted, [$c->id(), $c->accountKey()], true)),
        );

        if ($connections === []) {
            $wanted === '' || $this->error("[adolibarr:recheck] no active Dolibarr connection {$wanted}.");

            return $wanted === '' ? self::SUCCESS : self::FAILURE;
        }

        $config = (array) $app['config']->get('cms.settings.' . aDolibarrServiceProvider::NAME);
        $failed = false;

        foreach ($connections as $connection) {
            $label = "[adolibarr:recheck] {$connection->accountKey()} {$connection->environment()}: ";

            try {
                $until = hrtime(true) + max(1, (int) ($config['recheck']['max_seconds'] ?? 45)) * 1_000_000_000;
                $access = OrderAccess::forConnection($connection, $app, $config);
                $orders = OrderReconciliation::make($app, $access);
                $failed = !($orderId !== '' ? $this->order($orders, $orderId, $label) : $this->poll($orders, (array) ($config['recheck'] ?? []), $label)) || $failed;
                $failed = !$this->invoices(static fn () => InvoiceTracer::make($access, $app, $config), $orderId, $config, $label, $until) || $failed;
            } catch (\Throwable $e) {
                // One connection that cannot be listed holds up no other; the next run goes on where this one stopped.
                $failed = true;
                $this->error($label . SecretMask::redact($e->getMessage(), 300));
                $app->bound('log') && $app->make('log')->warning('aDolibarr: exported orders could not be checked', ['connection' => $connection->id(), 'error' => SecretMask::redact($e->getMessage(), 300)]);
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @param array<string, mixed> $bounds the `recheck` config */
    private function poll(OrderReconciliation $orders, array $bounds, string $label): bool
    {
        $until = hrtime(true) + max(1, (int) ($bounds['max_seconds'] ?? 45)) * 1_000_000_000;
        $result = $orders->poll(max(1, (int) ($bounds['max_pages'] ?? 20)), max(1, (int) ($bounds['max_reads'] ?? 50)), max(0, (int) ($bounds['stale_days'] ?? 7)),
            static fn (): bool => hrtime(true) < $until);

        if ($result === null) {
            $this->line($label . 'no completed export to check.');

            return true;
        }

        $this->line($label . "{$result->checked} checked, {$result->changed} with something new, {$result->reads} read by id, {$result->failed} not readable"
            . ($result->stopped === null ? '.' : "; stopped early ({$result->stopped}), the next run goes on."));

        return $result->stopped !== 'failing';
    }

    /**
     * Follows the invoices of exported orders: one order now, or what is due within the `invoices` bounds and the time
     * left of the connection's run.
     *
     * @param \Closure(): InvoiceTracer $tracer
     * @param array<string, mixed> $config `cms.settings.aDolibarr`
     */
    private function invoices(\Closure $tracer, string $orderId, array $config, string $label, int $until): bool
    {
        $bounds = (array) ($config['invoices'] ?? []);

        if (($bounds['trace'] ?? true) !== true || !InvoiceStore::installed()) {
            return true;
        }

        $tracer = $tracer();

        if ($orderId === '') {
            $traced = $tracer->poll(max(1, (int) ($bounds['max_orders'] ?? 20)), max(4, (int) ($bounds['max_reads'] ?? 80)), static fn (): bool => hrtime(true) < $until);
            $traced === 0 || $this->line($label . "invoices of {$traced} exported orders followed.");

            return true;
        }

        try {
            $trace = $tracer->trace($orderId);
        } catch (\Throwable $e) {
            $this->error($label . 'invoices not read: ' . SecretMask::redact($e->getMessage(), 300));

            return false;
        }

        // An order without a completed export was reported by the comparison above.
        $view = $trace === null ? null : $tracer->view($orderId);
        $view === null || $this->line($label . "order {$orderId} invoices: {$view['state']}, " . count($view['invoices']) . ' found'
            . ($view['review'] === null ? '.' : "; a person has to decide ({$view['review']})."));

        return true;
    }

    private function order(OrderReconciliation $orders, string $orderId, string $label): bool
    {
        try {
            $result = $orders->recheck($orderId);
        } catch (ReconciliationException $e) {
            $this->error($label . $e->getMessage());

            return false;
        }

        if ($result === null) {
            $this->error($label . "order {$orderId} has no completed export.");

            return false;
        }

        $seen = OrderReconciliation::describe($result->record);
        $read = in_array($result->outcome, [ObserveResult::COMPARED, ObserveResult::SAME], true);
        $this->line($label . "order {$orderId}: " . ($read ? $seen['classification'] : "not compared ({$result->outcome}" . ($seen['failure'] === null ? '' : ", {$seen['failure']}") . ')')
            . ($seen['review'] === null ? '' : "; a person has to decide ({$seen['review']})") . '.');

        return $read;
    }
}
