<?php

namespace Elcreator\aDolibarr\Connection;

final class HealthReport
{
    /** @param list<array{id: string, status: string, code: ?string, message_key: string, replace: array<string, string>}> $steps */
    public function __construct(
        public readonly array $steps,
        public readonly ?string $version,
        public readonly array $features,
        public readonly int $durationMs,
    ) {
    }

    /** Kernel connection status this report maps to. */
    public function status(): string
    {
        $statuses = array_column($this->steps, 'status');

        return in_array('fail', $statuses, true) ? 'error' : (in_array('warn', $statuses, true) ? 'degraded' : 'active');
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'status' => $this->status(),
            'dolibarr_version' => $this->version,
            'features' => $this->features,
            'duration_ms' => $this->durationMs,
            'steps' => $this->steps,
        ];
    }
}
