<?php

declare(strict_types=1);

final class ResearchMarkingScheme
{
    public static function questions(): array
    {
        return [
            '1' => [
                'question' =>
                    'Give an environmentally friendly term.',
                'model_answer' =>
                    'පරිසර හිතකාමී',
                'maximum_marks' => 2,
                'allowed_marks' => [0, 2],
                'instructions' =>
                    'Accept semantically equivalent expressions.',
            ],

            '2' => [
                'question' =>
                    'Name the process by which plants make food.',
                'model_answer' =>
                    'ප්‍රභාසංශ්ලේෂණය',
                'maximum_marks' => 2,
                'allowed_marks' => [0, 2],
                'instructions' =>
                    'Accept equivalent scientific terminology.',
            ],

            '3' => [
                'question' =>
                    'Name two raw materials for photosynthesis.',
                'model_answer' =>
                    'ජලය සහ කාබන් ඩයොක්සයිඩ්',
                'maximum_marks' => 2,
                'allowed_marks' => [0, 1, 2],
                'instructions' =>
                    'Award one mark for each correct material.',
            ],

            '4' => [
                'question' =>
                    'State an environmental protection measure.',
                'model_answer' =>
                    'පරිසර දූෂණය අවම කිරීම',
                'maximum_marks' => 2,
                'allowed_marks' => [0, 2],
                'instructions' =>
                    'Accept other valid pollution reduction measures.',
            ],

            '5' => [
                'question' =>
                    'Give an example of renewable energy.',
                'model_answer' =>
                    'ජල විදුලිය',
                'maximum_marks' => 2,
                'allowed_marks' => [0, 2],
                'instructions' =>
                    'Accept valid renewable energy sources, '
                    . 'including solar, wind and hydropower.',
            ],
        ];
    }

    public static function maximumMarks(): array
    {
        return array_map(
            static fn (array $question): int =>
                $question['maximum_marks'],
            self::questions()
        );
    }

    public static function prompt(): string
    {
        $sections = [];

        foreach (self::questions() as $id => $question) {
            $sections[] = implode(PHP_EOL, [
                "Q$id:",
                'Question: ' . $question['question'],
                'Model answer: ' . $question['model_answer'],
                'Maximum marks: ' . $question['maximum_marks'],
                'Allowed marks: '
                    . implode(', ', $question['allowed_marks']),
                $question['instructions'],
            ]);
        }

        return implode(
            PHP_EOL . PHP_EOL,
            $sections
        );
    }
}
