<?php

namespace App\Modules\Student\Services;

use RuntimeException;

/**
 * Internal signal that rolls back an import whose rows failed validation.
 *
 * @internal
 */
final class ImportRejected extends RuntimeException
{
    /**
     * @param  array{summary: array{total: int, valid: int, invalid: int}, rows: list<array<string, mixed>>}  $result
     */
    public function __construct(public readonly array $result)
    {
        parent::__construct('Import rejected.');
    }
}
