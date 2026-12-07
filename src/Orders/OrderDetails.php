<?php

namespace Elcreator\aDolibarr\Orders;

/**
 * Order data the kernel snapshot does not carry yet: the shop's business order number,
 * the tax data of each line, the order totals and the lines the shop marks as vouchers.
 * Every part is optional; what is absent falls back to the connection settings.
 */
final readonly class OrderDetails
{
    /**
     * @param array<int, LineTax> $lineTaxes tax data by line index of the snapshot
     * @param list<int> $vouchers line indexes the shop marks as multi-purpose vouchers
     */
    public function __construct(
        public ?string $reference = null,
        public array $lineTaxes = [],
        public ?OrderTotals $totals = null,
        public array $vouchers = [],
    ) {
    }
}
