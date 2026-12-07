<?php

namespace Elcreator\aDolibarr\Dolibarr;

/**
 * A failed Dolibarr call. `errorCode` is a stable taxonomy code; the message is
 * safe to log because the client scrubs the API key from it.
 */
final class DolibarrException extends \RuntimeException
{
    /** HTTP answers of a proxy or of Dolibarr itself that mean the service is down. */
    public const DOWN_STATUSES = [502, 503, 504];

    /** @param int|null $retryAfter seconds from Dolibarr's Retry-After header */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly ?int $httpStatus = null,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }

    /** Translation key (under `aDolibarr::global`) of the operator-facing text. */
    public function messageKey(): string
    {
        return 'aDolibarr::global.error_' . strtolower($this->errorCode);
    }

    /**
     * Whether Dolibarr as a whole is down, so the consumer pauses instead of spending attempts.
     * A bare 500 stays an error of this request: Dolibarr answers 500 for one order it cannot
     * store, and a pause would retry that order forever without spending attempts. A TIMEOUT is
     * only presumed down: the order subscriber confirms it with a status check first.
     */
    public function serviceDown(): bool
    {
        return match ($this->errorCode) {
            'CONNECTION_UNREACHABLE', 'TIMEOUT' => true,
            'SERVER_ERROR' => in_array($this->httpStatus, self::DOWN_STATUSES, true),
            'RATE_LIMITED' => $this->retryAfter !== null,
            default => false,
        };
    }
}
