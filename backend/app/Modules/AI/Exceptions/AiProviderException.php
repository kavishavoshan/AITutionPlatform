<?php

namespace App\Modules\AI\Exceptions;

/**
 * Transport and HTTP failures. Timeouts, connection failures, 408, 429 (not
 * daily quota), 500, 502, 503 and 504 are retryable; quota exhaustion,
 * authentication and request errors are not (AIT-008 retry policy).
 * 4xx responses are not billed; 408/5xx and timeouts have unknown billing.
 */
final class AiProviderException extends AiException
{
    public function __construct(string $message, string $failureCode, bool $retryable, public readonly ?int $httpStatus = null, string $billing = self::BILLING_UNKNOWN)
    {
        parent::__construct($message, $failureCode, $retryable, $billing);
    }

    public static function fromStatus(int $status, bool $quotaExhausted): self
    {
        return match (true) {
            $status === 429 && $quotaExhausted => new self('AI provider quota exhausted.', 'AI_QUOTA_EXHAUSTED', false, $status, self::BILLING_NONE),
            $status === 429 => new self('AI provider rate limit reached.', 'AI_RATE_LIMITED', true, $status, self::BILLING_NONE),
            in_array($status, [408, 500, 502, 503, 504], true) => new self("AI provider unavailable (HTTP {$status}).", 'AI_UNAVAILABLE', true, $status),
            in_array($status, [401, 403], true) => new self('AI provider rejected the credentials.', 'AI_AUTHENTICATION', false, $status, self::BILLING_NONE),
            $status >= 400 && $status < 500 => new self("AI provider rejected the request (HTTP {$status}).", 'AI_REQUEST_REJECTED', false, $status, self::BILLING_NONE),
            default => new self("AI provider rejected the request (HTTP {$status}).", 'AI_REQUEST_REJECTED', false, $status),
        };
    }
}
