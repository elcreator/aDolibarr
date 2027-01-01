<?php

namespace Elcreator\aDolibarr\Invoices;

use Carbon\Carbon;
use Elcreator\aDolibarr\Orders\OrderDays;
use Illuminate\Support\Facades\DB;

/** The traces and invoice rows of adolibarr_invoice_traces and adolibarr_invoice_links. */
final class InvoiceStore
{
    public const TRACES = 'adolibarr_invoice_traces';
    public const LINKS = 'adolibarr_invoice_links';

    private static bool $installed = false;

    public static function installed(): bool
    {
        try {
            // Once there, the table stays: only a missing one is asked again.
            return self::$installed = self::$installed || DB::getSchemaBuilder()->hasTable(self::TRACES);
        } catch (\Throwable) {
            return false;
        }
    }

    public function trace(string $connectionId, string $environment, string $orderId): ?object
    {
        return DB::table(self::TRACES)->where(['connection_id' => $connectionId, 'environment' => $environment, 'order_id' => $orderId])->first();
    }

    public function traceById(int $id): ?object
    {
        return DB::table(self::TRACES)->where('id', $id)->first();
    }

    /** The trace as it is now, held until the transaction ends: whoever changes its review takes this lock first. */
    public function lockTrace(string $connectionId, string $environment, string $orderId): ?object
    {
        return DB::table(self::TRACES)->where(['connection_id' => $connectionId, 'environment' => $environment, 'order_id' => $orderId])->lockForUpdate()->first();
    }

    /** @param array<string, mixed> $values */
    public function saveTrace(string $connectionId, string $environment, string $orderId, array $values): object
    {
        $key = ['connection_id' => $connectionId, 'environment' => $environment, 'order_id' => $orderId];
        $now = Carbon::now();

        if (DB::table(self::TRACES)->where($key)->update($values + ['updated_at' => $now]) === 0) {
            DB::table(self::TRACES)->insertOrIgnore($key + $values + ['created_at' => $now, 'updated_at' => $now]);
        }

        return $this->trace($connectionId, $environment, $orderId);
    }

    /** @return list<object> the invoice rows of an order, oldest first */
    public function links(string $connectionId, string $environment, string $orderId): array
    {
        return DB::table(self::LINKS)->where(['connection_id' => $connectionId, 'environment' => $environment, 'order_id' => $orderId])
            ->orderBy('id')->get()->all();
    }

    /**
     * Stores what was read of one invoice of the order. A reading that found nothing new writes nothing.
     *
     * @param array<string, mixed> $columns InvoiceFacts::columns()
     * @return bool whether anything changed
     */
    public function saveLink(string $connectionId, string $environment, string $orderId, string $invoiceId, string $link, array $columns): bool
    {
        $key = ['connection_id' => $connectionId, 'environment' => $environment, 'order_id' => $orderId, 'invoice_id' => $invoiceId];
        $row = DB::table(self::LINKS)->where($key)->first();
        $now = Carbon::now();

        if ($row === null) {
            DB::table(self::LINKS)->insertOrIgnore($key + ['link' => $link] + $columns + ['changed_at' => $now, 'created_at' => $now, 'updated_at' => $now]);

            return true;
        }

        if ($row->fingerprint === $columns['fingerprint'] && $row->link === $link) {
            return false;
        }

        DB::table(self::LINKS)->where('id', $row->id)->update(['link' => $link] + array_filter($columns, static fn ($value, string $column) => $value !== null
            || !in_array($column, ['payments', 'credits'], true), ARRAY_FILTER_USE_BOTH) + ['changed_at' => $now, 'updated_at' => $now]);

        return true;
    }

    /**
     * Marks the rows of invoices Dolibarr no longer links to the order; manual links stay.
     *
     * @return list<string> the invoice ids it marked
     */
    public function unlink(string $connectionId, string $environment, string $orderId, array $keep): array
    {
        $query = DB::table(self::LINKS)->where(['connection_id' => $connectionId, 'environment' => $environment, 'order_id' => $orderId, 'link' => 'linked'])
            ->whereNotIn('invoice_id', $keep === [] ? [''] : $keep);
        $ids = array_map('strval', (clone $query)->pluck('invoice_id')->all());

        if ($ids !== []) {
            $query->update(['link' => 'unlinked', 'money_settled_at' => null, 'changed_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
        }

        return $ids;
    }

    /**
     * Records whether a money review still waits for unlinked invoices of the order.
     *
     * @param list<string>|null $invoiceIds null for every unlinked one
     */
    public function settleMoney(string $connectionId, string $environment, string $orderId, ?array $invoiceIds = null, bool $settled = true): void
    {
        DB::table(self::LINKS)->where(['connection_id' => $connectionId, 'environment' => $environment, 'order_id' => $orderId, 'link' => 'unlinked'])
            ->when($invoiceIds !== null, static fn ($q) => $q->whereIn('invoice_id', $invoiceIds))
            ->update(['money_settled_at' => $settled ? Carbon::now() : null]);
    }

    /**
     * Records that a person accepted these invoices of an order of another issuer. It stays with the invoice, whatever is
     * read of it later; one accepted before keeps who accepted it.
     *
     * @param list<string> $invoiceIds
     */
    public function acceptIssuer(string $connectionId, string $environment, string $orderId, array $invoiceIds, string $actor, string $reason): void
    {
        DB::table(self::LINKS)->where(['connection_id' => $connectionId, 'environment' => $environment, 'order_id' => $orderId])
            ->whereIn('invoice_id', $invoiceIds)->whereNull('issuer_accepted_ts')
            ->update(['issuer_accepted_ts' => Carbon::now()->getTimestamp(), 'issuer_accepted_zone' => OrderDays::siteZone(), 'issuer_accepted_by' => $actor, 'issuer_accepted_reason' => $reason]);
    }

    /**
     * Makes an exported order known, so that its invoices are followed from the next run on. The export calls it when it
     * completes, and the order reconciliation for every export it reads, older ones included. Repeats change nothing.
     */
    public static function seed(string $connectionId, string $environment, string $orderId, string $dolibarrOrderId, string $source): void
    {
        if (!self::installed()) {
            return;
        }

        $now = Carbon::now();
        DB::table(self::TRACES)->insertOrIgnore(['connection_id' => $connectionId, 'environment' => $environment, 'order_id' => $orderId, 'commerce_source' => $source,
            'dolibarr_order_id' => $dolibarrOrderId, 'state' => 'pending', 'created_at' => $now, 'updated_at' => $now]);
    }

    /** @return list<string> order ids of the connection whose trace is due */
    public function due(string $connectionId, string $environment, int $limit): array
    {
        return DB::table(self::TRACES)->where(['connection_id' => $connectionId, 'environment' => $environment])
            ->where(fn ($q) => $q->whereNull('next_check_at')->orWhere('next_check_at', '<=', Carbon::now()))
            ->orderBy('next_check_at')->orderBy('id')->limit($limit)->pluck('order_id')->map(static fn ($id) => (string) $id)->all();
    }

    public function openCount(?\DateTimeInterface $since = null): int
    {
        return $this->open($since)->count();
    }

    /** @return list<object> */
    public function openPage(int $page, int $size, ?string $code = null): array
    {
        return $this->open(null, $code)->orderBy('review_opened_at')->orderBy('id')->forPage(max(1, $page), $size)->get()->all();
    }

    private function open(?\DateTimeInterface $since = null, ?string $code = null): \Illuminate\Database\Query\Builder
    {
        return DB::table(self::TRACES)->whereNotNull('review_code')
            ->when($code !== null, static fn ($q) => $q->where('review_code', $code))
            ->when($since !== null, static fn ($q) => $q->where('review_opened_at', '>=', Carbon::instance($since)));
    }

    /**
     * The order's invoices as stored. The order's own balance is null when an invoice is shared with another order
     * (its share is not known) or a part is unknown.
     *
     * @return array<string, mixed>|null
     */
    public function view(string $connectionId, string $environment, string $orderId): ?array
    {
        $trace = $this->trace($connectionId, $environment, $orderId);

        if ($trace === null) {
            return null;
        }

        $invoices = [];
        $sums = ['invoiced_minor' => 0, 'paid_minor' => 0, 'credited_minor' => 0, 'remaining_minor' => 0];
        $currency = null;

        foreach ($this->links($connectionId, $environment, $orderId) as $row) {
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

    private static function int(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }
}
