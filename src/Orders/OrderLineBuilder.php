<?php

namespace Elcreator\aDolibarr\Orders;

use Carbon\Carbon;
use Elcreator\aDolibarr\Sync\ProductIdentity;
use Elcreator\aDolibarr\Sync\SyncFailure;
use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Mappings\MappingQuery;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Mappings\MappingValue;

/**
 * Commerce order snapshot to the Dolibarr order body: one line per item in the shop's
 * order, an adjustment line when the stored total disagrees, the shipping line last, and
 * the header. Every missing mapping is a failure item naming the mapping that unblocks it.
 *
 * Taxes are mapped, never computed: a line takes the rate and code the shop stored on it
 * (tax_code mapping), else the order rate (tax_rate mapping by country). Multi-purpose
 * vouchers go to their own Dolibarr product at 0 %. When the shop stored order totals, the
 * tax and grand total Dolibarr will compute must match them. Reference, line taxes and totals
 * come from the kernel snapshot; a bound OrderDetailsReader may override them.
 */
final class OrderLineBuilder
{
    public const PAYMENT_METHOD = 'payment_method';
    public const SHIPPING_METHOD = 'shipping_method';
    public const TAX_RATE = 'tax_rate';
    public const TAX_CODE = 'tax_code';
    public const VOUCHER_PRODUCT = 'voucher_product';
    public const WAREHOUSE = 'warehouse';

    /** The order rate of the order being built; looked up only when a line needs it. */
    private ?float $orderRate = null;

    public function __construct(
        private ProductIdentity $products,
        private MappingRepository $mappings,
        private SyncScope $scope,
        private OrderExportSettings $settings,
        private ?OrderDetailsReader $details = null,
    ) {
    }

    public static function refExt(SyncScope $scope, string $orderId): string
    {
        return "evo:{$scope->site}:order:{$orderId}";
    }

    /** @throws SyncFailure */
    public function build(OrderSnapshot $order, int $socid, string $paymentMethod): DolibarrOrderDraft
    {
        $details = OrderDetails::fromSnapshot($order);
        $details = $this->details === null ? $details : $details->overlay($this->details->read($order));
        $this->orderRate = null;
        $lines = [];
        $rates = [];
        $gross = new Money(0, $order->currency);

        foreach ($order->lines as $index => $line) {
            if ($this->isVoucher($line, $index, $details)) {
                $lines[] = $this->voucherLine($order, $line, $index, $details->lineTaxes[$index] ?? null);
            } else {
                $lines[] = $item = $this->itemLine($order, $line, $index, $details->lineTaxes[$index] ?? null);
                $includesTax = $this->includesTax($details->lineTaxes[$index] ?? null);
                $key = $item['tva_tx'] . '|' . ($item['vat_src_code'] ?? '') . '|' . (int) $includesTax;
                $rates[$key] ??= ['rate' => (float) $item['tva_tx'], 'code' => (string) ($item['vat_src_code'] ?? ''), 'includes_tax' => $includesTax, 'gross' => 0];
                $rates[$key]['gross'] += $line->lineTotal->amount_minor;
            }

            $gross = $gross->add($line->lineTotal);
        }

        $delivers = !self::isFalse($order->shipping['required'] ?? null);
        $cost = $this->money($order->shipping['cost'] ?? 0, $order->currency);
        $shipping = null;

        if ($delivers && $cost->amount_minor > 0) {
            $method = (string) ($order->shipping['method'] ?? '');
            $title = trim((string) ($order->shipping['title'] ?? ''));
            $shipping = $this->serviceLine($this->linkedProduct($this->settings->shippingProductRef, 'UNMAPPED_SHIPPING_PRODUCT'),
                $title !== '' ? $title : $method, $cost, $this->shippingRate($order, $details->totals),
                $details->totals?->pricesIncludeTax ?? $this->settings->pricesIncludeTax, 'evo:line:shipping');
            $gross = $gross->add($cost);
        }

        $diff = $order->total->subtract($gross);

        if (abs($diff->amount_minor) > $this->minor($this->settings->totalTolerance, $order->currency)) {
            if ($this->settings->totalMismatch === 'fail') {
                throw new SyncFailure('ORDER_TOTAL_MISMATCH', "The order total differs from its lines by {$diff->toDecimalString()} {$diff->currency}.");
            }

            array_push($lines, ...$this->adjustmentLines($order, $diff, $rates, $details->totals?->pricesIncludeTax ?? $this->settings->pricesIncludeTax));
        }

        if ($shipping !== null) {
            $lines[] = $shipping;
        }

        if ($details->totals !== null && $this->settings->taxMode !== 'none') {
            $this->reconcile($lines, $details->totals, $order->currency);
        }

        $warehouse = $this->settings->autoValidate ? (int) $this->mapped(self::WAREHOUSE, $this->settings->defaultWarehouse, 'UNMAPPED_WAREHOUSE') : null;
        // The shop's business number; the order id stands in while the snapshot has none. Identity stays on ref_ext.
        $reference = trim((string) $details->reference);
        $reference = $reference !== '' ? $reference : $order->localId;

        $header = array_filter([
            'socid' => $socid,
            'date' => Carbon::parse($order->createdAt)->getTimestamp(),
            'ref_client' => $reference,
            'ref_ext' => self::refExt($this->scope, $order->localId),
            'mode_reglement_id' => (int) $this->mapped(self::PAYMENT_METHOD, $paymentMethod, 'UNMAPPED_PAYMENT_METHOD'),
            'shipping_method_id' => $delivers ? (int) $this->mapped(self::SHIPPING_METHOD, (string) ($order->shipping['method'] ?? ''), 'UNMAPPED_SHIPPING_METHOD') : null,
            'warehouse_id' => $warehouse,
            'note_public' => $this->render($this->settings->notePublicTemplate, $order, $paymentMethod, $reference),
            'note_private' => $this->render($this->settings->notePrivateTemplate, $order, $paymentMethod, $reference),
        ], static fn ($v) => $v !== null && $v !== '');

        return new DolibarrOrderDraft($header, self::rank($lines), $warehouse);
    }

    /** @return array<string, mixed> */
    private function itemLine(OrderSnapshot $order, OrderLine $line, int $index, ?LineTax $tax): array
    {
        [$rate, $code, $includesTax] = $this->lineRate($order, $tax);
        $type = $line->requiresShipping ? 0 : 1;

        try {
            $product = $this->products->resolve($line->sku);
        } catch (SyncFailure $e) {
            if ($e->errorCode !== 'UNMAPPED_PRODUCT' || $this->settings->unmappedLine !== 'free_text') {
                throw $e;
            }
            $product = null;
            $type = 0;
        }

        $label = $product === null ? trim($line->sku . ' ' . $line->name) : $line->name;

        $out = self::compact([
            'fk_product' => $product,
            'product_type' => $type,
            'qty' => self::quantity($line->quantity),
            'subprice' => $this->net($line->unitPrice, $rate, $includesTax),
            'tva_tx' => $rate,
            'vat_src_code' => $code,
            'desc' => $label,
            'label' => $label,
            'ref_ext' => "evo:line:{$index}:{$line->sku}",
        ]);

        if ($tax?->amount !== null && $this->settings->taxMode !== 'none') {
            $given = $this->minor($tax->amount, $order->currency);
            $computed = self::computed($out, $order->currency)[1];

            if (abs($given - $computed) > max(1, $this->minor($this->settings->totalTolerance, $order->currency))) {
                throw new SyncFailure('ORDER_TAX_MISMATCH', sprintf('Line %d (%s): the shop tax %s differs from the tax %s Dolibarr computes at %s %%.',
                    $index, $line->sku, $this->decimal($given, $order->currency), $this->decimal($computed, $order->currency), $rate));
            }
        }

        return $out;
    }

    /**
     * A multi-purpose voucher (gift card) sold: a means of payment the shop owes, not revenue.
     * VAT is due when it is redeemed, so the line goes to the mapped liability product at 0 %,
     * with the exemption code of the mapping. A shop that taxed the line fails the export.
     *
     * @return array<string, mixed>
     */
    private function voucherLine(OrderSnapshot $order, OrderLine $line, int $index, ?LineTax $tax): array
    {
        $taxed = $tax?->amount !== null && abs($this->minor($tax->amount, $order->currency)) > max(1, $this->minor($this->settings->totalTolerance, $order->currency));

        if ($this->settings->taxMode !== 'none' && (($tax?->rate ?? 0.0) > 0 || $taxed)) {
            throw new SyncFailure('ORDER_TAX_MISMATCH', "Line {$index} ({$line->sku}) is a multi-purpose voucher, but the shop charged tax on it.");
        }

        $value = $this->mapping(self::VOUCHER_PRODUCT, $line->sku)?->value;
        $id = is_array($value) ? ($value['id'] ?? null) : $value;

        if (!is_numeric($id) || (int) $id <= 0) {
            $key = trim($line->sku) === '' ? MappingQuery::WILDCARD : trim($line->sku);

            throw new SyncFailure('UNMAPPED_VOUCHER_PRODUCT', "No Dolibarr voucher product is mapped to {$key}.", true, self::VOUCHER_PRODUCT . ':' . $key);
        }

        return self::compact([
            'fk_product' => (int) $id,
            'product_type' => 1,
            'qty' => self::quantity($line->quantity),
            'subprice' => $this->net($line->unitPrice, 0.0, false),
            'tva_tx' => 0.0,
            'vat_src_code' => is_array($value) ? trim((string) ($value['vat_src_code'] ?? '')) : '',
            'desc' => $line->name,
            'label' => $line->name,
            'ref_ext' => "evo:line:{$index}:{$line->sku}",
        ]);
    }

    /** @return array<string, mixed> */
    private function serviceLine(int $product, string $label, Money $gross, float $rate, bool $includesTax, string $refExt, string $code = ''): array
    {
        return self::compact([
            'fk_product' => $product,
            'product_type' => 1,
            'qty' => 1,
            'subprice' => $this->net($gross, $rate, $includesTax),
            'tva_tx' => $rate,
            'vat_src_code' => $code,
            'desc' => $label,
            'label' => $label,
            'ref_ext' => $refExt,
        ]);
    }

    /**
     * The difference between the order total and its lines, taxed like the items it adjusts:
     * at their rate and price basis when they share them, else one line per rate (and basis),
     * split by the line totals of the item lines in it (vouchers and shipping excluded); the
     * largest share takes the rounding. Without item lines, the order rate and basis.
     *
     * @param array<string, array{rate: float, code: string, includes_tax: bool, gross: int}> $rates item lines by rate, VAT code and price basis
     * @param bool $includesTax the order's price basis, for an order without item lines
     * @return list<array<string, mixed>>
     */
    private function adjustmentLines(OrderSnapshot $order, Money $diff, array $rates, bool $includesTax): array
    {
        $product = $this->linkedProduct($this->settings->adjustmentProductRef, 'UNMAPPED_PRODUCT');
        $label = $this->settings->adjustmentLabel;
        $rates = array_values(array_filter($rates, static fn (array $r) => $r['gross'] > 0));

        if ($rates === [] || $this->settings->taxMode === 'none') {
            return [$this->serviceLine($product, $label, $diff, $this->orderRate($order), $includesTax, 'evo:line:adjustment')];
        }

        if (count($rates) === 1) {
            return [$this->serviceLine($product, $label, $diff, $rates[0]['rate'], $rates[0]['includes_tax'], 'evo:line:adjustment', $rates[0]['code'])];
        }

        usort($rates, static fn (array $a, array $b) => $b['gross'] <=> $a['gross']);
        $weight = array_sum(array_column($rates, 'gross'));
        $shares = array_map(static fn (array $r) => (int) round($diff->amount_minor * $r['gross'] / $weight), $rates);
        $shares[0] += $diff->amount_minor - array_sum($shares);
        $out = [];

        foreach ($rates as $i => $r) {
            if ($shares[$i] !== 0) {
                $out[] = $this->serviceLine($product, $label, new Money($shares[$i], $diff->currency), $r['rate'], $r['includes_tax'], 'evo:line:adjustment:' . ($i + 1), $r['code']);
            }
        }

        return $out;
    }

    private function isVoucher(OrderLine $line, int $index, OrderDetails $details): bool
    {
        if (in_array($index, $details->vouchers, true)) {
            return true;
        }

        foreach ($this->settings->voucherSkus as $pattern) {
            $prefix = str_ends_with($pattern, '*') ? substr($pattern, 0, -1) : null;

            foreach (array_unique([$line->sku, $line->productSku]) as $sku) {
                if ($sku !== '' && ($prefix === null ? $sku === $pattern : str_starts_with($sku, $prefix))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Rate, Dolibarr VAT code and price basis of an item line. A shop tax code goes through
     * the tax_code mapping, whose rate (if any) wins over the line's; an unmapped code keeps
     * the line rate without a VAT code. A line without tax data takes the order rate.
     *
     * @return array{float, string, bool}
     */
    private function lineRate(OrderSnapshot $order, ?LineTax $tax): array
    {
        $includesTax = $this->includesTax($tax);

        if ($this->settings->taxMode === 'none') {
            return [0.0, '', $includesTax];
        }

        $code = trim((string) $tax?->code);

        if ($code === '') {
            return [$tax?->rate ?? $this->orderRate($order), '', $includesTax];
        }

        $value = $this->mapping(self::TAX_CODE, $code)?->value;
        $mapped = is_array($value) ? ($value['rate'] ?? null) : $value;
        $rate = is_numeric($mapped) ? (float) $mapped : $tax->rate;

        if ($rate === null) {
            throw new SyncFailure('UNMAPPED_TAX_CODE', "No tax_code mapping gives a rate for {$code}.", true, self::TAX_CODE . ':' . $code);
        }

        return [$rate, is_array($value) ? trim((string) ($value['vat_src_code'] ?? '')) : '', $includesTax];
    }

    /** Whether the price of an item line includes tax: the line says so, else `tax.prices_include_tax`. */
    private function includesTax(?LineTax $tax): bool
    {
        return $tax?->pricesIncludeTax ?? $this->settings->pricesIncludeTax;
    }

    private function shippingRate(OrderSnapshot $order, ?OrderTotals $totals): float
    {
        return $this->settings->taxMode === 'none' ? 0.0 : ($totals?->shippingTaxRate ?? $this->orderRate($order));
    }

    private function orderRate(OrderSnapshot $order): float
    {
        return $this->orderRate ??= $this->taxRate($order);
    }

    /**
     * The tax and the grand total Dolibarr computes from the lines must match the shop's
     * totals. Dolibarr rounds each line, so up to one minor unit per line is rounding.
     *
     * @param list<array<string, mixed>> $lines
     */
    private function reconcile(array $lines, OrderTotals $totals, string $currency): void
    {
        $net = $tax = 0;

        foreach ($lines as $line) {
            [$lineNet, $lineTax] = self::computed($line, $currency);
            $net += $lineNet;
            $tax += $lineTax;
        }

        $allowed = max(count($lines), $this->minor($this->settings->totalTolerance, $currency));

        if ($totals->taxTotal !== null && abs($tax - $this->minor($totals->taxTotal, $currency)) > $allowed) {
            throw new SyncFailure('ORDER_TAX_MISMATCH', sprintf('The tax of the lines (%s) differs from the order tax total (%s).',
                $this->decimal($tax, $currency), $this->decimal($this->minor($totals->taxTotal, $currency), $currency)));
        }

        if ($totals->grandTotal !== null && abs($net + $tax - $this->minor($totals->grandTotal, $currency)) > $allowed) {
            throw new SyncFailure('ORDER_TOTAL_MISMATCH', sprintf('The lines with tax (%s) differ from the order grand total (%s).',
                $this->decimal($net + $tax, $currency), $this->decimal($this->minor($totals->grandTotal, $currency), $currency)));
        }
    }

    /**
     * Net and tax of a Dolibarr line in minor units, rounded per line as Dolibarr does.
     *
     * @param array<string, mixed> $line
     * @return array{int, int}
     */
    private static function computed(array $line, string $currency): array
    {
        $scale = 10 ** (CurrencyTable::exponent($currency) ?? 2);
        $net = (int) round((float) $line['qty'] * (float) $line['subprice'] * $scale);

        return [$net, (int) round($net * (float) $line['tva_tx'] / 100)];
    }

    /**
     * Ranks in the shop's order. Dolibarr's create shifts the lines it already inserted
     * whenever a sent rank is not above its current line count (Commande::addline), which
     * moved the first lines to the end; ranks above that count are kept as sent.
     *
     * @param list<array<string, mixed>> $lines
     * @return list<array<string, mixed>>
     */
    private static function rank(array $lines): array
    {
        $count = count($lines);

        return array_map(static fn (array $line, int $i) => $line + ['rang' => $count + 1 + $i], $lines, array_keys($lines));
    }

    /**
     * @param array<string, mixed> $line
     * @return array<string, mixed>
     */
    private static function compact(array $line): array
    {
        return array_filter($line, static fn ($v, $k) => $v !== null && ($k !== 'vat_src_code' || $v !== ''), ARRAY_FILTER_USE_BOTH);
    }

    private function linkedProduct(string $ref, string $code): int
    {
        try {
            return $this->products->resolve($ref);
        } catch (SyncFailure $e) {
            if ($e->errorCode === 'UNMAPPED_PRODUCT') {
                throw new SyncFailure($code, "No Dolibarr product is linked to {$ref}.", true, $e->mappingKey);
            }
            throw $e;
        }
    }

    private function taxRate(OrderSnapshot $order): float
    {
        if ($this->settings->taxMode === 'none') {
            return 0.0;
        }

        $country = strtoupper(trim((string) ($order->shipping['country'] ?? $order->contact['country'] ?? '')));
        $key = preg_match('/^[A-Z]{2}$/', $country) ? $country : MappingQuery::WILDCARD;
        $value = $this->mapped(self::TAX_RATE, $key, 'UNMAPPED_TAX_RATE');

        return (float) $value;
    }

    private function mapping(string $domain, string $key): ?MappingValue
    {
        $key = trim($key) === '' ? MappingQuery::WILDCARD : trim($key);

        return $this->mappings->resolve(new MappingQuery($domain, $key, $this->scope->connectionId, $this->scope->environment));
    }

    /** The mapped value of a key, falling back to the `*` mapping. */
    private function mapped(string $domain, string $key, string $code): int|float|string
    {
        $key = trim($key) === '' ? MappingQuery::WILDCARD : trim($key);
        $found = $this->mapping($domain, $key);
        $value = $found === null ? null : (is_array($found->value) ? ($found->value['id'] ?? $found->value['rate'] ?? null) : $found->value);

        if (!is_numeric($value)) {
            throw new SyncFailure($code, "No {$domain} mapping for {$key}.", true, "{$domain}:{$key}");
        }

        return $value + 0;
    }

    private function net(Money $gross, float $rate, bool $includesTax): float
    {
        $amount = (float) $gross->toDecimalString();

        return round($includesTax ? $amount / (1 + $rate / 100) : $amount, 5);
    }

    private function minor(mixed $amount, string $currency): int
    {
        return $this->money($amount, $currency)->amount_minor;
    }

    private function decimal(int $minor, string $currency): string
    {
        return (new Money($minor, $currency))->toDecimalString();
    }

    private function money(mixed $amount, string $currency): Money
    {
        if ($amount instanceof Money) {
            return $amount;
        }

        $exponent = CurrencyTable::exponent($currency) ?? 2;

        return Money::fromDecimalString(number_format(round((float) $amount, $exponent), $exponent, '.', ''), $currency);
    }

    private function render(string $template, OrderSnapshot $order, string $paymentMethod, string $reference): string
    {
        $values = ['reference' => $reference, 'id' => $order->localId, 'payment_method' => $paymentMethod];

        foreach ($order->shipping as $key => $value) {
            $values['delivery.' . $key] = (string) $value;
        }

        foreach ($order->contact as $key => $value) {
            $values['user.' . $key] = (string) $value;
        }

        $out = [];

        foreach (preg_split('/\R/', $template) as $line) {
            $filled = false;
            $text = preg_replace_callback('/\{([a-z_.]+)\}/i', static function (array $m) use ($values, &$filled): string {
                $value = trim($values[$m[1]] ?? '');
                $filled = $filled || $value !== '';

                return $value;
            }, $line);

            // A line whose placeholders are all empty is dropped.
            if (($filled || !str_contains($line, '{')) && trim($text) !== '') {
                $out[] = trim($text);
            }
        }

        return implode("\n", $out);
    }

    private static function quantity(string $quantity): int|float
    {
        $value = (float) $quantity;

        return floor($value) === $value ? (int) $value : $value;
    }

    private static function isFalse(mixed $value): bool
    {
        return $value === false || $value === 0 || $value === '0' || $value === 'false';
    }
}
