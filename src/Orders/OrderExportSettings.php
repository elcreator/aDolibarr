<?php

namespace Elcreator\aDolibarr\Orders;

use Elcreator\aDolibarr\Support\DolibarrDay;

/** Sales order export settings of one connection (`sales_order`, `tax`, `currency`, `stock` config sections). */
final readonly class OrderExportSettings
{
    public const TRIGGER_PAYMENT_CAPTURED = 'payment_captured';

    /**
     * @param array<string, string> $exportOnByPaymentMethod payment method code => trigger
     * @param list<string> $exportOnKinds PaymentCaptured ledger kinds that export
     * @param list<int> $skipStatuses order statuses that are never exported
     * @param list<int> $paidStatuses payment statuses of a fully paid order; empty exports at any payment status
     * @param list<string> $voucherSkus SKUs of multi-purpose vouchers; a trailing `*` matches a prefix
     * @param list<int> $cancelStatuses order statuses of a cancelled order
     * @param list<int> $refundedStatuses payment statuses of a fully refunded order
     */
    public function __construct(
        public string $exportOn = self::TRIGGER_PAYMENT_CAPTURED,
        public array $exportOnByPaymentMethod = [],
        public array $exportOnKinds = ['deposit', 'final', 'manual'],
        public array $skipStatuses = [0, 9, 13],
        public string $unmappedLine = 'fail',
        public string $shippingProductRef = 'SHIPPING',
        public string $adjustmentProductRef = 'ADJUSTMENT',
        public string $adjustmentLabel = 'Price adjustment (EVO)',
        public string $totalTolerance = '0.01',
        public string $totalMismatch = 'adjustment_line',
        public bool $pricesIncludeTax = true,
        public string $taxMode = 'mapping',
        public string $currencyMode = 'main_only',
        public ?string $mainCurrency = null,
        public bool $autoValidate = true,
        public string $defaultWarehouse = 'default',
        public string $notePublicTemplate = "{delivery.title}\n{user.name}\n{delivery.address}\n{delivery.zip} {delivery.city}\n{delivery.country}\n{delivery.pickup_point_id}",
        public string $notePrivateTemplate = "EVO order {reference} (#{id})\nPayment method: {payment_method}",
        public array $voucherSkus = [],
        // sCommerce sOrder::PAYMENT_STATUS_PAID; statuses are the source's own codes.
        public array $paidStatuses = [3],
        // Cancel the Dolibarr order when the shop order is cancelled and fully refunded (OrderUpdated).
        public bool $cancelOnRefund = true,
        // sCommerce sOrder::ORDER_STATUS_CANCELED and sOrder::PAYMENT_STATUS_REFUNDED.
        public array $cancelStatuses = [9],
        public array $refundedStatuses = [6],
        public string $singlePurposeLabel = 'Single-purpose gift card, taxed when sold (EVO)',
        public string $promotionalLabel = 'Promotional gift card (EVO)',
        // The time zone Dolibarr works in (connection field `time_zone`); null when not set.
        public ?string $dolibarrZone = null,
    ) {
        $allowed = [
            'unmapped_line' => [$unmappedLine, ['fail', 'free_text']],
            'total_mismatch' => [$totalMismatch, ['adjustment_line', 'fail']],
            'tax.mode' => [$taxMode, ['mapping', 'none']],
            // multicurrency and convert_to_main need verified Dolibarr field names first.
            'currency.mode' => [$currencyMode, ['main_only']],
        ];

        foreach ($allowed as $name => [$value, $values]) {
            if (!in_array($value, $values, true)) {
                throw new \InvalidArgumentException("Unsupported {$name}: {$value}.");
            }
        }

        if (!is_numeric($totalTolerance) || (float) $totalTolerance < 0) {
            throw new \InvalidArgumentException('The total tolerance is a non-negative decimal.');
        }
    }

    /** @param array<string, mixed> $config `cms.settings.aDolibarr` or a connection's override of it */
    public static function fromConfig(array $config, ?string $dolibarrZone = null): self
    {
        $order = (array) ($config['sales_order'] ?? []);
        $tax = (array) ($config['tax'] ?? []);
        $currency = (array) ($config['currency'] ?? []);
        $defaults = new self();

        return new self(
            (string) ($order['export_on'] ?? $defaults->exportOn),
            array_map('strval', (array) ($order['export_on_by_payment_method'] ?? [])),
            array_values(array_map('strval', (array) ($order['export_on_kinds'] ?? $defaults->exportOnKinds))),
            array_values(array_map('intval', (array) ($order['skip_statuses'] ?? $defaults->skipStatuses))),
            (string) ($order['unmapped_line'] ?? $defaults->unmappedLine),
            (string) ($order['shipping_product_ref'] ?? $defaults->shippingProductRef),
            (string) ($order['adjustment_product_ref'] ?? $defaults->adjustmentProductRef),
            (string) ($order['adjustment_label'] ?? $defaults->adjustmentLabel),
            (string) ($order['total_tolerance'] ?? $defaults->totalTolerance),
            (string) ($order['total_mismatch'] ?? $defaults->totalMismatch),
            (bool) ($tax['prices_include_tax'] ?? $defaults->pricesIncludeTax),
            (string) ($tax['mode'] ?? $defaults->taxMode),
            (string) ($currency['mode'] ?? $defaults->currencyMode),
            isset($currency['main']) && $currency['main'] !== '' ? strtoupper((string) $currency['main']) : null,
            (bool) ($order['auto_validate'] ?? $defaults->autoValidate),
            (string) ($config['stock']['default_warehouse'] ?? $defaults->defaultWarehouse),
            (string) ($order['note_public_template'] ?? $defaults->notePublicTemplate),
            (string) ($order['note_private_template'] ?? $defaults->notePrivateTemplate),
            array_values(array_filter(array_map(static fn ($sku) => trim((string) $sku), (array) ($order['voucher_skus'] ?? [])), static fn (string $sku) => $sku !== '')),
            array_values(array_map('intval', (array) ($order['paid_statuses'] ?? $defaults->paidStatuses))),
            (bool) ($order['cancel_on_refund'] ?? $defaults->cancelOnRefund),
            array_values(array_map('intval', (array) ($order['cancel_statuses'] ?? $defaults->cancelStatuses))),
            array_values(array_map('intval', (array) ($order['refunded_statuses'] ?? $defaults->refundedStatuses))),
            (string) ($order['single_purpose_label'] ?? $defaults->singlePurposeLabel),
            (string) ($order['promotional_label'] ?? $defaults->promotionalLabel),
            $dolibarrZone,
        );
    }

    /**
     * @param array<string, mixed> $config `cms.settings.aDolibarr`
     * @param array<string, mixed> $connectionConfig the connection's config; its sections override the package's
     */
    public static function forConnection(array $config, array $connectionConfig): self
    {
        return self::fromConfig(array_replace_recursive($config, array_intersect_key($connectionConfig, array_flip(['sales_order', 'tax', 'currency', 'stock']))),
            DolibarrDay::zone($connectionConfig));
    }

    /** Whether an order with these source statuses is cancelled and fully refunded, so its Dolibarr order is cancelled. */
    public function cancels(int $status, int $paymentStatus): bool
    {
        return $this->cancelOnRefund && $this->cancelledInShop($status, $paymentStatus);
    }

    /** Whether the shop order is cancelled and fully refunded, whatever is done about it. */
    public function cancelledInShop(int $status, int $paymentStatus): bool
    {
        return in_array($status, $this->cancelStatuses, true) && in_array($paymentStatus, $this->refundedStatuses, true);
    }

    /** The trigger in force for a payment method. */
    public function triggerFor(string $paymentMethod): string
    {
        return $this->exportOnByPaymentMethod[$paymentMethod] ?? $this->exportOn;
    }
}
