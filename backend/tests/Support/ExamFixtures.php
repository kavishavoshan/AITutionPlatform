<?php

namespace Tests\Support;

use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;

/**
 * Synthetic examination documents and API helpers (AIT-023..025).
 * Requires TenantFixtures and AcademicFixtures. Documents contain no real
 * student information.
 */
trait ExamFixtures
{
    /**
     * A minimal, valid PDF with $pages pages and correct xref offsets.
     */
    protected function pdfBytes(int $pages = 1, string $extra = ''): string
    {
        $objects = [];
        $kids = [];

        for ($i = 0; $i < $pages; $i++) {
            $kids[] = (3 + $i).' 0 R';
        }

        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.$pages.' >>';

        for ($i = 0; $i < $pages; $i++) {
            $objects[3 + $i] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] >>';
        }

        $pdf = "%PDF-1.4\n";
        $offsets = [];

        foreach ($objects as $number => $body) {
            $offsets[$number] = strlen($pdf);
            $pdf .= "{$number} 0 obj\n{$body}\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= 'xref'."\n".'0 '.(count($objects) + 1)."\n0000000000 65535 f \n";

        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        $pdf .= 'trailer'."\n".'<< /Size '.(count($objects) + 1).' /Root 1 0 R '.$extra.'>>'."\nstartxref\n{$xref}\n%%EOF\n";

        return $pdf;
    }

    protected function pdf(string $name = 'model-answer.pdf', int $pages = 1): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $this->pdfBytes($pages));
    }

    protected function png(string $name = 'paper.png', int $width = 40, int $height = 30): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed> exam detail
     */
    protected function createExam(User $actor, string $classId, array $overrides = [], string $slug = 'alpha-tuition'): array
    {
        return $this->actAs($actor)->postJson($this->api($slug).'/exams', [
            'class_id' => $classId,
            'title' => 'Grade 10 Science Term Test',
            'maximum_marks' => '4',
            ...$overrides,
        ])->assertCreated()->json('data');
    }

    /**
     * @param  list<array<string, mixed>>|null  $questions
     * @return array<string, mixed> exam detail
     */
    protected function setQuestions(User $actor, string $examId, ?array $questions = null): array
    {
        return $this->actAs($actor)->putJson($this->api().'/exams/'.$examId.'/questions', [
            'questions' => $questions ?? [
                ['question_code' => '1', 'question_text' => 'පරිසර හිතකාමී යන්නට සමාන පදයක් දෙන්න.', 'maximum_marks' => '2'],
                ['question_code' => '2', 'question_text' => 'Name two raw materials for photosynthesis.', 'maximum_marks' => '2'],
            ],
        ])->assertOk()->json('data');
    }

    protected function upload(User $actor, string $examId, string $purpose, ?UploadedFile $file = null): TestResponse
    {
        return $this->actAs($actor)->post($this->api().'/exams/'.$examId.'/files', [
            'purpose' => $purpose,
            'file' => $file ?? $this->pdf(),
        ]);
    }

    /**
     * Owner, active tutor class, exam with two questions and both files.
     *
     * @return array{tenant: Tenant, owner: User, tutor: TenantMembership, class: string, exam: array<string, mixed>}
     */
    protected function preparedExam(): array
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $tutor = $this->addTutor($tenant);
        $class = $this->createClass($owner, $this->createSubject($owner), ['tutor_membership_id' => $tutor->public_id]);
        $exam = $this->createExam($owner, $class);
        $exam = $this->setQuestions($owner, $exam['public_id']);
        $this->upload($owner, $exam['public_id'], 'question_paper', $this->pdf('question-paper.pdf', 2))->assertCreated();
        $this->upload($owner, $exam['public_id'], 'model_answer')->assertCreated();

        return ['tenant' => $tenant, 'owner' => $owner, 'tutor' => $tutor, 'class' => $class, 'exam' => $this->actAs($owner)->getJson($this->api().'/exams/'.$exam['public_id'])->json('data')];
    }

    /**
     * Complete answers for the two default questions (Sinhala semantic example).
     *
     * @param  array<string, mixed>  $exam
     * @return list<array<string, mixed>>
     */
    protected function completeAnswers(array $exam): array
    {
        $questions = $exam['current_version']['questions'];

        return [
            [
                'question_id' => $questions[0]['public_id'],
                'canonical_answer' => 'පරිසර හිතකාමී',
                'accepted_alternatives' => ['සොබාදහමට හිතකර'],
                'required_concepts' => ['පරිසරයට හානියක් නොවන'],
                'allowed_marks' => ['0', '2'],
                'semantic_instructions' => 'Award full marks for any answer with the same meaning.',
            ],
            [
                'question_id' => $questions[1]['public_id'],
                'canonical_answer' => 'ජලය සහ කාබන් ඩයොක්සයිඩ්',
                'allowed_marks' => ['0', '1', '2'],
                'criteria' => [
                    ['code' => 'water', 'description' => 'Names water', 'maximum_marks' => '1', 'required_concepts' => ['ජලය']],
                    ['code' => 'co2', 'description' => 'Names carbon dioxide', 'maximum_marks' => '1', 'required_concepts' => ['කාබන් ඩයොක්සයිඩ්']],
                ],
            ],
        ];
    }

    /**
     * Creates, fills and approves a scheme; returns its detail.
     *
     * @param  array<string, mixed>  $exam
     * @return array<string, mixed>
     */
    protected function approvedScheme(User $actor, array $exam): array
    {
        $base = $this->api().'/exams/'.$exam['public_id'].'/marking-schemes';
        $draft = $this->actAs($actor)->postJson($base)->assertCreated()->json('data');
        $saved = $this->actAs($actor)->putJson($base.'/'.$draft['public_id'], [
            'lock_version' => $draft['lock_version'],
            'answers' => $this->completeAnswers($exam),
        ])->assertOk()->json('data');

        return $this->actAs($actor)->postJson($base.'/'.$draft['public_id'].'/approve', ['lock_version' => $saved['lock_version']])
            ->assertOk()->json('data');
    }
}
