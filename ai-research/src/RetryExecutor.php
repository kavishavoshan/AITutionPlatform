<?php

declare(strict_types=1);

final class RetryExecutor
{
    public static function execute(
        callable $operation,
        callable $shouldRetry,
        int $maxAttempts = 3,
        int $baseDelayMs = 2000,
        ?callable $onRetry = null,
        ?callable $sleep = null
    ): mixed {
        if ($maxAttempts < 1 || $maxAttempts > 3) {
            throw new InvalidArgumentException(
                'Maximum attempts must be between 1 and 3.'
            );
        }

        if ($baseDelayMs < 0 || $baseDelayMs > 10000) {
            throw new InvalidArgumentException(
                'Invalid retry delay.'
            );
        }

        $sleep ??= static function (int $milliseconds): void {
            usleep($milliseconds * 1000);
        };

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                return $operation($attempt);

            } catch (Throwable $exception) {
                if (
                    $attempt >= $maxAttempts
                    || !$shouldRetry($exception)
                ) {
                    throw $exception;
                }

                $delay = $baseDelayMs * (2 ** ($attempt - 1));

                if ($onRetry !== null) {
                    $onRetry(
                        $attempt,
                        $delay,
                        $exception
                    );
                }

                $sleep($delay);
            }
        }

        throw new LogicException(
            'Unexpected retry execution state.'
        );
    }
}
