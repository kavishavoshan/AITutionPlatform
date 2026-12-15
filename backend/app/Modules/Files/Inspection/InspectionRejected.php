<?php

namespace App\Modules\Files\Inspection;

use RuntimeException;

/** The document was inspected and is not acceptable (encrypted, malformed, too many pages, infected). */
final class InspectionRejected extends RuntimeException
{
    public function __construct(public readonly string $rejectionCode)
    {
        parent::__construct($rejectionCode);
    }
}
