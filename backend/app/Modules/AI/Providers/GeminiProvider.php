<?php

namespace App\Modules\AI\Providers;

use App\Modules\AI\AiRequest;
use App\Modules\AI\AiResult;
use App\Modules\AI\Contracts\AiProvider;
use App\Modules\AI\Exceptions\AiException;
use App\Modules\AI\Exceptions\AiProviderException;
use App\Modules\AI\Exceptions\AiResponseException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Google Gemini generateContent with structured JSON output.
 *
 * Adapted from the AIT-005 research client: same endpoint, header-based key
 * (never in URLs or logs), quota detection and thought-part filtering, now
 * with Laravel's HTTP client, configurable timeouts and typed exceptions.
 * Temperature 0 for extraction. The API key comes with each request (the
 * tenant's credential, resolved at execution time by AiProviderResolver);
 * there is no global key here. Responses are size-bounded.
 */
final class GeminiProvider implements AiProvider
{
    public function name(): string
    {
        return 'gemini';
    }

    public function paid(): bool
    {
        return true;
    }

    public function generateJson(AiRequest $request): AiResult
    {
        if ($request->apiKey === null || $request->apiKey->isEmpty()) {
            throw new AiException('The AI provider is not configured.', 'AI_CREDENTIAL_MISSING', false, AiException::BILLING_NONE);
        }

        if (preg_match('/^[A-Za-z0-9._-]{1,120}$/', $request->model) !== 1) {
            throw new AiException('Invalid AI model identifier.', 'AI_MODEL_NOT_ALLOWED', false, AiException::BILLING_NONE);
        }

        $parts = [['text' => $request->text]];

        foreach ($request->documents as $document) {
            $parts[] = ['inline_data' => ['mime_type' => $document['mime'], 'data' => base64_encode($document['bytes'])]];
        }

        $payload = [
            'systemInstruction' => ['parts' => [['text' => $request->systemInstruction]]],
            'contents' => [['role' => 'user', 'parts' => $parts]],
            'generationConfig' => [
                'temperature' => 0,
                'responseMimeType' => 'application/json',
                'responseSchema' => $request->responseSchema,
                'maxOutputTokens' => $request->maxOutputTokens,
            ],
        ];

        $started = hrtime(true);

        try {
            $response = Http::withHeaders(['x-goog-api-key' => $request->apiKey->reveal()])
                ->acceptJson()
                ->connectTimeout((int) config('ai.gemini.connect_timeout'))
                ->timeout((int) config('ai.gemini.timeout'))
                ->post(rtrim((string) config('ai.gemini.base_url'), '/').'/models/'.$request->model.':generateContent', $payload);
        } catch (ConnectionException) {
            throw new AiProviderException('AI provider connection failed or timed out.', 'AI_TIMEOUT', true);
        }

        $durationMs = (int) ((hrtime(true) - $started) / 1_000_000);

        if (! $response->successful()) {
            throw AiProviderException::fromStatus($response->status(), $this->quotaExhausted($response->json()));
        }

        if (strlen($response->body()) > (int) config('ai.gemini.max_response_bytes')) {
            throw new AiResponseException('The AI response is too large.');
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw new AiResponseException('The AI provider returned an unreadable response.');
        }

        $candidate = $data['candidates'][0] ?? [];
        $text = '';

        foreach ($candidate['content']['parts'] ?? [] as $part) {
            if (isset($part['text']) && empty($part['thought'])) {
                $text .= $part['text'];
            }
        }

        $usage = $data['usageMetadata'] ?? [];

        return new AiResult(
            text: $text,
            modelVersion: isset($data['modelVersion']) ? mb_substr((string) $data['modelVersion'], 0, 150) : null,
            inputTokens: isset($usage['promptTokenCount']) ? (int) $usage['promptTokenCount'] : null,
            outputTokens: isset($usage['candidatesTokenCount']) ? (int) $usage['candidatesTokenCount'] : null,
            totalTokens: isset($usage['totalTokenCount']) ? (int) $usage['totalTokenCount'] : null,
            durationMs: $durationMs,
            finishReason: $candidate['finishReason'] ?? null,
            thinkingTokens: isset($usage['thoughtsTokenCount']) ? (int) $usage['thoughtsTokenCount'] : null,
        );
    }

    /**
     * Daily quota violations are not retryable (AIT-008).
     */
    private function quotaExhausted(mixed $error): bool
    {
        foreach ((array) ($error['error']['details'] ?? []) as $detail) {
            foreach ((array) ($detail['violations'] ?? []) as $violation) {
                $id = strtolower((string) ($violation['quotaId'] ?? ''));

                if (str_contains($id, 'perday') || str_contains($id, 'per_day') || str_contains($id, 'daily')) {
                    return true;
                }
            }
        }

        return false;
    }
}
