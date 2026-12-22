<?php

namespace Elcreator\aDolibarr\Invoices;

use Elcreator\aDolibarr\Connection\DolibarrConnector;
use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\External\AdoptionTarget;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFina\Finance\External\ExternalMovement;
use Elcreator\aFina\References\ExternalIdentity;
use Elcreator\aFina\References\ExternalReferenceRepository;

/**
 * Reports the payments and credit notes Dolibarr shows on an order's invoice to aFina's ExternalMoneyLedger, which
 * adopts each once or leaves it to a person. Needs aFina 0.1.82 or later: build it only through make(). aDolibarr
 * exports no payment to Dolibarr, so there is no export of its own to record with ExternalOrigins.
 */
final class MoneyReporter
{
    /** The internal payment source of money adopted from Dolibarr. */
    public const SOURCE = 'dolibarr';

    /** Dolibarr payment type codes (c_paiement) and the method a capture is recorded with. */
    private const METHODS = ['VIR' => 'bank_transfer', 'CB' => 'card', 'LIQ' => 'cash', 'CHQ' => 'cheque', 'PRE' => 'direct_debit'];

    /** @param \Closure(string $orderId): ?int $due what the shop order owes in total, in minor units; null when unknown */
    public function __construct(private ExternalMoneyLedger $ledger, private ExternalReferenceRepository $references, private \Closure $due)
    {
    }

    /** Whether this aFina can take the reports. */
    public static function supported(string $ledger = ExternalMoneyLedger::class): bool
    {
        return class_exists($ledger);
    }

    /**
     * Reports what the invoice shows now, and withdraws what a complete reading no longer shows.
     *
     * @param object|null $previous the invoice's row of adolibarr_invoice_links from the reading before
     */
    public function report(SyncScope $scope, string $source, InvoiceFacts $facts, ?object $previous): void
    {
        if ($facts->currency === null || $source === '') {
            return;
        }

        $candidates = [];
        $binding = new ExternalIdentity(DolibarrConnector::ID, InvoiceTracer::ENTITY, $facts->id, $scope->connectionId, $scope->environment);

        foreach ($this->references->reverse($binding) as $reference) {
            $orderId = $reference->local->localId;
            $candidates[] = new AdoptionTarget(new OrderIdentity($scope->environment, $source, $orderId), '', $facts->currency, ($this->due)($orderId), $binding,
                (string) $facts->ref);
        }

        $movements = [];

        foreach ($facts->payments as $payment) {
            // Without the payment's own ref there is no identity to adopt it by.
            if ($payment['ref'] !== null && $payment['amount_minor'] > 0) {
                $movements[] = [ExternalMovement::PAYMENT, $payment['ref'], $payment['amount_minor'], $payment['date'], self::METHODS[$payment['type'] ?? ''] ?? 'other'];
            }
        }

        foreach ($facts->credits as $credit) {
            $movements[] = [ExternalMovement::CREDIT, $credit['id'], $credit['amount_minor'], $credit['date'], 'bank_transfer'];
        }

        foreach ($movements as [$kind, $remoteId, $amount, $date, $method]) {
            $this->quietly(fn () => $this->ledger->observe(new ExternalMovement(self::SOURCE, $scope->connectionId, $scope->environment, '', $kind, $remoteId,
                new Money($amount, $facts->currency), $candidates, allocationId: $facts->id, occurredAt: self::time($date), methodCode: $method)));
        }

        if ($previous === null) {
            return;
        }

        // Only a complete reading of the list says that a payment or credit note is gone.
        $gone = [
            [ExternalMovement::PAYMENT, ExternalMoneyLedger::DEALLOCATED, $facts->paymentStatus, 'payments', 'ref', array_column($facts->payments, 'ref')],
            [ExternalMovement::CREDIT, ExternalMoneyLedger::REVERSED, $facts->creditStatus, 'credits', 'id', array_column($facts->credits, 'id')],
        ];

        foreach ($gone as [$kind, $how, $status, $column, $key, $now]) {
            if ($status === InvoiceFacts::UNKNOWN) {
                continue;
            }

            foreach ((array) json_decode((string) $previous->{$column}, true) as $before) {
                $id = $before[$key] ?? null;

                if (is_string($id) && !in_array($id, $now, true)) {
                    $this->quietly(fn () => $this->ledger->withdraw($scope->environment, $scope->connectionId, '', $kind, $id, $facts->id, $how,
                        "Dolibarr invoice {$facts->id} no longer lists it"));
                }
            }
        }
    }

    /** The ledger refuses a movement it cannot take (a source not registered, a changed currency): the trace goes on. */
    private function quietly(\Closure $call): void
    {
        try {
            $call();
        } catch (\Throwable $e) {
            if (function_exists('report')) {
                report($e);
            }
        }
    }

    private static function time(?string $date): ?string
    {
        return $date !== null && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $date) === 1 ? substr($date, 0, -1) . '.000Z' : null;
    }
}
