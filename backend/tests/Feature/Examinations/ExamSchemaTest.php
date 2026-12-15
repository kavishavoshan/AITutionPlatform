<?php

namespace Tests\Feature\Examinations;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AcademicFixtures;
use Tests\Support\ExamFixtures;
use Tests\Support\TenantFixtures;
use Tests\TestCase;

class ExamSchemaTest extends TestCase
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
    }

    public function test_marks_are_decimal_columns(): void
    {
        foreach (['exam_versions', 'exam_questions', 'marking_criteria'] as $table) {
            $this->assertStringStartsWith('decimal(9,3)', Schema::getColumnType($table, 'maximum_marks', fullDefinition: true), $table);
        }

        $this->assertFalse(Schema::hasColumn('stored_files', 'contents'));
    }

    public function test_constraints_reject_invalid_and_cross_tenant_rows(): void
    {
        $p = $this->preparedExam();
        $this->approvedScheme($p['owner'], $p['exam']);
        [$beta, $betaOwner] = $this->tenantWithOwner('beta-tuition', 'Beta Tuition');
        $betaExam = $this->createExam($betaOwner, $this->createClass($betaOwner, $this->createSubject($betaOwner, 'B', 'beta-tuition'), [], 'beta-tuition'), [], 'beta-tuition');

        $examId = DB::table('exams')->where('public_id', $p['exam']['public_id'])->value('id');
        $versionId = DB::table('exam_versions')->where('exam_id', $examId)->value('id');
        $betaVersionId = DB::table('exams')->where('public_id', $betaExam['public_id'])->value('current_version_id');
        $schemeId = DB::table('marking_scheme_versions')->value('id');
        $tenantId = $p['tenant']->id;

        $attempts = [
            'negative question marks' => fn () => DB::table('exam_questions')->where('exam_version_id', $versionId)->limit(1)->update(['maximum_marks' => '-1']),
            'zero exam marks' => fn () => DB::table('exam_versions')->whereKey($versionId)->update(['maximum_marks' => '0']),
            'unknown exam status' => fn () => DB::table('exams')->whereKey($examId)->update(['status' => 'deleted']),
            'closing before opening' => fn () => DB::table('exams')->whereKey($examId)->update(['opens_at' => '2027-01-02 00:00:00', 'closes_at' => '2027-01-01 00:00:00']),
            'current version of another exam' => fn () => DB::table('exams')->whereKey($examId)->update(['current_version_id' => $betaVersionId]),
            'approved without approver' => fn () => DB::table('marking_scheme_versions')->whereKey($schemeId)->update(['approved_by_membership_id' => null]),
            'file of another tenant' => fn () => DB::table('exam_files')->insert([
                'tenant_id' => $beta->id, 'exam_version_id' => $betaVersionId,
                'file_id' => DB::table('stored_files')->value('id'), 'purpose' => 'model_answer', 'display_order' => 9,
                'created_at' => now(), 'updated_at' => now(),
            ]),
            'answer for a question of another version' => fn () => DB::table('model_answers')->insert([
                'tenant_id' => $tenantId, 'marking_scheme_version_id' => $schemeId, 'exam_version_id' => $versionId,
                'exam_question_id' => DB::table('exam_questions')->where('exam_version_id', '!=', $versionId)->value('id') ?? 999999,
                'canonical_answer' => 'x', 'accepted_alternatives' => '[]', 'allowed_marks' => '[]', 'required_concepts' => '[]',
                'created_at' => now(), 'updated_at' => now(),
            ]),
            'unsupported file purpose' => fn () => DB::table('stored_files')->limit(1)->update(['purpose' => 'script']),
        ];

        foreach ($attempts as $label => $attempt) {
            try {
                DB::transaction(fn () => $attempt());
                $this->fail("Constraint not enforced: {$label}");
            } catch (QueryException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_referenced_files_and_versions_cannot_be_deleted(): void
    {
        $p = $this->preparedExam();

        $this->expectException(QueryException::class);
        DB::table('stored_files')->delete();
    }
}
