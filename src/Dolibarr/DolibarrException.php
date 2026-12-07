<?php

namespace Elcreator\aDolibarr\Dolibarr;

/**
 * A failed Dolibarr call. `errorCode` is a stable taxonomy code; the message is
 * safe to log because the client scrubs the API key from it.
 */
final class DolibarrException extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly ?int $httpStatus = null,
    ) {
        parent::__construct($message);
    }

    /** Translation key (under `aDolibarr::global`) of the operator-facing text. */
    public function messageKey(): string
    {
        return 'aDolibarr::global.error_' . strtolower($this->errorCode);
    }
}
