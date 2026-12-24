<?php

namespace Elcreator\aDolibarr\Sync;

use Elcreator\aDolibarr\Dolibarr\DolibarrClient;
use Elcreator\aDolibarr\Dolibarr\DolibarrException;
use Elcreator\aDolibarr\Dolibarr\Sqlfilter;
use Elcreator\aDolibarr\Orders\OrderLineBuilder;
use Elcreator\aDolibarr\Orders\OrderPaymentsReader;
use Elcreator\aDolibarr\Orders\VoucherUse;
use Elcreator\aFina\Connectors\MappingCheck;

/**
 * The one check of a mapping value the order export reads, for the aFina manager form and
 * `afina.mapping.save` / `adolibarr.mapping.save` alike (aFina K28): a Dolibarr id that exists
 * (or JSON with `id`), a rate, for tax_code a rate or `{rate, vat_src_code}`, or for
 * voucher_treatment what a person decided about one gift card payment.
 *
 * A product ref, a payment or shipping code or a warehouse ref typed instead of the id is refused
 * with the id it belongs to as the suggested value; nothing is substituted unasked. A Dolibarr
 * error other than "not found" is thrown: aFina then saves nothing and says the value could not
 * be checked.
 */
final class MappingValueCheck
{
    /** The Dolibarr list each mapping domain takes its value from (adolibarr.lookup type); null: none, a rate or a treatment. */
    public const DOMAIN_LOOKUP = [
        ProductIdentity::DOMAIN => 'product',
        OrderLineBuilder::VOUCHER_PRODUCT => 'product',
        OrderLineBuilder::VOUCHER_USE => 'product',
        OrderLineBuilder::PAYMENT_METHOD => 'payment_type',
        OrderLineBuilder::SHIPPING_METHOD => 'shipping_method',
        OrderLineBuilder::WAREHOUSE => 'warehouse',
        OrderLineBuilder::TAX_RATE => null,
        OrderLineBuilder::TAX_CODE => null,
        OrderPaymentsReader::VOUCHER_TREATMENT => null,
    ];

    private const DICTIONARIES = ['payment_type' => 'setup/dictionary/payment_types', 'shipping_method' => 'setup/dictionary/shipping_methods'];

    private const KEY = 'aDolibarr::global.';

    /** @var array<string, list<array<string, mixed>>> */
    private array $dictionaries = [];

    /** @param \Closure(): DolibarrClient $client built only when a value needs Dolibarr */
    public function __construct(private \Closure $client)
    {
    }

    /** @throws DolibarrException Dolibarr could not answer */
    public function check(string $domain, mixed $value): MappingCheck
    {
        if (!array_key_exists($domain, self::DOMAIN_LOOKUP)) {
            return MappingCheck::valid();
        }

        $rate = static fn (mixed $v): bool => is_numeric($v) && (float) $v >= 0 && (float) $v <= 100;

        if ($domain === OrderLineBuilder::TAX_RATE) {
            return $rate($value) ? self::store($value, $value + 0)
                : MappingCheck::invalid('A tax_rate value is a percent from 0 to 100, such as 20.', self::KEY . 'mapping_tax_rate');
        }

        if ($domain === OrderLineBuilder::TAX_CODE) {
            if ($rate($value)) {
                return self::store($value, $value + 0);
            }

            if (is_array($value) && $value !== [] && array_diff(array_keys($value), ['rate', 'vat_src_code']) === []
                && (!isset($value['rate']) || $rate($value['rate'])) && (!isset($value['vat_src_code']) || is_string($value['vat_src_code']))) {
                return MappingCheck::valid();
            }

            return MappingCheck::invalid('A tax_code value is a percent, or JSON {"rate": 10, "vat_src_code": "RED"}.', self::KEY . 'mapping_tax_code');
        }

        if ($domain === OrderPaymentsReader::VOUCHER_TREATMENT) {
            return in_array($value, VoucherUse::DECISIONS, true) ? MappingCheck::valid()
                : MappingCheck::invalid('A voucher_treatment value is one of ' . implode(', ', VoucherUse::DECISIONS) . '.', self::KEY . 'mapping_voucher_treatment',
                    ['values' => implode(', ', VoucherUse::DECISIONS)]);
        }

        // Checked before Dolibarr is asked: a rate that is not one would silently place no card.
        if ($domain === OrderLineBuilder::VOUCHER_USE && is_array($value) && isset($value['rate']) && !$rate($value['rate'])) {
            return MappingCheck::invalid('The rate of a voucher_use value is a percent from 0 to 100, such as {"id": 12, "rate": 20}.', self::KEY . 'mapping_voucher_use_rate');
        }

        $type = (string) self::DOMAIN_LOOKUP[$domain];
        $raw = is_array($value) ? ($value['id'] ?? null) : $value;
        $id = is_int($raw) || (is_string($raw) && ctype_digit($raw)) ? (int) $raw : 0;

        if ($id <= 0 || (string) $id !== (string) $raw) {
            return $this->notAnId($domain, $type, $value);
        }

        if (!$this->exists($type, $id)) {
            return MappingCheck::invalid("Dolibarr has no {$type} with id {$id}. Find it with adolibarr.lookup (type {$type}).", self::KEY . 'mapping_unknown_id',
                ['type' => $type, 'id' => $id]);
        }

        return self::store($value, is_array($value) ? ['id' => $id] + $value : $id);
    }

    /** Valid; the normalized form is stored when it differs from what was typed. */
    private static function store(mixed $typed, mixed $normalized): MappingCheck
    {
        return $typed === $normalized ? MappingCheck::valid() : MappingCheck::normalized($normalized);
    }

    /** A ref or code typed instead of the id: the id it belongs to is suggested. */
    private function notAnId(string $domain, string $type, mixed $value): MappingCheck
    {
        $text = is_string($value) ? trim($value) : '';
        $found = $text === '' ? null : $this->findByCode($type, $text);

        if ($found !== null) {
            return MappingCheck::invalid("Enter the numeric Dolibarr id, not the ref or code: {$type} {$found} has the ref or code {$text}.",
                self::KEY . 'mapping_ref_found', ['type' => $type, 'id' => $found, 'ref' => $text], $found);
        }

        return MappingCheck::invalid("A {$domain} value is the Dolibarr id (adolibarr.lookup type {$type}), or JSON {\"id\": 12, ...}.", self::KEY . 'mapping_id_required',
            ['domain' => $domain, 'type' => $type]);
    }

    private function exists(string $type, int $id): bool
    {
        if (isset(self::DICTIONARIES[$type])) {
            return array_filter($this->dictionary($type), static fn (array $row) => (int) ($row['id'] ?? 0) === $id) !== [];
        }

        try {
            $row = ($this->client)()->get(($type === 'product' ? 'products/' : 'warehouses/') . $id)->data;
        } catch (DolibarrException $e) {
            if ($e->errorCode === 'NOT_FOUND') {
                return false;
            }

            throw $e;
        }

        return is_array($row) && (int) ($row['id'] ?? 0) === $id;
    }

    /** The id of the product or warehouse with exactly this ref, or the dictionary entry with this code. */
    private function findByCode(string $type, string $code): ?int
    {
        if (isset(self::DICTIONARIES[$type])) {
            foreach ($this->dictionary($type) as $row) {
                if (strcasecmp((string) ($row['code'] ?? ''), $code) === 0 && (int) ($row['id'] ?? 0) > 0) {
                    return (int) $row['id'];
                }
            }

            return null;
        }

        try {
            if ($type === 'product') {
                $row = ($this->client)()->get('products/ref/' . rawurlencode($code))->data;
                // Dolibarr compares refs case-insensitively; only an exact ref counts (as ProductIdentity).
                $rows = is_array($row) && ($row['ref'] ?? null) === $code ? [$row] : [];
            } else {
                if (preg_match('/[\'"\\\\\x00-\x1f]/', $code) === 1) {
                    return null;
                }

                $rows = ($this->client)()->get('warehouses', ['sqlfilters' => Sqlfilter::criterion('t.ref', '=', $code), 'limit' => 2])->data;
                $rows = is_array($rows) ? array_values(array_filter($rows, static fn ($r) => is_array($r) && ($r['ref'] ?? null) === $code)) : [];
            }
        } catch (DolibarrException $e) {
            if ($e->errorCode === 'NOT_FOUND') {
                return null;
            }

            throw $e;
        }

        return count($rows) === 1 && (int) ($rows[0]['id'] ?? 0) > 0 ? (int) $rows[0]['id'] : null;
    }

    /** @return list<array<string, mixed>> */
    private function dictionary(string $type): array
    {
        if (!isset($this->dictionaries[$type])) {
            try {
                $data = ($this->client)()->get(self::DICTIONARIES[$type], ['limit' => 100])->data;
            } catch (DolibarrException $e) {
                if ($e->errorCode !== 'NOT_FOUND') {
                    throw $e;
                }

                $data = [];
            }

            $this->dictionaries[$type] = array_values(array_filter(is_array($data) ? $data : [], 'is_array'));
        }

        return $this->dictionaries[$type];
    }
}
