<?php

namespace Elcreator\aDolibarr\Orders;

use Elcreator\aFina\Events\Money;

/** One payment of an order made with a gift card, and how it is treated. */
final readonly class VoucherUse
{
    public const SINGLE_PURPOSE = 'single_purpose';
    public const MULTI_PURPOSE = 'multi_purpose';
    public const PROMOTIONAL = 'promotional';
    public const CUSTOMER_CREDIT = 'customer_credit';

    /** Only a person says so: the amount went back onto the card, so it pays nothing of the order. */
    public const RETURNED = 'returned';

    /** What a person can decide for one payment (`voucher_treatment` mapping). */
    public const DECISIONS = [self::SINGLE_PURPOSE, self::MULTI_PURPOSE, self::PROMOTIONAL, self::CUSTOMER_CREDIT, self::RETURNED];

    /**
     * @param string $paymentId aFina's payment id
     * @param string $treatment one of DECISIONS
     * @param Money $amount captured and not refunded
     * @param bool $decided a person decided it for this payment
     */
    public function __construct(
        public string $paymentId,
        public string $treatment,
        public Money $amount,
        public bool $decided = false,
    ) {
    }

    /** Whether the Dolibarr order needs lines for it; any other use is a plain payment. */
    public function changesLines(): bool
    {
        return $this->treatment === self::SINGLE_PURPOSE || $this->treatment === self::PROMOTIONAL;
    }

    /** Whether it is a payment of the order: not a discount and not money that went back. */
    public function pays(): bool
    {
        return $this->treatment !== self::PROMOTIONAL && $this->treatment !== self::RETURNED;
    }
}
