<?php

namespace App\Modules\Student\Services;

use App\Exceptions\ApiException;
use App\Models\Student;
use App\Models\StudentImport;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\Classroom\Services\ClassroomAccess;
use App\Modules\Student\Support\StudentCsv;
use App\Modules\Student\Support\StudentFields;
use App\Modules\Tenant\Services\ActorAuthorization;
use App\Modules\Tenant\Services\TenantContext;
use App\Support\Accounts\EmailCheckBudget;
use App\Support\Audit\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * AIT-021 bulk student import (CSV).
 *
 * Transaction behaviour (all-or-nothing):
 * - Preview parses and validates without writing anything.
 * - Execution repeats parsing and validation inside the transaction, after
 *   the tenant lock, and never trusts the preview. If any row is invalid,
 *   nothing is created and every row error is returned.
 * - All students are created in one transaction; an interruption or failure
 *   rolls back the whole import.
 * - A repeated submission with the same Idempotency-Key is refused with the
 *   first import's summary; re-uploading the same file under a new key
 *   fails validation because the emails now exist.
 *
 * Credentials: imported accounts get an unusable password (a hash of a
 * random secret that is discarded) and must_change_password. An
 * administrator issues each student's one-time temporary password from the
 * student page when handing over access. No credential list is generated,
 * stored or downloadable.
 */
final class StudentImportService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly ClassroomAccess $access,
        private readonly ActorAuthorization $actor,
        private readonly StudentAccountFactory $factory,
        private readonly AuditLogger $audit,
        private readonly EmailCheckBudget $emailChecks,
    ) {}

    /**
     * @return array{summary: array{total: int, valid: int, invalid: int}, rows: list<array<string, mixed>>}
     */
    public function preview(string $content): array
    {
        $this->access->assertAdministrator();

        // Previews check the file and this tenant only, never global
        // accounts, so repeated previews reveal nothing outside the tenant.
        $rows = $this->validate($this->context->tenant(), StudentCsv::parse($content));
        $result = $this->summarize($rows);

        $this->audit->record('student.import.previewed', 'student_import', null, $result['summary']);

        return $result;
    }

    /**
     * @return array<string, mixed> Result; 'replayed' is true when the key was already used.
     */
    public function execute(string $content, string $idempotencyKey): array
    {
        $this->access->assertAdministrator();

        $hash = hash('sha256', $content);

        // A retry after a lost response returns the original result and
        // consumes nothing.
        $replay = $this->replay($idempotencyKey, $hash);

        if ($replay !== null) {
            return $replay;
        }

        $parsed = StudentCsv::parse($content);

        // Execution is the only step that checks global accounts; budget
        // every distinct address before doing so (enumeration control).
        $this->emailChecks->consume($this->distinctEmailCount($parsed), 'student.import');

        $unusablePassword = Hash::make(Str::random(64));

        try {
            return DB::transaction(function () use ($parsed, $idempotencyKey, $hash, $unusablePassword): array {
                $tenant = $this->actor->lockTenantAndAssert('students.manage', 'academics.administer');

                // A concurrent submission with the same key may have committed
                // while this request waited for the tenant lock.
                $replay = $this->replay($idempotencyKey, $hash);

                if ($replay !== null) {
                    return $replay;
                }

                $rows = $this->validate($tenant, $parsed, checkGlobalAccounts: true);
                $summary = $this->summarize($rows);

                if ($summary['summary']['invalid'] > 0) {
                    throw new ImportRejected($summary);
                }

                $import = new StudentImport;
                $import->forceFill([
                    'membership_id' => $this->context->membership()->getKey(),
                    'idempotency_key' => $idempotencyKey,
                    'file_sha256' => $hash,
                    'total_rows' => count($rows),
                    'created_count' => 0,
                    'created_students' => [],
                    'status' => 'completed',
                    'completed_at' => now(),
                ])->save();

                $created = [];

                foreach ($rows as $row) {
                    $student = $this->factory->create($tenant, $row['input'], $unusablePassword, credentialsIssued: false);

                    $this->audit->record('student.registered', 'student', $student->public_id, [
                        'student_code' => $student->student_code,
                        'source' => 'import',
                        'import' => $import->public_id,
                        'temporary_password_issued' => false,
                    ]);

                    $created[] = ['row' => $row['row'], 'public_id' => $student->public_id];
                }

                $import->forceFill(['created_count' => count($created), 'created_students' => $created])->save();

                $this->audit->record('student.import.executed', 'student_import', $import->public_id, [
                    'total_rows' => count($rows),
                    'created_count' => count($created),
                    'file_sha256' => $hash,
                ]);

                return $this->result($import, replayed: false);
            });
        } catch (ImportRejected $rejected) {
            $unavailable = 0;

            foreach ($rejected->result['rows'] as $row) {
                foreach ($row['errors'] as $error) {
                    $unavailable += $error['code'] === 'ACCOUNT_UNAVAILABLE' ? 1 : 0;
                }
            }

            // Counts only. Repeated unavailable-account rejections are the
            // signal to review for enumeration attempts.
            $this->audit->record('student.import.rejected', 'student_import', null, [
                ...$rejected->result['summary'],
                'account_unavailable' => $unavailable,
            ]);

            throw new ApiException(
                'The import was not started because some rows are invalid. Nothing was created.',
                'IMPORT_INVALID',
                422,
                $this->rowErrorFields($rejected->result['rows'])
            );
        } catch (UniqueConstraintViolationException) {
            // A concurrent registration took an email or code after validation.
            $this->audit->record('student.import.rejected', 'student_import', null, ['code' => 'CONFLICT']);

            throw new ApiException(
                'The import conflicted with another change and nothing was created. Check the file again.',
                'IMPORT_CONFLICT',
                409
            );
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function replay(string $idempotencyKey, string $hash): ?array
    {
        $import = StudentImport::query()
            ->where('tenant_id', $this->context->tenantId())
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($import === null) {
            return null;
        }

        if (! hash_equals($import->file_sha256, $hash)) {
            throw new ApiException(
                'This import key was already used for a different file. Nothing was created.',
                'IDEMPOTENCY_KEY_REUSED',
                409
            );
        }

        return $this->result($import, replayed: true);
    }

    /**
     * Current code and name of the students an import created.
     *
     * @return array<string, mixed>
     */
    private function result(StudentImport $import, bool $replayed): array
    {
        $entries = $import->created_students ?? [];
        $ids = array_column($entries, 'public_id');

        $students = $ids === [] ? collect() : DB::table('students')
            ->join('student_profiles', function ($join): void {
                $join->on('student_profiles.student_id', '=', 'students.id')
                    ->on('student_profiles.tenant_id', '=', 'students.tenant_id');
            })
            ->where('students.tenant_id', $this->context->tenantId())
            ->whereIn('students.public_id', $ids)
            ->get(['students.public_id', 'students.student_code', 'student_profiles.display_name'])
            ->keyBy('public_id');

        return [
            'replayed' => $replayed,
            'import' => [
                'public_id' => $import->public_id,
                'total_rows' => $import->total_rows,
                'created_count' => $import->created_count,
                'failed_count' => 0,
                'completed_at' => $import->completed_at->toIso8601String(),
            ],
            'students' => array_values(array_filter(array_map(function (array $entry) use ($students): ?array {
                $student = $students->get($entry['public_id']);

                return $student === null ? null : [
                    'row' => (int) $entry['row'],
                    'public_id' => $student->public_id,
                    'student_code' => $student->student_code,
                    'name' => $student->display_name,
                ];
            }, $entries))),
        ];
    }

    /**
     * @param  list<array{row: int, data: array<string, string>, extra_columns: bool}>  $parsed
     */
    private function distinctEmailCount(array $parsed): int
    {
        $emails = [];

        foreach ($parsed as $item) {
            $email = mb_strtolower(trim($item['data']['email'] ?? ''));

            if ($email !== '') {
                $emails[$email] = true;
            }
        }

        return count($emails);
    }

    /**
     * Validates every row against the same rules as single registration,
     * duplicates inside the file, members and codes of this tenant, and,
     * during execution only, global accounts (generic ACCOUNT_UNAVAILABLE).
     *
     * @param  list<array{row: int, data: array<string, string>, extra_columns: bool}>  $parsed
     * @return list<array{row: int, input: array<string, mixed>, errors: list<array{field: string, code: string, message: string}>}>
     */
    private function validate(Tenant $tenant, array $parsed, bool $checkGlobalAccounts = false): array
    {
        $rules = StudentFields::registrationRules();
        $rows = [];

        foreach ($parsed as $item) {
            $input = StudentFields::normalize($item['data']);
            $errors = [];

            if ($item['extra_columns']) {
                $errors[] = ['field' => 'row', 'code' => 'EXTRA_COLUMNS', 'message' => 'The row has more values than the header.'];
            }

            $validator = Validator::make($input, $rules);

            foreach ($validator->errors()->messages() as $field => $messages) {
                $errors[] = ['field' => $field, 'code' => 'INVALID', 'message' => $messages[0]];
            }

            $rows[] = ['row' => $item['row'], 'input' => $input, 'errors' => $errors];
        }

        $this->flagDuplicates($rows, 'email', 'DUPLICATE_EMAIL_IN_FILE', 'This email address appears more than once in the file.');
        $this->flagDuplicates($rows, 'student_code', 'DUPLICATE_CODE_IN_FILE', 'This student code appears more than once in the file.');
        $this->flagExisting($tenant, $rows, $checkGlobalAccounts);

        return $rows;
    }

    /**
     * @param  list<array{row: int, input: array<string, mixed>, errors: list<array<string, string>>}>  $rows
     */
    private function flagDuplicates(array &$rows, string $field, string $code, string $message): void
    {
        $seen = [];

        foreach ($rows as $index => $row) {
            $value = $row['input'][$field] ?? null;

            if (! is_string($value) || $value === '') {
                continue;
            }

            $key = mb_strtolower($value);
            $seen[$key][] = $index;
        }

        foreach ($seen as $indexes) {
            if (count($indexes) < 2) {
                continue;
            }

            foreach ($indexes as $index) {
                $rows[$index]['errors'][] = ['field' => $field, 'code' => $code, 'message' => $message];
            }
        }
    }

    /**
     * @param  list<array{row: int, input: array<string, mixed>, errors: list<array<string, string>>}>  $rows
     */
    private function flagExisting(Tenant $tenant, array &$rows, bool $checkGlobalAccounts): void
    {
        $emails = array_values(array_unique(array_filter(
            array_map(fn ($row) => is_string($row['input']['email'] ?? null) ? mb_strtolower($row['input']['email']) : null, $rows)
        )));
        $codes = array_values(array_filter(array_map(fn ($row) => $row['input']['student_code'] ?? null, $rows), 'is_string'));

        // Members of this tenant: information the owner already has.
        $members = $emails === [] ? [] : DB::table('users')
            ->join('tenant_memberships', 'tenant_memberships.user_id', '=', 'users.id')
            ->where('tenant_memberships.tenant_id', $tenant->id)
            ->whereIn('users.email', $emails)
            ->pluck('users.email')
            ->map(fn ($email) => mb_strtolower($email))
            ->all();

        // Accounts outside the tenant, checked only during execution.
        $unavailable = ! $checkGlobalAccounts || $emails === [] ? [] : User::query()
            ->whereIn('email', $emails)
            ->pluck('email')
            ->map(fn ($email) => mb_strtolower($email))
            ->reject(fn ($email) => in_array($email, $members, true))
            ->values()
            ->all();

        $existingCodes = $codes === [] ? [] : Student::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('student_code', $codes)
            ->pluck('student_code')
            ->map(fn ($code) => mb_strtolower($code))
            ->all();

        foreach ($rows as $index => $row) {
            $email = is_string($row['input']['email'] ?? null) ? mb_strtolower($row['input']['email']) : null;

            if ($email !== null && in_array($email, $members, true)) {
                $rows[$index]['errors'][] = ['field' => 'email', 'code' => 'MEMBER_EXISTS', 'message' => 'This person is already a member of this tuition business.'];
            } elseif ($email !== null && in_array($email, $unavailable, true)) {
                $rows[$index]['errors'][] = ['field' => 'email', 'code' => 'ACCOUNT_UNAVAILABLE', 'message' => 'This email address cannot be used for a new student account.'];
            }

            $code = $row['input']['student_code'] ?? null;

            if (is_string($code) && in_array(mb_strtolower($code), $existingCodes, true)) {
                $rows[$index]['errors'][] = ['field' => 'student_code', 'code' => 'STUDENT_CODE_TAKEN', 'message' => 'This student code is already used.'];
            }
        }
    }

    /**
     * @param  list<array{row: int, input: array<string, mixed>, errors: list<array<string, string>>}>  $rows
     * @return array{summary: array{total: int, valid: int, invalid: int}, rows: list<array<string, mixed>>}
     */
    private function summarize(array $rows): array
    {
        $invalid = count(array_filter($rows, fn ($row) => $row['errors'] !== []));

        return [
            'summary' => [
                'total' => count($rows),
                'valid' => count($rows) - $invalid,
                'invalid' => $invalid,
            ],
            'rows' => array_map(fn ($row) => [
                'row' => $row['row'],
                'status' => $row['errors'] === [] ? 'valid' : 'invalid',
                'name' => $this->cell($row['input']['name'] ?? null, 150),
                'email' => $this->cell($row['input']['email'] ?? null, 254),
                'student_code' => $this->cell($row['input']['student_code'] ?? null, 50),
                'errors' => $row['errors'],
            ], $rows),
        ];
    }

    private function cell(mixed $value, int $max): ?string
    {
        return is_string($value) && $value !== '' ? mb_substr($value, 0, $max) : null;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, list<string>>
     */
    private function rowErrorFields(array $rows): array
    {
        $fields = [];

        foreach ($rows as $row) {
            foreach ($row['errors'] as $error) {
                $fields["rows.{$row['row']}.{$error['field']}"][] = $error['message'];
            }
        }

        return $fields;
    }
}
