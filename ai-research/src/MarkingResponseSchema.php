<?php

declare(strict_types=1);

final class MarkingResponseSchema
{
    public static function get(): array
    {
        $properties = [
            'question_id' => [
                'type' => 'STRING',
            ],

            'observed_answer' => [
                'type' => 'STRING',
            ],

            'interpreted_meaning' => [
                'type' => 'STRING',
            ],

            'model_answer' => [
                'type' => 'STRING',
            ],

            'classification' => [
                'type' => 'STRING',
                'enum' => [
                    'correct',
                    'partial',
                    'incorrect',
                    'unanswered',
                    'uncertain',
                ],
            ],

            'maximum_marks' => [
                'type' => 'INTEGER',
            ],

            'awarded_marks' => [
                'type' => 'NUMBER',
                'nullable' => true,
            ],

            'semantic_match' => [
                'type' => 'BOOLEAN',
                'nullable' => true,
            ],

            'requires_review' => [
                'type' => 'BOOLEAN',
            ],

            'uncertain_words' => [
                'type' => 'ARRAY',
                'items' => [
                    'type' => 'STRING',
                ],
            ],

            'explanation_si' => [
                'type' => 'STRING',
            ],

            'correct_answer_si' => [
                'type' => 'STRING',
            ],
        ];

        return [
            'type' => 'OBJECT',

            'properties' => [
                'language' => [
                    'type' => 'STRING',
                    'enum' => ['si'],
                ],

                'questions' => [
                    'type' => 'ARRAY',

                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => $properties,
                        'required' => array_keys($properties),
                    ],
                ],

                'warnings' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'STRING',
                    ],
                ],
            ],

            'required' => [
                'language',
                'questions',
                'warnings',
            ],
        ];
    }
}
