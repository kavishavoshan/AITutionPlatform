<?php

namespace Tests\Support;

use App\Models\User;
use Database\Seeders\AiCatalogSeeder;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

/**
 * Gemini configuration through the owner API, and faked Gemini HTTP
 * responses. No test calls the real Gemini service: Http::fake intercepts
 * every request and stray requests are refused.
 */
trait AiFixtures
{
    protected function useGemini(): void
    {
        $this->seed(AiCatalogSeeder::class);
        config(['ai.provider' => 'gemini', 'ai.gemini.api_key' => null, 'ai.gemini.allow_platform_key' => false]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function configureAi(User $owner, string $key, ?string $unit = 'TOKENS', ?string $limit = '1000000', string $slug = 'alpha-tuition'): array
    {
        $base = $this->api($slug).'/ai-settings';
        $settings = $this->actAs($owner)->getJson($base)->assertOk()->json('data');

        $this->actAs($owner)->putJson($base.'/credential', ['api_key' => $key])->assertOk();
        $lock = $this->actAs($owner)->getJson($base)->json('data.lock_version');

        return $this->actAs($owner)->patchJson($base, [
            'lock_version' => $lock,
            'enabled' => true,
            'model_code' => 'gemini-3.5-flash-lite',
            'budget_unit' => $unit,
            'monthly_budget_limit' => $limit,
        ])->assertOk()->json('data') + ['initial' => $settings];
    }

    /**
     * @param  list<array<string, mixed>>  $questions
     * @return array<string, mixed>
     */
    protected function geminiBody(array $questions = [], array $usage = ['promptTokenCount' => 2000, 'candidatesTokenCount' => 400, 'thoughtsTokenCount' => 100, 'totalTokenCount' => 2500]): array
    {
        return [
            'modelVersion' => 'gemini-3.5-flash-lite-001',
            'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [
                ['text' => json_encode(['questions' => $questions, 'unmatched_content' => []], JSON_UNESCAPED_UNICODE)],
            ]]]],
            'usageMetadata' => $usage,
        ];
    }

    protected function resetHttp(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
    }
}
