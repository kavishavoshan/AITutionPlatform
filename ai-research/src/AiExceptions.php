<?php

declare(strict_types=1);

class AiException extends RuntimeException
{
}

final class AiTransportException extends AiException
{
    public function __construct(
        string $message,
        public readonly int $curlErrorCode
    ) {
        parent::__construct($message);
    }

    public function isRetryable(): bool
    {
        return in_array(
            $this->curlErrorCode,
            [6, 7, 18, 28, 52, 55, 56],
            true
        );
    }
}

final class AiHttpException extends AiException
{
    public function __construct(
        string $message,
        public readonly int $httpStatus,
        public readonly bool $quotaExhausted = false
    ) {
        parent::__construct($message, $httpStatus);
    }

    public function isRetryable(): bool
    {
        if ($this->quotaExhausted) {
            return false;
        }

        return in_array(
            $this->httpStatus,
            [408, 429, 500, 502, 503, 504],
            true
        );
    }
}

final class AiResponseException extends AiException
{
}

final class AiValidationException extends AiException
{
}

final class AiBudgetExceededException extends AiException
{
}
