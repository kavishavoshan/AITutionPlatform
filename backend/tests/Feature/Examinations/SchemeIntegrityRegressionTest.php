<?php

namespace Tests\Feature\Examinations;

use App\Models\MarkingSchemeVersion;
use App\Modules\MarkingScheme\Services\MarkingSchemeHasher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AcademicFixtures;
use Tests\Support\ExamFixtures;
use Tests\Support\TenantFixtures;
use Tests\TestCase;

/**
 * Integrity gaps found in the AIT-023/025 review: approval with files that
 * have not passed inspection, and approved hashes that ignored question and
 * version instructions.
 */
class SchemeIntegrityRegressionTest extends TestCase
{
    use AcademicFixtures;
    use ExamFixtures;
    use RefreshDatabase;
    use TenantFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootTenantFixtures();
        Storage::fake('academic');
        config(['academic_files.inspector.temp_dir' => storage_path('framework/testing/inspection-tmp')]);
    }

    public function test_schemes_cannot_be_approved_while_files_are_unvalidated(): void
    {
        $p = $this->preparedExam();
        Queue::fake();
        $this->upload($p['owner'], $p['exam']['public_id'], 'reference')->assertCreated()->assertJsonPath('data.status', 'pending');

        $base = $this->api().'/exams/'.$p['exam']['public_id'].'/marking-schemes';
        $draft = $this->actAs($p['owner'])->postJson($base)->assertCreated()->json('data');
        $saved = $this->actAs($p['owner'])->putJson($base.'/'.$draft['public_id'], ['lock_version' => 1, 'answers' => $this->completeAnswers($p['exam'])])->assertOk()->json('data');

        $this->actAs($p['owner'])->postJson($base.'/'.$draft['public_id'].'/approve', ['lock_version' => $saved['lock_version']])
            ->assertStatus(409)->assertJsonPath('errors.code', 'FILES_NOT_VALIDATED');
        $this->assertSame(0, MarkingSchemeVersion::query()->withoutGlobalScopes()->where('status', 'approved')->count());
    }

    public function test_approved_hash_covers_question_and_version_instructions(): void
    {
        $p = $this->preparedExam();
        $base = $this->api().'/exams/'.$p['exam']['public_id'].'/marking-schemes';
        $draft = $this->actAs($p['owner'])->postJson($base)->assertCreated()->json('data');
        $scheme = MarkingSchemeVersion::query()->withoutGlobalScopes()->where('public_id', $draft['public_id'])->firstOrFail();
        $hasher = app(MarkingSchemeHasher::class);

        $this->staleContext($p['tenant'], $this->membershipOf($p['tenant'], $p['owner']));
        $original = $hasher->hash($scheme);

        DB::table('exam_questions')->where('public_id', $p['exam']['current_version']['questions'][0]['public_id'])->update(['instructions' => 'Answer in Sinhala only.']);
        $withQuestionInstructions = $hasher->hash($scheme);
        $this->assertNotSame($original, $withQuestionInstructions);

        DB::table('exam_versions')->where('public_id', $p['exam']['current_version']['public_id'])->update(['instructions' => 'Calculators are not allowed.']);
        $this->assertNotSame($withQuestionInstructions, $hasher->hash($scheme));
    }
}
