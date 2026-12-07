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

/**
 * Commerce order snapshot to the Dolibarr order body: one line per item, a shipping
 * line, an adjustment line when the stored total disagrees, and the header. Every
 * missing mapping is a failure item naming the mapping that unblocks it.
 */
final class OrderLineBuilder
{
    public const PAYMENT_METHOD = 'payment_method';
    public const SHIPPING_METHOD = 'shipping_method';
    public const TAX_RATE = 'tax_rate';
    public const WAREHOUSE = 'warehouse';

    public function __construct(
        private ProductIdentity $products,
        private MappingRepository $mappings,
        private SyncScope $scope,
        private OrderExportSettings $settings,
    ) {
    }

    public static function refExt(SyncScope $scope, string $orderId): string
    {
        return "evo:{$scope->site}:order:{$orderId}";
    }

    /** @throws SyncFailure */
    public function build(OrderSnapshot $order, int $socid, string $paymentMethod): DolibarrOrderDraft
    {
        $rate = $this->taxRate($order);
        $lines = [];
        $gross = new Money(0, $order->currency);

        foreach ($order->lines as $index => $line) {
            $lines[] = $this->itemLine($line, $index, $rate);
            $gross = $gross->add($line->lineTotal);
        }

        $delivers = !self::isFalse($order->shipping['required'] ?? null);
        $cost = $this->money($order->shipping['cost'] ?? 0, $order->currency);

        if ($delivers && $cost->amount_minor > 0) {
            $method = (string) ($order->shipping['method'] ?? '');
            $title = trim((string) ($order->shipping['title'] ?? ''));
            $lines[] = $this->serviceLine($this->linkedProduct($this->settings->shippingProductRef, 'UNMAPPED_SHIPPING_PRODUCT'),
                $title !== '' ? $title : $method, $cost, $rate, 'evo:line:shipping', count($lines) + 1);
            $gross = $gross->add($cost);
        }

        $diff = $order->total->subtract($gross);

        if (abs($diff->amount_minor) > $this->money($this->settings->totalTolerance, $order->currency)->amount_minor) {
            if ($this->settings->totalMismatch === 'fail') {
                throw new SyncFailure('ORDER_TOTAL_MISMATCH', "The order total differs from its lines by {$diff->toDecimalString()} {$diff->currency}.");
            }

            $lines[] = $this->serviceLine($this->linkedProduct($this->settings->adjustmentProductRef, 'UNMAPPED_PRODUCT'),
                $this->settings->adjustmentLabel, $diff, $rate, 'evo:line:adjustment', count($lines) + 1);
        }

        $warehouse = $this->settings->autoValidate ? (int) $this->mapped(self::WAREHOUSE, $this->settings->defaultWarehouse, 'UNMAPPED_WAREHOUSE') : null;
        $reference = $order->localId;

        $header = array_filter([
            'socid' => $socid,
            'date' => Carbon::parse($order->createdAt)->getTimestamp(),
            // The snapshot carries no separate business reference, so the order id stands in (§10.4 fallback).
            'ref_client' => $reference,
            'ref_ext' => self::refExt($this->scope, $order->localId),
            'mode_reglement_id' => (int) $this->mapped(self::PAYMENT_METHOD, $paymentMethod, 'UNMAPPED_PAYMENT_METHOD'),
            'shipping_method_id' => $delivers ? (int) $this->mapped(self::SHIPPING_METHOD, (string) ($order->shipping['method'] ?? ''), 'UNMAPPED_SHIPPING_METHOD') : null,
            'warehouse_id' => $warehouse,
            'note_public' => $this->render($this->settings->notePublicTemplate, $order, $paymentMethod),
            'note_private' => $this->render($this->settings->notePrivateTemplate, $order, $paymentMethod),
        ], static fn ($v) => $v !== null && $v !== '');

        return new DolibarrOrderDraft($header, $lines, $warehouse);
    }

    /** @return array<string, mixed> */
    private function itemLine(OrderLine $line, int $index, float $rate): array
    {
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

        return array_filter([
            'fk_product' => $product,
            'product_type' => $type,
            'qty' => self::quantity($line->quantity),
            'subprice' => $this->net($line->unitPrice, $rate),
            'tva_tx' => $rate,
            'desc' => $label,
            'label' => $label,
            'ref_ext' => "evo:line:{$index}:{$line->sku}",
            'rang' => $index + 1,
        ], static fn ($v) => $v !== null);
    }

    /** @return array<string, mixed> */
    private function serviceLine(int $product, string $label, Money $gross, float $rate, string $refExt, int $rang): array
    {
        return [
            'fk_product' => $product,
            'product_type' => 1,
            'qty' => 1,
            'subprice' => $this->net($gross, $rate),
            'tva_tx' => $rate,
            'desc' => $label,
            'label' => $label,
            'ref_ext' => $refExt,
            'rang' => $rang,
        ];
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

    /** The mapped value of a key, falling back to the `*` mapping. */
    private function mapped(string $domain, string $key, string $code): int|float|string
    {
        $key = trim($key) === '' ? MappingQuery::WILDCARD : trim($key);
        $found = $this->mappings->resolve(new MappingQuery($domain, $key, $this->scope->connectionId, $this->scope->environment));
        $value = $found === null ? null : (is_array($found->value) ? ($found->value['id'] ?? $found->value['rate'] ?? null) : $found->value);

        if (!is_numeric($value)) {
            throw new SyncFailure($code, "No {$domain} mapping for {$key}.", true, "{$domain}:{$key}");
        }

        return $value + 0;
    }

    private function net(Money $gross, float $rate): float
    {
        $amount = (float) $gross->toDecimalString();

        return round($this->settings->pricesIncludeTax ? $amount / (1 + $rate / 100) : $amount, 5);
    }

    private function money(mixed $amount, string $currency): Money
    {
        $exponent = CurrencyTable::exponent($currency) ?? 2;

        return Money::fromDecimalString(number_format(round((float) $amount, $exponent), $exponent, '.', ''), $currency);
    }

    private function render(string $template, OrderSnapshot $order, string $paymentMethod): string
    {
        $values = ['reference' => $order->localId, 'id' => $order->localId, 'payment_method' => $paymentMethod];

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
