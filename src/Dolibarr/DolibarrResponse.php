<?php

namespace Elcreator\aDolibarr\Dolibarr;

final class DolibarrResponse
{
    public function __construct(
        public readonly int $status,
        public readonly mixed $data,
        public readonly int $durationMs,
    ) {
    }
}
