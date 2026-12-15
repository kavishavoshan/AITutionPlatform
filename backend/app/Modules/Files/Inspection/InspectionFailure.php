<?php

namespace App\Modules\Files\Inspection;

use RuntimeException;

/** The inspection could not complete (timeout, crash, invalid output, scanner error). */
final class InspectionFailure extends RuntimeException
{
    public function __construct(public readonly string $failureCode, public readonly bool $retryable)
    {
        parent::__construct($failureCode);
    }
}
