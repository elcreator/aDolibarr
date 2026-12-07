<?php

namespace Elcreator\aDolibarr\Connection;

use Carbon\Carbon;
use Elcreator\aDolibarr\Dolibarr\DolibarrClient;
use Elcreator\aDolibarr\Dolibarr\DolibarrException;

/**
 * Whether Dolibarr answers at all: the `GET status` that "Test connection" and `adolibarr.status`
 * start with, sent once with a short timeout. The answer is reused for $ttlSeconds, so the
 * timed-out orders of one worker run check Dolibarr once instead of doubling its load.
 */
final class Liveness
{
    private ?bool $alive = null;
    private int $checkedAt = 0;

    /** @param \Closure(): DolibarrClient $client a client with a short timeout and no retries */
    public function __construct(private \Closure $client, private int $ttlSeconds = 60)
    {
    }

    public function alive(): bool
    {
        $now = Carbon::now()->getTimestamp();

        if ($this->alive !== null && $now - $this->checkedAt < $this->ttlSeconds) {
            return $this->alive;
        }

        $this->checkedAt = $now;

        return $this->alive = $this->check();
    }

    private function check(): bool
    {
        try {
            ($this->client)()->get('status');

            return true;
        } catch (DolibarrException $e) {
            // Any HTTP answer, even a refusal, is Dolibarr up; what counts as no answer is the outage rule.
            return $e->httpStatus !== null && !$e->serviceDown();
        } catch (\Throwable) {
            // Not proven up: the timeout keeps counting as an outage.
            return false;
        }
    }
}
