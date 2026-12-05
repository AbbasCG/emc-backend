<?php

namespace App\Services\ProgramDetails;

use App\Models\Course;
use App\Models\ProgramEvaluationInvitation;
use App\Models\ProgramEvaluationResponse;
use App\Models\ProgramEvaluationTemplate;

/**
 * GET /api/admin/programs/{course}/evaluations: the results of the post-program evaluation.
 *
 * Every question is read from the invitation's OWN frozen `questions_snapshot` (what that participant was actually asked), so a later
 * template version never rewrites the meaning of an old answer. Answers are aggregated per question key; free-text answers come back as
 * `comments` carrying NO name, e-mail or any id of the author. READ-ONLY.
 */
final class ProgramEvaluationResultsService
{
    /** Newest comments returned in one response (the total is reported beside it). */
    public const COMMENTS_LIMIT = 500;

    /** Free-text comments are shown only from this many responses on: with fewer, a comment (and its day) points at one person. */
    public const MIN_RESPONSES_FOR_COMMENTS = 3;

    /** @return array<string, mixed> */
    public function results(Course $course): array
    {
        $invitations = ProgramEvaluationInvitation::query()
            ->where('course_id', $course->id)
            ->with(['template:id,version'])
            ->get(['id', 'template_id', 'questions_snapshot', 'sent_at', 'expires_at', 'answered_at', 'created_at']);

        $responses = $invitations->isEmpty() ? collect() : ProgramEvaluationResponse::query()
            ->whereIn('invitation_id', $invitations->pluck('id'))
            ->orderByDesc('submitted_at')->orderByDesc('id')
            ->get(['invitation_id', 'answers', 'submitted_at'])
            ->keyBy('invitation_id');

        $invited   = $invitations->count();
        $answered  = $responses->count();
        $open      = $invitations->filter(fn (ProgramEvaluationInvitation $i) => ! $responses->has($i->id) && ($i->expires_at === null || $i->expires_at->isFuture()))->count();

        // question definitions: newest invitation first, so the label shown is the one most recently asked
        $questions = [];
        foreach ($invitations->sortByDesc('id') as $invitation) {
            foreach ((array) $invitation->questions_snapshot as $q) {
                if (is_array($q) && isset($q['key']) && ! isset($questions[$q['key']])) {
                    $questions[$q['key']] = $q;
                }
            }
        }

        $acc = [];
        $comments = [];
        foreach ($invitations as $invitation) {
            $response = $responses->get($invitation->id);
            if (! $response) {
                continue;
            }
            $answers = (array) $response->answers;
            foreach ((array) $invitation->questions_snapshot as $q) {
                if (! is_array($q) || ! isset($q['key'])) {
                    continue;
                }
                $key = (string) $q['key'];
                if (! array_key_exists($key, $answers)) {
                    continue;
                }
                $value = $answers[$key];
                $type  = (string) ($q['type'] ?? '');

                if ($type === 'rating') {
                    $n = is_numeric($value) ? (int) $value : 0;
                    if ($n >= 1 && $n <= 5) {
                        $acc[$key]['ratings'][] = $n;
                    }
                } elseif ($type === 'choice') {
                    if (is_string($value) && $value !== '') {
                        $acc[$key]['choices'][$value] = ($acc[$key]['choices'][$value] ?? 0) + 1;
                    }
                } elseif ($type === 'boolean') {
                    if (is_bool($value) || in_array($value, [0, 1, '0', '1', 'true', 'false'], true)) {
                        $yes = $value === true || $value === 1 || $value === '1' || $value === 'true';
                        $acc[$key][$yes ? 'yes' : 'no'] = ($acc[$key][$yes ? 'yes' : 'no'] ?? 0) + 1;
                    }
                } elseif ($type === 'text') {
                    $text = is_string($value) ? trim($value) : '';
                    if ($text !== '') {
                        $acc[$key]['texts'] = ($acc[$key]['texts'] ?? 0) + 1;
                        $comments[] = [
                            'key'          => $key,
                            'label_ar'     => (string) ($q['label_ar'] ?? $key),
                            'text'         => $text,
                            'submitted_at' => $response->submitted_at,
                        ];
                    }
                }
            }
        }

        usort($comments, fn (array $a, array $b) => $b['submitted_at'] <=> $a['submitted_at']);
        $commentsTotal  = count($comments);
        $commentsHidden = $commentsTotal > 0 && $answered < self::MIN_RESPONSES_FOR_COMMENTS;
        // anonymity: nothing below the threshold, and the instant is rounded to its DAY so a comment cannot be tied to a mail or a click
        $comments = $commentsHidden ? [] : array_map(fn (array $c) => [
            'key'          => $c['key'],
            'label_ar'     => $c['label_ar'],
            'text'         => $c['text'],
            'submitted_at' => $c['submitted_at']?->clone()->utc()->startOfDay()->toIso8601ZuluString(),
        ], array_slice($comments, 0, self::COMMENTS_LIMIT));

        $perQuestion = [];
        foreach ($questions as $key => $q) {
            $perQuestion[] = $this->questionResult($q, $acc[$key] ?? []);
        }

        return [
            'sent'             => $invited > 0,
            'invited'          => $invited,
            'responses'        => $answered,
            'response_rate'    => $invited > 0 ? round($answered / $invited * 100, 1) : 0.0,
            'template_version' => $this->templateVersion($course, $invitations),
            'per_question'     => $perQuestion,
            'comments'         => $comments,
            'comments_total'   => $commentsTotal,
            'comments_hidden'  => $commentsHidden,
            'comments_min_responses' => self::MIN_RESPONSES_FOR_COMMENTS,
            // nobody is left who can still answer: every invitation is answered or has expired
            'completed'        => $invited > 0 && $open === 0,
        ];
    }

    /**
     * @param  array<string, mixed>  $q
     * @param  array<string, mixed>  $acc
     * @return array<string, mixed>
     */
    private function questionResult(array $q, array $acc): array
    {
        $type = (string) ($q['type'] ?? '');
        $out  = ['key' => (string) $q['key'], 'label_ar' => (string) ($q['label_ar'] ?? $q['key']), 'type' => $type];

        if ($type === 'rating') {
            $ratings = $acc['ratings'] ?? [];
            $dist = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
            foreach ($ratings as $n) {
                $dist[$n]++;
            }
            $out['answered']     = count($ratings);
            $out['avg']          = $ratings === [] ? null : round(array_sum($ratings) / count($ratings), 2);
            $out['distribution'] = $dist;
        } elseif ($type === 'choice') {
            $counts = [];
            foreach ((array) ($q['options'] ?? []) as $option) {
                $counts[(string) $option] = 0;
            }
            foreach ((array) ($acc['choices'] ?? []) as $option => $n) {
                $counts[(string) $option] = $n;
            }
            $out['answered'] = array_sum($counts);
            $out['counts']   = $counts;
        } elseif ($type === 'boolean') {
            $out['yes']      = (int) ($acc['yes'] ?? 0);
            $out['no']       = (int) ($acc['no'] ?? 0);
            $out['answered'] = $out['yes'] + $out['no'];
        } else {
            $out['answered'] = (int) ($acc['texts'] ?? 0);
        }

        return $out;
    }

    /** The template version of the newest invitation; with none sent yet, the version that would be used now. */
    private function templateVersion(Course $course, $invitations): ?int
    {
        $latest = $invitations->sortByDesc('id')->first(fn (ProgramEvaluationInvitation $i) => $i->template !== null);
        if ($latest) {
            return (int) $latest->template->version;
        }

        return ProgramEvaluationTemplate::current(ProgramOverviewService::kind($course))?->version;
    }
}
