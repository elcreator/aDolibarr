<?php

namespace Elcreator\aDolibarr\Sync;

use Elcreator\aDolibarr\Dolibarr\DolibarrException;

/**
 * A failure item: the sync stops for this entity and the operator sees a stable
 * code. `mappingKey` ("domain:source_key") names the mapping that would unblock
 * it, so a saved mapping can requeue exactly these items. `serviceDown` says the
 * failure came from Dolibarr being down rather than from this entity; `outageCode` is
 * the code of that outage (a `TIMEOUT` alone still has to be confirmed).
 */
final class SyncFailure extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly bool $retryable = false,
        public readonly ?string $mappingKey = null,
        public readonly bool $serviceDown = false,
        public readonly ?int $retryAfter = null,
        public readonly ?string $outageCode = null,
    ) {
        parent::__construct($message);
    }

    /** A Dolibarr refusal or outage as a failure item, keeping whether Dolibarr was down. */
    public static function fromDolibarr(DolibarrException $e, bool $retryable): self
    {
        return new self($e->errorCode, $e->getMessage(), $retryable, null, $e->serviceDown(), $e->retryAfter, $e->serviceDown() ? $e->errorCode : null);
    }

    /**
     * A write whose outcome is unknown; when Dolibarr was down while sending it or proving it,
     * the delivery waits for the service instead of spending an attempt.
     */
    public static function unknown(string $what, ?DolibarrException $outage): self
    {
        return new self('OPERATION_UNKNOWN', "{$what} has no confirmed outcome yet.", true, null, $outage !== null, $outage?->retryAfter, $outage?->errorCode);
    }

    /** Translation key (under `aDolibarr::global`) of the operator-facing text. */
    public function messageKey(): string
    {
        return 'aDolibarr::global.error_' . strtolower($this->errorCode);
    }
}
