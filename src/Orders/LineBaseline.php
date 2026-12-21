<?php

namespace Elcreator\aDolibarr\Orders;

/**
 * What the lines of an exported order were when they were sent, kept in the metadata of its
 * `sales_order` reference, and their comparison with the lines Dolibarr returns.
 *
 * Version 2 stores the fields of every line (`lines`); version 1 is the older `lines_hash`, which
 * covers product or label, quantity, unit price and VAT rate only. A baseline always comes from a
 * draft, never from Dolibarr's answer: that would accept whatever was changed there.
 */
final readonly class LineBaseline
{
    public const VERSION = 2;

    public const FIELDS = ['product', 'qty', 'unit_price', 'vat_rate', 'vat_code', 'discount', 'vat_npr', 'local_tax1', 'local_tax2', 'line_type', 'tax_base'];

    /** What a version 1 baseline says nothing about. Discount and NPR are known: no version that wrote it sent them. */
    public const UNVERIFIED_V1 = ['vat_code', 'local_tax1', 'local_tax2', 'line_type', 'tax_base'];

    /** Dolibarr field and decimals of the numeric fields; the decimals are those Dolibarr keeps (`qty` is a float there). */
    private const NUMBERS = [
        'qty' => ['qty', 6],
        'unit_price' => ['subprice', 8],
        'vat_rate' => ['tva_tx', 4],
        'discount' => ['remise_percent', 4],
        'local_tax1' => ['localtax1_tx', 4],
        'local_tax2' => ['localtax2_tx', 4],
    ];

    /** Stored by Dolibarr for what a draft leaves out. */
    private const DEFAULTS = ['vat_code' => '', 'discount' => '0', 'vat_npr' => '0'];

    /** Not sent, and Dolibarr may add the local taxes of the seller by itself: only their absence is certain. */
    private const LOCAL_TAXES = ['local_tax1', 'local_tax2'];

    private const CORE = ['product', 'qty', 'unit_price', 'vat_rate'];

    /** Dolibarr rounds the net of a line to the cent by default, half a cent at most; coarser settings may explain up to half a unit. */
    private const HALF_CENT = 0.005;
    private const ROUNDING_SETTING = 0.5;

    /** @param list<array<string, ?string>> $rows */
    private function __construct(public int $version, private array $rows, private string $hash)
    {
    }

    /** @param iterable<array<string, mixed>> $lines lines of a `POST /orders` body */
    public static function ofDraft(iterable $lines): self
    {
        $rows = [];

        foreach ($lines as $line) {
            // What a draft leaves out is empty; only in an answer it is unknown.
            $row = self::row(['desc' => $line['desc'] ?? ''] + $line + ['label' => null]);

            foreach (self::DEFAULTS as $field => $default) {
                $row[$field] ??= $default;
            }

            // Dolibarr takes the type of a linked product from the product, whatever was sent.
            $row['line_type'] = str_starts_with((string) $row['product'], 'id:') ? null : $row['line_type'];
            unset($row['tax_base'], $row['local_tax1'], $row['local_tax2']);
            $rows[] = $row;
        }

        return new self(self::VERSION, $rows, '');
    }

    /**
     * The baseline of a `sales_order` reference; null when it holds none this version can read.
     *
     * @param array<string, mixed>|null $metadata
     */
    public static function fromMetadata(?array $metadata): ?self
    {
        $stored = $metadata['lines'] ?? null;

        if (is_array($stored) && ($stored['version'] ?? null) === self::VERSION && is_array($stored['rows'] ?? null)) {
            return new self(self::VERSION, array_values($stored['rows']), '');
        }

        $hash = (string) ($metadata['lines_hash'] ?? '');

        return $hash === '' ? null : new self(1, [], $hash);
    }

    /** @return array{version: int, rows: list<array<string, ?string>>} the `lines` metadata of a version 2 baseline */
    public function toMetadata(): array
    {
        return ['version' => $this->version, 'rows' => $this->rows];
    }

    /** @param array<mixed> $remote `lines` of `GET /orders/{id}` */
    public function compare(array $remote): LineComparison
    {
        $remote = array_values(array_map(static fn ($line) => is_array($line) ? $line : [], $remote));

        if ($this->version === 1) {
            return $this->compareHash($remote);
        }

        $found = array_map(self::found(...), $remote);
        $conflicts = $unverified = $unconfirmed = [];

        foreach ($this->pair($found) as $i => $j) {
            $sent = $this->rows[$i];

            if ($j === null) {
                $conflicts[] = ['line' => self::name($sent, $i), 'field' => 'missing_line', 'expected' => null, 'actual' => null];
                continue;
            }

            [$different, $unknown] = self::differences($sent, $found[$j]);

            foreach ($different as $field) {
                $conflicts[] = ['line' => self::name($sent, $i), 'field' => $field,
                    'expected' => $field === 'tax_base' ? self::decimal(self::net($sent), 2) : $sent[$field], 'actual' => $found[$j][$field]];
            }

            foreach ($unknown as $field) {
                $unverified[$field] = true;

                if (in_array($field, self::CORE, true) || (isset(self::DEFAULTS[$field]) && $sent[$field] !== self::DEFAULTS[$field])) {
                    $unconfirmed[$field] = true;
                }
            }

            unset($found[$j]);
        }

        foreach ($found as $j => $row) {
            $conflicts[] = ['line' => self::name($row, $j), 'field' => 'extra_line', 'expected' => null, 'actual' => null];
        }

        return new LineComparison(self::VERSION, $conflicts, self::ordered($unverified), self::ordered($unconfirmed));
    }

    /**
     * @param array<string, true> $fields
     * @return list<string>
     */
    private static function ordered(array $fields): array
    {
        return array_values(array_filter(self::FIELDS, static fn (string $field) => isset($fields[$field])));
    }

    /**
     * The hash reads a missing field as 0 or '', so it proves nothing, equal or not, while a field
     * it covers is missing.
     *
     * @param list<array<string, mixed>> $remote
     */
    private function compareHash(array $remote): LineComparison
    {
        $same = DolibarrOrderDraft::hashLines($remote) === $this->hash;
        $unconfirmed = [];

        foreach (array_map(self::found(...), $remote) as $row) {
            foreach (self::CORE as $field) {
                if ($row[$field] === null) {
                    $unconfirmed[$field] = true;
                }
            }

            // An equal hash has seen the text that was sent, but not whether the line is linked to a product.
            if (!str_starts_with((string) $row['product'], 'id:') && (!$row['has_id'] || (!$same && !$row['has_label']))) {
                $unconfirmed['product'] = true;
            }
        }

        $conflicts = $same || $unconfirmed !== [] ? [] : [['line' => '', 'field' => 'lines', 'expected' => null, 'actual' => null]];
        $unverified = array_fill_keys(self::UNVERIFIED_V1, true) + $unconfirmed;

        foreach ($remote as $i => $line) {
            $row = self::row($line);

            foreach (['discount', 'vat_npr'] as $field) {
                if ($row[$field] === null) {
                    $unverified[$field] = true;
                } elseif ($row[$field] !== self::DEFAULTS[$field]) {
                    $conflicts[] = ['line' => self::name($row, $i), 'field' => $field, 'expected' => self::DEFAULTS[$field], 'actual' => $row[$field]];
                }
            }
        }

        return new LineComparison(1, $conflicts, self::ordered($unverified), self::ordered($unconfirmed));
    }

    /**
     * Which returned line answers each sent one. Whole lines are matched first, whatever their
     * position or `ref_ext`: Dolibarr reorders lines, and an operator who deletes and adds a line
     * again loses its `ref_ext`. As many lines as possible are paired without a conflict. Only
     * what is left is paired by `ref_ext`, then by product, so that the fields that differ can be
     * named.
     *
     * @param list<array<string, ?string>> $found
     * @return array<int, ?int>
     */
    private function pair(array $found): array
    {
        $pairs = array_fill_keys(array_keys($this->rows), null);
        $sameRef = static fn (array $a, array $b) => $a['ref'] !== null && $a['ref'] === $b['ref'];
        $sameProduct = static fn (array $a, array $b) => $a['product'] !== null && $a['product'] === $b['product'];
        $equal = static fn (array $a, array $b) => self::differences($a, $b) === [[], []];
        $noConflict = static fn (array $a, array $b) => self::differences($a, $b)[0] === [];

        $pairs = $this->pairBy([
            static fn (array $a, array $b) => $sameRef($a, $b) && $equal($a, $b),
            $equal,
            static fn (array $a, array $b) => $sameRef($a, $b) && $noConflict($a, $b),
            $noConflict,
        ], $pairs, $found);

        if (in_array(null, $pairs, true)) {
            $pairs = self::augment($pairs, array_map(
                static fn (array $sent) => array_keys(array_filter($found, static fn (array $row) => $noConflict($sent, $row))),
                $this->rows,
            ));
        }

        return $this->pairBy([$sameRef, $sameProduct], $pairs, $found);
    }

    /**
     * Gives each unpaired line the first free one that fits, rule by rule.
     *
     * @param list<\Closure(array<string, ?string>, array<string, ?string>): bool> $rules
     * @param array<int, ?int> $pairs
     * @param list<array<string, ?string>> $found
     * @return array<int, ?int>
     */
    private function pairBy(array $rules, array $pairs, array $found): array
    {
        $found = array_diff_key($found, array_flip(array_filter($pairs, is_int(...))));

        foreach ($rules as $fits) {
            foreach ($pairs as $i => $taken) {
                foreach ($taken === null ? $found : [] as $j => $row) {
                    if ($fits($this->rows[$i], $row)) {
                        $pairs[$i] = $j;
                        unset($found[$j]);
                        break;
                    }
                }
            }
        }

        return $pairs;
    }

    /**
     * Extends the pairs to as many as $fits allows (bipartite matching by augmenting paths): an
     * unpaired line may take a returned one whose line can move to another.
     *
     * @param array<int, ?int> $pairs
     * @param array<int, list<int>> $fits returned lines that fit each sent one
     * @return array<int, ?int>
     */
    private static function augment(array $pairs, array $fits): array
    {
        $owner = array_flip(array_filter($pairs, is_int(...)));
        // Reset only by a path found: what a failed search has seen leads nowhere for the next one either.
        $from = [];

        foreach (array_keys($pairs, null, true) as $start) {
            for ($queue = [$start], $q = 0; $q < count($queue); $q++) {
                foreach ($fits[$queue[$q]] as $j) {
                    if (isset($from[$j])) {
                        continue;
                    }

                    $from[$j] = $queue[$q];

                    if (isset($owner[$j])) {
                        $queue[] = $owner[$j];
                        continue;
                    }

                    for ($free = $j; $free !== null; $free = $next) {
                        $i = $from[$free];
                        $next = $pairs[$i];
                        $pairs[$i] = $free;
                        $owner[$free] = $i;
                    }

                    $from = [];
                    break 2;
                }
            }
        }

        return $pairs;
    }

    /**
     * @param array<string, ?string> $sent
     * @param array<string, string|bool|null> $found a found() row
     * @return array{list<string>, list<string>} fields that differ, fields without evidence
     */
    private static function differences(array $sent, array $found): array
    {
        $different = $unknown = [];

        foreach (self::FIELDS as $field) {
            if ($field === 'tax_base' || ($field === 'line_type' && $sent[$field] === null)) {
                continue;
            }

            if (in_array($field, self::LOCAL_TAXES, true)) {
                if ($found[$field] !== '0') {
                    $unknown[] = $field;
                }
            } elseif ($sent[$field] === null) {
                $unknown[] = $field;
            } elseif ($field === 'product') {
                if ($found['product'] !== $sent['product']) {
                    self::otherProduct($sent['product'], $found) ? $different[] = $field : $unknown[] = $field;
                } elseif (!$found['has_id'] && !str_starts_with((string) $found['product'], 'id:')) {
                    // A linked product can have the same text: only a null or 0 id says the line is free text.
                    $unknown[] = $field;
                }
            } elseif ($found[$field] === null) {
                $unknown[] = $field;
            } elseif ($found[$field] !== $sent[$field]) {
                $different[] = $field;
            }
        }

        // The net follows from quantity, price and discount: worth a look only when those agree.
        if (array_intersect(['qty', 'unit_price', 'discount'], [...$different, ...$unknown]) === []) {
            $off = $found['tax_base'] === null ? null : round(abs((float) $found['tax_base'] - self::net($sent)), 6);

            if ($off === null || ($off > self::HALF_CENT && $off <= self::ROUNDING_SETTING)) {
                $unknown[] = 'tax_base';
            } elseif ($off > self::ROUNDING_SETTING) {
                $different[] = 'tax_base';
            }
        } elseif ($different === []) {
            $unknown[] = 'tax_base';
        }

        return [$different, $unknown];
    }

    /**
     * Whether a returned product that does not equal the sent one is another one, not just one the
     * answer lacks the fields of.
     *
     * @param array<string, string|bool|null> $found a found() row
     */
    private static function otherProduct(string $sent, array $found): bool
    {
        return match (true) {
            str_starts_with((string) $found['product'], 'id:') => true,
            str_starts_with($sent, 'id:') => $found['has_id'],
            default => $found['product'] !== null && $found['has_label'],
        };
    }

    /**
     * The row() of a returned line, and which product fields the answer has. Dolibarr returns
     * `fk_product: null` for a free-text line and `label: null` for one without a label; without
     * the keys, or with an empty product id, neither is known.
     *
     * @param array<string, mixed> $line
     * @return array<string, string|bool|null>
     */
    private static function found(array $line): array
    {
        return self::row($line) + ['has_id' => array_key_exists('fk_product', $line) && $line['fk_product'] !== '', 'has_label' => array_key_exists('label', $line)];
    }

    /**
     * The lines of an answer in the words of a baseline, without their `ref_ext`; null is a field the answer does not
     * show, also a product nothing proves.
     *
     * @param array<mixed> $lines `lines` of `GET /orders/{id}`
     * @return list<array<string, ?string>>
     */
    public static function returned(array $lines): array
    {
        return array_map(static function (mixed $line): array {
            $line = is_array($line) ? $line : [];
            $row = self::found($line);
            // Dolibarr may omit the label of a free-text line and show its text only as `desc`.
            $text = $row['has_label'] || (is_scalar($line['desc'] ?? null) && trim((string) $line['desc']) !== '');

            if (!str_starts_with((string) $row['product'], 'id:') && (!$row['has_id'] || !$text)) {
                $row['product'] = null;
            }

            return array_diff_key($row, ['ref' => true, 'has_id' => true, 'has_label' => true]);
        }, array_values($lines));
    }

    /**
     * The compared fields of a line, sent or returned; null is "not given", never a default.
     *
     * @param array<string, mixed> $line
     * @return array<string, ?string>
     */
    private static function row(array $line): array
    {
        $ref = trim((string) ($line['ref_ext'] ?? ''));
        $id = (int) ($line['fk_product'] ?? 0);
        $label = trim((string) (($line['label'] ?? '') !== '' ? $line['label'] : ($line['desc'] ?? '')));
        $row = [
            'ref' => $ref === '' ? null : $ref,
            // A free-text label may name a person: enough of its hash to tell labels apart is kept.
            'product' => match (true) {
                $id > 0 => "id:{$id}",
                // No text is an empty one only if the line has both fields.
                $label === '' && !(array_key_exists('label', $line) && isset($line['desc'])) => null,
                default => 'text:' . substr(hash('sha256', $label), 0, 16),
            },
            'vat_code' => isset($line['vat_src_code']) ? trim((string) $line['vat_src_code']) : null,
            'vat_npr' => is_numeric($line['info_bits'] ?? null) ? (string) ((int) $line['info_bits'] & 1) : null,
            'line_type' => is_numeric($line['product_type'] ?? null) ? (string) (int) $line['product_type'] : null,
            'tax_base' => self::decimal($line['total_ht'] ?? null, 8),
        ];

        foreach (self::NUMBERS as $field => [$key, $decimals]) {
            $row[$field] = self::decimal($line[$key] ?? null, $decimals);
        }

        return $row;
    }

    /** @param array<string, ?string> $row */
    private static function net(array $row): float
    {
        return (float) $row['qty'] * (float) $row['unit_price'] * (1 - (float) $row['discount'] / 100);
    }

    /** One spelling of a number, so that 7, 7.0 and "7.00000000" are equal; null when it is none. */
    private static function decimal(mixed $value, int $decimals): ?string
    {
        if (!is_numeric($value)) {
            return null;
        }

        $value = number_format((float) $value, $decimals, '.', '');
        $value = str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;

        return $value === '-0' ? '0' : $value;
    }

    /** @param array<string, ?string> $row */
    private static function name(array $row, int $index): string
    {
        return $row['ref'] === null ? 'line ' . ($index + 1) : mb_substr($row['ref'], 0, 80);
    }
}
