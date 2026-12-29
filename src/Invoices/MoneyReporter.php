<?php

namespace Elcreator\aDolibarr\Invoices;

use Carbon\Carbon;
use Elcreator\aDolibarr\Connection\DolibarrConnector;
use Elcreator\aDolibarr\Orders\OrderDays;
use Elcreator\aDolibarr\Orders\OrderExporter;
use Elcreator\aDolibarr\Support\DolibarrDay;
use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\External\AdoptionTarget;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFina\Finance\External\ExternalMovement;
use Elcreator\aFina\References\ExternalIdentity;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\Support\SiteDay;
use Illuminate\Support\Facades\DB;

/**
 * Reports the payments and credit notes Dolibarr shows on an order's invoice to aFina's ExternalMoneyLedger, which
 * adopts each once or leaves it to a person. Needs aFina 0.1.82 or later: build it only when supported(). aDolibarr
 * exports no payment to Dolibarr, so there is no export of its own to record with ExternalOrigins.
 */
final class MoneyReporter
{
    /** The internal payment source of money adopted from Dolibarr. */
    public const SOURCE = 'dolibarr';

    public const TABLE = 'adolibarr_reported_money';

    /** Dolibarr payment type codes (c_paiement) and the method a capture is recorded with; any other is `other`, never cash. */
    private const METHODS = ['VIR' => 'bank_transfer', 'CB' => 'card', 'LIQ' => 'cash', 'CHQ' => 'cheque', 'PRE' => 'direct_debit'];

    /**
     * @param \Closure(string $orderId): ?array{source: string, total: Money} $shop the shop order; null when it cannot be read
     * @param bool|null $daily whether aFina takes a day; null asks it
     * @param string|null $zone the time zone Dolibarr works in; null when the connection names none
     */
    public function __construct(private ExternalMoneyLedger $ledger, private ExternalReferenceRepository $references, private \Closure $shop, private ?bool $daily = null,
        private ?string $zone = null)
    {
    }

    /** Whether this aFina can take the reports. */
    public static function supported(string $ledger = ExternalMoneyLedger::class): bool
    {
        return class_exists($ledger);
    }

    /** Whether aFina takes a day without a time and keeps it: 0.1.87 with its migration run. Before that it would keep midnight UTC of it. */
    public static function takesDay(): bool
    {
        return class_exists(SiteDay::class) && property_exists(ExternalMovement::class, 'occurredOn')
            && DB::getSchemaBuilder()->hasColumns(ExternalMoneyLedger::TABLE, ['occurred_on', 'reported_on', 'settled_on', 'day_zone']);
    }

    /** Whether aFina keeps the time zone a service works in with its money. Before that it kept the website's. */
    private static function takesZone(): bool
    {
        return property_exists(ExternalMovement::class, 'dayZone');
    }

    /**
     * Reports what the invoice shows now, and withdraws what was reported before and a complete reading no longer shows.
     * It never throws: what the ledger refuses is logged and tried again at the next reading.
     *
     * @return \DateTimeImmutable|null when the first day held back begins; null when none is
     */
    public function report(SyncScope $scope, InvoiceFacts $facts): ?\DateTimeImmutable
    {
        $begins = null;
        $this->quietly(function () use ($scope, $facts, &$begins) {
            $begins = $this->observe($scope, $facts);
        });
        $this->quietly(function () use ($scope, $facts) {
            $this->withdraw($scope, $facts);
        });

        return $begins;
    }

    private function observe(SyncScope $scope, InvoiceFacts $facts): ?\DateTimeImmutable
    {
        $movements = $facts->currency === null ? [] : [...self::payments($facts), ...self::credits($facts)];
        $candidates = $movements === [] ? [] : $this->candidates($scope, $facts);

        if ($candidates === []) {
            return null;
        }

        $daily = $this->daily ?? self::takesDay();
        $keeps = DB::getSchemaBuilder()->hasColumns(self::TABLE, ['occurred_on', 'day_zone', 'day_zone_from']);
        $begins = null;

        foreach ($movements as [$kind, $remoteId, $amount, $date, $method]) {
            $cash = $kind === ExternalMovement::PAYMENT;
            $own = $this->key($scope, $facts) + ['kind' => $kind, 'remote_id' => $remoteId];
            // The connection says where Dolibarr works now; once it does not any more, the zone kept with the row stays.
            $zone = $this->zone ?? ($keeps ? DB::table(self::TABLE)->where($own)->value('day_zone') : null);
            // Of a payment and of a credit note only the day counts, whatever form Dolibarr gives it in.
            $shown = DolibarrDay::told($date, $zone);
            $day = $daily ? $shown : null;

            // Named with a day only: midnight UTC would be the day before in a zone west of it.
            $named = $day !== null && $zone !== null && self::takesZone() ? ['dayZone' => $zone] : [];

            // Finance refuses a payment from the future. Held only here: for withdraw() Dolibarr does list it. A credit note
            // moves no money and is not held.
            if ($cash && $day !== null && ($begin = $this->begin($scope, $facts, $remoteId, $day, $named['dayZone'] ?? null)) > Carbon::now()) {
                $begins = min($begins ?? $begin, $begin);
                continue;
            }

            // An aFina before 0.1.87 has no parameter `occurredOn`.
            $named += ['allocationId' => $facts->id, 'methodCode' => $method] + ($day === null ? ['occurredAt' => self::time($date)] : ['occurredOn' => $day]);
            $kept = $keeps ? ['occurred_on' => $shown, 'day_zone' => $zone, 'day_zone_from' => $zone === null ? null : OrderDays::RECORDED] : [];
            $this->quietly(function () use ($scope, $facts, $candidates, $kind, $remoteId, $amount, $named, $own, $kept) {
                // Noted first: withdrawing what the ledger never took is harmless there.
                DB::table(self::TABLE)->insertOrIgnore($own + $kept + ['created_at' => Carbon::now()]);
                $kept === [] || DB::table(self::TABLE)->where($own)->update($kept);
                $this->ledger->observe(new ExternalMovement(self::SOURCE, $scope->connectionId, $scope->environment, '', $kind, $remoteId,
                    new Money($amount, (string) $facts->currency), $candidates, ...$named));
            });
        }

        return $begins;
    }

    /** A time that stands for the day of a payment; ahead of now while the day has not begun. */
    private function begin(SyncScope $scope, InvoiceFacts $facts, string $remoteId, string $day, ?string $zone): \DateTimeImmutable
    {
        if (!self::takesZone()) {
            return SiteDay::at($day);
        }

        $known = $this->ledger->find($scope->environment, $scope->connectionId, '', ExternalMovement::PAYMENT, $remoteId, $facts->id);

        if ($known === null) {
            return SiteDay::at($day, $zone);
        }

        // A movement aFina has already keeps its zone. Without one aFina takes the day in UTC or in the zone named now: the latest begin fits all.
        $kept = $known->dayZone ?? null;

        return $kept !== null ? SiteDay::at($day, $kept) : max(SiteDay::at($day, $zone), SiteDay::at($day), SiteDay::at($day, 'UTC'));
    }

    private function withdraw(SyncScope $scope, InvoiceFacts $facts): void
    {
        // What a complete reading would report: a row left with nothing is as gone as one that is not listed.
        $shown = [
            ExternalMovement::PAYMENT => $facts->paymentStatus === InvoiceFacts::UNKNOWN || self::refs($facts) === null ? null : array_column(self::payments($facts), 1),
            ExternalMovement::CREDIT => $facts->creditStatus === InvoiceFacts::UNKNOWN ? null : array_column(self::credits($facts), 1),
        ];

        foreach (DB::table(self::TABLE)->where($this->key($scope, $facts))->orderBy('id')->get() as $row) {
            $listed = $shown[$row->kind] ?? null;

            // Only a complete list says that a payment or credit note is gone.
            if ($listed === null || in_array((string) $row->remote_id, $listed, true)) {
                continue;
            }

            $this->quietly(function () use ($scope, $facts, $row) {
                $this->ledger->withdraw($scope->environment, $scope->connectionId, '', (string) $row->kind, (string) $row->remote_id, $facts->id,
                    $row->kind === ExternalMovement::PAYMENT ? ExternalMoneyLedger::DEALLOCATED : ExternalMoneyLedger::REVERSED,
                    "Dolibarr invoice {$facts->id} no longer lists it");
                DB::table(self::TABLE)->where('id', $row->id)->delete();
            });
        }
    }

    /**
     * The orders bound to the invoice, each with its shop total as what it owes. None while an order Dolibarr lists for
     * the invoice is not bound, or it does not say which it lists: the money may be that other order's.
     *
     * @return list<AdoptionTarget>
     */
    private function candidates(SyncScope $scope, InvoiceFacts $facts): array
    {
        if ($facts->orders === null) {
            return [];
        }

        $invoice = InvoiceTracer::identity($scope, $facts->id);
        $bound = [];

        foreach ($this->references->reverse($invoice) as $reference) {
            // aFina before 0.1.84 cannot end a binding: one Dolibarr unlinked is only marked there.
            if (($reference->metadata['link'] ?? null) !== 'unlinked') {
                $bound[$reference->local->localId] = ($reference->metadata['link'] ?? null) === 'manual';
            }
        }

        $listed = [];

        foreach ($facts->orders as $dolibarrOrder) {
            $exports = $this->references->reverse(new ExternalIdentity(DolibarrConnector::ID, OrderExporter::ENTITY, $dolibarrOrder, $scope->connectionId, $scope->environment));

            if (array_filter($exports, static fn ($export) => isset($bound[$export->local->localId])) === []) {
                return [];
            }

            foreach ($exports as $export) {
                $listed[$export->local->localId] = true;
            }
        }

        // An order Dolibarr unlinked keeps its binding until it is read again itself; one a manager linked needs no link in Dolibarr.
        $bound = array_filter($bound, static fn (bool $manual, int|string $orderId) => $manual || isset($listed[$orderId]), ARRAY_FILTER_USE_BOTH);
        $candidates = [];

        foreach (array_map('strval', array_keys($bound)) as $orderId) {
            $shop = ($this->shop)($orderId);
            // The source the order was exported from; an old export did not keep it.
            $source = (string) ($this->references->find($scope->reference(OrderExporter::ENTITY, 'order', $orderId))?->metadata['commerce_source'] ?? '') ?: ($shop['source'] ?? '');

            if ($source === '') {
                return [];
            }

            // In the order's own currency, so money in another one is never taken for it.
            $candidates[] = new AdoptionTarget(new OrderIdentity($scope->environment, $source, $orderId), '', $shop === null ? (string) $facts->currency : $shop['total']->currency,
                $shop === null ? null : $shop['total']->amount_minor, $invoice, (string) $facts->ref);
        }

        return $candidates;
    }

    /** @return list<array{string, string, int, ?string, string}> one per payment ref: the ref is its identity in the ledger */
    private static function payments(InvoiceFacts $facts): array
    {
        // A row whose amount could not be read is not listed. It, or a row without a ref, may be a part of any payment that is listed.
        if ($facts->paidMinor === null || self::refs($facts) === null) {
            return [];
        }

        $rows = [];

        foreach ($facts->payments as $payment) {
            if (self::absorbed($payment)) {
                continue;
            }

            $rows[$payment['ref']] ??= [ExternalMovement::PAYMENT, $payment['ref'], 0, $payment['date'], self::METHODS[$payment['type'] ?? ''] ?? 'other'];
            $rows[$payment['ref']][2] += $payment['amount_minor'];
        }

        return array_values(array_filter($rows, static fn (array $row) => $row[2] > 0));
    }

    /** @return list<string>|null the ref of every payment row; null when a row has none, as it may belong to any payment */
    private static function refs(InvoiceFacts $facts): ?array
    {
        $refs = array_column(array_filter($facts->payments, static fn (array $payment) => !self::absorbed($payment)), 'ref');

        return in_array(null, $refs, true) ? null : $refs;
    }

    /** @return list<array{string, string, int, ?string, string}> */
    private static function credits(InvoiceFacts $facts): array
    {
        return array_values(array_filter(array_map(static fn (array $credit) => [ExternalMovement::CREDIT, $credit['id'], $credit['amount_minor'], $credit['date'], 'other'],
            $facts->credits), static fn (array $row) => $row[2] > 0));
    }

    /**
     * Whether the row is no payment but a discount the invoice absorbed: a credit note, a deposit or an excess received.
     * Dolibarr lists it among the payments with the ref of the invoice it comes from and its description as the type,
     * `(CREDIT_NOTE)`, `(DEPOSIT)` or `(EXCESS RECEIVED)`, ` (1)` or ` (2)` after it when it was split (20.0.4 source,
     * CommonInvoice::getListOfPayments(); a discount with a text of its own has no source invoice and is not listed). Its money counts where it came from: the credit note, or that other invoice's payment.
     *
     * @param array{type: ?string, ...} $payment
     */
    private static function absorbed(array $payment): bool
    {
        return str_starts_with((string) $payment['type'], '(');
    }

    /** @return array{connection_id: string, environment: string, invoice_id: string} */
    private function key(SyncScope $scope, InvoiceFacts $facts): array
    {
        return ['connection_id' => $scope->connectionId, 'environment' => $scope->environment, 'invoice_id' => $facts->id];
    }

    private function quietly(\Closure $call): void
    {
        try {
            $call();
        } catch (\Throwable $e) {
            function_exists('report') && report($e);
        }
    }

    /** The day of a date without a time zone. Dolibarr gives a payment's time in the zone of its server, which is not known: only its day is kept. */
    private static function day(?string $date): ?string
    {
        return preg_match('/^(\d{4})-(\d\d)-(\d\d)( \d\d:\d\d:\d\d)?$/D', (string) $date, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            ? "{$m[1]}-{$m[2]}-{$m[3]}" : null;
    }

    /** The time of a date; a day is midnight UTC, as an aFina that takes no day compares days in UTC. */
    private static function time(?string $date): ?string
    {
        if (preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', (string) $date) === 1) {
            return substr((string) $date, 0, -1) . '.000Z';
        }

        $day = self::day($date);

        return $day === null ? null : $day . 'T00:00:00.000Z';
    }
}
