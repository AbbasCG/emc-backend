<?php

namespace App\Services\AiDraft;

/** What a provider call returned: the model text and the billing counters. */
final class AiDraftCompletion
{
    public function __construct(
        public readonly string $text,
        public readonly string $model,
        public readonly int $inputTokens,
        public readonly int $outputTokens,
        /** end_turn | max_tokens | refusal | ... (as the provider reported it) */
        public readonly ?string $stopReason = null,
        public readonly ?int $httpStatus = null,
    ) {}
}
