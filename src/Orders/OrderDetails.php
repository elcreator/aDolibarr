<?php

namespace Elcreator\aDolibarr\Orders;

use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Commerce\OrderSnapshot;

/**
 * Order data the export uses beyond lines and total: the shop's business order number, the
 * tax data of each line, the order totals and the lines the shop marks as vouchers. Read from
 * the kernel snapshot; an OrderDetailsReader may override any part. What is absent falls back
 * to the connection settings.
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

    /** What the snapshot carries (aFina K22): reference, line tax data and totals. It has no voucher flag. */
    public static function fromSnapshot(OrderSnapshot $order): self
    {
        $taxes = [];

        foreach ($order->lines as $index => $line) {
            $tax = self::lineTax($line);

            if ($tax !== null) {
                $taxes[$index] = $tax;
            }
        }

        $totals = $order->totals === null ? null : new OrderTotals(
            $order->totals->grandTotal,
            $order->totals->taxTotal,
            self::rate($order->totals->shippingTaxRate),
            $order->totals->pricesIncludeTax,
        );

        return new self($order->reference, $taxes, $totals);
    }

    /** These details with every part the override gives replaced by it; voucher flags add up. */
    public function overlay(self $override): self
    {
        return new self(
            $override->reference ?? $this->reference,
            array_replace($this->lineTaxes, $override->lineTaxes),
            $override->totals ?? $this->totals,
            array_values(array_unique([...$this->vouchers, ...$override->vouchers])),
        );
    }

    private static function lineTax(OrderLine $line): ?LineTax
    {
        if ($line->taxRate === null && $line->taxCode === null && $line->taxAmount === null && $line->pricesIncludeTax === null) {
            return null;
        }

        return new LineTax(self::rate($line->taxRate), $line->taxCode, $line->taxAmount, $line->pricesIncludeTax);
    }

    private static function rate(?string $rate): ?float
    {
        return $rate !== null && is_numeric($rate) ? (float) $rate : null;
    }
}
