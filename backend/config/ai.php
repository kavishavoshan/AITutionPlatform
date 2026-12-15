<?php

/*
 * AI provider configuration (AIT-025).
 *
 * Production provider is "gemini" with each tuition business's OWN API key
 * (tenant_ai_credentials, managed by the owner). There is no silent fallback
 * to another tenant's key or a shared platform key.
 *
 * "fake" never calls an external service. It is refused unless the
 * environment is local or testing AND AI_FAKE_PROVIDER_ALLOWED=true, so
 * production can never produce fabricated suggestions.
 *
 * GEMINI_API_KEY is a platform key for explicitly authorized local research
 * only: it is used when a tenant has no credential ONLY if
 * AI_ALLOW_PLATFORM_KEY=true and the environment is not production.
 */
return [
    'provider' => env('AI_PROVIDER', 'gemini'),

    'fake' => [
        'allowed' => (bool) env('AI_FAKE_PROVIDER_ALLOWED', false),
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'allow_platform_key' => (bool) env('AI_ALLOW_PLATFORM_KEY', false),
        'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
        'connect_timeout' => (int) env('GEMINI_CONNECT_TIMEOUT', 15),
        'timeout' => (int) env('GEMINI_TIMEOUT', 120),
        // Largest accepted response body; larger responses are discarded.
        'max_response_bytes' => (int) env('GEMINI_MAX_RESPONSE_BYTES', 1024 * 1024),
        // Model codes tenants may select (must also be enabled in ai_models).
        // Provisional per the AI research (docs/ai/ai-research-summary.md).
        'allowed_models' => array_values(array_filter(explode(',', (string) env(
            'AI_GEMINI_ALLOWED_MODELS',
            'gemini-3.5-flash-lite,gemini-3.1-flash-lite,gemini-3.5-flash'
        )))),
    ],

    // Version label stored with each credential (rotate APP_KEY with APP_PREVIOUS_KEYS).
    'credential_key_version' => env('AI_CREDENTIAL_KEY_VERSION', 'app-key-v1'),

    /*
     * Cost estimation for budget reservations. Reservations are conservative
     * upper bounds computed before each paid call; actual usage reported by
     * the provider is settled afterwards. These are estimates, not invoices.
     */
    'estimation' => [
        // Input tokens assumed per document page or image (conservative).
        'tokens_per_page' => (int) env('AI_ESTIMATE_TOKENS_PER_PAGE', 1600),
        // Fixed allowance for instructions and the question list.
        'prompt_overhead_tokens' => (int) env('AI_ESTIMATE_PROMPT_OVERHEAD_TOKENS', 4000),
        // Extra allowance for thinking tokens beyond max_output_tokens.
        'thinking_reserve_tokens' => (int) env('AI_ESTIMATE_THINKING_RESERVE_TOKENS', 8192),
    ],

    'rubric_extraction' => [
        'max_attempts' => (int) env('AI_RUBRIC_EXTRACTION_MAX_ATTEMPTS', 3),
        // Request-count limits per tenant (each request may retry up to max_attempts).
        'daily_limit_per_tenant' => (int) env('AI_RUBRIC_EXTRACTION_DAILY_LIMIT', 20),
        'monthly_limit_per_tenant' => (int) env('AI_RUBRIC_EXTRACTION_MONTHLY_LIMIT', 100),
        // Largest total size of documents sent in one request.
        // Raw bytes; base64 adds about a third, which must stay under the provider's inline limit.
        'max_input_bytes' => (int) env('AI_RUBRIC_EXTRACTION_MAX_INPUT_BYTES', 14 * 1024 * 1024),
        'max_input_pages' => (int) env('AI_RUBRIC_EXTRACTION_MAX_INPUT_PAGES', 40),
        'max_output_tokens' => (int) env('AI_RUBRIC_EXTRACTION_MAX_OUTPUT_TOKENS', 8192),
        // Whole job: max_attempts x (connect + request timeout) + backoff, with margin.
        // The queue connection's retry_after must be larger (checked by academic:check-deployment).
        'job_timeout' => (int) env('AI_RUBRIC_EXTRACTION_JOB_TIMEOUT', 480),
        // Pending requests never picked up by a worker within this time are failed.
        'stale_minutes' => (int) env('AI_RUBRIC_EXTRACTION_STALE_MINUTES', 15),
        'queue' => env('AI_QUEUE', 'ai'),
    ],
];
