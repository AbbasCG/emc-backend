<?php

/*
|--------------------------------------------------------------------------
| AI drafting («صياغة بالذكاء الاصطناعي») for the ticket and task create forms
|--------------------------------------------------------------------------
| Standalone: it does NOT use config/ai.php or the chat AiManager. OFF by default.
|
| Provider facts verified against the official Anthropic docs (platform.claude.com, 2026-12-03):
|   - model id  `claude-haiku-5-5` (Claude API id = alias; released 2026-10-07; text + image in, text out)
|   - POST {base_url}/v1/messages with headers x-api-key, anthropic-version (latest documented: 2026-10-21; 2023-06-01 is the
|     previous one), content-type: application/json
|   - image block: {"type":"image","source":{"type":"base64","media_type":"image/jpeg|png|gif|webp","data":"..."}}
|   - image limits: 10 MB per image (base64) on the Claude API, max 8000x8000 px; GIF = first frame only
|   - temperature / top_p / top_k must be OMITTED (400 on version 2026-10-21 and on Haiku 5.5)
|   - adaptive thinking is ON by default on Haiku 5.5 and its tokens count towards max_tokens; `thinking: {"type":"disabled"}` is
|     accepted at effort <= high, so the default here turns it off (a short JSON draft needs no scratch work).
*/

return [

    // Master switch. false => every draft endpoint answers 403 `ai_draft_disabled`; /status still answers (enabled=false).
    'enabled' => (bool) env('AI_DRAFT_ENABLED', false),

    // "anthropic" (default) or "mock". `mock` returns a deterministic fake draft with no network call. With "anthropic" and NO key,
    // local/testing fall back to the mock (so the feature can be demoed offline); any other environment reports "not available".
    'provider' => env('AI_DRAFT_PROVIDER', 'anthropic'),

    'anthropic' => [
        'api_key'  => env('ANTHROPIC_API_KEY'),            // server only: never returned, logged or sent to the frontend
        'model'    => env('ANTHROPIC_MODEL', 'claude-haiku-5-5'),
        'base_url' => env('ANTHROPIC_BASE_URL', 'https://api.anthropic.com'),   // must be https, redirects are never followed
        'version'  => env('ANTHROPIC_VERSION', '2026-10-21'),
        // "disabled" | "" (empty = omit the field and let the model decide). See the note on thinking above.
        'thinking' => env('AI_DRAFT_THINKING', 'disabled'),
    ],

    // Seconds for the whole provider call. No retries are made (a retry could bill the same draft twice).
    'timeout'    => (int) env('AI_DRAFT_TIMEOUT', 20),
    'max_tokens' => (int) env('AI_DRAFT_MAX_TOKENS', 2000),

    'limits' => [
        'max_text_chars'      => (int) env('AI_DRAFT_MAX_TEXT', 4000),
        'max_image_kb'        => (int) env('AI_DRAFT_MAX_IMAGE_KB', 5120),
        'max_image_dimension' => (int) env('AI_DRAFT_MAX_IMAGE_DIMENSION', 8000),
        'accepted_mimes'      => ['image/jpeg', 'image/png', 'image/webp', 'image/gif'],
    ],

    // Per user (minute, hour) + one global daily ceiling. Counted atomically before the provider is called; <= 0 / empty = default (fail closed).
    'rate' => [
        'per_minute' => (int) env('AI_DRAFT_RATE_PER_MINUTE', 3),
        'per_hour'   => (int) env('AI_DRAFT_RATE_PER_HOUR', 10),
        // One ceiling for ALL users per calendar day (a cost guard). A value <= 0 falls back to the default, never to "unlimited".
        'global_per_day' => (int) env('AI_DRAFT_GLOBAL_PER_DAY', 500),
    ],

    // USD per million tokens, for `php artisan ai-draft:estimate-cost` only. Defaults = Haiku 5.5 base price (prompts <= 100k tokens).
    'prices' => [
        'input_per_mtok'  => (float) env('AI_DRAFT_PRICE_INPUT_PER_MTOK', 0.10),
        'output_per_mtok' => (float) env('AI_DRAFT_PRICE_OUTPUT_PER_MTOK', 0.50),
    ],
];
