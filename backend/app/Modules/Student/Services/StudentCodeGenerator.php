<?php

namespace App\Modules\Student\Services;

use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Generates tenant-scoped student codes in the format STU-000001.
 *
 * Must run inside the caller's transaction. The tenant_sequences row is
 * locked FOR UPDATE, so concurrent registrations and imports in the same
 * tenant are serialized and never receive the same number. Numbers already
 * used by custom codes are skipped. students.uq_students_code remains the
 * final guarantee.
 */
final class StudentCodeGenerator
{
    public const PREFIX = 'STU-';

    private const SEQUENCE = 'student_code';

    public function next(int $tenantId): string
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Student codes must be generated inside a transaction.');
        }

        $row = $this->lockedRow($tenantId);

        if ($row === null) {
            DB::table('tenant_sequences')->insertOrIgnore([
                'tenant_id' => $tenantId,
                'sequence' => self::SEQUENCE,
                'next_value' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $row = $this->lockedRow($tenantId) ?? throw new LogicException('Sequence row missing.');
        }

        $value = (int) $row->next_value;

        do {
            $code = self::format($value);
            $value++;
        } while (
            DB::table('students')
                ->where('tenant_id', $tenantId)
                ->where('student_code', $code)
                ->exists()
        );

        DB::table('tenant_sequences')
            ->where('id', $row->id)
            ->update(['next_value' => $value, 'updated_at' => now()]);

        return $code;
    }

    public static function format(int $value): string
    {
        return self::PREFIX.str_pad((string) $value, 6, '0', STR_PAD_LEFT);
    }

    private function lockedRow(int $tenantId): ?object
    {
        return DB::table('tenant_sequences')
            ->where('tenant_id', $tenantId)
            ->where('sequence', self::SEQUENCE)
            ->lockForUpdate()
            ->first();
    }
}
