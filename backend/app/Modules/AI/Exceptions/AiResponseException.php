<?php

namespace App\Modules\AI\Exceptions;

/** The provider answered, but not with the required structure (retryable). */
final class AiResponseException extends AiException
{
    public function __construct(string $message)
    {
        parent::__construct($message, 'AI_INVALID_RESPONSE', true);
    }
}
