<?php

namespace Elcreator\aDolibarr\Reconciliation;

use Elcreator\aDolibarr\Orders\LineBaseline;
use Elcreator\aFina\Reconciliation\EntitySchema;
use Elcreator\aFina\Reconciliation\FieldSpec;
use Elcreator\aFina\Reconciliation\Unavailable;

/**
 * An exported order in the fields aFina compares: what was sent, from the metadata of its `sales_order` reference,
 * and what Dolibarr returns. Pure: it reads and writes nothing.
 *
 * What Dolibarr does with an order by itself (validated, shipped, closed, billed) belongs to it and asks nobody; an
 * order that is cancelled or a draft again does not.
 */
final class OrderFields
{
    /** The status of an order by its code in Dolibarr (Commande::STATUS_*). */
    private const STATUSES = [-1 => 'cancelled', 0 => 'draft', 1 => 'validated', 2 => 'in_shipment', 3 => 'closed'];

    private const NUMBERS = ['qty', 'unit_price', 'vat_rate', 'discount'];

    public static function schema(): EntitySchema
    {
        $optional = static fn (string $key) => FieldSpec::text($key, required: false, clear: true);

        return new EntitySchema([
            FieldSpec::text('owner', owner: FieldSpec::LOCAL, clear: true),
            FieldSpec::text('thirdparty', clear: true),
            FieldSpec::rows('lines', [
                FieldSpec::text('product', clear: true),
                ...array_map(static fn (string $key) => FieldSpec::decimal($key), self::NUMBERS),
                // Unknown for an export that kept only a hash; an answer without it makes all lines unknown, see returnedLines().
                $optional('vat_code'),
                FieldSpec::text('vat_npr', clear: true),
            ]),
            // What aDolibarr does not send or cannot vouch for: only what Dolibarr had before is compared with what it has now.
            FieldSpec::rows('line_details', array_map($optional, ['product', 'vat_code', 'line_type', 'local_tax1', 'local_tax2', 'tax_base']), required: false),
            FieldSpec::text('status', FieldSpec::STATUS, FieldSpec::EXTERNAL, clear: true),
            FieldSpec::bool('billed', FieldSpec::STATUS, FieldSpec::EXTERNAL, required: false),
            FieldSpec::bool('shipped', FieldSpec::STATUS, FieldSpec::EXTERNAL, required: false),
            FieldSpec::bool('reopened', FieldSpec::STATUS, FieldSpec::LOCAL),
            FieldSpec::bool('cancelled', FieldSpec::STATUS, FieldSpec::LOCAL),
        ]);
    }

    /**
     * The shop's side: what was sent, and whether the order is to be cancelled.
     *
     * @param array<string, mixed> $meta metadata of the reference
     * @param array<mixed>|null $returned the lines Dolibarr returns now, which an export that kept only a hash needs
     * @return array<string, mixed>
     */
    public static function sent(array $meta, ?array $returned, bool $cancelled): array
    {
        return [
            'owner' => self::text($meta['ref_ext'] ?? null),
            'thirdparty' => self::text($meta['socid'] ?? null),
            'lines' => self::sentLines($meta, $returned),
            // The shop keeps none of these.
            'status' => null,
            'billed' => null,
            'shipped' => null,
            'reopened' => false,
            'cancelled' => $cancelled,
        ];
    }

    /**
     * Dolibarr's side.
     *
     * @param array<string, mixed> $order answer of `GET /orders/{id}`
     * @param array<string, mixed> $meta metadata of the reference
     * @param bool|Unavailable $shipments whether the order has shipments
     * @return array<string, mixed>
     */
    public static function returned(array $order, array $meta, bool|Unavailable $shipments): array
    {
        $status = self::status($order);
        $unknown = new Unavailable();
        $lines = is_array($order['lines'] ?? null) ? LineBaseline::returned($order['lines']) : null;

        return [
            'owner' => array_key_exists('ref_ext', $order) && !is_array($order['ref_ext']) ? (string) $order['ref_ext'] : $unknown,
            'thirdparty' => self::text($order['socid'] ?? null),
            'lines' => self::returnedLines($lines),
            'line_details' => $lines === null ? $unknown : self::rows($lines, ['product', 'vat_code', 'line_type', 'local_tax1', 'local_tax2', 'tax_base']),
            'status' => $status === null ? $unknown : (self::STATUSES[$status] ?? "status {$status}"),
            'billed' => is_numeric($order['billed'] ?? null) ? (int) $order['billed'] === 1 : $unknown,
            'shipped' => $status === 2 ? true : $shipments,
            // An order left as a draft (auto_validate off) is none that was opened again.
            'reopened' => $status === null ? $unknown : $status === 0 && ($meta['state'] ?? '') !== 'created',
            'cancelled' => $status === null ? $unknown : $status === -1,
        ];
    }

    /**
     * Both sides as the export left them, for an export from before aFina kept a pair. It stored the reference as
     * verified after it had read the order back; what it could not compare then stays unknown.
     *
     * @param array<string, mixed> $meta
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} the shop's side and Dolibarr's
     */
    public static function verified(array $meta): array
    {
        $cancelled = ($meta['state'] ?? '') === 'cancelled';
        $sent = self::sent($meta, null, $cancelled);

        if (!is_array($sent['lines'])) {
            $sent['lines'] = self::hashed($meta);
        }

        $unverified = array_fill_keys((array) ($meta['unverified'] ?? []), new Unavailable(Unavailable::NOT_EXPOSED));

        return [$sent, [
            'lines' => array_map(static fn (array $row) => array_intersect_key($unverified, $row) + $row, $sent['lines']),
            'status' => match ($meta['state'] ?? '') {
                'cancelled' => 'cancelled',
                'created' => 'draft',
                default => 'validated',
            },
            'billed' => new Unavailable(),
            'shipped' => new Unavailable(),
        ] + $sent];
    }

    /**
     * Changes with everything a list row shows of the order, so an unchanged one is not read again. It covers no
     * shipment that left the order's status as it was: the list does not show it.
     *
     * @param array<string, mixed> $order
     */
    public static function revision(array $order): string
    {
        $seen = array_intersect_key($order, array_flip(['ref', 'ref_ext', 'socid', 'statut', 'status', 'billed', 'date_modification']));
        ksort($seen);
        $seen['lines'] = is_array($order['lines'] ?? null) ? LineBaseline::returned($order['lines']) : null;

        return hash('sha256', json_encode($seen, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** @param array<string, mixed> $order */
    public static function status(array $order): ?int
    {
        $status = $order['statut'] ?? $order['status'] ?? null;

        return is_numeric($status) ? (int) $status : null;
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<mixed>|null $returned
     * @return list<array<string, mixed>>|Unavailable
     */
    private static function sentLines(array $meta, ?array $returned): array|Unavailable
    {
        $columns = ['product', ...self::NUMBERS, 'vat_code', 'vat_npr'];
        $baseline = LineBaseline::fromMetadata($meta);

        if ($baseline?->version === LineBaseline::VERSION) {
            return self::rows($baseline->toMetadata()['rows'], $columns);
        }

        if ($returned === null) {
            return new Unavailable(Unavailable::NOT_EXPOSED);
        }

        $check = $baseline?->compare($returned);

        if ($check !== null && $check->unconfirmed !== []) {
            return new Unavailable(Unavailable::INCOMPLETE);
        }

        if ($check === null || in_array('lines', $check->conflictFields(), true)) {
            return self::hashed($meta);
        }

        // The hash proves these fields of the answer to be what was sent; no version with a hash sent a discount or NPR.
        return self::rows(array_map(static fn (array $row) => ['discount' => '0', 'vat_npr' => '0', 'vat_code' => null] + $row, LineBaseline::returned($returned)), $columns);
    }

    /**
     * The lines of an export that kept only their hash, once Dolibarr's are others: one row that equals none.
     *
     * @param array<string, mixed> $meta
     * @return list<array<string, ?string>>
     */
    private static function hashed(array $meta): array
    {
        return [['product' => 'hash:' . substr((string) ($meta['lines_hash'] ?? ''), 0, 12)] + array_fill_keys([...self::NUMBERS, 'vat_code', 'vat_npr'], null)];
    }

    /**
     * @param list<array<string, ?string>>|null $lines
     * @return list<array<string, mixed>>|Unavailable
     */
    private static function returnedLines(?array $lines): array|Unavailable
    {
        return match (true) {
            $lines === null => new Unavailable(),
            in_array(null, array_column($lines, 'vat_code'), true) => new Unavailable(Unavailable::INCOMPLETE),
            default => self::rows($lines, ['product', ...self::NUMBERS, 'vat_code', 'vat_npr']),
        };
    }

    /**
     * @param list<array<string, ?string>> $rows null is "not given"
     * @param list<string> $columns
     * @return list<array<string, string|Unavailable>>
     */
    private static function rows(array $rows, array $columns): array
    {
        return array_map(static fn (array $row) => array_combine($columns, array_map(static fn (string $key) => $row[$key] ?? new Unavailable(), $columns)), $rows);
    }

    private static function text(mixed $value): string|Unavailable
    {
        return is_scalar($value) && (string) $value !== '' ? (string) $value : new Unavailable();
    }
}
