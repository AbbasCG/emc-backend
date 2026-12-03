<?php

namespace App\Services\AiDraft;

/**
 * One model call. Swappable: tests fake the HTTP layer under AnthropicDraftProvider, local demos bind MockDraftProvider.
 */
interface AiDraftProvider
{
    /**
     * @param  string  $kind  ticket|task (only the offline mock needs it)
     * @param  string  $system  the fixed system prompt
     * @param  array<int, array<string, mixed>>  $content  user content blocks (image block first when there is one, then the text block)
     * @throws AiDraftException  UNAVAILABLE / TIMEOUT only; the provider's own error text is never carried
     */
    public function complete(string $kind, string $system, array $content, int $maxTokens): AiDraftCompletion;
}
