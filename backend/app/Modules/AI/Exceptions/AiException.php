<?php

namespace App\Modules\AI\Exceptions;

use RuntimeException;

/**
 * Base class for provider failures. $failureCode is stored on the request
 * record; messages never contain credentials or document content.
 *
 * $billing says whether the provider may have charged for the attempt:
 * "none" (rejected before processing, for example 400/401/403/429), or
 * "unknown" (timeouts, connection loss after sending, 5xx, unreadable
 * responses). Unknown outcomes are accounted conservatively as uncertain.
 */
class AiException extends RuntimeException
{
    public const BILLING_NONE = 'none';

    public const BILLING_UNKNOWN = 'unknown';

    public function __construct(
        string $message,
        public readonly string $failureCode,
        public readonly bool $retryable,
        public readonly string $billing = self::BILLING_UNKNOWN,
    ) {
        parent::__construct($message);
    }
}
