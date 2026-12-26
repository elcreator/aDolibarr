<?php

namespace Elcreator\aDolibarr\Invoices;

use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\Money;

/**
 * One Dolibarr invoice of an order as it was read: the invoice, its credit notes, the payments allocated to it and
 * its posting, each with its own status. A value Dolibarr did not give is null and its status `unknown`, never 0.
 */
final readonly class InvoiceFacts
{
    /** Dolibarr invoice types (llx_facture.type). */
    public const TYPE_CREDIT_NOTE = 2;

    public const UNKNOWN = 'unknown';

    /**
     * @param list<array{ref: ?string, amount_minor: int, date: ?string, type: ?string}> $payments
     * @param list<array{id: string, ref: ?string, amount_minor: int, date: ?string}> $credits
     * @param list<string>|null $orders ids of the Dolibarr orders the invoice is linked to; null when Dolibarr does not say
     */
    public function __construct(
        public string $id,
        public ?string $ref,
        public ?int $type,
        public ?string $thirdparty,
        public ?string $currency,
        public ?int $totalMinor,
        public string $status,
        public ?string $issuedAt,
        public ?string $validatedAt,
        public string $paymentStatus,
        public ?int $paidMinor,
        public array $payments,
        public string $creditStatus,
        public ?int $creditedMinor,
        public array $credits,
        public ?int $remainingMinor,
        public string $postingStatus,
        public ?string $postedAt,
        public ?string $postingReason,
        public int $ordersOnInvoice,
        public ?array $orders = null,
    ) {
    }

    /**
     * @param array<string, mixed> $invoice GET invoices/{id}
     * @param list<array<string, mixed>>|null $payments GET invoices/{id}/payments; null when it could not be read
     * @param list<array<string, mixed>>|null $creditNotes the credit notes of the invoice; null when they could not be read
     * @param array{status: string, at?: ?string, reason?: ?string} $posting
     */
    public static function read(array $invoice, ?array $payments, ?array $creditNotes, array $posting): self
    {
        $currency = self::currency($invoice);
        $total = self::minor($invoice['total_ttc'] ?? null, $currency);
        $status = match ((string) ($invoice['status'] ?? $invoice['statut'] ?? '')) {
            '0' => 'draft',
            '1' => 'validated',
            '2' => 'paid',
            '3' => 'abandoned',
            default => self::UNKNOWN,
        };

        $paid = null;
        $paymentRows = [];

        foreach ($payments ?? [] as $payment) {
            $amount = self::minor($payment['amount'] ?? null, $currency);

            if ($amount === null) {
                // One unreadable allocation makes the sum unknown; the rest are still listed.
                $paid = false;
                continue;
            }

            $paid = $paid === false ? false : ($paid ?? 0) + $amount;
            $paymentRows[] = ['ref' => self::text($payment['ref'] ?? null, 128), 'amount_minor' => $amount, 'date' => self::date($payment['date'] ?? null),
                'type' => self::text($payment['type'] ?? null, 32)];
        }

        $paid = $payments === null || $paid === false ? null : ($paid ?? 0);
        $credited = null;
        $creditRows = [];

        foreach ($creditNotes ?? [] as $note) {
            $noteStatus = (string) ($note['status'] ?? $note['statut'] ?? '');

            // A draft or abandoned credit note lowers nothing; one of a status not known makes the sum unknown.
            if (in_array($noteStatus, ['0', '3'], true)) {
                continue;
            }

            if (!in_array($noteStatus, ['1', '2'], true)) {
                $credited = false;
                continue;
            }

            $amount = self::minor($note['total_ttc'] ?? null, $currency);

            if ($amount === null || !isset($note['id'])) {
                $credited = false;
                continue;
            }

            $credited = $credited === false ? false : ($credited ?? 0) + abs($amount);
            $creditRows[] = ['id' => (string) $note['id'], 'ref' => self::text($note['ref'] ?? null, 128), 'amount_minor' => abs($amount),
                'date' => self::date($note['date'] ?? $note['datef'] ?? null)];
        }

        $credited = $creditNotes === null || $credited === false ? null : ($credited ?? 0);
        $remaining = self::minor($invoice['remaintopay'] ?? null, $currency);
        $linkedOrders = $invoice['linkedObjectsIds']['commande'] ?? null;

        return new self(
            id: (string) $invoice['id'],
            ref: self::text($invoice['ref'] ?? null, 128),
            type: is_numeric($invoice['type'] ?? null) ? (int) $invoice['type'] : null,
            thirdparty: is_scalar($invoice['socid'] ?? null) && (string) $invoice['socid'] !== '' ? (string) $invoice['socid'] : null,
            currency: $currency,
            totalMinor: $total,
            status: $status,
            issuedAt: self::date($invoice['date'] ?? null),
            validatedAt: self::date($invoice['date_validation'] ?? null),
            paymentStatus: match (true) {
                $paid === null || $total === null => self::UNKNOWN,
                $paid === 0 => 'none',
                $paid >= $total => 'paid',
                default => 'partial',
            },
            paidMinor: $paid,
            payments: $paymentRows,
            creditStatus: match (true) {
                $credited === null || $total === null => self::UNKNOWN,
                $credited === 0 => 'none',
                $credited >= $total => 'full',
                default => 'partial',
            },
            creditedMinor: $credited,
            credits: $creditRows,
            remainingMinor: $remaining,
            postingStatus: $posting['status'],
            postedAt: $posting['at'] ?? null,
            postingReason: $posting['reason'] ?? null,
            ordersOnInvoice: is_array($linkedOrders) ? count($linkedOrders) : 0,
            orders: is_array($invoice['linkedObjectsIds'] ?? null) && ($linkedOrders === null || is_array($linkedOrders))
                ? array_values(array_unique(array_map(static fn ($id) => is_scalar($id) ? (string) $id : '', $linkedOrders ?? []))) : null,
        );
    }

    /** The invoice is gone from Dolibarr (404): what was read before is kept, the statuses are unknown. */
    public static function gone(string $id): self
    {
        return new self($id, null, null, null, null, null, 'gone', null, null, self::UNKNOWN, null, [], self::UNKNOWN, null, [], null, self::UNKNOWN, null, null, 0);
    }

    /** @return array<string, mixed> the columns of adolibarr_invoice_links */
    public function columns(): array
    {
        $columns = [
            'invoice_ref' => $this->ref,
            'invoice_type' => $this->type,
            'currency' => $this->currency,
            'total_minor' => $this->totalMinor,
            'invoice_status' => $this->status,
            'issued_at' => $this->issuedAt,
            'validated_at' => $this->validatedAt,
            'payment_status' => $this->paymentStatus,
            'paid_minor' => $this->paidMinor,
            // null keeps the list of the last reading that could see it
            'payments' => $this->paymentStatus === self::UNKNOWN && $this->payments === [] ? null : json_encode($this->payments),
            'credit_status' => $this->creditStatus,
            'credited_minor' => $this->creditedMinor,
            'credits' => $this->creditStatus === self::UNKNOWN && $this->credits === [] ? null : json_encode($this->credits),
            'remaining_minor' => $this->remainingMinor,
            'posting_status' => $this->postingStatus,
            'posted_at' => $this->postedAt,
            'posting_reason' => $this->postingReason,
            'orders_on_invoice' => $this->ordersOnInvoice,
        ];

        return $columns + ['fingerprint' => hash('sha256', (string) json_encode($columns))];
    }

    /**
     * The currency the amounts are in. An invoice in another currency than Dolibarr's main one (a rate other than 1)
     * has its totals in the main currency only, so its amounts are not known here.
     *
     * @param array<string, mixed> $invoice
     */
    private static function currency(array $invoice): ?string
    {
        $code = strtoupper((string) ($invoice['multicurrency_code'] ?? ''));
        $rate = $invoice['multicurrency_tx'] ?? '1';

        return CurrencyTable::exponent($code) !== null && preg_match('/^1(\.0*)?$/D', (string) $rate) === 1 ? $code : null;
    }

    private static function minor(mixed $amount, ?string $currency): ?int
    {
        if ($currency === null || !is_string($amount) && !is_int($amount)) {
            return null;
        }

        try {
            return Money::fromDecimalString((string) $amount, $currency)->amount_minor;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Dolibarr gives dates as Unix timestamps; they are kept as UTC times, never cut to a day here. That of an order, an
     * invoice, a payment or a credit note is a day all the same: DolibarrDay::told() says which.
     */
    public static function date(mixed $value): ?string
    {
        return match (true) {
            is_int($value) || is_string($value) && ctype_digit($value) => gmdate('Y-m-d\TH:i:s\Z', (int) $value),
            is_string($value) && $value !== '' => substr($value, 0, 32),
            default => null,
        };
    }

    private static function text(mixed $value, int $max): ?string
    {
        return is_scalar($value) && (string) $value !== '' ? substr((string) $value, 0, $max) : null;
    }
}
