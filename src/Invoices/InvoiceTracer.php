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
use Elcreator\aFina\Privacy\Erasures;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceException;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aFina\Review\ReviewException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;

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
     * A detached invoice may carry money aFina's ledger counts for the order already: the ledger keeps an adopted movement,
     * so a person checks it. It closes only by their answer, never by a reading.
     */
    public const REVIEW_UNLINKED_MONEY = 'INVOICE_UNLINKED_MONEY';

    /** Reason code of a binding ended because Dolibarr no longer links the invoice to the order. */
    public const DETACH_REASON = 'dolibarr_unlinked';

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
        private int $intervalHours = 24,
        private int $staleDays = 7,
        private ?bool $detaches = null,
        private ?MoneyReporter $money = null,
    ) {
        // aFina before 0.1.84 cannot end a binding: the binding is only marked unlinked there.
        $this->detaches ??= method_exists($this->references, 'detach');
    }

    /**
     * The tracer of a connection as the site is set up: a PostingReader the site bound, aFina's issuer of the order, and
     * the money reports when `invoices.report_money` is on and aFina has the ledger.
     *
     * @param array<string, mixed> $config `cms.settings.aDolibarr`
     */
    public static function make(OrderAccess $access, Container $app, array $config): self
    {
        $invoices = (array) ($config['invoices'] ?? []);
        $money = ($invoices['report_money'] ?? false) === true && MoneyReporter::supported()
            ? new MoneyReporter($app->make(ExternalMoneyLedger::class), $app->make(ExternalReferenceRepository::class), static function (string $orderId) use ($access): ?array {
                try {
                    $order = $access->shop()->get($orderId);

                    return ['source' => $order->source, 'total' => $order->total];
                } catch (\Throwable) {
                    return null;
                }
            }) : null;

        return new self($access->scope, new InvoiceReader($access->client(), $app->bound(PostingReader::class) ? $app->make(PostingReader::class) : null),
            $app->make(ExternalReferenceRepository::class), new InvoiceStore(), self::issuer($app),
            max(1, (int) ($invoices['interval_hours'] ?? 24)), max(1, (int) ($invoices['stale_days'] ?? 7)), money: $money);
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
     * Traces the orders that are due, until a bound is reached. An exported order is due from its seed on.
     *
     * @param \Closure(): bool|null $goOn false stops before the next order
     * @return int orders traced
     */
    public function poll(int $maxOrders, int $maxRequests, ?\Closure $goOn = null): int
    {
        $done = 0;
        $orders = $this->store->due($this->scope->connectionId, $this->scope->environment, $maxOrders);
        // The bounds hold inside an order too: an order with many invoices is read over several runs.
        [$this->reader->limit, $this->reader->goOn] = [$this->reader->requests + $maxRequests, $goOn];

        try {
            foreach ($orders as $orderId) {
                if ($this->reader->requests >= $this->reader->limit || ($goOn !== null && !$goOn())) {
                    break;
                }

                try {
                    $this->trace($orderId);
                } catch (InvoiceBudgetReached) {
                    break;
                } catch (DolibarrException) {
                    // Says nothing about the invoices: the next run reads again.
                } catch (\Throwable $e) {
                    // Anything else, such as a binding aFina refuses: the order waits for its next check, never blocks the others.
                    $this->store->saveTrace($this->scope->connectionId, $this->scope->environment, $orderId, ['next_check_at' => $this->next(false)]);
                    function_exists('report') && report($e);
                }

                $done++;
            }
        } finally {
            [$this->reader->limit, $this->reader->goOn] = [null, null];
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

        $previous = $this->store->trace($connection, $environment, $orderId);
        $known = $this->store->links($connection, $environment, $orderId);
        $manual = array_map(static fn (object $row) => (string) $row->invoice_id, array_filter($known, static fn (object $row) => $row->link === 'manual'));
        // Unknown when Dolibarr does not list the order's linked objects: the rows read before are kept as they are.
        $linked = $remote['invoices'];
        $ids = array_values(array_unique(array_merge($linked ?? array_map(static fn (object $row) => (string) $row->invoice_id,
            array_filter($known, static fn (object $row) => $row->link === 'linked')), $manual)));
        // A run that ran out of its bounds went on from the invoice it left: the ones read since the cycle began are kept.
        $cursor = array_search((string) ($previous?->resume_invoice_id ?? ''), $ids, true);
        $stored = array_map(static fn (object $row) => (string) $row->invoice_id, $known);
        $todo = $cursor === false ? $ids : array_merge(array_slice($ids, $cursor), array_filter(array_slice($ids, 0, $cursor), fn (string $id) => !in_array($id, $stored, true)));
        $resumed = json_decode((string) ($previous?->resume_progress ?? ''), true);

        $unbound = false;

        foreach ($todo as $id) {
            // What a run read of an invoice before its bound: only that invoice goes on from it.
            $progress = is_array($resumed) && ($resumed['invoice'] ?? null) === $id ? $resumed : ['invoice' => $id];

            try {
                $invoice = $this->reader->invoice($id);
                $facts = $invoice === null || (int) ($invoice['type'] ?? 0) === InvoiceFacts::TYPE_CREDIT_NOTE ? null : $this->reader->facts($invoice, $progress);
            } catch (InvoiceBudgetReached $e) {
                // The next run starts at this invoice and goes on from what was read of it.
                $progress = $e->progress === [] ? $progress : $e->progress;

                return $this->store->saveTrace($connection, $environment, $orderId, $base + ['resume_invoice_id' => $id,
                    'resume_progress' => count($progress) > 1 ? json_encode($progress) : null, 'next_check_at' => Carbon::now()]);
            } catch (DolibarrException $e) {
                // The invoices read so far are kept; the order is read again at its next check.
                $this->store->saveTrace($connection, $environment, $orderId, $base + ['next_check_at' => $this->next(false)]);

                throw $e;
            }

            if ($invoice !== null && (int) ($invoice['type'] ?? 0) === InvoiceFacts::TYPE_CREDIT_NOTE) {
                continue; // a credit note linked to the order counts on the invoice it corrects
            }

            $facts ??= InvoiceFacts::gone($id);
            $link = in_array($id, $manual, true) ? 'manual' : 'linked';

            // An erased subject is never bound again; any other refusal leaves the invoice out of the ledger, so the order is read again soon.
            $unbound = $invoice !== null && $this->bind($orderId, $id, $link) || $unbound;

            $this->store->saveLink($connection, $environment, $orderId, $id, $link, $facts->columns());
            // Also when nothing changed: the ledger takes a repeat as nothing, and a report it refused before is made again.
            $invoice === null || $this->money?->report($this->scope, $facts);
        }

        // Invoices a resumed cycle skips were bound by an earlier run, which may have been refused: bind them again.
        foreach ($known as $row) {
            if (in_array((string) $row->invoice_id, $ids, true) && !in_array((string) $row->invoice_id, $todo, true) && in_array($row->link, ['linked', 'manual'], true)
                && $row->invoice_status !== 'gone' && $this->references->find($this->binding($orderId, (string) $row->invoice_id))?->externalId !== (string) $row->invoice_id) {
                $unbound = $this->bind($orderId, (string) $row->invoice_id, (string) $row->link) || $unbound;
            }
        }

        if ($linked !== null) {
            // The binding ends with the row, which stays unlinked as history; a later link binds the invoice again.
            DB::transaction(function () use ($connection, $environment, $orderId, $linked, &$unbound, &$previous) {
                $marked = $this->store->unlink($connection, $environment, $orderId, $linked);
                $rows = $this->store->links($connection, $environment, $orderId);

                // The ledger keeps what it adopted on the invoice before (aFina has no call to take it off): a person checks it.
                // Opened with the unlink, once per unlink, so no crash between them loses it.
                if (array_filter($rows, static fn (object $row) => in_array((string) $row->invoice_id, $marked, true) && self::mayHoldMoney($row)) !== []) {
                    $current = $this->store->trace($connection, $environment, $orderId);
                    $previous = $current?->review_code === self::REVIEW_UNLINKED_MONEY ? $current
                        : $this->store->saveTrace($connection, $environment, $orderId, ['review_code' => self::REVIEW_UNLINKED_MONEY,
                            'review_revision' => (int) ($current?->review_revision ?? 0) + 1, 'review_opened_at' => Carbon::now()]);
                }

                if (!$this->detaches) {
                    foreach ($marked as $id) {
                        $this->invalidate($this->binding($orderId, $id));
                    }

                    return;
                }

                // Every unlinked row, not only those marked now: one an older aFina only marked is detached too. Idempotent.
                foreach ($rows as $row) {
                    if ($row->link === 'unlinked' && !in_array((string) $row->invoice_id, $linked, true)) {
                        // Answered live when another worker changed the binding meanwhile: the detach did not apply, so read the order again soon.
                        $unbound = $this->references->detach($this->binding($orderId, (string) $row->invoice_id), self::DETACH_REASON)?->isLive() === true || $unbound;
                    }
                }
            });
        }

        // What the whole cycle read, not only this run: credit notes and gone invoices are no invoices of the order.
        $all = $this->store->links($connection, $environment, $orderId);
        // Once every unlinked invoice that may carry money is linked again, the money counted for the order is its own again.
        $moneyLeft = array_filter($all, static fn (object $row) => $row->link === 'unlinked' && self::mayHoldMoney($row)) !== [];
        $rows = array_filter($all, fn (object $row) => in_array((string) $row->invoice_id, $ids, true)
            && $row->link !== 'unlinked' && $row->invoice_status !== 'gone');
        $invoices = count($rows);
        // An abandoned invoice is history: only an active one competes with the other service.
        $active = count(array_filter($rows, static fn (object $row) => $row->invoice_status !== 'abandoned'));
        $settled = array_filter($rows, static fn (object $row) => !in_array($row->invoice_status, ['paid', 'abandoned'], true) || $row->posting_status === 'not_posted') === [];
        $issuer = $this->issuer === null || $source === '' ? null : ($this->issuer)($environment, $source, $orderId);
        $state = match (true) {
            $active > 0 && $issuer !== null && $issuer !== DolibarrConnector::ID && $issuer !== 'nobody' => self::OTHER_ISSUER,
            $invoices > 0 => self::LINKED,
            // The review stays until an answer that lists the linked objects shows the link.
            $linked === null && $invoices === 0 && $previous?->review_code === self::REVIEW_MISSING => self::MISSING_LINK,
            // Only an answer that lists the order's linked objects can show that none is an invoice.
            $remote['billed'] === true && $linked !== null => self::MISSING_LINK,
            default => self::PENDING,
        };

        return $this->store->saveTrace($connection, $environment, $orderId, $base + $this->review($previous, $state, $moneyLeft)
            + ['state' => $state, 'resume_invoice_id' => null, 'resume_progress' => null, 'checked_at' => Carbon::now(), 'next_check_at' => $this->next($state === self::LINKED && $settled && !$unbound)]);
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

    /** The environment the tracer reads: its connection's at the time it was made. */
    public function environment(): string
    {
        return $this->scope->environment;
    }

    /** @return array<string, mixed>|null the order's invoices as stored, see InvoiceStore::view() */
    public function view(string $orderId): ?array
    {
        return $this->store->view($this->scope->connectionId, $this->scope->environment, $orderId);
    }

    /** The order's local identity for its binding to one invoice. */
    public function binding(string $orderId, string $invoiceId): ReferenceQuery
    {
        return new ReferenceQuery(DolibarrConnector::ID, self::ENTITY, 'order', $orderId, $this->scope->connectionId, $this->scope->environment, role: $invoiceId);
    }

    /** @return bool true when aFina refused the binding of a subject that is not erased */
    private function bind(string $orderId, string $invoiceId, string $link): bool
    {
        try {
            $this->references->attach(new ReferenceBinding($this->binding($orderId, $invoiceId), $invoiceId, ['link' => $link]));
        } catch (ReferenceException) {
            return !$this->erased($orderId, $invoiceId);
        }

        return false;
    }

    private function erased(string $orderId, string $invoiceId): bool
    {
        $erasures = new Erasures();

        return $erasures->isErased($orderId) || $erasures->isErased($invoiceId);
    }

    private function invalidate(ReferenceQuery $binding): void
    {
        $reference = $this->references->find($binding);

        try {
            $reference === null || $this->references->attach(new ReferenceBinding($binding, $reference->externalId, ['link' => 'unlinked']));
        } catch (ReferenceException) {
            // An erased subject is not bound again; the unlinked row is enough.
        }
    }

    /** Opens the review the state needs, keeps an open one of the same code, and closes it once the reading shows it gone. */
    private function review(?object $trace, string $state, bool $moneyLeft): array
    {
        if ($trace?->review_code === self::REVIEW_UNLINKED_MONEY && $moneyLeft) {
            return [];
        }

        $code = match ($state) {
            self::MISSING_LINK => self::REVIEW_MISSING,
            self::OTHER_ISSUER => self::REVIEW_OTHER_ISSUER,
            default => null,
        };

        if ($code === ($trace?->review_code)) {
            return [];
        }

        return ['review_code' => $code, 'review_revision' => (int) ($trace?->review_revision ?? 0) + 1, 'review_opened_at' => $code === null ? null : Carbon::now()];
    }

    /**
     * Whether the invoice may carry a payment, credit or write-off the ledger adopted: only one read with both its payments
     * and credit notes known, none of them, and neither paid nor abandoned, carries none.
     */
    public static function mayHoldMoney(object $row): bool
    {
        return !($row->payment_status !== InvoiceFacts::UNKNOWN && $row->credit_status !== InvoiceFacts::UNKNOWN && (string) $row->paid_minor === '0'
            && (string) $row->credited_minor === '0' && !in_array($row->invoice_status, ['paid', 'abandoned'], true));
    }

    private function next(bool $settled): Carbon
    {
        return $settled ? Carbon::now()->addDays(max(1, $this->staleDays)) : Carbon::now()->addHours(max(1, $this->intervalHours));
    }
}
