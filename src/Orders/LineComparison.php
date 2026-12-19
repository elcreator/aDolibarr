<?php

namespace Elcreator\aDolibarr\Orders;

/**
 * Outcome of comparing the lines of a Dolibarr order with a LineBaseline. A conflict is positive
 * evidence of a difference; an unverified field is one nothing can be said about.
 */
final readonly class LineComparison
{
    private const SHOWN = 3;

    /**
     * @param int $version of the baseline that was compared
     * @param list<array{line: string, field: string, expected: ?string, actual: ?string}> $conflicts
     *        `line` is the line's `ref_ext`; the fields are LineBaseline::FIELDS, or `missing_line`,
     *        `extra_line` and, for a version 1 baseline, `lines` (the hash names no field)
     * @param list<string> $unverified fields without evidence on at least one line
     * @param list<string> $unconfirmed the unverified ones an order must not be validated without:
     *        product, quantity, price, VAT rate, and any value that was sent and is not Dolibarr's default
     */
    public function __construct(
        public int $version,
        public array $conflicts = [],
        public array $unverified = [],
        public array $unconfirmed = [],
    ) {
    }

    public function hasConflicts(): bool
    {
        return $this->conflicts !== [];
    }

    /** No difference, and enough was seen to say so; `unverified` says what that does not cover. */
    public function matches(): bool
    {
        return $this->conflicts === [] && $this->unconfirmed === [];
    }

    /** @return list<string> */
    public function conflictFields(): array
    {
        return array_values(array_unique(array_column($this->conflicts, 'field')));
    }

    /** The differences for an operator message, '' when the baseline cannot name them. */
    public function describe(): string
    {
        $named = array_values(array_filter($this->conflicts, static fn (array $c) => $c['field'] !== 'lines'));
        $out = array_map(static fn (array $c) => match ($c['field']) {
            'missing_line' => "{$c['line']} is missing",
            'extra_line' => "{$c['line']} is not in the EVO order",
            default => sprintf('%s %s %s instead of %s', $c['line'], $c['field'], self::quote($c['actual']), self::quote($c['expected'])),
        }, array_slice($named, 0, self::SHOWN));

        if (count($named) > self::SHOWN) {
            $out[] = (count($named) - self::SHOWN) . ' more';
        }

        return implode('; ', $out);
    }

    /** @return array{version: int, matches: bool, conflicts: list<array<string, ?string>>, unverified: list<string>, unconfirmed: list<string>} */
    public function toArray(): array
    {
        return ['version' => $this->version, 'matches' => $this->matches(), 'conflicts' => $this->conflicts, 'unverified' => $this->unverified,
            'unconfirmed' => $this->unconfirmed];
    }

    private static function quote(?string $value): string
    {
        return $value === null || $value === '' ? 'none' : $value;
    }
}
