<?php

namespace App\Services\AiDraft;

use App\Models\User;
use App\Support\Permissions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * AI drafting for the ticket and task create forms. A draft is a suggestion the user edits and chooses to use: this service never
 * reads or writes a ticket or a task, so a failure here cannot affect saving one.
 *
 * What is logged per call (Log::info / Log::warning, event `ai_draft`): model, duration_ms, status, input_tokens, output_tokens,
 * kind, user_id, had_image, http_status, error_type (provider status + short error.type token only). Never the text, the image, the key or the model's output. status = ok | invalid_output | provider_error
 * | timeout | refused.
 */
class AiDraftService
{
    public const KINDS = ['ticket', 'task'];

    public function __construct(
        private readonly AiDraftProvider $provider,
        private readonly AiDraftPromptBuilder $prompts,
        private readonly AiDraftOutputNormaliser $normaliser,
    ) {}

    // ── Availability ─────────────────────────────────────────────────────────

    public static function usesMock(): bool
    {
        $provider = (string) config('ai_draft.provider', 'anthropic');
        if ($provider === 'mock') {
            return true;
        }

        return trim((string) config('ai_draft.anthropic.api_key')) === '' && app()->environment('local', 'testing');
    }

    /** The provider the container hands to the service: the offline mock, or Anthropic. */
    public static function makeProvider(): AiDraftProvider
    {
        return self::usesMock() ? new MockDraftProvider() : new AnthropicDraftProvider();
    }

    /** Switched on AND able to answer (a key is configured, or the mock is in use). */
    public static function isAvailable(): bool
    {
        if (! (bool) config('ai_draft.enabled')) {
            return false;
        }

        return self::usesMock() || (trim((string) config('ai_draft.anthropic.api_key')) !== '' && self::baseUrl() !== null);
    }

    /** The provider base URL, only when it is https with a host (a plain-http / odd value makes the real provider unavailable). */
    public static function baseUrl(): ?string
    {
        $url = rtrim(trim((string) config('ai_draft.anthropic.base_url')), '/');
        $parts = parse_url($url);

        return is_array($parts) && strtolower((string) ($parts['scheme'] ?? '')) === 'https' && ($parts['host'] ?? '') !== '' ? $url : null;
    }

    /** @return array{enabled: bool, can: array{ticket: bool, task: bool}, limits: array<string, mixed>} */
    public static function status(User $user): array
    {
        $enabled = self::isAvailable();
        $mayTask = $user->isSuperAdmin() || $user->isTechAdmin() || $user->hasPermission(Permissions::TASKS_CREATE);

        return [
            'enabled' => $enabled,
            'can' => ['ticket' => $enabled, 'task' => $enabled && $mayTask],
            'limits' => [
                'max_text_chars' => (int) config('ai_draft.limits.max_text_chars'),
                'max_image_bytes' => (int) config('ai_draft.limits.max_image_kb') * 1024,
                'accepted_mimes' => array_values((array) config('ai_draft.limits.accepted_mimes')),
            ],
        ];
    }

    // ── Drafting ─────────────────────────────────────────────────────────────

    /**
     * @return array{kind: string, draft: array<string, mixed>, needs_confirmation: array<int, string>, usage: array{model: string, input_tokens: int, output_tokens: int}}
     * @throws AiDraftException
     */
    public function draft(string $kind, User $user, string $text, ?string $category = null, ?AiDraftImage $image = null): array
    {
        if (! in_array($kind, self::KINDS, true) || ! self::isAvailable()) {
            throw AiDraftException::disabled();
        }

        $this->consumeAllowance($user);

        $started = hrtime(true);
        $completion = null;
        $failure = null;
        $status = 'provider_error';

        try {
            $completion = $this->provider->complete(
                $kind,
                $this->prompts->system($kind),
                $this->prompts->content($kind, AiDraftText::clean($text), $category, $image),
                max(256, (int) config('ai_draft.max_tokens')),
            );

            if ($completion->stopReason === 'refusal') {
                $status = 'refused';
                throw AiDraftException::invalidOutput();
            }
            // A cut-off answer is never half-trusted.
            if ($completion->stopReason === 'max_tokens') {
                $status = 'invalid_output';
                throw AiDraftException::invalidOutput();
            }

            try {
                $result = $this->normaliser->normalise($kind, $completion->text);
            } catch (AiDraftException $e) {
                $status = 'invalid_output';
                throw $e;
            }

            $status = 'ok';

            return [
                'kind' => $kind,
                'draft' => $result['draft'],
                'needs_confirmation' => $result['needs_confirmation'],
                'usage' => [
                    'model' => $this->safeModel($completion->model),
                    'input_tokens' => $completion->inputTokens,
                    'output_tokens' => $completion->outputTokens,
                ],
            ];
        } catch (AiDraftException $e) {
            if ($e->errorCode === AiDraftException::TIMEOUT) {
                $status = 'timeout';
            }
            $failure = $e;
            throw $e;
        } finally {
            $this->logCall($kind, $user, $image !== null, $status, $completion, $started, $failure);
        }
    }

    // ── Internals ────────────────────────────────────────────────────────────

    /**
     * Atomic allowance: every counter is incremented FIRST and the returned count compared, so concurrent requests cannot all pass a
     * read-then-hit check. Per user (minute, hour) and one global daily ceiling. A limit that is missing, empty or <= 0 is not
     * "unlimited": it falls back to the default (fail closed). An over-limit request keeps its count (it is refused, never refunded).
     */
    private function consumeAllowance(User $user): void
    {
        $limits = [
            ['key' => 'ai-draft:m:' . $user->id, 'max' => $this->limit('ai_draft.rate.per_minute', 3), 'decay' => 60],
            ['key' => 'ai-draft:h:' . $user->id, 'max' => $this->limit('ai_draft.rate.per_hour', 10), 'decay' => 3600],
            ['key' => 'ai-draft:day:' . now()->format('Ymd'), 'max' => $this->limit('ai_draft.rate.global_per_day', 500), 'decay' => 86400],
        ];

        $wait = 0;
        foreach ($limits as $l) {
            if (RateLimiter::increment($l['key'], $l['decay']) > $l['max']) {
                $wait = max($wait, RateLimiter::availableIn($l['key']) ?: $l['decay']);
            }
        }
        if ($wait > 0) {
            throw AiDraftException::throttled($wait);
        }
    }

    private function limit(string $configKey, int $default): int
    {
        $value = (int) config($configKey);

        return $value > 0 ? $value : $default;
    }

    /** The model name echoed in `usage` comes from the provider response: plain id characters only, capped. */
    private function safeModel(string $model): string
    {
        $model = substr((string) preg_replace('/[^A-Za-z0-9._:\/-]/', '', $model), 0, 64);

        return $model !== '' ? $model : substr((string) preg_replace('/[^A-Za-z0-9._:\/-]/', '', (string) config('ai_draft.anthropic.model')), 0, 64);
    }

    private function logCall(string $kind, User $user, bool $hadImage, string $status, ?AiDraftCompletion $c, int $started, ?AiDraftException $failure = null): void
    {
        $context = [
            'model' => $c !== null ? $this->safeModel($c->model) : (self::usesMock() ? 'mock' : $this->safeModel('')),
            'duration_ms' => (int) round((hrtime(true) - $started) / 1_000_000),
            'status' => $status,
            'input_tokens' => $c?->inputTokens,
            'output_tokens' => $c?->outputTokens,
            'kind' => $kind,
            'user_id' => $user->id,
            'had_image' => $hadImage,
            // Provider HTTP status and its short error.type token only; never a body or message.
            'http_status' => $failure?->httpStatus ?? $c?->httpStatus,
            'error_type' => $failure?->providerErrorType,
        ];

        $status === 'ok' ? Log::info('ai_draft', $context) : Log::warning('ai_draft', $context);
    }
}
