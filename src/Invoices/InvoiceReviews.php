<?php

namespace Elcreator\aDolibarr\Invoices;

use Carbon\Carbon;
use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\Review\ResolvesWithActionInputs;
use Elcreator\aFina\Review\ReviewAction;
use Elcreator\aFina\Review\ReviewActionInput;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Support\Facades\DB;

/**
 * The invoice reviews of aDolibarr in aFina's Reviews tab. Only an action closes one: *Read Dolibarr again* after the
 * accountant fixed the link there, or one that a person answers for. Resolve and Dismiss are refused.
 */
final class InvoiceReviews implements ResolvesWithActionInputs
{
    public const KEY = 'adolibarr_invoices';
    public const RECHECK = 'recheck';
    public const LINK = 'link';
    /** A person checked in aFina the money of an unlinked invoice: the money review closes. */
    public const MONEY_CHECKED = 'money_checked';
    /** A person accepts the invoices shown although another service issues the order's documents. */
    public const ACCEPT_ISSUER = 'accept_issuer';
    /** A person closes a review of the environment the connection worked in before; nothing is read or checked. */
    public const CLOSE_ENVIRONMENT = 'close_environment';

    /** Never taken by an agent. aFina refuses it from 0.1.86 on, this package with every aFina. */
    private const PEOPLE_ONLY = [self::LINK, self::ACCEPT_ISSUER, self::CLOSE_ENVIRONMENT, self::MONEY_CHECKED];
    private const NEEDS_REASON = [self::ACCEPT_ISSUER, self::CLOSE_ENVIRONMENT];
    /** How many invoice ids fit in one detail: aFina cuts a longer text. */
    private const IDS_PER_DETAIL = 8;
    private const CHANGED = 'The review is not open any more, or it changed since it was shown.';

    /** @var array<string, string|null> the environment each connection works in, for one list of reviews */
    private array $environments = [];

    /** @param \Closure(string $connectionId): InvoiceTracer $tracer */
    public function __construct(private InvoiceStore $store, private \Closure $tracer, private ?Translator $translator = null)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'aDolibarr::global.invoice_reviews';
    }

    public function openCount(?\DateTimeInterface $since = null): int
    {
        return InvoiceStore::installed() ? $this->store->openCount($since) : 0;
    }

    public function open(int $page, array $filters = []): array
    {
        if (!InvoiceStore::installed()) {
            return [];
        }

        $this->environments = [];

        return array_map($this->item(...), $this->store->openPage($page, self::PAGE_SIZE, isset($filters['code']) ? (string) $filters['code'] : null));
    }

    public function find(string $id): ?ReviewItem
    {
        $trace = $this->trace($id);
        $this->environments = [];

        return $trace === null ? null : $this->item($trace);
    }

    public function resolve(string $id, string $actor, string $reason): void
    {
        throw new ReviewException('An invoice review closes only by one of its actions.');
    }

    public function dismiss(string $id, string $actor, string $reason): void
    {
        $this->resolve($id, $actor, $reason);
    }

    public function resolveWith(string $id, string $action, string $actor, string $reason): void
    {
        $this->resolveWithInputs($id, $action, $actor, $reason, []);
    }

    public function resolveWithInputs(string $id, string $action, string $actor, string $reason, array $inputs): void
    {
        $trace = $this->trace($id) ?? throw new ReviewException(self::CHANGED);
        $money = $trace->review_code === InvoiceTracer::REVIEW_UNLINKED_MONEY;

        if (in_array($action, self::PEOPLE_ONLY, true) && stripos(ltrim($actor), 'mcp:') === 0) {
            throw new ReviewException("Only a person may take the decision {$action}: the owner takes it in the Reviews tab of the manager.");
        }

        if (in_array($action, self::NEEDS_REASON, true) && trim($reason) === '') {
            throw new ReviewException("The decision {$action} needs a reason.");
        }

        try {
            $tracer = ($this->tracer)((string) $trace->connection_id);
        } catch (\Throwable) {
            throw new ReviewException('The Dolibarr connection of the review is not active.');
        }

        $elsewhere = $tracer->environment() !== (string) $trace->environment;

        if ($action === self::CLOSE_ENVIRONMENT && $elsewhere) {
            // Its next reading, once the connection works there again, opens it anew if the cause still stands. The money
            // was not checked, so its invoices are kept for that reading.
            $this->decide($trace, $action, $actor, $reason, true, values: ['next_check_at' => Carbon::now(),
                'review_invoices' => $money ? json_encode($this->unchecked($trace)) : null]);

            return;
        }

        if ($elsewhere) {
            // The tracer reads the connection's current environment: its order of the same id is another order.
            throw new ReviewException("The Dolibarr connection of the review now works in another environment than {$trace->environment}; the review stays open.");
        }

        if ($action === self::ACCEPT_ISSUER && $trace->review_code === InvoiceTracer::REVIEW_OTHER_ISSUER) {
            $invoices = InvoiceTracer::reviewInvoices($trace, InvoiceTracer::REVIEW_OTHER_ISSUER);

            if ($invoices === []) {
                throw new ReviewException('The review names no invoice yet: read Dolibarr again first.');
            }

            // The next reading may have another cause to show, which this review covered.
            $this->decide($trace, $action, $actor, $reason, true, fn () => $this->store->acceptIssuer((string) $trace->connection_id,
                (string) $trace->environment, (string) $trace->order_id, InvoiceTracer::inView($invoices), $actor, $reason), ['next_check_at' => Carbon::now()]);

            return;
        }

        if ($action === self::MONEY_CHECKED && $money) {
            $this->decide($trace, $action, $actor, $reason, true, function () use ($trace): array {
                // Under the lock these are at most the ones shown: one more would have changed the revision.
                $unchecked = $this->unchecked($trace);
                $shown = self::inView($trace, $unchecked);
                $this->store->settleMoney((string) $trace->connection_id, (string) $trace->environment, (string) $trace->order_id, $shown);
                $rest = array_values(array_diff($unchecked, $shown));

                // Kept for the next reading, which asks about them.
                return $rest === [] ? [] : ['review_invoices' => json_encode($rest), 'next_check_at' => Carbon::now()];
            });

            try {
                // What Dolibarr says now may open another review; this one is closed either way.
                $tracer->trace((string) $trace->order_id);
            } catch (\Throwable) {
            }

            return;
        }

        if ($action === self::LINK && $trace->review_code === InvoiceTracer::REVIEW_MISSING) {
            $after = $tracer->link((string) $trace->order_id, trim((string) ($inputs['invoice_id'] ?? '')), $actor, $reason);
        } elseif ($action === self::RECHECK && !$money) {
            $this->decide($trace, $action, $actor, $reason, false);

            try {
                $after = $tracer->trace((string) $trace->order_id);
            } catch (\Throwable $e) {
                throw new ReviewException('Dolibarr cannot be read now; the review stays open.');
            }
        } else {
            throw new ReviewException("The review offers no action {$action}.");
        }

        if ($after?->review_code !== null) {
            throw new ReviewException(match ($after->review_code) {
                InvoiceTracer::REVIEW_MISSING => 'Dolibarr still links no invoice to the order; the review stays open.',
                InvoiceTracer::REVIEW_CONFLICT => 'aFina still has the binding of an invoice under another invoice id; the review stays open.',
                InvoiceTracer::REVIEW_UNLINKED_MONEY => 'The money of an invoice Dolibarr unlinked from the order waits for a person; the review stays open.',
                default => 'Dolibarr still has an invoice of an order another service issues for, which nobody accepted; the review stays open.',
            });
        }
    }

    /**
     * Records a decision on the review as it was shown, with what belongs to it, or nothing at all.
     *
     * @param array<string, mixed> $values more columns of the trace
     * @throws ReviewException when the review changed since it was shown
     */
    private function decide(object $shown, string $action, string $actor, string $reason, bool $close, ?\Closure $with = null, array $values = []): void
    {
        DB::transaction(function () use ($shown, $action, $actor, $reason, $close, $with, $values): void {
            $key = [(string) $shown->connection_id, (string) $shown->environment, (string) $shown->order_id];
            $trace = $this->store->lockTrace(...$key);

            if ($trace?->review_code !== $shown->review_code || (int) $trace->review_revision !== (int) $shown->review_revision) {
                throw new ReviewException(self::CHANGED);
            }

            $more = $with === null ? null : $with();
            $this->store->saveTrace(...[...$key, (is_array($more) ? $more : []) + $values + ($close ? ['review_code' => null, 'review_revision' => (int) $trace->review_revision + 1, 'review_opened_at' => null, 'review_invoices' => null] : [])
                + ['decided_by' => $actor, 'decided_action' => $action, 'decided_reason' => $reason === '' ? null : $reason, 'decided_at' => Carbon::now()]]);
        });
    }

    /** @return list<string> the unlinked invoices of the order whose money still waits for a person */
    private function unchecked(object $trace): array
    {
        return array_values(array_map(static fn (object $row) => (string) $row->invoice_id, array_filter(
            $this->store->links((string) $trace->connection_id, (string) $trace->environment, (string) $trace->order_id), InvoiceTracer::awaitsMoneyCheck(...))));
    }

    /**
     * Those of the invoices the review was shown with. One that only came into view since, as another was linked again,
     * waits for the next reading, which gives the review a new revision.
     *
     * @param list<string> $invoices
     * @return list<string>
     */
    private static function inView(object $trace, array $invoices): array
    {
        $shown = InvoiceTracer::reviewInvoices($trace, (string) $trace->review_code);

        // A review from before the update kept none.
        return InvoiceTracer::inView($shown === [] ? $invoices : array_values(array_intersect($invoices, $shown)));
    }

    /** The open trace a review id names, at the revision it was shown with. */
    private function trace(string $id): ?object
    {
        if (!InvoiceStore::installed() || preg_match('/^(\d+):(\d+)$/D', $id, $m) !== 1) {
            return null;
        }

        $trace = $this->store->traceById((int) $m[1]);

        return $trace !== null && $trace->review_code !== null && (int) $trace->review_revision === (int) $m[2] ? $trace : null;
    }

    private function item(object $trace): ReviewItem
    {
        $missing = $trace->review_code === InvoiceTracer::REVIEW_MISSING;
        $money = $trace->review_code === InvoiceTracer::REVIEW_UNLINKED_MONEY;
        $elsewhere = $this->elsewhere($trace);
        // As arrays: an aFina before 0.1.86 has no `people_only` and leaves it out.
        $actions = [$money ? ReviewAction::from(['key' => self::MONEY_CHECKED, 'label' => 'aDolibarr::global.invoice_review_money_checked', 'confirm' => true, 'people_only' => true])
            : new ReviewAction(self::RECHECK, 'aDolibarr::global.invoice_review_recheck')];
        $text = match (true) {
            $missing => 'invoice_review_missing',
            $money => 'invoice_review_unlinked_money',
            $trace->review_code === InvoiceTracer::REVIEW_CONFLICT => 'invoice_review_conflict',
            default => 'invoice_review_other_issuer',
        };
        // For the money review the unlinked invoices that still wait, for another issuer those the review was shown with.
        $invoices = $money ? $this->unchecked($trace) : InvoiceTracer::reviewInvoices($trace, InvoiceTracer::REVIEW_OTHER_ISSUER);
        $shown = self::inView($trace, $invoices);

        if ($elsewhere) {
            $actions = [ReviewAction::from(['key' => self::CLOSE_ENVIRONMENT, 'label' => 'aDolibarr::global.invoice_review_close_environment', 'people_only' => true,
                'confirm' => 'aDolibarr::global.invoice_review_close_environment_' . ($money ? 'money_confirm' : 'confirm')])];
        } elseif ($missing) {
            // It binds the invoice to the order, so its money counts there.
            $actions[] = ReviewAction::from(['key' => self::LINK, 'label' => 'aDolibarr::global.invoice_review_link', 'permission' => Permissions::CAPTURE, 'people_only' => true,
                'inputs' => [new ReviewActionInput('invoice_id', 'text', 'aDolibarr::global.invoice_review_invoice_id', true, help: 'aDolibarr::global.invoice_review_invoice_id_help', maxLength: 32)]]);
        } elseif (!$money && $invoices !== []) {
            $actions[] = ReviewAction::from(['key' => self::ACCEPT_ISSUER, 'label' => 'aDolibarr::global.invoice_review_accept_issuer', 'people_only' => true,
                'confirm' => 'aDolibarr::global.invoice_review_accept_issuer_confirm']);
        }

        return new ReviewItem(
            id: $trace->id . ':' . $trace->review_revision,
            code: (string) $trace->review_code,
            subject: 'order:' . $trace->order_id,
            createdAt: Carbon::parse($trace->review_opened_at ?? $trace->created_at),
            title: $this->text($text, ['order' => (string) $trace->order_id]),
            remedy: $this->text($elsewhere ? 'invoice_review_other_environment_remedy' : $text . '_remedy'),
            details: ['order_id' => (string) $trace->order_id, 'dolibarr_order_id' => (string) $trace->dolibarr_order_id, 'environment' => (string) $trace->environment,
                'checked_at' => $trace->checked_at === null ? null : (string) $trace->checked_at] + self::listed('invoice_ids', $shown)
                + (count($invoices) > count($shown) ? ['more_invoices' => count($invoices) - count($shown)] : [])
                + ($trace->review_code === InvoiceTracer::REVIEW_CONFLICT ? $this->conflicts($trace) : []),
            actions: $actions,
            closableBy: ReviewItem::CLOSABLE_ACTIONS_ONLY,
        );
    }

    /** Whether the connection of the review works in another environment now; false when it cannot be said. */
    private function elsewhere(object $trace): bool
    {
        $connection = (string) $trace->connection_id;

        if (!array_key_exists($connection, $this->environments)) {
            try {
                $this->environments[$connection] = ($this->tracer)($connection)->environment();
            } catch (\Throwable) {
                $this->environments[$connection] = null;
            }
        }

        return $this->environments[$connection] !== null && $this->environments[$connection] !== (string) $trace->environment;
    }

    /**
     * Ids as details a person can read: aFina shows texts only, no lists.
     *
     * @param list<string> $ids
     * @return array<string, string> `name`, and `name_2`, `name_3` for more than fit in one
     */
    private static function listed(string $name, array $ids): array
    {
        $details = [];

        foreach (array_chunk($ids, self::IDS_PER_DETAIL) as $i => $part) {
            $details[$name . ($i === 0 ? '' : '_' . ($i + 1))] = implode(', ', $part);
        }

        return $details;
    }

    /** @return array<string, string> the invoices whose binding names another id, and those ids */
    private function conflicts(object $trace): array
    {
        $scope = new SyncScope((string) $trace->connection_id, (string) $trace->environment);
        $conflicts = ['invoice_ids' => [], 'bound_ids' => []];

        foreach ($this->store->links($scope->connectionId, $scope->environment, (string) $trace->order_id) as $row) {
            $bound = $row->link === 'unlinked' ? null : (new ExternalReferenceRepository())->find(InvoiceTracer::bindingOf($scope, (string) $trace->order_id, (string) $row->invoice_id));

            if ($bound !== null && $bound->externalId !== (string) $row->invoice_id) {
                $conflicts['invoice_ids'][] = (string) $row->invoice_id;
                $conflicts['bound_ids'][] = $bound->externalId;
            }
        }

        return self::listed('invoice_ids', $conflicts['invoice_ids']) + self::listed('bound_ids', $conflicts['bound_ids']);
    }

    /** @param array<string, string> $replace */
    private function text(string $key, array $replace = []): string
    {
        $full = 'aDolibarr::global.' . $key;

        foreach ($this->translator === null ? [] : [null, 'en'] as $locale) {
            $text = $this->translator->get($full, $replace, $locale);

            if (is_string($text) && $text !== $full) {
                return $text;
            }
        }

        return implode(' ', [$key, ...array_values($replace)]);
    }
}
