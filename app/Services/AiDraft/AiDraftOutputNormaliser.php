<?php

namespace App\Services\AiDraft;

/**
 * Turns the model's raw text into the ONLY shape the API returns. The model's output is untrusted: it is decoded strictly,
 * checked key by key, stripped of invisible characters and HTML-like tags (plain text only) and capped in length. Unknown keys (anything an injected instruction might
 * have asked for: priority, assignee, status, ...) are dropped, never passed on.
 */
class AiDraftOutputNormaliser
{
    private const MAX_TITLE = 200;

    private const MAX_BODY = 4000;

    private const MAX_ITEM = 400;

    private const MAX_LIST = 12;

    /**
     * key => kind of value. "s!" required non-empty string; "s" optional string (missing / null => ''); "l" optional list of strings
     * (missing / null => []); "l?" optional list (missing / null / empty => null). A present value of the wrong type is invalid.
     *
     * @var array<string, array<string, string>>
     */
    private const SHAPES = [
        'ticket' => ['title' => 's!', 'problem_description' => 's!', 'expected_behavior' => 's', 'acceptance_criteria' => 'l', 'steps_to_reproduce' => 'l?'],
        'task' => ['title' => 's!', 'requirement' => 's!', 'deliverables' => 's', 'acceptance_criteria' => 'l'],
    ];

    /**
     * @return array{draft: array<string, mixed>, needs_confirmation: array<int, string>}
     * @throws AiDraftException  INVALID_OUTPUT when the text is not a well-formed draft of this kind
     */
    public function normalise(string $kind, string $raw): array
    {
        $data = $this->decode($raw);
        $shape = self::SHAPES[$kind] ?? null;
        if ($shape === null || ! isset($data['draft']) || ! is_array($data['draft'])) {
            throw AiDraftException::invalidOutput();
        }

        $draft = [];
        foreach ($shape as $key => $type) {
            $value = $data['draft'][$key] ?? null;
            switch ($type) {
                case 's!':
                case 's':
                    if ($value === null && $type === 's') {
                        $draft[$key] = '';
                        break;
                    }
                    if (! is_string($value)) {
                        throw AiDraftException::invalidOutput();
                    }
                    $clean = $this->clean($value, $key === 'title' ? self::MAX_TITLE : self::MAX_BODY, $key !== 'title');
                    if ($type === 's!' && $clean === '') {
                        throw AiDraftException::invalidOutput();
                    }
                    $draft[$key] = $clean;
                    break;
                case 'l':
                case 'l?':
                    if ($value === null) {
                        $draft[$key] = $type === 'l' ? [] : null;
                        break;
                    }
                    if (! is_array($value) || ! array_is_list($value)) {
                        throw AiDraftException::invalidOutput();
                    }
                    $draft[$key] = $this->cleanList($value);
                    // An empty steps list means "none supplied": null, as the contract says.
                    if ($type === 'l?' && $draft[$key] === []) {
                        $draft[$key] = null;
                    }
                    break;
            }
        }

        $notes = $data['needs_confirmation'] ?? [];
        $notes = is_array($notes) && array_is_list($notes) ? $this->cleanList($notes) : [];

        return ['draft' => $draft, 'needs_confirmation' => $notes];
    }

    /** @return array<string, mixed> */
    private function decode(string $raw): array
    {
        $raw = trim($raw);
        // Tolerate one markdown fence around the JSON; nothing else.
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/su', $raw, $m)) {
            $raw = $m[1];
        }

        $data = json_decode($raw, true, 8);
        if (! is_array($data) || array_is_list($data)) {
            throw AiDraftException::invalidOutput();
        }

        return $data;
    }

    /** @param array<int, mixed> $items */
    private function cleanList(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            if (! is_string($item)) {
                continue;
            }
            $s = $this->clean($item, self::MAX_ITEM, false);
            if ($s !== '') {
                $out[] = $s;
            }
            if (count($out) >= self::MAX_LIST) {
                break;
            }
        }

        return $out;
    }

    private function clean(string $value, int $max, bool $keepNewlines): string
    {
        $value = AiDraftText::clean(AiDraftText::stripTags(AiDraftText::clean($value, $keepNewlines)), $keepNewlines);

        return mb_strlen($value) > $max ? rtrim(mb_substr($value, 0, $max)) : $value;
    }
}
