<?php

namespace Elcreator\aDolibarr\Orders;

/** The `POST /orders` body for one commerce order, plus what later steps need from it. */
final readonly class DolibarrOrderDraft
{
    /**
     * @param array<string, mixed> $header order fields without lines
     * @param list<array<string, mixed>> $lines
     * @param int|null $warehouseId validation warehouse; null when none is needed
     */
    public function __construct(
        public array $header,
        public array $lines,
        public ?int $warehouseId,
    ) {
    }

    public function refExt(): string
    {
        return (string) $this->header['ref_ext'];
    }

    public function socid(): int
    {
        return (int) $this->header['socid'];
    }

    /** @return array<string, mixed> */
    public function body(): array
    {
        return $this->header + ['lines' => $this->lines];
    }

    public function linesHash(): string
    {
        return self::hashLines($this->lines);
    }

    /** What the order is compared with later; stored with its reference. */
    public function lineBaseline(): LineBaseline
    {
        return LineBaseline::ofDraft($this->lines);
    }

    /**
     * Version 1 of the line comparison (LineBaseline), kept as it is for the hashes already stored:
     * sha256 over [fk_product|label, qty, subprice, tva_tx] of each line. Works on both
     * the draft and Dolibarr's read-back (numeric strings). Sorted, because Dolibarr does
     * not keep the sent `rang` order on create.
     *
     * @param iterable<array<string, mixed>> $lines
     */
    public static function hashLines(iterable $lines): string
    {
        $rows = [];

        foreach ($lines as $line) {
            $product = (int) ($line['fk_product'] ?? 0);
            $label = (string) (($line['label'] ?? '') !== '' ? $line['label'] : ($line['desc'] ?? ''));
            $rows[] = implode('|', [
                $product > 0 ? 'p' . $product : 'l' . $label,
                number_format((float) ($line['qty'] ?? 0), 6, '.', ''),
                number_format((float) ($line['subprice'] ?? 0), 5, '.', ''),
                number_format((float) ($line['tva_tx'] ?? 0), 3, '.', ''),
            ]);
        }

        sort($rows, SORT_STRING);

        return hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
    }
}
