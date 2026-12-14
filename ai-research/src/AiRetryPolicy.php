<?php

declare(strict_types=1);

require_once __DIR__ . '/AiExceptions.php';

final class AiRetryPolicy
{
    public static function shouldRetry(
        Throwable $exception
    ): bool {
        return match (true) {
            $exception instanceof AiBudgetExceededException
                => false,

            $exception instanceof AiTransportException
                => $exception->isRetryable(),

            $exception instanceof AiHttpException
                => $exception->isRetryable(),

            $exception instanceof AiResponseException
                => true,

            $exception instanceof AiValidationException
                => true,

            default => false,
        };
    }
}
