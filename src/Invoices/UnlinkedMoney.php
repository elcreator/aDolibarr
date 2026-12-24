<?php

namespace Elcreator\aDolibarr\Invoices;

use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;

/**
 * Tells aFina's money ledger that an invoice is no longer the order's: it takes the credits counted through the invoice
 * off the order and asks a person about the payments. Needs aFina 0.1.86 or later: build it only when supported(). It
 * works also while `invoices.report_money` is off, since money counted before that stays counted.
 */
final class UnlinkedMoney
{
    /**
     * @param \Closure(): ExternalMoneyLedger $ledger
     * @param \Closure(string $orderId): ?array{source: string, total: Money} $shop the shop order; null when it cannot be read
     */
    public function __construct(private \Closure $ledger, private \Closure $shop)
    {
    }

    /** Whether this aFina can be told. */
    public static function supported(string $ledger = ExternalMoneyLedger::class): bool
    {
        return method_exists($ledger, 'unbound');
    }

    /**
     * The order as the ledger knows it. Null when the ledger cannot be told now: its migration did not run, or nobody
     * knows the source of an old export (the ledger would find no money under an empty one, and say nothing).
     */
    public function order(SyncScope $scope, string $orderId, string $source): ?OrderIdentity
    {
        $source = $source !== '' ? $source : (string) (($this->shop)($orderId)['source'] ?? '');

        return $source === '' || !($this->ledger)()->tracksBindings() ? null : new OrderIdentity($scope->environment, $source, $orderId);
    }

    /** Call it in the transaction that detaches the invoice, before the detach. A repeat changes nothing. */
    public function unbound(SyncScope $scope, OrderIdentity $order, string $invoiceId): void
    {
        ($this->ledger)()->unbound(InvoiceTracer::identity($scope, $invoiceId), $order, InvoiceTracer::DETACH_REASON);
    }
}
