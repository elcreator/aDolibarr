<?php

namespace Elcreator\aDolibarr\Invoices;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** The traces and invoice rows of adolibarr_invoice_traces and adolibarr_invoice_links. */
final class InvoiceStore
{
    public const TRACES = 'adolibarr_invoice_traces';
    public const LINKS = 'adolibarr_invoice_links';

    public static function installed(): bool
    {
        try {
            return DB::getSchemaBuilder()->hasTable(self::TRACES);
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

    /** Marks the rows of invoices Dolibarr no longer links to the order; manual links stay. */
    public function unlink(string $connectionId, string $environment, string $orderId, array $keep): void
    {
        DB::table(self::LINKS)->where(['connection_id' => $connectionId, 'environment' => $environment, 'order_id' => $orderId, 'link' => 'linked'])
            ->whereNotIn('invoice_id', $keep === [] ? [''] : $keep)->update(['link' => 'unlinked', 'changed_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
    }

    /**
     * Exported orders of the connection that have no trace yet. Reads aFina's references table, where the export keeps
     * the Dolibarr order of each shop order (entity sales_order).
     *
     * @return list<string> shop order ids
     */
    public function untraced(string $connectionId, string $environment, int $limit): array
    {
        return DB::table('afina_external_refs as r')
            ->leftJoin(self::TRACES . ' as t', static fn ($join) => $join->on('t.connection_id', '=', 'r.connection_id')
                ->on('t.environment', '=', 'r.environment')->on('t.order_id', '=', 'r.local_id'))
            ->where(['r.provider' => 'dolibarr', 'r.entity_type' => 'sales_order', 'r.local_type' => 'order', 'r.role' => '',
                'r.connection_id' => $connectionId, 'r.environment' => $environment])
            ->whereNull('t.id')->orderBy('r.created_at')->orderBy('r.local_id')->limit($limit)->pluck('r.local_id')->map(static fn ($id) => (string) $id)->all();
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
}
