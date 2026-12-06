<?php

namespace App\Services;

use App\Models\Course;
use App\Models\ProgramEvaluationInvitation;
use App\Models\ProgramEvaluationResponse;
use App\Models\User;
use App\Support\ProgramEvaluationQuestions;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The PUBLIC side of the post-program evaluation: what the link opens and what it accepts. The only credential is the token of the
 * emailed link; only its SHA-256 is stored, so the lookup is by hash (an unknown token and a wrong one are indistinguishable).
 *
 * Answers are validated against the invitation's own questions_snapshot, never against the current template.
 *
 * `state` of an invitation, in the order it is judged: answered (stored for good, whatever happens to the program afterwards) ->
 * expired -> unavailable -> open -> (a link nobody issued) invalid. UNAVAILABLE means the program was cancelled, deleted or is
 * unpublished RIGHT NOW: an unanswered invitation does not work while that lasts (inspect shows no questions, submit writes nothing);
 * nothing is deleted, so republishing the program makes the same link work again until it expires.
 * NOT_ELIGIBLE (round 4): the invitee no longer qualifies RIGHT NOW (ProgramEvaluationService::stillQualifies: no present / late row left,
 * or only ended registrations), e.g. a manager corrected the attendance after the invitation went out. Judged after unavailable, before
 * open: inspect shows no questions, submit writes nothing (403 NOT_ELIGIBLE).
 */
class ProgramEvaluationAnswerService
{
    public const OPEN     = 'open';
    public const ANSWERED = 'answered';
    public const EXPIRED  = 'expired';
    public const INVALID  = 'invalid';
    public const UNAVAILABLE = 'unavailable';
    public const NOT_ELIGIBLE = 'not_eligible';

    public const NOT_ELIGIBLE_MESSAGE_AR = 'هذا التقييم متاح لمن سُجّل حضوره في البرنامج فقط.';

    public const UNAVAILABLE_MESSAGE_AR = 'هذا التقييم غير متاح حاليًا لأن البرنامج أُلغي أو أُوقف. إن أُعيد نشر البرنامج يعمل الرابط نفسه من جديد حتى تنتهي صلاحيته.';

    public const DEFAULT_TEXT_LIMIT = 2000;

    public function find(string $token): ?ProgramEvaluationInvitation
    {
        $token = trim($token);
        if ($token === '' || strlen($token) > 200) {
            return null;
        }

        return ProgramEvaluationInvitation::query()->where('token_hash', ProgramEvaluationInvitation::hashToken($token))->first();
    }

    public function stateOf(?ProgramEvaluationInvitation $invitation): string
    {
        if ($invitation === null) {
            return self::INVALID;
        }
        if ($invitation->answered_at !== null) {
            return self::ANSWERED;
        }
        if ($invitation->expires_at !== null && $invitation->expires_at->lessThanOrEqualTo(now())) {
            return self::EXPIRED;
        }
        $course = Course::withTrashed()->find($invitation->course_id);
        if (ProgramEvaluationService::unavailableReason($course) !== null) {
            return self::UNAVAILABLE;
        }

        $user = User::query()->find($invitation->user_id);
        if ($user === null || ! app(ProgramEvaluationService::class)->stillQualifies($course, $user)) {
            return self::NOT_ELIGIBLE;
        }

        return self::OPEN;
    }

    /**
     * The payload of the evaluation page. Questions only while the link is open; nothing about anyone else, ever.
     *
     * @return array<string, mixed>
     */
    public function inspect(string $token): array
    {
        $invitation = $this->find($token);
        $state      = $this->stateOf($invitation);

        if ($invitation === null) {
            return ['state' => $state, 'code' => strtoupper($state), 'program' => null, 'questions' => []];
        }

        $course = Course::withTrashed()->find($invitation->course_id);

        return [
            'state'     => $state,
            'code'      => $state === self::OPEN ? null : strtoupper($state),
            'program'   => $course ? ['title' => (string) $course->title, 'kind' => ProgramEvaluationService::kindOf($course)] : null,
            'questions' => $state === self::OPEN ? $this->publicQuestions($invitation) : [],
        ] + ($state === self::UNAVAILABLE ? ['message_ar' => self::UNAVAILABLE_MESSAGE_AR] : [])
          + ($state === self::NOT_ELIGIBLE ? ['message_ar' => self::NOT_ELIGIBLE_MESSAGE_AR] : []);
    }

    /**
     * Validate and store the single response.
     *
     * @param  array<string, mixed>  $answers
     * @return array{status: 'created'|'invalid'|'answered'|'expired'|'unavailable'|'not_eligible'|'rejected', errors?: array<string, list<string>>}
     */
    public function submit(string $token, array $answers): array
    {
        $invitation = $this->find($token);
        $state      = $this->stateOf($invitation);
        if ($state !== self::OPEN) {
            return ['status' => $state];
        }

        $validated = $this->validateAnswers($this->questionsOf($invitation), $answers);
        if ($validated['errors'] !== []) {
            return ['status' => 'rejected', 'errors' => $validated['errors']];
        }

        try {
            return DB::transaction(function () use ($invitation, $validated) {
                // the row is locked and re-read: two submits racing each other cannot both pass the «not answered» check
                $locked = ProgramEvaluationInvitation::query()->whereKey($invitation->id)->lockForUpdate()->first();
                $state  = $this->stateOf($locked);
                if ($state !== self::OPEN) {
                    return ['status' => $state];
                }

                ProgramEvaluationResponse::query()->create([
                    'invitation_id' => $locked->id,
                    'answers'       => $validated['answers'],
                    'submitted_at'  => now(),
                ]);
                $locked->forceFill(['answered_at' => now()])->save();

                return ['status' => 'created'];
            });
        } catch (QueryException $e) {
            // UNIQUE invitation_id: the other submit won
            if ((string) $e->getCode() === '23000' || str_contains($e->getMessage(), 'UNIQUE') || str_contains($e->getMessage(), 'Duplicate entry')) {
                return ['status' => self::ANSWERED];
            }
            throw $e;
        }
    }

    /**
     * @param  list<array<string, mixed>>  $questions
     * @param  array<string, mixed>  $answers
     * @return array{answers: array<string, mixed>, errors: array<string, list<string>>}
     */
    public function validateAnswers(array $questions, array $answers): array
    {
        $clean  = [];
        $errors = [];

        foreach ($questions as $q) {
            $key      = (string) ($q['key'] ?? '');
            $type     = (string) ($q['type'] ?? '');
            $required = (bool) ($q['required'] ?? false);
            $label    = (string) ($q['label_ar'] ?? $key);
            $present  = array_key_exists($key, $answers) && $answers[$key] !== null && $answers[$key] !== '';
            $value    = $present ? $answers[$key] : null;

            if (! $present) {
                if ($required) {
                    $errors[$key] = ['هذا السؤال مطلوب: '.$label];
                }

                continue;
            }

            switch ($type) {
                case 'rating':
                    $min = (int) ($q['min'] ?? 1);
                    $max = (int) ($q['max'] ?? 5);
                    $int = is_int($value) ? $value : (is_string($value) && preg_match('/^\d{1,2}$/', $value) === 1 ? (int) $value : null);
                    if ($int === null || $int < $min || $int > $max) {
                        $errors[$key] = ["التقييم يجب أن يكون رقمًا صحيحًا من {$min} إلى {$max}"];
                    } else {
                        $clean[$key] = $int;
                    }
                    break;

                case 'choice':
                    $options = array_map('strval', (array) ($q['options'] ?? []));
                    if (! is_string($value) || ! in_array($value, $options, true)) {
                        $errors[$key] = ['اختر إحدى الإجابات المتاحة'];
                    } else {
                        $clean[$key] = $value;
                    }
                    break;

                case 'boolean':
                    $bool = match (true) {
                        is_bool($value)                                  => $value,
                        $value === 1 || $value === '1' || $value === 'true'  => true,
                        $value === 0 || $value === '0' || $value === 'false' => false,
                        default                                          => null,
                    };
                    if ($bool === null) {
                        $errors[$key] = ['اختر نعم أو لا'];
                    } else {
                        $clean[$key] = $bool;
                    }
                    break;

                case 'text':
                    $limit = max(1, (int) ($q['max_length'] ?? self::DEFAULT_TEXT_LIMIT));
                    if (! is_string($value)) {
                        $errors[$key] = ['الإجابة يجب أن تكون نصًا'];
                        break;
                    }
                    $text = trim($value);
                    if ($text === '') {
                        if ($required) {
                            $errors[$key] = ['هذا السؤال مطلوب: '.$label];
                        }
                    } elseif (mb_strlen($text) > $limit) {
                        $errors[$key] = ["الإجابة طويلة جدًا (الحد الأقصى {$limit} حرفًا)"];
                    } else {
                        $clean[$key] = $text;
                    }
                    break;

                default:
                    break;   // an unknown question type is never accepted nor stored
            }
        }

        return ['answers' => $clean, 'errors' => $errors];
    }

    /** @return list<array<string, mixed>> */
    private function questionsOf(ProgramEvaluationInvitation $invitation): array
    {
        $questions = $invitation->questions_snapshot;

        return is_array($questions) && $questions !== [] ? array_values($questions) : ProgramEvaluationQuestions::forKind('course');
    }

    /** @return list<array<string, mixed>> */
    private function publicQuestions(ProgramEvaluationInvitation $invitation): array
    {
        return array_map(function (array $q) {
            $out = [
                'key'      => (string) $q['key'],
                'type'     => (string) $q['type'],
                'label_ar' => (string) ($q['label_ar'] ?? $q['key']),
                'required' => (bool) ($q['required'] ?? false),
            ];
            foreach (['options', 'min', 'max', 'max_length'] as $extra) {
                if (isset($q[$extra])) {
                    $out[$extra] = $q[$extra];
                }
            }

            return $out;
        }, $this->questionsOf($invitation));
    }
}
