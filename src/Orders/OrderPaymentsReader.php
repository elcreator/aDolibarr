<?php

namespace Elcreator\aDolibarr\Orders;

use Elcreator\aDolibarr\Sync\SyncFailure;
use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Delivery\DeliveryFilter;
use Elcreator\aFina\Delivery\DeliveryQueries;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Events\PaymentCaptured;
use Elcreator\aFina\Finance\Internal\CaptureTreatment;
use Elcreator\aFina\Finance\Payments\PaymentQueries;
use Elcreator\aFina\Finance\Payments\PaymentRecord;
use Elcreator\aFina\Mappings\MappingQuery;
use Elcreator\aFina\Mappings\MappingRepository;
use Illuminate\Container\Container;

/**
 * Reads how the gift cards that paid an order are treated. The capture that exports an order is often not the one of the
 * card, so all payments of the order are read: the amounts from aFina's payments, the treatment from this consumer's own
 * `PaymentCaptured` deliveries, as its minimisation policy shows them.
 *
 * A treatment that is missing where one may exist is never guessed: the export waits for a person, who decides with a
 * `voucher_treatment` mapping of that one payment.
 */
final class OrderPaymentsReader
{
    /** aFina payment id => one of VoucherUse::DECISIONS. A `*` mapping is not read: a decision is about one payment. */
    public const VOUCHER_TREATMENT = 'voucher_treatment';

    public function __construct(
        private MappingRepository $mappings,
        private SyncScope $scope,
        private ?PaymentQueries $payments = null,
        private ?DeliveryQueries $deliveries = null,
    ) {
    }

    /**
     * @param string $method the method code of the capture that exports the order
     * @throws SyncFailure
     */
    public function read(OrderSnapshot $order, string $method): OrderPayments
    {
        // An aFina before 0.1.85 carries no treatment: every card is a plain payment, as before.
        if (!class_exists(CaptureTreatment::class)) {
            return new OrderPayments($method);
        }

        $payments = array_values(array_filter($this->payments($order), static fn (PaymentRecord $p) => $p->capturedMinor > $p->refundedMinor));

        // Only an internal payment source, which has no connection, gives a treatment.
        if (array_filter($payments, static fn (PaymentRecord $p) => $p->connectionId === '') === []) {
            return new OrderPayments($method);
        }

        $captures = $this->captures(array_map(static fn (PaymentRecord $p) => $p->id, $payments));
        $uses = $paying = $other = [];
        $paid = 0;

        foreach ($payments as $payment) {
            $use = $payment->connectionId === '' ? $this->use($order, $payment, $captures[$payment->id] ?? null) : null;
            $code = (string) ($captures[$payment->id]['method_code'] ?? '');

            if ($use !== null) {
                $uses[] = $use;
            }

            if ($use === null || $use->pays()) {
                $paying[$payment->id] = $code;
            } else {
                $other[] = $code;
            }

            $paid += $use?->treatment === VoucherUse::RETURNED ? 0 : $payment->capturedMinor - $payment->refundedMinor;
        }

        $unknown = null;

        // A discount is no payment: the payment type is the one of the newest real payment with a known method, if any.
        // aFina's payment records carry no method, so without an event of any real payment its id is what gets mapped.
        if (in_array($method, $other, true) && !in_array($method, $paying, true)) {
            $method = array_values(array_filter($paying, static fn (string $code) => $code !== ''))[0] ?? null;
            $unknown = $method === null ? array_key_first($paying) : null;
        }

        return new OrderPayments($method, $uses, $paid, $unknown);
    }

    /** @return array<string, PaymentRecord> every payment of the order by id, newest first */
    private function payments(OrderSnapshot $order): array
    {
        $this->payments ??= new PaymentQueries();
        $type = OrderIdentity::of($order)->localType;
        $payments = [];

        for ($offset = 0; ; $offset += PaymentQueries::MAX_LIMIT) {
            $page = $this->payments->forOrder($order->localId, $this->scope->environment, $order->source, $type, PaymentQueries::MAX_LIMIT, $offset);

            foreach ($page as $payment) {
                // By id: a payment created meanwhile shifts the pages, and none may count twice.
                $payments[$payment->id] = $payment;
            }

            if (count($page) < PaymentQueries::MAX_LIMIT) {
                return $payments;
            }
        }
    }

    /**
     * @param array<string, mixed>|null $capture the consumer's view of the PaymentCaptured; null when there is none
     * @return VoucherUse|null null for a capture without a treatment: a plain payment, as before treatments existed
     * @throws SyncFailure
     */
    private function use(OrderSnapshot $order, PaymentRecord $payment, ?array $capture): ?VoucherUse
    {
        $decision = $this->decision($payment->id);

        if ($decision === null && $capture !== null && !array_key_exists('treatment', $capture)) {
            return null;
        }

        $treatment = $decision ?? self::treatment($capture['treatment'] ?? null);

        if ($treatment === null) {
            $movement = is_array($capture['treatment'] ?? null) ? (string) ($capture['treatment']['movement_ref'] ?? '') : '';

            throw self::waits('VOUCHER_TREATMENT_UNKNOWN', sprintf('Payment %s of order %s was made with a gift card %s%s.', $payment->id, $order->localId,
                $capture === null ? 'and this consumer has no readable event of it' : 'whose treatment is not known',
                $movement === '' ? '' : ", movement {$movement}"), $payment->id);
        }

        if ($payment->currency !== $order->currency) {
            throw new SyncFailure('VOUCHER_USE_UNPLACED', "Gift card payment {$payment->id} is in {$payment->currency}, order {$order->localId} in {$order->currency}.");
        }

        return new VoucherUse($payment->id, $treatment, new Money($payment->capturedMinor - $payment->refundedMinor, $payment->currency), $decision !== null);
    }

    /** A failure that a decision about this payment ends. */
    public static function waits(string $code, string $message, string $paymentId): SyncFailure
    {
        return new SyncFailure($code, $message, true, self::VOUCHER_TREATMENT . ':' . $paymentId);
    }

    /** Null for `unknown`, for values that do not fit together and for a treatment the minimisation policy hides (an empty object). */
    private static function treatment(mixed $treatment): ?string
    {
        $role = is_array($treatment) ? ($treatment['role'] ?? null) : null;
        $kind = is_array($treatment) ? ($treatment['voucher_treatment'] ?? null) : null;

        return match (true) {
            $role === 'discount' && $kind === VoucherUse::PROMOTIONAL => $kind,
            $role === 'payment' && in_array($kind, [VoucherUse::SINGLE_PURPOSE, VoucherUse::MULTI_PURPOSE, VoucherUse::CUSTOMER_CREDIT], true) => $kind,
            default => null,
        };
    }

    private function decision(string $paymentId): ?string
    {
        $found = $this->mappings->getExact(new MappingQuery(self::VOUCHER_TREATMENT, $paymentId, $this->scope->connectionId, $this->scope->environment));

        return $found !== null && !$found->tombstone && in_array($found->value, VoucherUse::DECISIONS, true) ? $found->value : null;
    }

    /**
     * @param list<string> $paymentIds
     * @return array<string, array<string, mixed>|null> the newest capture event of each payment; no key when there is none
     */
    private function captures(array $paymentIds): array
    {
        $filter = new DeliveryFilter(consumerId: ADolibarrSubscriber::consumerId($this->scope->connectionId, $this->scope->environment),
            eventType: PaymentCaptured::TYPE, source: PaymentCaptured::SOURCE, entityType: PaymentCaptured::ENTITY, entityIds: $paymentIds, withPayload: true);
        $captures = [];

        for ($offset = 0; ; $offset += DeliveryQueries::MAX_LIMIT) {
            $page = $this->deliveries()->list($filter, DeliveryQueries::MAX_LIMIT, $offset);

            foreach ($page as $record) {
                $captures[$record->entityId] ??= $record->payload;
            }

            if (count($page) < DeliveryQueries::MAX_LIMIT) {
                return $captures;
            }
        }
    }

    /** Resolved on use, when every minimisation policy is installed (see ADolibarrSubscriber::queries()). */
    private function deliveries(): DeliveryQueries
    {
        $app = Container::getInstance();

        return $this->deliveries ??= $app->bound(DeliveryQueries::class) ? $app->make(DeliveryQueries::class) : new DeliveryQueries();
    }
}
