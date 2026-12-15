<?php

namespace Tests\Feature\Academics;

use App\Models\User;
use App\Modules\Auth\Enums\RoleCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\Support\AcademicFixtures;
use Tests\Support\TenantFixtures;
use Tests\TestCase;

class StudentImportApiTest extends TestCase
{
    use AcademicFixtures;
    use RefreshDatabase;
    use TenantFixtures;

    private const HEADER = "student_code,name,email,contact_phone,guardian_contact,academic_level,admitted_on\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootTenantFixtures();
    }

    private function csv(string $content, string $name = 'students.csv'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content);
    }

    private function preview(User $actor, string $content): TestResponse
    {
        return $this->actAs($actor)->post($this->api().'/students/import/preview', ['file' => $this->csv($content)]);
    }

    private function import(User $actor, string $content, string $key = 'import-key-0000000001'): TestResponse
    {
        return $this->actAs($actor)->post(
            $this->api().'/students/import',
            ['file' => $this->csv($content)],
            ['Idempotency-Key' => $key]
        );
    }

    public function test_template_lists_the_supported_columns(): void
    {
        [, $owner] = $this->tenantWithOwner();

        $response = $this->actAs($owner)->get($this->api().'/students/import/template')->assertOk();

        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', $response->headers->get('Content-Disposition'));
        $this->assertSame(trim(self::HEADER), trim($response->getContent()));
    }

    public function test_preview_validates_rows_without_writing_anything(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        User::factory()->create(['email' => 'taken@example.test']);
        $existing = $this->registerStudent($owner, ['student_code' => 'OLD-1']);
        $usersBefore = DB::table('users')->count();

        $content = "\xEF\xBB\xBF".self::HEADER
            ."S-1,Nimal Perera,nimal@example.test,0771234567,,Grade 10,2027-01-05\n"
            .",Kamala Silva,KAMALA@example.test,,,,\n"
            .",Dup One,dup@example.test,,,,\n"
            .",Dup Two,DUP@example.test,,,,\n"
            .",Taken,taken@example.test,,,,\n"
            .",Member,{$existing['email']},,,,\n"
            .",Old Code,oldcode@example.test,,,,\n"
            ."OLD-1,Code Clash,clash@example.test,,,,\n"
            .",,missing-name@example.test,,,,\n"
            .",Bad Email,not-an-email,,,,\n"
            ."=1+1,Formula,formula@example.test,,,,\n"
            ."\n"
            .",Extra,extra@example.test,,,,,surprise\n";

        $response = $this->preview($owner, $content)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.summary.total', 12)
            ->assertJsonPath('data.summary.valid', 4)
            ->assertJsonPath('data.summary.invalid', 8);

        $rows = collect($response->json('data.rows'))->keyBy('row');
        $codes = fn (int $row) => collect($rows[$row]['errors'])->pluck('code')->all();

        $this->assertSame('valid', $rows[2]['status']);
        $this->assertSame('kamala@example.test', $rows[3]['email']);
        $this->assertSame(['DUPLICATE_EMAIL_IN_FILE'], $codes(4));
        $this->assertSame(['DUPLICATE_EMAIL_IN_FILE'], $codes(5));
        // Accounts outside the tenant are not checked (or revealed) by previews.
        $this->assertSame('valid', $rows[6]['status']);
        $this->assertSame(['MEMBER_EXISTS'], $codes(7));
        $this->assertSame('valid', $rows[8]['status']);
        $this->assertSame(['STUDENT_CODE_TAKEN'], $codes(9));
        $this->assertSame('name', $rows[10]['errors'][0]['field']);
        $this->assertSame('email', $rows[11]['errors'][0]['field']);
        $this->assertSame('student_code', $rows[12]['errors'][0]['field']);
        // Blank row 13 is skipped; row numbering follows the spreadsheet.
        $this->assertContains('EXTRA_COLUMNS', $codes(14));

        $this->assertSame($usersBefore, DB::table('users')->count());
        $this->assertContains('student.import.previewed', $this->auditActions($tenant));
    }

    public function test_invalid_files_are_rejected(): void
    {
        [, $owner] = $this->tenantWithOwner();

        $this->preview($owner, "name,email,password\nA,a@example.test,secret\n")
            ->assertUnprocessable()->assertJsonPath('errors.code', 'IMPORT_HEADERS_INVALID');

        $this->preview($owner, "student_code,email\nA,a@example.test\n")
            ->assertUnprocessable()->assertJsonPath('errors.code', 'IMPORT_HEADERS_INVALID');

        $this->preview($owner, "name,email,name\nA,a@example.test,B\n")
            ->assertUnprocessable()->assertJsonPath('errors.code', 'IMPORT_HEADERS_INVALID');

        $this->preview($owner, "name,email\n")
            ->assertUnprocessable()->assertJsonPath('errors.code', 'IMPORT_EMPTY');

        $this->preview($owner, "name,email\n\xC3\x28bad,a@example.test\n")
            ->assertUnprocessable()->assertJsonPath('errors.code', 'IMPORT_FILE_ENCODING');

        $tooMany = "name,email\n";
        for ($i = 1; $i <= 501; $i++) {
            $tooMany .= "Student {$i},s{$i}@example.test\n";
        }
        $this->preview($owner, $tooMany)
            ->assertUnprocessable()->assertJsonPath('errors.code', 'IMPORT_TOO_MANY_ROWS');

        // Oversized upload (over 512 KB) is rejected by request validation.
        $this->preview($owner, "name,email\n".str_repeat('x', 530 * 1024))
            ->assertUnprocessable()->assertJsonValidationErrorFor('file', 'errors.fields');

        // Wrong file type.
        $this->actAs($owner)->post($this->api().'/students/import/preview', [
            'file' => UploadedFile::fake()->createWithContent('students.xlsx', 'PK'),
        ])->assertUnprocessable()->assertJsonValidationErrorFor('file', 'errors.fields');

        $this->actAs($owner)->post($this->api().'/students/import/preview', [])
            ->assertUnprocessable()->assertJsonValidationErrorFor('file', 'errors.fields');
    }

    public function test_import_creates_all_students_with_unusable_passwords(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $content = self::HEADER;

        // The initial Phase 1 load: 170 students in one file.
        for ($i = 1; $i <= 170; $i++) {
            $content .= ",Student {$i},student{$i}@example.test,,,Grade 10,\n";
        }

        $response = $this->import($owner, $content)
            ->assertCreated()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.import.total_rows', 170)
            ->assertJsonPath('data.import.created_count', 170)
            ->assertJsonPath('data.import.failed_count', 0)
            ->assertJsonCount(170, 'data.students');

        $this->assertStringNotContainsString('password', strtolower(json_encode($response->json('data'))));
        $this->assertSame('STU-000001', $response->json('data.students.0.student_code'));
        $this->assertSame('STU-000170', $response->json('data.students.169.student_code'));
        $this->assertSame(170, DB::table('students')->where('tenant_id', $tenant->id)->count());
        $this->assertSame(170, DB::table('student_profiles')->where('tenant_id', $tenant->id)->count());

        $user = User::query()->where('email', 'student1@example.test')->firstOrFail();
        $this->assertTrue($user->must_change_password);
        // Nobody knows the password: common guesses fail and the student
        // cannot sign in until an administrator issues credentials.
        $this->assertFalse(Hash::check('', $user->password));
        $this->postJson('/api/v1/auth/login', ['email' => 'student1@example.test', 'password' => 'password'])
            ->assertStatus(422);

        $student = $this->actAs($owner)->getJson($this->api().'/students?search=Student 1&per_page=1')->json('data.0');
        $this->assertFalse($student['credentials_issued']);

        $issued = $this->actAs($owner)->postJson($this->api().'/students/'.$student['public_id'].'/temporary-password')
            ->assertOk()->json('data');
        $this->assertTrue($issued['student']['credentials_issued']);
        $this->assertTrue(Hash::check($issued['temporary_password'], User::query()->where('email', $student['email'])->value('password')));

        $actions = $this->auditActions($tenant);
        $this->assertContains('student.import.executed', $actions);
        $this->assertSame(170, collect($actions)->filter(fn ($a) => $a === 'student.registered')->count());
        $this->assertDatabaseHas('student_imports', ['tenant_id' => $tenant->id, 'created_count' => 170, 'status' => 'completed']);
    }

    public function test_import_is_all_or_nothing(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        User::factory()->create(['email' => 'taken@example.test']);

        $this->import($owner, self::HEADER
            .",Good One,good1@example.test,,,,\n"
            .",Good Two,good2@example.test,,,,\n"
            .",Taken,taken@example.test,,,,\n")
            ->assertUnprocessable()
            ->assertJsonPath('errors.code', 'IMPORT_INVALID')
            ->assertJsonValidationErrorFor('rows.4.email', 'errors.fields');

        $this->assertSame(0, DB::table('students')->where('tenant_id', $tenant->id)->count());
        $this->assertDatabaseMissing('users', ['email' => 'good1@example.test']);
        $this->assertSame(0, DB::table('student_imports')->count());
        $this->assertContains('student.import.rejected', $this->auditActions($tenant));
    }

    public function test_repeated_submission_does_not_create_duplicates(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $content = self::HEADER.",Once,once@example.test,,,,\n";

        $this->import($owner, $content, 'repeat-key-00000000001')->assertCreated();

        // Same key and file (double click, retry after a lost response): the
        // original result is returned and nothing is created again.
        $this->import($owner, $content, 'repeat-key-00000000001')
            ->assertOk()
            ->assertJsonPath('data.replayed', true)
            ->assertJsonPath('data.import.created_count', 1)
            ->assertJsonPath('data.students.0.name', 'Once');

        // Same key with a different file is refused.
        $this->import($owner, self::HEADER.",Other,other@example.test,,,,\n", 'repeat-key-00000000001')
            ->assertStatus(409)->assertJsonPath('errors.code', 'IDEMPOTENCY_KEY_REUSED');

        // Same file under a new key: the email now exists, nothing is created.
        $this->import($owner, $content, 'repeat-key-00000000002')
            ->assertUnprocessable()->assertJsonPath('errors.code', 'IMPORT_INVALID');

        $this->assertSame(1, DB::table('students')->where('tenant_id', $tenant->id)->count());

        // The key is mandatory and validated.
        $this->actAs($owner)->post($this->api().'/students/import', ['file' => $this->csv($content)])
            ->assertUnprocessable()->assertJsonPath('errors.code', 'IDEMPOTENCY_KEY_REQUIRED');
    }

    public function test_execution_revalidates_instead_of_trusting_the_preview(): void
    {
        [, $owner] = $this->tenantWithOwner();
        $content = self::HEADER.",Race,race@example.test,,,,\n";

        $this->preview($owner, $content)->assertOk()->assertJsonPath('data.summary.valid', 1);

        // The email is registered between preview and execution.
        $this->registerStudent($owner, ['email' => 'race@example.test']);

        $this->import($owner, $content)->assertUnprocessable()->assertJsonPath('errors.code', 'IMPORT_INVALID');
    }

    public function test_only_academic_administrators_can_import(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $tutor = $this->addTutor($tenant);
        $student = $this->registerStudent($owner);
        $studentUser = $this->userOfStudent($student['public_id']);
        $studentUser->forceFill(['must_change_password' => false])->save();
        $content = self::HEADER.",X,x@example.test,,,,\n";

        // Tutors hold students.manage but not academics.administer.
        $this->preview($tutor->user, $content)->assertForbidden();
        $this->import($tutor->user, $content)->assertForbidden();
        $this->actAs($tutor->user)->get($this->api().'/students/import/template')->assertForbidden();

        $this->preview($studentUser->fresh(), $content)->assertForbidden();
        $this->import($studentUser->fresh(), $content)->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'x@example.test']);
    }

    public function test_import_cannot_target_another_tenant(): void
    {
        [, $owner] = $this->tenantWithOwner();
        $this->tenantWithOwner('beta-tuition', 'Beta Tuition');
        $content = self::HEADER.",X,x@example.test,,,,\n";

        $this->actAs($owner)->post('/api/v1/tenants/beta-tuition/students/import', ['file' => $this->csv($content)], [
            'Idempotency-Key' => 'cross-tenant-key-000001',
        ])->assertNotFound();

        $this->assertDatabaseMissing('users', ['email' => 'x@example.test']);
    }

    public function test_tutor_role_membership_cannot_be_reused_for_import_rows(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $tutor = $this->addMember($tenant, [RoleCode::Tutor]);

        $response = $this->preview($owner, self::HEADER.",Tutor,{$tutor->user->email},,,,\n")->assertOk();

        $this->assertSame('MEMBER_EXISTS', $response->json('data.rows.0.errors.0.code'));
    }
}
