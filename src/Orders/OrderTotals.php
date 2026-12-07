<?php

namespace Elcreator\aDolibarr\Orders;

use Elcreator\aFina\Events\Money;

/** The totals the shop stored with the order (sCommerce `s_orders.totals`), as far as the export uses them. */
final readonly class OrderTotals
{
    /**
     * @param Money|int|float|string|null $grandTotal order total with tax (a decimal unless Money)
     * @param Money|int|float|string|null $taxTotal tax of the whole order
     */
    public function __construct(
        public Money|int|float|string|null $grandTotal = null,
        public Money|int|float|string|null $taxTotal = null,
        public ?float $shippingTaxRate = null,
        public ?bool $pricesIncludeTax = null,
    ) {
    }
}
