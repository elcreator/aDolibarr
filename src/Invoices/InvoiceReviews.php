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
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Support\Facades\DB;

/**
 * The invoice reviews of aDolibarr in aFina's Reviews tab. Only an action closes one: *Read Dolibarr again* after the
 * accountant fixed the link there, or *Link an invoice* that names it. Resolve and Dismiss are refused.
 */
final class InvoiceReviews implements ResolvesWithActionInputs
{
    public const KEY = 'adolibarr_invoices';
    public const RECHECK = 'recheck';
    public const LINK = 'link';
    /** A person checked in aFina the money of an unlinked invoice: the money review closes. */
    public const MONEY_CHECKED = 'money_checked';

    private const CHANGED = 'The review is not open any more, or it changed since it was shown.';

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

        return array_map($this->item(...), $this->store->openPage($page, self::PAGE_SIZE, isset($filters['code']) ? (string) $filters['code'] : null));
    }

    public function find(string $id): ?ReviewItem
    {
        $trace = $this->trace($id);

        return $trace === null ? null : $this->item($trace);
    }

    public function resolve(string $id, string $actor, string $reason): void
    {
        throw new ReviewException('An invoice review closes only by reading Dolibarr again or by linking the invoice.');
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

        try {
            $tracer = ($this->tracer)((string) $trace->connection_id);
        } catch (\Throwable) {
            throw new ReviewException('The Dolibarr connection of the review is not active.');
        }

        if ($tracer->environment() !== (string) $trace->environment) {
            // The tracer reads the connection's current environment: its order of the same id is another order.
            throw new ReviewException("The Dolibarr connection of the review now works in another environment than {$trace->environment}; the review stays open.");
        }

        $money = $trace->review_code === InvoiceTracer::REVIEW_UNLINKED_MONEY;

        if ($action === self::MONEY_CHECKED && $money) {
            $this->decide($trace, $action, $actor, $reason, true, function () use ($trace): void {
                // Under the lock these are at most the ones shown: one more would have changed the revision.
                $this->store->settleMoney((string) $trace->connection_id, (string) $trace->environment, (string) $trace->order_id, $this->unchecked($trace));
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
                default => 'Dolibarr still has an invoice of an order another service issues for; the review stays open.',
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

            $with === null || $with();
            $this->store->saveTrace(...[...$key, $values + ($close ? ['review_code' => null, 'review_revision' => (int) $trace->review_revision + 1, 'review_opened_at' => null] : [])
                + ['decided_by' => $actor, 'decided_action' => $action, 'decided_reason' => $reason === '' ? null : $reason, 'decided_at' => Carbon::now()]]);
        });
    }

    /** @return list<string> the unlinked invoices of the order whose money still waits for a person */
    private function unchecked(object $trace): array
    {
        return array_values(array_map(static fn (object $row) => (string) $row->invoice_id, array_filter(
            $this->store->links((string) $trace->connection_id, (string) $trace->environment, (string) $trace->order_id), InvoiceTracer::awaitsMoneyCheck(...))));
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
        $actions = [$money ? new ReviewAction(self::MONEY_CHECKED, 'aDolibarr::global.invoice_review_money_checked', needsConfirm: true)
            : new ReviewAction(self::RECHECK, 'aDolibarr::global.invoice_review_recheck')];
        $text = match (true) {
            $missing => 'invoice_review_missing',
            $money => 'invoice_review_unlinked_money',
            $trace->review_code === InvoiceTracer::REVIEW_CONFLICT => 'invoice_review_conflict',
            default => 'invoice_review_other_issuer',
        };
        // The unlinked invoices that still wait: the ones the person checks in aFina's external money reviews.
        $unlinked = $money ? $this->unchecked($trace) : [];

        if ($missing) {
            $actions[] = new ReviewAction(self::LINK, 'aDolibarr::global.invoice_review_link', inputs: [
                new ReviewActionInput('invoice_id', 'text', 'aDolibarr::global.invoice_review_invoice_id', true, help: 'aDolibarr::global.invoice_review_invoice_id_help', maxLength: 32),
            ]);
        }

        return new ReviewItem(
            id: $trace->id . ':' . $trace->review_revision,
            code: (string) $trace->review_code,
            subject: 'order:' . $trace->order_id,
            createdAt: Carbon::parse($trace->review_opened_at ?? $trace->created_at),
            title: $this->text($text, ['order' => (string) $trace->order_id]),
            remedy: $this->text($text . '_remedy'),
            details: ['order_id' => (string) $trace->order_id, 'dolibarr_order_id' => (string) $trace->dolibarr_order_id, 'environment' => (string) $trace->environment,
                'checked_at' => $trace->checked_at === null ? null : (string) $trace->checked_at] + ($money ? ['invoice_ids' => $unlinked] : [])
                + ($trace->review_code === InvoiceTracer::REVIEW_CONFLICT ? $this->conflicts($trace) : []),
            actions: $actions,
            closableBy: ReviewItem::CLOSABLE_ACTIONS_ONLY,
        );
    }

    /** @return array{invoice_ids: list<string>, bound_ids: list<string>} the invoices whose binding names another id, and those ids */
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

        return $conflicts;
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
