<?php

namespace App\Modules\AI\RubricExtraction;

use App\Modules\AI\Exceptions\AiResponseException;
use App\Modules\MarkingScheme\Services\MarkingSchemeValidator;
use App\Support\Decimal;

/**
 * Turns provider output into reviewable suggestions, trusting nothing.
 *
 * - Malformed JSON or structure raises AiResponseException (retryable).
 * - Question codes must match the examination version; unknown codes are
 *   flagged and discarded; a code that appears more than once is ambiguous,
 *   so ALL its entries are discarded and flagged (nothing is guessed).
 * - Maximum marks always come from the database; proposed allowed marks are
 *   used only if they are valid for that maximum, otherwise the default
 *   [0, maximum] is proposed and flagged for review.
 * - Missing answers, low confidence and stated ambiguity are flagged.
 * - Text is length-bounded and stored as data; nothing in it is executed
 *   or interpreted as an instruction.
 */
final class ExtractionResponseValidator
{
    private const MAX_RESPONSE_BYTES = 512 * 1024;

    private const MAX_TEXT = 5000;

    private const MAX_LIST = 25;

    public function __construct(
        private readonly MarkingSchemeValidator $schemes,
    ) {}

    /**
     * @param  array<string, string>  $maximumByCode  question code => canonical maximum marks
     * @return array{suggestions: array<string, array<string, mixed>>, flags: list<array{question_code: ?string, code: string, message: string}>}
     */
    public function normalize(string $text, array $maximumByCode): array
    {
        if (strlen($text) > self::MAX_RESPONSE_BYTES) {
            throw new AiResponseException('The AI response is too large.');
        }

        try {
            $data = json_decode($text, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new AiResponseException('The AI response is not valid JSON.');
        }

        if (! is_array($data) || ! array_key_exists('questions', $data) || ! is_array($data['questions']) || ! array_is_list($data['questions'])) {
            throw new AiResponseException('The AI response does not match the required structure.');
        }

        $suggestions = [];
        $flags = [];
        $occurrences = [];

        foreach ($data['questions'] as $item) {
            if (! is_array($item) || ! is_string($item['question_code'] ?? null)) {
                throw new AiResponseException('The AI response contains a malformed question.');
            }

            $code = trim($item['question_code']);
            $occurrences[$code] = ($occurrences[$code] ?? 0) + 1;
        }

        $duplicates = [];

        foreach ($occurrences as $code => $count) {
            if ($count > 1 && array_key_exists((string) $code, $maximumByCode)) {
                $duplicates[(string) $code] = true;
                $flags[] = $this->flag((string) $code, 'DUPLICATE_QUESTION', "Question {$code} appeared {$count} times; none of the entries was used. Enter it manually.");
            }
        }

        foreach ($data['questions'] as $item) {
            $code = trim($item['question_code']);

            if (isset($duplicates[$code])) {
                continue;
            }

            if (! array_key_exists($code, $maximumByCode)) {
                $flags[] = $this->flag(null, 'UNEXPECTED_QUESTION', 'The document mentions a question that is not in this examination: '.mb_substr($code, 0, 50).'.');

                continue;
            }

            $max = $maximumByCode[$code];
            $questionFlags = [];
            $answer = $this->text($item['model_answer'] ?? null);

            if ($answer === null) {
                $questionFlags[] = $this->flag($code, 'MISSING_ANSWER', "No model answer was found for question {$code}.");
            }

            $allowed = $this->marks($item['allowed_marks'] ?? [], $max);

            if ($allowed === null) {
                $allowed = Decimal::equals($max, '0') ? ['0'] : ['0', $max];
                $questionFlags[] = $this->flag($code, 'MARKS_DEFAULTED', "Allowed marks for question {$code} were not stated or not valid; 0 and full marks are proposed.");
            }

            if (($item['confidence'] ?? null) === 'low') {
                $questionFlags[] = $this->flag($code, 'LOW_CONFIDENCE', "The extraction for question {$code} is uncertain.");
            }

            $ambiguity = $this->text($item['ambiguity'] ?? null);

            if ($ambiguity !== null) {
                $questionFlags[] = $this->flag($code, 'AMBIGUOUS', mb_substr($ambiguity, 0, 500));
            }

            $suggestions[$code] = [
                'canonical_answer' => $answer ?? '',
                'accepted_alternatives' => $this->list($item['accepted_alternatives'] ?? []),
                'required_concepts' => $this->list($item['required_concepts'] ?? []),
                'allowed_marks' => $allowed,
                'semantic_instructions' => $this->text($item['partial_marking_notes'] ?? null),
                'flags' => $questionFlags,
            ];
            array_push($flags, ...$questionFlags);
        }

        foreach (array_keys($maximumByCode) as $code) {
            if (! isset($suggestions[(string) $code]) && ! isset($duplicates[(string) $code])) {
                $flags[] = $this->flag((string) $code, 'MISSING_QUESTION', "Question {$code} was not found in the model answer documents.");
            }
        }

        foreach (array_slice($this->list($data['unmatched_content'] ?? []), 0, 10) as $unmatched) {
            $flags[] = $this->flag(null, 'UNMATCHED_CONTENT', mb_substr($unmatched, 0, 300));
        }

        return ['suggestions' => $suggestions, 'flags' => $flags];
    }

    /**
     * @return list<string>|null
     */
    private function marks(mixed $values, string $max): ?array
    {
        if (! is_array($values) || $values === []) {
            return null;
        }

        $marks = [];

        foreach ($values as $value) {
            if (! (is_string($value) || is_int($value)) || ! Decimal::isValid((string) $value)) {
                return null;
            }

            $marks[] = Decimal::canonical((string) $value);
        }

        usort($marks, fn ($a, $b) => Decimal::compare($a, $b));
        $marks = array_values(array_unique($marks));

        return $this->schemes->allowedMarkIssues('x', $max, $marks) === [] ? $marks : null;
    }

    private function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        // Control characters except tab and newline, and bidi overrides, are removed.
        $value = trim(preg_replace('/[\x{0}-\x{8}\x{B}\x{C}\x{E}-\x{1F}\x{7F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', ' ', $value) ?? '');

        return $value === '' ? null : mb_substr($value, 0, self::MAX_TEXT);
    }

    /**
     * @return list<string>
     */
    private function list(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        $items = [];

        foreach ($values as $value) {
            $text = $this->text($value);

            if ($text !== null) {
                $items[] = mb_substr($text, 0, 500);
            }
        }

        return array_slice(array_values(array_unique($items)), 0, self::MAX_LIST);
    }

    /**
     * @return array{question_code: ?string, code: string, message: string}
     */
    private function flag(?string $questionCode, string $code, string $message): array
    {
        return ['question_code' => $questionCode, 'code' => $code, 'message' => $message];
    }
}
