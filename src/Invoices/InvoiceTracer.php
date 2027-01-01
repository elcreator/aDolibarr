<?php

namespace Elcreator\aDolibarr\Invoices;

use Carbon\Carbon;
use Elcreator\aDolibarr\Connection\DolibarrConnector;
use Elcreator\aDolibarr\Dolibarr\DolibarrException;
use Elcreator\aDolibarr\Orders\OrderDays;
use Elcreator\aDolibarr\Orders\OrderExporter;
use Elcreator\aDolibarr\Reconciliation\OrderAccess;
use Elcreator\aDolibarr\Reconciliation\OrderReconciliation;
use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aFina\Documents\Issuers\DocumentIssuers;
use Elcreator\aFina\Documents\Issuers\IssuerAssignment;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFina\Privacy\Erasures;
use Elcreator\aFina\References\ExternalIdentity;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceConflictException;
use Elcreator\aFina\References\ReferenceContentionException;
use Elcreator\aFina\References\ReferenceErasedException;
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
     * A detached invoice may carry money aFina's ledger counts for the order already, and the ledger cannot be told of the
     * detach (see UnlinkedMoney), so a person checks it. It closes by their answer, once the ledger can be told, or once
     * the invoice is linked again.
     */
    /** How many invoices a review shows: 15 details of 8 (InvoiceReviews), beside its other details. */
    public const IN_VIEW = 120;
    public const REVIEW_UNLINKED_MONEY = 'INVOICE_UNLINKED_MONEY';
    /** aFina has the order's binding to the invoice under another invoice id, and never replaces it by itself. */
    public const REVIEW_CONFLICT = 'INVOICE_BINDING_CONFLICT';

    /** decided_by and decided_action of a money review closed because the ledger was told instead. */
    public const SYSTEM = 'aDolibarr';
    public const HANDED_OVER = 'handed_over';

    /** Reason code of a binding ended because Dolibarr no longer links the invoice to the order. */
    public const DETACH_REASON = 'dolibarr_unlinked';

    /** Why aFina did not bind an invoice: other workers kept changing the binding, another id has it, or (before 0.1.86) not said. */
    private const CONTENDED = 'contended';
    private const CONFLICT = 'conflict';
    private const REFUSED = 'refused';

    /**
     * @param \Closure(string $environment, string $source, string $orderId): ?string $issuer the service aFina gave the
     *        order's documents to, null when none is assigned
     * @param \Closure(string $orderId): ?string|null $created the shop's time of an order, null when it cannot be read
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
        private ?UnlinkedMoney $unlinkedMoney = null,
        private ?\Closure $created = null,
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
        $shop = static function (string $orderId) use ($access): ?array {
            try {
                $order = $access->shop()->get($orderId);

                return ['source' => $order->source, 'total' => $order->total, 'created_at' => $order->createdAt];
            } catch (\Throwable) {
                return null;
            }
        };
        $money = ($invoices['report_money'] ?? false) === true && MoneyReporter::supported()
            ? new MoneyReporter($app->make(ExternalMoneyLedger::class), $app->make(ExternalReferenceRepository::class), $shop,
                zone: $access->settings->dolibarrZone) : null;
        // Resolved only when an invoice was unlinked.
        $unlinked = UnlinkedMoney::supported() ? new UnlinkedMoney(static fn () => $app->make(ExternalMoneyLedger::class), $shop) : null;

        return new self($access->scope, new InvoiceReader($access->client(), $app->bound(PostingReader::class) ? $app->make(PostingReader::class) : null),
            $app->make(ExternalReferenceRepository::class), new InvoiceStore(), self::issuer($app),
            max(1, (int) ($invoices['interval_hours'] ?? 24)), max(1, (int) ($invoices['stale_days'] ?? 7)), money: $money, unlinkedMoney: $unlinked,
            created: static fn (string $orderId): ?string => $shop($orderId)['created_at'] ?? null);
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

        (new OrderDays())->seen($this->scope, $orderId, $export->externalId, $remote['date'], $this->created === null ? null : fn (): ?string => ($this->created)($orderId));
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

        // Bindings aFina refused, by the reason; and whether a detach did not apply.
        [$refused, $unbound] = [[], false];
        // When the first payment held back by the money reports has its day; a resumed cycle keeps what the invoices it skips said.
        $begins = $cursor !== false && isset($resumed['begins'])
            ? new \DateTimeImmutable('@' . (int) $resumed['begins']) : null;

        foreach ($todo as $id) {
            // What a run read of an invoice before its bound: only that invoice goes on from it.
            $progress = is_array($resumed) && ($resumed['invoice'] ?? null) === $id ? array_diff_key($resumed, ['begins' => null]) : ['invoice' => $id];

            try {
                $invoice = $this->reader->invoice($id);
                $facts = $invoice === null || (int) ($invoice['type'] ?? 0) === InvoiceFacts::TYPE_CREDIT_NOTE ? null : $this->reader->facts($invoice, $progress);
            } catch (InvoiceBudgetReached $e) {
                // The next run starts at this invoice and goes on from what was read of it.
                $progress = $e->progress === [] ? $progress : $e->progress;
                $progress += $begins === null ? [] : ['begins' => $begins->getTimestamp()];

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
            $refused[] = $invoice === null ? null : $this->bind($orderId, $id, $link);

            $this->store->saveLink($connection, $environment, $orderId, $id, $link, $facts->columns());
            // Also when nothing changed: the ledger takes a repeat as nothing, and a report it refused before is made again.
            $held = $invoice === null ? null : $this->money?->report($this->scope, $facts);
            $begins = $held === null ? $begins : min($begins ?? $held, $held);
        }

        // Invoices a resumed cycle skips were bound by an earlier run, which may have been refused: bind them again.
        foreach ($known as $row) {
            if (in_array((string) $row->invoice_id, $ids, true) && !in_array((string) $row->invoice_id, $todo, true) && in_array($row->link, ['linked', 'manual'], true)
                && $row->invoice_status !== 'gone' && $this->references->find($this->binding($orderId, (string) $row->invoice_id))?->externalId !== (string) $row->invoice_id) {
                $refused[] = $this->bind($orderId, (string) $row->invoice_id, (string) $row->link);
            }
        }

        $previous = $this->endUnlinked($orderId, $source, $linked, $previous, $unbound);

        // What the whole cycle read, not only this run: credit notes and gone invoices are no invoices of the order.
        $all = $this->store->links($connection, $environment, $orderId);
        $rows = array_filter($all, fn (object $row) => in_array((string) $row->invoice_id, $ids, true)
            && $row->link !== 'unlinked' && $row->invoice_status !== 'gone');
        $invoices = count($rows);
        // An abandoned invoice is history: only an active one competes with the other service.
        $competes = static fn (object $row): bool => in_array((string) $row->invoice_id, $ids, true) && !in_array($row->invoice_status, ['abandoned', 'gone'], true)
            && $row->link !== 'unlinked';
        $active = count(array_filter($all, $competes));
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

        $refused = array_filter($refused);
        // Contention passes by itself: the next run tries again.
        $next = in_array(self::CONTENDED, $refused, true) ? Carbon::now() : $this->next($state === self::LINKED && $settled && !$unbound && $refused === []);
        // The column holds the server's time, and the day of a payment comes in UTC.
        $next = $begins !== null && $begins < $next ? Carbon::instance($begins)->setTimezone(date_default_timezone_get()) : $next;

        return DB::transaction(function () use ($connection, $environment, $orderId, $base, $state, $refused, $next, $competes): object {
            // The review as it is now, not as this reading found it: a person may have answered it meanwhile.
            $trace = $this->store->lockTrace($connection, $environment, $orderId);
            // Once every unlinked invoice still waiting for a check is linked again, the money counted for the order is its own again.
            $links = $this->store->links($connection, $environment, $orderId);
            $moneyLeft = array_filter($links, self::awaitsMoneyCheck(...)) !== [];
            $rivals = $state !== self::OTHER_ISSUER ? [] : array_values(array_map(static fn (object $row) => (string) $row->invoice_id,
                array_filter($links, static fn (object $row) => $competes($row) && $row->issuer_accepted_ts === null)));

            return $this->store->saveTrace($connection, $environment, $orderId, $base + $this->review($trace, $state, $moneyLeft, $rivals, in_array(self::CONFLICT, $refused, true))
                + ['state' => $state, 'resume_invoice_id' => null, 'resume_progress' => null, 'checked_at' => Carbon::now(), 'next_check_at' => $next]);
        });
    }

    /**
     * Ends the bindings of the invoices Dolibarr no longer links to the order, and tells aFina's ledger in the same
     * transaction, so no crash between them loses the money. Where the ledger cannot be told, a review asks a person; one
     * open from before is handed over to the ledger once it can. The rows stay unlinked as history; a later link binds again.
     *
     * @param list<string>|null $linked the invoices Dolibarr links; null when it does not say: nothing is unlinked then
     * @param bool $unbound set when a detach did not apply
     * @return object|null the trace as it is now
     */
    private function endUnlinked(string $orderId, string $source, ?array $linked, ?object $previous, bool &$unbound): ?object
    {
        [$connection, $environment] = [$this->scope->connectionId, $this->scope->environment];
        $rows = array_filter($this->store->links($connection, $environment, $orderId), static fn (object $row) => $row->link === 'unlinked'
            || ($linked !== null && $row->link === 'linked' && !in_array((string) $row->invoice_id, $linked, true)));

        if ($rows === []) {
            return $previous;
        }

        // Before the transaction: it may read the shop.
        $order = $this->unlinkedMoney?->order($this->scope, $orderId, $source);

        return DB::transaction(function () use ($connection, $environment, $orderId, $linked, $previous, $order, &$unbound) {
            // First, so that a person's answer waits for this reading or this reading sees it.
            $trace = $this->store->lockTrace($connection, $environment, $orderId);
            $ids = static fn (array $of): array => array_values(array_map(static fn (object $row) => (string) $row->invoice_id, $of));
            $marked = $linked === null ? [] : $this->store->unlink($connection, $environment, $orderId, $linked);
            // One Dolibarr lists again but this cycle has not read yet is not among them.
            $rows = array_filter($this->store->links($connection, $environment, $orderId), static fn (object $row) => $row->link === 'unlinked'
                && !in_array((string) $row->invoice_id, $linked ?? [], true));
            $open = $trace?->review_code === self::REVIEW_UNLINKED_MONEY;
            $ended = array_filter($rows, fn (object $row) => in_array((string) $row->invoice_id, $marked, true)
                || ($this->unlinkedMoney !== null && $this->stillBound($orderId, $row)));
            // The open review is about these only: the others a person checked, or the ledger was told of them.
            $waiting = array_filter($rows, self::awaitsMoneyCheck(...));
            // Closed unchecked while the connection worked in another environment: their money is asked about again.
            $left = self::reviewInvoices($trace, null);
            $owed = $open ? $waiting : array_filter($waiting, static fn (object $row) => in_array((string) $row->invoice_id, $left, true));

            if ($order !== null) {
                $told = $ended + $owed;

                // Before the detach: aFina locks the order's money first and then the reference.
                foreach ($told as $row) {
                    $this->unlinkedMoney->unbound($this->scope, $order, (string) $row->invoice_id);
                }

                $this->store->settleMoney($connection, $environment, $orderId, $ids($told));

                if ($owed !== []) {
                    $previous = $this->store->saveTrace($connection, $environment, $orderId, ['review_code' => null, 'review_revision' => (int) $trace->review_revision + 1,
                        'review_opened_at' => null, 'review_invoices' => null, 'decided_by' => self::SYSTEM, 'decided_action' => self::HANDED_OVER, 'decided_at' => Carbon::now(),
                        'decided_reason' => 'aFina looks at the money of the unlinked invoices itself now; what needs a person is in its external money reviews. Invoices: '
                            . implode(', ', $ids($owed))]);
                }
            } else {
                // One found still bound waits again, checked before or not: its money may have been counted anew.
                $asked = array_intersect_key(array_filter($rows, self::mayHoldMoney(...)), $ended) + $owed;
                ksort($asked); // the order the review lists them in
                $this->store->settleMoney($connection, $environment, $orderId, $ids($asked), false);

                if ($open) {
                    // One more invoice than the person was shown: an answer to what they saw must not count for it.
                    $view = self::inView($ids($asked));
                    $was = self::reviewInvoices($trace, self::REVIEW_UNLINKED_MONEY);
                    $previous = $view === $was ? $trace : $this->store->saveTrace($connection, $environment, $orderId, ['review_invoices' => json_encode($view)]
                        + (array_diff($view, $was) === [] ? [] : ['review_revision' => (int) $trace->review_revision + 1]));
                } elseif ($asked !== []) {
                    $previous = $this->store->saveTrace($connection, $environment, $orderId, ['review_code' => self::REVIEW_UNLINKED_MONEY,
                        'review_revision' => (int) ($trace?->review_revision ?? 0) + 1, 'review_opened_at' => Carbon::now(), 'review_invoices' => json_encode(self::inView($ids($asked)))]);
                }
            }

            if (!$this->detaches) {
                foreach ($marked as $id) {
                    $this->invalidate($this->binding($orderId, $id));
                }

                return $previous;
            }

            // Every unlinked row, not only those marked now: one an older aFina only marked is detached too. Idempotent.
            foreach ($rows as $row) {
                // Answered live when another worker changed the binding meanwhile: the detach did not apply, so read the order again soon.
                $unbound = $this->references->detach($this->binding($orderId, (string) $row->invoice_id), self::DETACH_REASON)?->isLive() === true || $unbound;
            }

            return $previous;
        });
    }

    /**
     * Whether an invoice unlinked before is still bound: a detach that did not apply, after which the ledger may have counted
     * its money again. One an older aFina only marked is left out once its money is settled.
     */
    private function stillBound(string $orderId, object $row): bool
    {
        $reference = $this->references->find($this->binding($orderId, (string) $row->invoice_id));

        return $reference !== null && !(($reference->metadata['link'] ?? null) === 'unlinked' && $row->money_settled_at !== null);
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
        return self::bindingOf($this->scope, $orderId, $invoiceId);
    }

    public static function bindingOf(SyncScope $scope, string $orderId, string $invoiceId): ReferenceQuery
    {
        return new ReferenceQuery(DolibarrConnector::ID, self::ENTITY, 'order', $orderId, $scope->connectionId, $scope->environment, role: $invoiceId);
    }

    /** The invoice as aFina's references and money ledger name it. */
    public static function identity(SyncScope $scope, string $invoiceId): ExternalIdentity
    {
        return new ExternalIdentity(DolibarrConnector::ID, self::ENTITY, $invoiceId, $scope->connectionId, $scope->environment);
    }

    /** @return string|null why aFina refused the binding; null when it is bound, or never will be because its subject was erased */
    private function bind(string $orderId, string $invoiceId, string $link): ?string
    {
        try {
            $this->references->attach(new ReferenceBinding($this->binding($orderId, $invoiceId), $invoiceId, ['link' => $link]));
        } catch (ReferenceErasedException) {
            return null;
        } catch (ReferenceContentionException) {
            return self::CONTENDED;
        } catch (ReferenceConflictException) {
            return self::CONFLICT;
        } catch (ReferenceException) {
            // aFina before 0.1.86 throws only this one.
            return $this->erased($orderId, $invoiceId) ? null : self::REFUSED;
        }

        return null;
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
            // Only aFina before 0.1.84 comes here, which has no types of refusal; the unlinked row is enough.
        }
    }

    /**
     * Opens the review the state needs, keeps an open one of the same code, and closes it once the reading shows it gone.
     *
     * @param list<string> $rivals the invoices of an order of another issuer that nobody accepted
     */
    private function review(?object $trace, string $state, bool $moneyLeft, array $rivals, bool $conflict): array
    {
        if ($trace?->review_code === self::REVIEW_UNLINKED_MONEY && $moneyLeft) {
            return [];
        }

        $code = match (true) {
            $state === self::MISSING_LINK => self::REVIEW_MISSING,
            $rivals !== [] => self::REVIEW_OTHER_ISSUER,
            default => $conflict ? self::REVIEW_CONFLICT : null,
        };
        $changed = ['review_revision' => (int) ($trace?->review_revision ?? 0) + 1];
        $invoices = ['review_invoices' => $rivals === [] ? null : json_encode($rivals)];

        if ($code !== $trace?->review_code) {
            return ['review_code' => $code, 'review_opened_at' => $code === null ? null : Carbon::now()] + $changed + $invoices;
        }

        // One more invoice than the person was shown: an answer to what they saw must not count for it.
        return $invoices + (array_diff(self::inView($rivals), self::inView(self::reviewInvoices($trace, $code))) === [] ? [] : $changed);
    }

    /**
     * The invoices kept with a review of this code: those an open INVOICE_OTHER_ISSUER review shows (none before the first
     * reading after the update), or, with null, those of a money review closed unchecked in another environment.
     *
     * @return list<string>
     */
    public static function reviewInvoices(?object $trace, ?string $code): array
    {
        return $trace === null || $trace->review_code !== $code ? [] : array_map('strval', (array) json_decode((string) $trace->review_invoices, true));
    }

    /**
     * The invoices a review shows and an answer to it counts for: aFina shows 20 details, and the rest is asked about next.
     *
     * @param list<string> $invoices
     * @return list<string>
     */
    public static function inView(array $invoices): array
    {
        return array_slice($invoices, 0, self::IN_VIEW);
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

    /** Whether a money review of aDolibarr is about this invoice: unlinked, maybe with money, and not settled yet. */
    public static function awaitsMoneyCheck(object $row): bool
    {
        return $row->link === 'unlinked' && $row->money_settled_at === null && self::mayHoldMoney($row);
    }

    private function next(bool $settled): Carbon
    {
        return $settled ? Carbon::now()->addDays(max(1, $this->staleDays)) : Carbon::now()->addHours(max(1, $this->intervalHours));
    }
}
