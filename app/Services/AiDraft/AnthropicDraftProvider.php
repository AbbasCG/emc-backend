<?php

namespace App\Services\AiDraft;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Anthropic Messages API over Laravel's HTTP client. One attempt only (no ->retry(): a retry could bill the same draft twice),
 * a hard timeout, the key read from config alone. Whatever the provider answers on failure is discarded, never forwarded or logged.
 */
class AnthropicDraftProvider implements AiDraftProvider
{
    public function complete(string $kind, string $system, array $content, int $maxTokens): AiDraftCompletion
    {
        $cfg = (array) config('ai_draft.anthropic');
        $key = (string) ($cfg['api_key'] ?? '');
        $base = AiDraftService::baseUrl();
        if ($key === '' || $base === null) {
            throw AiDraftException::unavailable();
        }

        $payload = [
            'model' => (string) $cfg['model'],
            'max_tokens' => $maxTokens,
            'system' => $system,
            'messages' => [['role' => 'user', 'content' => $content]],
            // temperature / top_p / top_k are deliberately absent: the current API version rejects them.
        ];
        if (($cfg['thinking'] ?? '') === 'disabled') {
            $payload['thinking'] = ['type' => 'disabled'];
        }

        $timeout = max(1, (int) config('ai_draft.timeout'));

        try {
            $response = Http::withHeaders([
                'x-api-key' => $key,
                'anthropic-version' => (string) $cfg['version'],
            ])
                ->acceptJson()
                ->withoutRedirecting()
                ->asJson()
                ->connectTimeout(min(5, $timeout))
                ->timeout($timeout)
                ->post($base . '/v1/messages', $payload);
        } catch (ConnectionException $e) {
            // cURL error 28 = operation / connection timed out. The message is only inspected here, never stored or returned.
            $timedOut = str_contains($e->getMessage(), 'cURL error 28') || stripos($e->getMessage(), 'timed out') !== false;
            throw $timedOut ? AiDraftException::timeout() : AiDraftException::unavailable();
        } catch (Throwable) {
            throw AiDraftException::unavailable();
        }

        if (! $response->successful()) {
            // Only the status and the short error.type token go to the log; the body (message, request id, anything) is dropped here.
            $type = $response->json('error.type');
            $type = is_string($type) && preg_match('/^[a-z_]{1,40}$/', $type) ? $type : null;
            throw AiDraftException::unavailable($response->status(), $type);
        }

        $json = $response->json();
        if (! is_array($json) || ! isset($json['content']) || ! is_array($json['content'])) {
            throw AiDraftException::invalidOutput();
        }

        // Only `text` blocks form the answer (a thinking block, if the model emitted one, is not part of it).
        $text = '';
        foreach ($json['content'] as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $text .= $block['text'];
            }
        }

        return new AiDraftCompletion(
            text: $text,
            model: is_string($json['model'] ?? null) ? $json['model'] : (string) $cfg['model'],
            inputTokens: max(0, (int) ($json['usage']['input_tokens'] ?? 0)),
            outputTokens: max(0, (int) ($json['usage']['output_tokens'] ?? 0)),
            stopReason: is_string($json['stop_reason'] ?? null) ? $json['stop_reason'] : null,
            httpStatus: $response->status(),
        );
    }
}
