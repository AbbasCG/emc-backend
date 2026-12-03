<?php

namespace App\Services\AiDraft;

/**
 * Offline stand-in (AI_DRAFT_PROVIDER=mock, or no key in local/testing): a deterministic draft built from the user's own words,
 * no network call. It returns model TEXT (JSON) like the real provider, so the same parser / normaliser path runs.
 */
class MockDraftProvider implements AiDraftProvider
{
    public function complete(string $kind, string $system, array $content, int $maxTokens): AiDraftCompletion
    {
        $text = '';
        $hasImage = false;
        foreach ($content as $block) {
            if (($block['type'] ?? null) === 'image') {
                $hasImage = true;
            }
            if (($block['type'] ?? null) === 'text' && preg_match('#<user_text>\s*(.*?)\s*</user_text>#su', (string) $block['text'], $m)) {
                $text = $m[1];
            }
        }

        $oneLine = trim((string) preg_replace('/\s+/u', ' ', $text));
        $title = mb_substr($oneLine, 0, 60);
        $notes = ['هذه صياغة تجريبية (وضع المحاكاة) ولم يُرسل أي شيء إلى مزوّد خارجي.'];
        if ($hasImage) {
            $notes[] = 'الصورة المرفقة لم تُحلَّل في وضع المحاكاة.';
        }

        $draft = $kind === 'task'
            ? [
                'title' => $title,
                'requirement' => $oneLine,
                'deliverables' => 'يُحدَّد المخرَج المطلوب بعد مراجعة النص.',
                'acceptance_criteria' => ['يتحقق ما ورد في وصف المهمة.'],
            ]
            : [
                'title' => $title,
                'problem_description' => $oneLine,
                'expected_behavior' => 'أن يعمل الأمر كما هو متوقع.',
                'acceptance_criteria' => ['لا تظهر المشكلة الموصوفة بعد المعالجة.'],
                'steps_to_reproduce' => null,
            ];

        return new AiDraftCompletion(
            text: json_encode(['draft' => $draft, 'needs_confirmation' => $notes], JSON_UNESCAPED_UNICODE),
            model: 'mock',
            inputTokens: (int) ceil(mb_strlen($oneLine) / 3) + ($hasImage ? 800 : 0) + 250,
            outputTokens: (int) ceil(mb_strlen($oneLine) / 2) + 120,
            stopReason: 'end_turn',
        );
    }
}
