<?php

namespace Elcreator\aDolibarr\Invoices;

use Carbon\Carbon;
use Elcreator\aFina\Review\ResolvesWithActionInputs;
use Elcreator\aFina\Review\ReviewAction;
use Elcreator\aFina\Review\ReviewActionInput;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Illuminate\Contracts\Translation\Translator;

/**
 * The invoice reviews of aDolibarr in aFina's Reviews tab. Only an action closes one: *Read Dolibarr again* after the
 * accountant fixed the link there, or *Link an invoice* that names it. Resolve and Dismiss are refused.
 */
final class InvoiceReviews implements ResolvesWithActionInputs
{
    public const KEY = 'adolibarr_invoices';
    public const RECHECK = 'recheck';
    public const LINK = 'link';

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
        $trace = $this->trace($id) ?? throw new ReviewException('The review is not open any more, or it changed since it was shown.');

        try {
            $tracer = ($this->tracer)((string) $trace->connection_id);
        } catch (\Throwable) {
            throw new ReviewException('The Dolibarr connection of the review is not active.');
        }

        if ($tracer->environment() !== (string) $trace->environment) {
            // The tracer reads the connection's current environment: its order of the same id is another order.
            throw new ReviewException("The Dolibarr connection of the review now works in another environment than {$trace->environment}; the review stays open.");
        }

        if ($action === self::LINK && $trace->review_code === InvoiceTracer::REVIEW_MISSING) {
            $after = $tracer->link((string) $trace->order_id, trim((string) ($inputs['invoice_id'] ?? '')), $actor, $reason);
        } elseif ($action === self::RECHECK) {
            $this->store->saveTrace((string) $trace->connection_id, (string) $trace->environment, (string) $trace->order_id, ['decided_by' => $actor,
                'decided_action' => self::RECHECK, 'decided_reason' => $reason === '' ? null : $reason, 'decided_at' => Carbon::now()]);

            try {
                $after = $tracer->trace((string) $trace->order_id);
            } catch (\Throwable $e) {
                throw new ReviewException('Dolibarr cannot be read now; the review stays open.');
            }
        } else {
            throw new ReviewException("The review offers no action {$action}.");
        }

        if ($after?->review_code !== null) {
            throw new ReviewException($after->review_code === InvoiceTracer::REVIEW_MISSING
                ? 'Dolibarr still links no invoice to the order; the review stays open.'
                : 'Dolibarr still has an invoice of an order another service issues for; the review stays open.');
        }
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
        $actions = [new ReviewAction(self::RECHECK, 'aDolibarr::global.invoice_review_recheck')];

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
            title: $this->text($missing ? 'invoice_review_missing' : 'invoice_review_other_issuer', ['order' => (string) $trace->order_id]),
            remedy: $this->text($missing ? 'invoice_review_missing_remedy' : 'invoice_review_other_issuer_remedy'),
            details: ['order_id' => (string) $trace->order_id, 'dolibarr_order_id' => (string) $trace->dolibarr_order_id, 'environment' => (string) $trace->environment,
                'checked_at' => $trace->checked_at === null ? null : (string) $trace->checked_at],
            actions: $actions,
            closableBy: ReviewItem::CLOSABLE_ACTIONS_ONLY,
        );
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
