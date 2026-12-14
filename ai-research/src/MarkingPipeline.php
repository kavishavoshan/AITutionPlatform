<?php

declare(strict_types=1);

require_once __DIR__ . '/MarkingCorrectionEngine.php';
require_once __DIR__ . '/RetryExecutor.php';
require_once __DIR__ . '/AiRetryPolicy.php';
require_once __DIR__ . '/RubricIntegrityValidator.php';

final class MarkingPipeline
{
    private array $rubricAudit = [];

    public function __construct(
        private Closure $evaluator,
        private int $retryDelayMs = 2000,
        private ?array $rubric = null
    ) {
    }

    public function process(
        string $file,
        array $scheme,
        string $primaryModel = 'gemini-3.5-flash-lite',
        string $verificationModel = 'gemini-3.1-flash-lite',
        string $advancedModel = 'gemini-3.5-flash'
    ): array {
        if ($scheme === []) {
            throw new RuntimeException(
                'Marking scheme cannot be empty.'
            );
        }

        if (count(array_unique([
            $primaryModel,
            $verificationModel,
            $advancedModel,
        ])) !== 3) {
            throw new RuntimeException(
                'Three distinct model identifiers are required.'
            );
        }

        if ($this->rubric !== null) {
            $rubricScheme = array_map(
                static fn (array $question): int =>
                    $question['maximum_marks'],
                $this->rubric
            );

            if ($rubricScheme !== $scheme) {
                throw new InvalidArgumentException(
                    'Rubric and marking scheme mismatch.'
                );
            }
        }

        $this->rubricAudit = [];

        $startedAt = microtime(true);

        $usage = [
            'input_tokens' => 0,
            'output_tokens' => 0,
            'thinking_tokens' => 0,
            'total_tokens' => 0,
        ];

        $requests = 0;
        $advancedUsed = false;

        $primary = $this->evaluate(
            $primaryModel,
            $file,
            $scheme,
            $usage,
            $requests
        );

        $verification = $this->evaluate(
            $verificationModel,
            $file,
            $scheme,
            $usage,
            $requests
        );

        $comparison = MarkingVerificationEngine::compare(
            $primary,
            $verification,
            $scheme
        );

        $advanced = [];
        $advancedFull = null;

        if ($comparison['requires_re_evaluation']) {
            $advancedUsed = true;

            try {
                $advancedFull = $this->evaluate(
                    $advancedModel,
                    $file,
                    $scheme,
                    $usage,
                    $requests
                );
            } catch (AiException $e) {
                if (!AiRetryPolicy::shouldRetry($e)) {
                    throw $e;
                }

                return [
                    'pipeline_status' => 'awaiting_correction',

                    'duration_seconds' => round(
                        microtime(true) - $startedAt,
                        3
                    ),

                    'api_requests' => $requests,

                    'advanced_model_used' => true,

                    'models' => [
                        'primary' => $primaryModel,
                        'verification' => $verificationModel,
                        'advanced' => $advancedModel,
                    ],

                    'verification' => $comparison,

                    'result' => [
                        'correction_status' => 'pending',
                        'maximum_marks' => array_sum($scheme),
                        'total_questions' => count($scheme),
                        'resolved_questions' =>
                            $comparison['verified_questions'],
                        'unresolved_questions' =>
                            $comparison['disputed_questions'],
                        'resolved_marks' =>
                            $comparison['verified_marks'],
                        'final_marks' => null,
                        'requires_tutor_review' => false,
                        'ready_for_publication' => false,
                    ],

                    'usage' => $usage,
                    'rubric_audit' => $this->rubricAudit,

                    'evaluations' => [
                        'primary' => $primary,
                        'verification' => $verification,
                        'advanced' => null,
                    ],

                    'failure' => [
                        'stage' => 'advanced_correction',
                        'model' => $advancedModel,
                        'exception' => get_class($e),
                        'http_status' =>
                            $e instanceof AiHttpException
                                ? $e->httpStatus
                                : null,
                        'retryable' => true,
                        'attempts_exhausted' => true,
                    ],

                    'ready_for_publication' => false,
                ];
            }

            $disputedIds = array_column(
                $comparison['disagreements'],
                'question_id'
            );

            $advanced = [
                'language' => 'si',
                'questions' => array_values(
                    array_filter(
                        $advancedFull['questions'],
                        static fn (array $question): bool =>
                            in_array(
                                $question['question_id'],
                                $disputedIds,
                                true
                            )
                    )
                ),
                'warnings' => $advancedFull['warnings'],
            ];
        }

        $result = MarkingCorrectionEngine::resolve(
            $primary,
            $verification,
            $advanced,
            $scheme
        );

        return [
            'pipeline_status' =>
                $result['requires_tutor_review']
                    ? 'requires_tutor_review'
                    : 'completed',

            'duration_seconds' => round(
                microtime(true) - $startedAt,
                3
            ),

            'api_requests' => $requests,

            'advanced_model_used' => $advancedUsed,

            'models' => [
                'primary' => $primaryModel,
                'verification' => $verificationModel,
                'advanced' => $advancedModel,
            ],

            'verification' => $comparison,

            'result' => $result,

            'usage' => $usage,
                    'rubric_audit' => $this->rubricAudit,

            'evaluations' => [
                'primary' => $primary,
                'verification' => $verification,
                'advanced' => $advancedFull,
            ],

            'ready_for_publication' => false,
        ];
    }

    private function evaluate(
        string $model,
        string $file,
        array $scheme,
        array &$usage,
        int &$requests
    ): array {
        return RetryExecutor::execute(
            operation: function (int $attempt) use (
                $model,
                $file,
                $scheme,
                &$usage,
                &$requests
            ): array {
                $requests++;

                $response = ($this->evaluator)(
                    $model,
                    $file
                );

                $tokens = $response['usage'] ?? [];

                $usage['input_tokens'] +=
                    $tokens['promptTokenCount'] ?? 0;

                $usage['output_tokens'] +=
                    $tokens['candidatesTokenCount'] ?? 0;

                $usage['thinking_tokens'] +=
                    $tokens['thoughtsTokenCount'] ?? 0;

                $usage['total_tokens'] +=
                    $tokens['totalTokenCount'] ?? 0;

                $evaluation = $response['evaluation'] ?? null;

                if (!is_array($evaluation)) {
                    throw new AiResponseException(
                        'Missing evaluation.'
                    );
                }

                try {
                    MarkingValidator::validate(
                        $evaluation,
                        $scheme
                    );

                    if ($this->rubric !== null) {
                        $integrity =
                            RubricIntegrityValidator::enforce(
                                $evaluation,
                                $this->rubric
                            );

                        $this->rubricAudit[] = [
                            'model' => $model,
                            'attempt' => $attempt,
                            'original_evaluation' =>
                                $integrity['original_evaluation'],
                            'rubric_changes' =>
                                $integrity['rubric_changes'],
                        ];

                        $evaluation = $integrity['evaluation'];
                    }
                } catch (RuntimeException $e) {
                    throw new AiValidationException(
                        $e->getMessage(),
                        0,
                        $e
                    );
                }

                return $evaluation;
            },

            shouldRetry: [
                AiRetryPolicy::class,
                'shouldRetry',
            ],

            maxAttempts: 3,

            baseDelayMs: $this->retryDelayMs,

            onRetry: static function (
                int $attempt,
                int $delay,
                Throwable $e
            ) use ($model): void {
                fwrite(
                    STDERR,
                    "Retrying $model after attempt $attempt"
                    . " in {$delay}ms: "
                    . get_class($e)
                    . PHP_EOL
                );
            }
        );
    }
}
