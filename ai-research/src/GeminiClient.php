<?php

declare(strict_types=1);

final class GeminiClient
{
    private string $apiKey;

    private const BASE_URL =
        'https://generativelanguage.googleapis.com/v1beta';

    public function __construct()
    {
        $this->apiKey = getenv('GEMINI_API_KEY') ?: '';

        if ($this->apiKey === '') {
            throw new RuntimeException(
                'GEMINI_API_KEY is not configured.'
            );
        }
    }

    public function generate(
        string $model,
        array $parts,
        array $generationConfig = []
    ): array {
        if (!preg_match('/^[a-zA-Z0-9._-]+$/', $model)) {
            throw new InvalidArgumentException('Invalid model name.');
        }

        $url = self::BASE_URL
            . '/models/'
            . $model
            . ':generateContent';

        $payload = [
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => $parts,
                ],
            ],
        ];

        if ($generationConfig !== []) {
            $payload['generationConfig'] = $generationConfig;
        }

        $curl = curl_init($url);

        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'x-goog-api-key: ' . $this->apiKey,
            ],
            CURLOPT_POSTFIELDS => json_encode(
                $payload,
                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
            ),
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 120,
        ]);

        $startTime = microtime(true);

        $response = curl_exec($curl);

        $duration = round(
            microtime(true) - $startTime,
            3
        );

        $statusCode = curl_getinfo(
            $curl,
            CURLINFO_HTTP_CODE
        );

        if ($response === false) {
            throw new RuntimeException(
                'Connection failed: ' . curl_error($curl)
            );
        }

        $data = json_decode(
            $response,
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        if ($statusCode !== 200) {
            throw new RuntimeException(
                'Gemini API error (' . $statusCode . '): '
                . ($data['error']['message'] ?? 'Unknown error')
            );
        }

        $candidate = $data['candidates'][0] ?? [];
        $textParts = [];

        foreach ($candidate['content']['parts'] ?? [] as $part) {
            if (isset($part['text']) && empty($part['thought'])) {
                $textParts[] = $part['text'];
            }
        }

        return [
            'model' => $model,
            'model_version' => $data['modelVersion'] ?? null,
            'http_status' => $statusCode,
            'duration_seconds' => $duration,
            'finish_reason' => $candidate['finishReason'] ?? null,
            'text' => implode("\n", $textParts),
            'usage' => $data['usageMetadata'] ?? [],
        ];
    }
}
