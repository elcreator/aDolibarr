<?php

namespace Elcreator\aDolibarr\Dolibarr;

/**
 * Builds `sqlfilters` criteria. Dolibarr 20 has no working escape for a quote
 * inside a value (recorded in tests/fixtures/README.md), so such values are
 * refused instead of being sent in a form that silently matches nothing.
 */
final class Sqlfilter
{
    private const OPERATORS = ['=', '<', '>', '<=', '>=', '!=', 'in', 'notin', 'like', 'notlike', 'is', 'isnot'];

    /** @param int|float|string|list<int|float|string> $value */
    public static function criterion(string $field, string $operator, int|float|string|array $value): string
    {
        if (!preg_match('/^[a-z]{1,3}\.[a-z0-9_]+$/i', $field)) {
            throw new \InvalidArgumentException('Invalid sqlfilters field.');
        }

        if (!in_array($operator, self::OPERATORS, true)) {
            throw new \InvalidArgumentException('Invalid sqlfilters operator.');
        }

        $values = is_array($value) ? $value : [$value];

        if ($values === [] || (is_array($value) && !in_array($operator, ['in', 'notin'], true))) {
            throw new \InvalidArgumentException('A list is valid only for in/notin.');
        }

        return '(' . $field . ':' . $operator . ':' . implode(',', array_map(self::literal(...), $values)) . ')';
    }

    private static function literal(int|float|string $value): string
    {
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (preg_match('/[\'"\\\\\x00-\x1f]/', $value)) {
            throw new \InvalidArgumentException('A sqlfilters value cannot contain quotes, backslashes or control characters.');
        }

        return "'" . $value . "'";
    }
}
