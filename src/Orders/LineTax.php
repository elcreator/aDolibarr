<?php

namespace Elcreator\aDolibarr\Orders;

use Elcreator\aFina\Events\Money;

/**
 * Tax data the shop stored on one order line (sCommerce `line-tax-data`). aDolibarr never
 * computes a tax: it maps these values, and a null rate means the shop gave none (0.0 is a rate).
 */
final readonly class LineTax
{
    /** @param Money|int|float|string|null $amount tax of the whole line, in the order currency (a decimal unless Money) */
    public function __construct(
        public ?float $rate = null,
        public ?string $code = null,
        public Money|int|float|string|null $amount = null,
        public ?bool $pricesIncludeTax = null,
    ) {
    }
}
