<?php

namespace App\Exceptions;

use RuntimeException;

final class ApiException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly int $statusCode = 400,
        public readonly ?array $fields = null
    ) {
        parent::__construct($message);
    }
}
