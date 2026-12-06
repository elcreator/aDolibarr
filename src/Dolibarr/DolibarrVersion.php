<?php

namespace Elcreator\aDolibarr\Dolibarr;

final class DolibarrVersion
{
    private function __construct(
        public readonly int $major,
        public readonly int $minor,
        public readonly int $patch,
        public readonly string $raw,
    ) {
    }

    /** Accepts `20.0.4` and suffixed forms such as `21.0.0-beta`; null when unparseable. */
    public static function tryParse(string $raw): ?self
    {
        if (!preg_match('/^\s*(\d+)\.(\d+)(?:\.(\d+))?/', $raw, $m)) {
            return null;
        }

        return new self((int) $m[1], (int) $m[2], (int) ($m[3] ?? 0), trim($raw));
    }

    public function atLeast(int $major, int $minor = 0): bool
    {
        return [$this->major, $this->minor] >= [$major, $minor];
    }

    public function __toString(): string
    {
        return $this->raw;
    }
}
