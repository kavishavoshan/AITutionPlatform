<?php

namespace Tests\Feature\Examinations;

use App\Models\ExamFile;
use App\Models\StoredFile;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AcademicFixtures;
use Tests\Support\ExamFixtures;
use Tests\Support\TenantFixtures;
use Tests\TestCase;

class ExamFileApiTest extends TestCase
{
    use AcademicFixtures;
    use ExamFixtures;
    use RefreshDatabase;
    use TenantFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootTenantFixtures();
        // Temporary private storage for tests.
        Storage::fake('academic');
    }

    /**
     * @return array{0: Tenant, 1: User, 2: array<string, mixed>, 3: string}
     */
    private function draftExam(): array
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $class = $this->createClass($owner, $this->createSubject($owner));
        $exam = $this->createExam($owner, $class);

        return [$tenant, $owner, $exam, $class];
    }

    public function test_upload_stores_privately_with_metadata_and_no_internal_paths(): void
    {
        [$tenant, $owner, $exam] = $this->draftExam();

        $file = $this->upload($owner, $exam['public_id'], 'model_answer', $this->pdf('පිළිතුරු පත්‍රය.pdf', 3))
            ->assertCreated()
            ->assertJsonPath('data.purpose', 'model_answer')
            ->assertJsonPath('data.mime', 'application/pdf')
            ->assertJsonPath('data.page_count', 3)
            ->assertJsonPath('data.original_name', 'පිළිතුරු පත්‍රය.pdf')
            ->json('data');

        $this->assertArrayNotHasKey('object_key', $file);
        $this->assertArrayNotHasKey('disk', $file);

        $row = StoredFile::query()->withoutGlobalScopes()->where('public_id', $file['public_id'])->firstOrFail();
        // Generated key under the tenant prefix; the filename is not part of it.
        $this->assertMatchesRegularExpression('#^tenants/[0-9a-z]{26}/model_answer/[0-9a-z]{26}$#', $row->object_key);
        $this->assertSame(hash('sha256', $this->pdfBytes(3)), $row->sha256);
        Storage::disk('academic')->assertExists($row->object_key);
        $this->assertDirectoryDoesNotExist(public_path('storage/tenants'));

        $png = $this->upload($owner, $exam['public_id'], 'question_paper', $this->png())->assertCreated()->json('data');
        $this->assertSame('image/png', $png['mime']);

        $audit = DB::table('audit_logs')->where('tenant_id', $tenant->id)->where('action', 'exam.file.uploaded')->first();
        $this->assertStringNotContainsString('පිළිතුරු', $audit->safe_changes);
        $this->assertStringNotContainsString('tenants/', $audit->safe_changes);
    }

    public function test_dangerous_names_never_become_paths(): void
    {
        [, $owner, $exam] = $this->draftExam();

        $file = $this->upload($owner, $exam['public_id'], 'reference', $this->pdf('../../../.env.pdf'))->assertCreated()->json('data');

        $this->assertSame('.env.pdf', $file['original_name']);
        $row = StoredFile::query()->withoutGlobalScopes()->where('public_id', $file['public_id'])->firstOrFail();
        $this->assertStringNotContainsString('..', $row->object_key);
        $this->assertStringNotContainsString('env', $row->object_key);
    }

    public function test_content_type_is_detected_from_contents_not_names_or_headers(): void
    {
        [, $owner, $exam] = $this->draftExam();
        $id = $exam['public_id'];

        $cases = [
            // Executable content named as a PDF and declared as one.
            [UploadedFile::fake()->createWithContent('answers.pdf', "MZ\x90\x00\x03".str_repeat("\x00", 200)), 'FILE_TYPE_NOT_ALLOWED'],
            // HTML and SVG are never accepted.
            [UploadedFile::fake()->createWithContent('answers.html', '<html><script>alert(1)</script></html>'), 'FILE_TYPE_NOT_ALLOWED'],
            [UploadedFile::fake()->createWithContent('answers.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'), 'FILE_TYPE_NOT_ALLOWED'],
            // A real PDF with an image extension.
            [UploadedFile::fake()->createWithContent('answers.png', $this->pdfBytes()), 'FILE_TYPE_MISMATCH'],
            // Not a PDF signature at all.
            [UploadedFile::fake()->createWithContent('answers.pdf', '%PDX-1.4 '.str_repeat('x', 100)), 'FILE_TYPE_NOT_ALLOWED'],
        ];

        // Rejected while the request is open (cheap checks): nothing is stored.
        foreach ($cases as [$file, $code]) {
            $this->upload($owner, $id, 'model_answer', $file)
                ->assertUnprocessable()
                ->assertJsonPath('errors.code', $code);
        }

        $this->assertSame(0, DB::table('stored_files')->count());
        $this->assertSame([], Storage::disk('academic')->allFiles());

        // Structural problems are found by the isolated inspector after the
        // upload is accepted: the file is rejected and its bytes deleted.
        $deep = [
            [UploadedFile::fake()->createWithContent('truncated.pdf', substr($this->pdfBytes(), 0, 60)), 'FILE_UNREADABLE'],
            [UploadedFile::fake()->createWithContent('encrypted.pdf', $this->pdfBytes(1, '/Encrypt 9 0 R ')), 'FILE_ENCRYPTED'],
            [UploadedFile::fake()->createWithContent('damaged.png', substr($this->png()->getContent(), 0, 40)), 'FILE_UNREADABLE'],
        ];

        foreach ($deep as [$file, $code]) {
            $this->upload($owner, $id, 'model_answer', $file)
                ->assertCreated()
                ->assertJsonPath('data.status', 'rejected')
                ->assertJsonPath('data.rejection_code', $code);
        }

        $this->assertSame(3, DB::table('stored_files')->where('status', 'rejected')->count());
        $this->assertSame([], Storage::disk('academic')->allFiles());
    }

    public function test_tenant_limits_for_size_pages_types_and_dimensions(): void
    {
        [, $owner, $exam] = $this->draftExam();
        $id = $exam['public_id'];

        $this->actAs($owner)->patchJson($this->api().'/settings', ['upload_limits' => [
            'max_file_size_mb' => 1, 'max_pages' => 2, 'allowed_mime_types' => ['application/pdf'],
        ]])->assertOk();

        // Page counts come from the isolated inspector (tenant limit 2).
        $this->upload($owner, $id, 'model_answer', $this->pdf('long.pdf', 3))
            ->assertCreated()->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.rejection_code', 'TOO_MANY_PAGES');
        DB::table('exam_files')->delete();

        $this->upload($owner, $id, 'model_answer', UploadedFile::fake()->createWithContent('big.pdf', $this->pdfBytes().str_repeat('%', 1024 * 1024 + 10)))
            ->assertUnprocessable()->assertJsonPath('errors.code', 'FILE_TOO_LARGE');

        $this->upload($owner, $id, 'question_paper', $this->png())
            ->assertUnprocessable()->assertJsonPath('errors.code', 'FILE_TYPE_NOT_ALLOWED');

        $this->actAs($owner)->patchJson($this->api().'/settings', ['upload_limits' => [
            'max_file_size_mb' => 10, 'max_pages' => 10, 'allowed_mime_types' => ['application/pdf', 'image/png'],
        ]])->assertOk();

        // Pixel limits are checked from the header before decoding.
        config(['academic_files.max_image_pixels' => 1000]);
        $this->upload($owner, $id, 'question_paper', $this->png('huge.png', 100, 100))
            ->assertUnprocessable()->assertJsonPath('errors.code', 'IMAGE_TOO_LARGE');

        config(['academic_files.max_files_per_version' => 1]);
        $this->upload($owner, $id, 'question_paper', $this->pdf())->assertCreated();
        $this->upload($owner, $id, 'model_answer', $this->pdf())->assertStatus(409)->assertJsonPath('errors.code', 'TOO_MANY_FILES');
    }

    public function test_authorized_download_uses_safe_headers(): void
    {
        [$tenant, $owner, $exam] = $this->draftExam();
        $file = $this->upload($owner, $exam['public_id'], 'model_answer', $this->pdf('model "answer".pdf'))->assertCreated()->json('data');
        $url = $this->api().'/exams/'.$exam['public_id'].'/files/'.$file['public_id'];

        $response = $this->actAs($owner)->get($url)->assertOk();
        $this->assertSame($this->pdfBytes(), $response->streamedContent());
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment;', $response->headers->get('Content-Disposition'));
        $this->assertStringNotContainsString('"answer"', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('sandbox', $response->headers->get('Content-Security-Policy'));

        $inline = $this->actAs($owner)->get($url.'?disposition=inline')->assertOk();
        $this->assertStringStartsWith('inline;', $inline->headers->get('Content-Disposition'));
        $this->assertContains('exam.file.downloaded', $this->auditActions($tenant));
    }

    public function test_model_answers_are_private_to_authorized_staff(): void
    {
        $p = $this->preparedExam();
        $file = collect($p['exam']['current_version']['files'])->firstWhere('purpose', 'model_answer');
        $url = $this->api().'/exams/'.$p['exam']['public_id'].'/files/'.$file['public_id'];

        // The assigned tutor can read the model answer.
        $this->actAs($p['tutor']->user)->get($url)->assertOk();

        $otherTutor = $this->addTutor($p['tenant']);
        $this->actAs($otherTutor->user)->get($url)->assertNotFound();

        $student = $this->registerStudent($p['owner']);
        $this->enroll($p['owner'], $p['class'], [$student['public_id']]);
        $studentUser = $this->userOfStudent($student['public_id']);
        $studentUser->forceFill(['must_change_password' => false])->save();
        $this->actAs($studentUser->fresh())->get($url)->assertForbidden();

        [, $betaOwner] = $this->tenantWithOwner('beta-tuition', 'Beta Tuition');
        $betaExam = $this->createExam($betaOwner, $this->createClass($betaOwner, $this->createSubject($betaOwner, 'B', 'beta-tuition'), [], 'beta-tuition'), [], 'beta-tuition');
        // Guessing the file id under another tenant's (own) examination fails.
        $this->actAs($betaOwner)->get($this->api('beta-tuition').'/exams/'.$betaExam['public_id'].'/files/'.$file['public_id'])->assertNotFound();
        // And the file under the owning examination is not reachable for that tenant.
        $this->actAs($betaOwner)->get($this->api('beta-tuition').'/exams/'.$p['exam']['public_id'].'/files/'.$file['public_id'])->assertNotFound();
    }

    public function test_removal_and_version_preservation(): void
    {
        $p = $this->preparedExam();
        $owner = $p['owner'];
        $id = $p['exam']['public_id'];
        $model = collect($p['exam']['current_version']['files'])->firstWhere('purpose', 'model_answer');
        $row = StoredFile::query()->withoutGlobalScopes()->where('public_id', $model['public_id'])->firstOrFail();

        // Files of a version with an approved scheme cannot change.
        $this->approvedScheme($owner, $p['exam']);
        $this->actAs($owner)->deleteJson($this->api().'/exams/'.$id.'/files/'.$model['public_id'])
            ->assertStatus(409)->assertJsonPath('errors.code', 'VERSION_LOCKED');
        $this->upload($owner, $id, 'reference')->assertStatus(409);

        $this->actAs($owner)->postJson($this->api().'/exams/'.$id.'/mark-ready')->assertOk();
        $this->actAs($owner)->postJson($this->api().'/exams/'.$id.'/revise')->assertOk();

        // Removing the shared file from version 2 keeps it for version 1.
        $this->actAs($owner)->deleteJson($this->api().'/exams/'.$id.'/files/'.$model['public_id'])->assertOk();
        Storage::disk('academic')->assertExists($row->object_key);
        $this->assertSame('ready', $row->fresh()->status);
        $this->actAs($owner)->get($this->api().'/exams/'.$id.'/files/'.$model['public_id'])->assertOk();

        // A file only version 2 used is deleted when removed.
        $extra = $this->upload($owner, $id, 'reference')->assertCreated()->json('data');
        $extraRow = StoredFile::query()->withoutGlobalScopes()->where('public_id', $extra['public_id'])->firstOrFail();
        $this->actAs($owner)->deleteJson($this->api().'/exams/'.$id.'/files/'.$extra['public_id'])->assertOk();
        Storage::disk('academic')->assertMissing($extraRow->object_key);
        $this->assertSame('deleted', $extraRow->fresh()->status);
        $this->actAs($owner)->get($this->api().'/exams/'.$id.'/files/'.$extra['public_id'])->assertNotFound();
    }

    public function test_failed_database_write_removes_the_stored_object(): void
    {
        [, $owner, $exam] = $this->draftExam();

        ExamFile::creating(function (): void {
            throw new \RuntimeException('Simulated failure.');
        });

        $this->upload($owner, $exam['public_id'], 'model_answer')->assertServerError();

        $this->assertSame(0, DB::table('stored_files')->count());
        $this->assertSame([], Storage::disk('academic')->allFiles());
    }

    public function test_prune_command_removes_only_unreferenced_old_objects(): void
    {
        [, $owner, $exam] = $this->draftExam();
        $kept = $this->upload($owner, $exam['public_id'], 'model_answer')->assertCreated()->json('data');
        $keptKey = StoredFile::query()->withoutGlobalScopes()->where('public_id', $kept['public_id'])->value('object_key');

        $disk = Storage::disk('academic');
        $disk->put('tenants/orphan/model_answer/old', 'x');
        touch($disk->path('tenants/orphan/model_answer/old'), now()->subHours(3)->getTimestamp());
        $disk->put('tenants/orphan/model_answer/recent', 'x');

        $this->artisan('academic-files:prune-orphans')->assertSuccessful();

        $disk->assertMissing('tenants/orphan/model_answer/old');
        $disk->assertExists('tenants/orphan/model_answer/recent');
        $disk->assertExists($keptKey);
    }

    public function test_tutors_and_students_cannot_upload_to_unrelated_examinations(): void
    {
        $p = $this->preparedExam();
        $other = $this->addTutor($p['tenant']);

        $this->upload($other->user, $p['exam']['public_id'], 'reference')->assertNotFound();
        $this->assertSame(2, DB::table('exam_files')->count());
    }
}
