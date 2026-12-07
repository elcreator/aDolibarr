<?php

namespace Elcreator\aDolibarr\Orders;

/** The totals the shop stored with the order (sCommerce `s_orders.totals`), as far as the export uses them. */
final readonly class OrderTotals
{
    /**
     * @param int|float|string|null $grandTotal order total with tax
     * @param int|float|string|null $taxTotal tax of the whole order
     */
    public function __construct(
        public int|float|string|null $grandTotal = null,
        public int|float|string|null $taxTotal = null,
        public ?float $shippingTaxRate = null,
        public ?bool $pricesIncludeTax = null,
    ) {
    }
}
