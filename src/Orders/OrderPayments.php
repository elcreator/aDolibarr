<?php

namespace Elcreator\aDolibarr\Orders;

/** What the payments of an order say about its Dolibarr order. */
final readonly class OrderPayments
{
    /**
     * @param string|null $method the method code of the order's Dolibarr payment type; null when nothing but promotional cards paid it, or see $unknownMethodPayment
     * @param list<VoucherUse> $uses gift card payments with a treatment
     * @param int $paidMinor everything captured for the order and not refunded, in minor units
     * @param string|null $unknownMethodPayment aFina id of a real payment whose method is not known: the `payment_method` key of the order's payment type
     */
    public function __construct(
        public ?string $method,
        public array $uses = [],
        public int $paidMinor = 0,
        public ?string $unknownMethodPayment = null,
    ) {
    }

    /** The amount paid with cards of one treatment, in minor units. */
    public function used(string $treatment): int
    {
        return array_sum(array_map(static fn (VoucherUse $use) => $use->treatment === $treatment ? $use->amount->amount_minor : 0, $this->uses));
    }

    /** The first use that changes the lines and that no person decided about. */
    public function undecided(): ?VoucherUse
    {
        foreach ($this->uses as $use) {
            if ($use->changesLines() && !$use->decided) {
                return $use;
            }
        }

        return null;
    }
}
