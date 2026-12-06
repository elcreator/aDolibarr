<?php

namespace Elcreator\aDolibarr\Sync;

/**
 * A failure item: the sync stops for this entity and the operator sees a stable
 * code. `mappingKey` ("domain:source_key") names the mapping that would unblock
 * it, so a saved mapping can requeue exactly these items.
 */
final class SyncFailure extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly bool $retryable = false,
        public readonly ?string $mappingKey = null,
    ) {
        parent::__construct($message);
    }

    /** Translation key (under `aDolibarr::global`) of the operator-facing text. */
    public function messageKey(): string
    {
        return 'aDolibarr::global.error_' . strtolower($this->errorCode);
    }
}
