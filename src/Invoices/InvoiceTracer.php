<?php

namespace Elcreator\aDolibarr\Invoices;

use Carbon\Carbon;
use Elcreator\aDolibarr\Connection\DolibarrConnector;
use Elcreator\aDolibarr\Dolibarr\DolibarrException;
use Elcreator\aDolibarr\Orders\OrderExporter;
use Elcreator\aDolibarr\Reconciliation\OrderAccess;
use Elcreator\aDolibarr\Reconciliation\OrderReconciliation;
use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aFina\Documents\Issuers\DocumentIssuers;
use Elcreator\aFina\Documents\Issuers\IssuerAssignment;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aFina\Review\ReviewException;
use Illuminate\Contracts\Container\Container;

/**
 * Follows an exported order into Dolibarr's invoicing: which invoices Dolibarr links to it, and for each the invoice,
 * credit, payment and posting status apart. Only reads Dolibarr. Each invoice is bound to the order in aFina's
 * references (entity `invoice`, role = the invoice id), so one order may have several invoices and one invoice
 * several orders.
 */
final class InvoiceTracer
{
    public const ENTITY = 'invoice';

    public const PENDING = 'pending';
    public const LINKED = 'linked';
    public const MISSING_LINK = 'missing_link';
    public const OTHER_ISSUER = 'other_issuer';

    /** Dolibarr says the order is invoiced, but links no invoice to it. */
    public const REVIEW_MISSING = 'INVOICE_LINK_MISSING';
    /** Another service issues the order's documents, and Dolibarr has an invoice of it too. */
    public const REVIEW_OTHER_ISSUER = 'INVOICE_OTHER_ISSUER';

    /**
     * @param \Closure(string $environment, string $source, string $orderId): ?string $issuer the service aFina gave the
     *        order's documents to, null when none is assigned
     */
    public function __construct(
        private SyncScope $scope,
        private InvoiceReader $reader,
        private ExternalReferenceRepository $references,
        private InvoiceStore $store,
        private ?\Closure $issuer = null,
        private ?MoneyReporter $money = null,
        private int $intervalHours = 24,
        private int $staleDays = 7,
    ) {
    }

    /**
     * The tracer of a connection as the site is set up: a PostingReader the site bound, aFina's issuer of the order,
     * and the money reports when `invoices.report_money` is on and aFina has the ledger.
     *
     * @param array<string, mixed> $config `cms.settings.aDolibarr`
     */
    public static function make(OrderAccess $access, Container $app, array $config): self
    {
        $invoices = (array) ($config['invoices'] ?? []);
        $money = null;

        if (($invoices['report_money'] ?? false) === true && MoneyReporter::supported()) {
            $providers = $app->make(ProviderRegistry::class);
            $providers->hasInternalSource(MoneyReporter::SOURCE) || $providers->registerInternalSource(MoneyReporter::SOURCE);
            $money = new MoneyReporter($app->make(ExternalMoneyLedger::class), $app->make(ExternalReferenceRepository::class), static function (string $orderId) use ($access): ?int {
                try {
                    return $access->shop()->get($orderId)->total->amount_minor;
                } catch (\Throwable) {
                    return null;
                }
            });
        }

        return new self($access->scope, new InvoiceReader($access->client(), $app->bound(PostingReader::class) ? $app->make(PostingReader::class) : null),
            $app->make(ExternalReferenceRepository::class), new InvoiceStore(), self::issuer($app), $money,
            max(1, (int) ($invoices['interval_hours'] ?? 24)), max(1, (int) ($invoices['stale_days'] ?? 7)));
    }

    /**
     * The service aFina gave an order's documents to; null when none is assigned or aFina cannot say.
     *
     * @return \Closure(string, string, string): ?string
     */
    public static function issuer(Container $app): \Closure
    {
        return static function (string $environment, string $source, string $orderId) use ($app): ?string {
            try {
                $assignment = $app->make(DocumentIssuers::class)->assignment(new OrderIdentity($environment, $source, $orderId));
            } catch (\Throwable) {
                return null;
            }

            return $assignment !== null && $assignment->state === IssuerAssignment::ASSIGNED && $assignment->provider !== '' ? $assignment->provider : null;
        };
    }

    /**
     * Traces the orders that are due, then exported orders never traced, until a bound is reached.
     *
     * @param \Closure(): bool|null $goOn false stops before the next order
     * @return int orders traced
     */
    public function poll(int $maxOrders, int $maxRequests, ?\Closure $goOn = null): int
    {
        $done = 0;
        $orders = $this->store->due($this->scope->connectionId, $this->scope->environment, $maxOrders);
        $orders = array_merge($orders, $this->store->untraced($this->scope->connectionId, $this->scope->environment, max(0, $maxOrders - count($orders))));

        foreach ($orders as $orderId) {
            if ($this->reader->requests >= $maxRequests || ($goOn !== null && !$goOn())) {
                break;
            }

            try {
                $this->trace($orderId);
            } catch (DolibarrException) {
                // Says nothing about the invoices: the next run reads again.
            }

            $done++;
        }

        return $done;
    }

    /**
     * Reads the order's invoices again and stores what changed.
     *
     * @return object|null the trace; null when the order was never exported through this connection
     * @throws DolibarrException when Dolibarr cannot be read now; nothing is changed then but the next check
     */
    public function trace(string $orderId): ?object
    {
        $export = $this->references->find($this->scope->reference(OrderExporter::ENTITY, 'order', $orderId));

        if ($export === null) {
            return null;
        }

        [$connection, $environment] = [$this->scope->connectionId, $this->scope->environment];
        $source = (string) ($export->metadata['commerce_source'] ?? '');
        $base = ['commerce_source' => $source, 'dolibarr_order_id' => $export->externalId];

        if (!OrderReconciliation::completed($export)) {
            // The export has not finished: its delivery says where it stands.
            return $this->store->saveTrace($connection, $environment, $orderId, $base + ['state' => self::PENDING, 'next_check_at' => $this->next(false)]);
        }

        try {
            $remote = $this->reader->order($export->externalId);
        } catch (DolibarrException $e) {
            $this->store->saveTrace($connection, $environment, $orderId, $base + ['next_check_at' => $this->next(false)]);

            throw $e;
        }

        $known = $this->store->links($connection, $environment, $orderId);
        $manual = array_map(static fn (object $row) => (string) $row->invoice_id, array_filter($known, static fn (object $row) => $row->link === 'manual'));
        $previous = [];

        foreach ($known as $row) {
            $previous[(string) $row->invoice_id] = $row;
        }

        // Unknown when Dolibarr does not list the order's linked objects: the rows read before are kept as they are.
        $linked = $remote['invoices'];
        $ids = array_values(array_unique(array_merge($linked ?? array_map(static fn (object $row) => (string) $row->invoice_id,
            array_filter($known, static fn (object $row) => $row->link === 'linked')), $manual)));
        $invoices = 0;
        $settled = true;

        foreach ($ids as $id) {
            $invoice = $this->reader->invoice($id);

            if ($invoice !== null && (int) ($invoice['type'] ?? 0) === InvoiceFacts::TYPE_CREDIT_NOTE) {
                continue; // a credit note linked to the order counts on the invoice it corrects
            }

            $facts = $invoice === null ? InvoiceFacts::gone($id) : $this->reader->facts($invoice);
            $link = in_array($id, $manual, true) ? 'manual' : 'linked';

            if ($invoice !== null) {
                $this->references->attach(new ReferenceBinding($this->binding($orderId, $id), $id, ['link' => $link]));
                $invoices++;
                $settled = $settled && in_array($facts->status, ['paid', 'abandoned'], true) && $facts->postingStatus !== 'not_posted';
                $this->money?->report($this->scope, $source, $facts, isset($previous[$id]) ? $previous[$id] : null);
            }

            $this->store->saveLink($connection, $environment, $orderId, $id, $link, $facts->columns());
        }

        if ($linked !== null) {
            $this->store->unlink($connection, $environment, $orderId, $linked);
        }

        $issuer = $this->issuer === null || $source === '' ? null : ($this->issuer)($environment, $source, $orderId);
        $state = match (true) {
            $invoices > 0 && $issuer !== null && $issuer !== DolibarrConnector::ID && $issuer !== 'nobody' => self::OTHER_ISSUER,
            $invoices > 0 => self::LINKED,
            $remote['billed'] === true => self::MISSING_LINK,
            default => self::PENDING,
        };

        return $this->store->saveTrace($connection, $environment, $orderId, $base + $this->review($connection, $environment, $orderId, $state)
            + ['state' => $state, 'checked_at' => Carbon::now(), 'next_check_at' => $this->next($state === self::LINKED && $settled)]);
    }

    /**
     * Binds an invoice a manager named to the order, once Dolibarr shows that it may be the order's: an issued invoice
     * (not a credit note) of the same thirdparty. Then reads the order again.
     *
     * @throws ReviewException when the invoice cannot be the order's or Dolibarr cannot be read
     */
    public function link(string $orderId, string $invoiceId, string $actor, string $reason): object
    {
        $export = $this->references->find($this->scope->reference(OrderExporter::ENTITY, 'order', $orderId));

        if ($export === null || !OrderReconciliation::completed($export)) {
            throw new ReviewException('The order has no completed export through this connection.');
        }

        try {
            $order = $this->reader->order($export->externalId);
            $invoice = $this->reader->invoice($invoiceId);
        } catch (DolibarrException $e) {
            throw new ReviewException('Dolibarr cannot be read now: ' . $e->getMessage());
        }

        $refusal = match (true) {
            $invoice === null => "Dolibarr has no invoice {$invoiceId}.",
            (int) ($invoice['type'] ?? 0) === InvoiceFacts::TYPE_CREDIT_NOTE => "Invoice {$invoiceId} is a credit note.",
            !in_array((string) ($invoice['status'] ?? $invoice['statut'] ?? ''), ['1', '2'], true) => "Invoice {$invoiceId} is not issued (a draft or abandoned).",
            $order['socid'] === null || (string) ($invoice['socid'] ?? '') !== $order['socid'] => "Invoice {$invoiceId} is not for the thirdparty of the order.",
            default => null,
        };

        if ($refusal !== null) {
            throw new ReviewException($refusal);
        }

        $facts = $this->reader->facts($invoice);
        $this->store->saveLink($this->scope->connectionId, $this->scope->environment, $orderId, $invoiceId, 'manual', $facts->columns());
        $this->store->saveTrace($this->scope->connectionId, $this->scope->environment, $orderId, ['decided_by' => $actor, 'decided_action' => 'link',
            'decided_reason' => $reason === '' ? null : $reason, 'decided_at' => Carbon::now()]);

        try {
            return $this->trace($orderId);
        } catch (DolibarrException $e) {
            throw new ReviewException('The invoice is linked; reading the order again failed: ' . $e->getMessage());
        }
    }

    /**
     * The order's invoices as stored. The order's own balance is null when an invoice is shared with another order
     * (its share is not known) or a part is unknown.
     *
     * @return array<string, mixed>|null
     */
    public function view(string $orderId): ?array
    {
        $trace = $this->store->trace($this->scope->connectionId, $this->scope->environment, $orderId);

        if ($trace === null) {
            return null;
        }

        $invoices = [];
        $sums = ['invoiced_minor' => 0, 'paid_minor' => 0, 'credited_minor' => 0, 'remaining_minor' => 0];
        $currency = null;

        foreach ($this->store->links($this->scope->connectionId, $this->scope->environment, $orderId) as $row) {
            if ($row->link === 'unlinked' || $row->invoice_status === 'gone') {
                continue;
            }

            $invoices[] = [
                'id' => $row->invoice_id, 'ref' => $row->invoice_ref, 'link' => $row->link, 'status' => $row->invoice_status, 'currency' => $row->currency,
                'issued_at' => $row->issued_at, 'validated_at' => $row->validated_at, 'total_minor' => self::int($row->total_minor),
                'payment' => ['status' => $row->payment_status, 'paid_minor' => self::int($row->paid_minor), 'payments' => json_decode((string) $row->payments, true) ?: []],
                'credit' => ['status' => $row->credit_status, 'credited_minor' => self::int($row->credited_minor), 'credit_notes' => json_decode((string) $row->credits, true) ?: []],
                'remaining_minor' => self::int($row->remaining_minor),
                'posting' => ['status' => $row->posting_status, 'posted_at' => $row->posted_at, 'reason' => $row->posting_reason],
                'orders_on_invoice' => (int) $row->orders_on_invoice,
            ];
            $shared = (int) $row->orders_on_invoice !== 1;
            $currency ??= $row->currency;

            foreach (['invoiced_minor' => 'total_minor', 'paid_minor' => 'paid_minor', 'credited_minor' => 'credited_minor', 'remaining_minor' => 'remaining_minor'] as $sum => $column) {
                $sums[$sum] = $sums[$sum] === null || $shared || $row->{$column} === null || $row->currency !== $currency ? null : $sums[$sum] + (int) $row->{$column};
            }
        }

        return [
            'state' => $trace->state, 'dolibarr_order_id' => $trace->dolibarr_order_id, 'checked_at' => $trace->checked_at, 'review' => $trace->review_code,
            'currency' => $currency, 'balance' => $invoices === [] ? null : $sums, 'invoices' => $invoices,
        ];
    }

    /** The order's local identity for its binding to one invoice. */
    public function binding(string $orderId, string $invoiceId): ReferenceQuery
    {
        return new ReferenceQuery(DolibarrConnector::ID, self::ENTITY, 'order', $orderId, $this->scope->connectionId, $this->scope->environment, role: $invoiceId);
    }

    /** Opens the review the state needs, keeps an open one of the same code, and closes it once the reading shows it gone. */
    private function review(string $connection, string $environment, string $orderId, string $state): array
    {
        $code = match ($state) {
            self::MISSING_LINK => self::REVIEW_MISSING,
            self::OTHER_ISSUER => self::REVIEW_OTHER_ISSUER,
            default => null,
        };
        $trace = $this->store->trace($connection, $environment, $orderId);

        if ($code === ($trace?->review_code)) {
            return [];
        }

        return ['review_code' => $code, 'review_revision' => (int) ($trace?->review_revision ?? 0) + 1, 'review_opened_at' => $code === null ? null : Carbon::now()];
    }

    private function next(bool $settled): Carbon
    {
        return $settled ? Carbon::now()->addDays(max(1, $this->staleDays)) : Carbon::now()->addHours(max(1, $this->intervalHours));
    }

    private static function int(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }
}
