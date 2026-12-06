<?php

namespace App\Services;

use App\Exceptions\ScheduleTimeException;
use App\Models\Course;
use App\Models\CourseSession;
use App\Support\AmsterdamWallClock;
use App\Support\CourseDisplay;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * «هل جدول هذا البرنامج صالح؟» — answers with an Arabic REASON (or null), never rewrites anything.
 *
 * Legacy schedules can be invalid (an end before the start, a workshop spread over two days, a time that does not exist on the day
 * clocks change). Those rows are NEVER fixed silently when an unrelated field is saved: the rules are enforced when schedule fields
 * are part of the request, and when an ACTION needs a valid schedule (publish, confirm the schedule, create an occurrence). This class
 * is that second check; the first one lives in AdminCourseController::applyOneSessionSchedule.
 *
 * `$requireComplete = false` (publish): an EMPTY schedule is not «invalid» (next cohort pending), only a contradictory one is.
 * `$requireComplete = true` (confirm): the schedule must exist and be usable.
 */
class ProgramScheduleValidator
{
    /** The Arabic reason this course's schedule is unusable, or null when it is fine. */
    public function reasonFor(Course $course, bool $requireComplete = false): ?string
    {
        if (CourseDisplay::isOneSession($course->program_type, $course->session_format)) {
            return self::oneSessionProblem(
                $course->start_date?->format('Y-m-d'),
                $course->start_time,
                $course->end_date?->format('Y-m-d'),
                $course->end_time,
                $requireComplete,
            );
        }

        $prefix   = 'جدول هذه الدورة غير صالح: ';
        $sessions = CourseSession::query()->where('course_id', $course->id)->where('status', '!=', 'cancelled')->orderBy('start_at')->get();
        if ($sessions->isEmpty()) {
            return $requireComplete ? $prefix.'لا توجد لقاءات في جدول الدورة' : null;
        }
        foreach ($sessions as $session) {
            $problem = $this->sessionProblem($session, $requireComplete);
            if ($problem !== null) {
                return $prefix.'اللقاء «'.($session->title ?: '#'.$session->id).'»: '.$problem;
            }
        }

        return null;
    }

    /** @throws ValidationException  422 on the `schedule` key with the reason */
    public function assertValid(Course $course, bool $requireComplete = false): void
    {
        $reason = $this->reasonFor($course, $requireComplete);
        if ($reason !== null) {
            throw ValidationException::withMessages(['schedule' => [$reason]]);
        }
    }

    /** The reason one curriculum session of a course cannot be a meeting, or null. */
    public function sessionProblem(CourseSession $session, bool $requireComplete = true): ?string
    {
        if ($session->start_at === null) {
            return $requireComplete ? 'موعد البداية غير محدد' : null;
        }
        if ($session->end_at === null) {
            return $requireComplete ? 'موعد النهاية غير محدد' : null;
        }
        if ($session->end_at->lte($session->start_at)) {
            return $session->end_at->lt($session->start_at) ? 'وقت الانتهاء يسبق وقت البداية' : 'وقت الانتهاء يساوي وقت البداية';
        }

        return null;
    }

    /**
     * The one-session (workshop) rules on plain values, so a request can be checked BEFORE it is saved.
     *
     * @param  string|null  $startDate  Y-m-d
     * @param  string|null  $startTime  H:i (or H:i:s)
     * @param  string|null  $endDate    Y-m-d
     * @param  string|null  $endTime    H:i (or H:i:s)
     */
    public static function oneSessionProblem(?string $startDate, ?string $startTime, ?string $endDate, ?string $endTime, bool $requireComplete): ?string
    {
        $prefix = 'جدول هذه الورشة غير صالح: ';
        $hm     = static fn (?string $v): ?string => ($v === null || trim($v) === '') ? null : substr(trim($v), 0, 5);
        $startTime = $hm($startTime);
        $endTime   = $hm($endTime);

        if ($requireComplete) {
            if ($startDate === null || $startDate === '') {
                return $prefix.'تاريخ الورشة غير محدد';
            }
            if ($startTime === null) {
                return $prefix.'وقت بداية الورشة غير محدد';
            }
            if ($endTime === null) {
                return $prefix.'وقت نهاية الورشة غير محدد';
            }
        }

        if ($startDate !== null && $startDate !== '' && $endDate !== null && $endDate !== '' && $endDate !== $startDate) {
            return $prefix.'الورشة تمتد على أكثر من يوم؛ يجب أن تبدأ وتنتهي في اليوم نفسه';
        }
        if ($startTime !== null && $endTime !== null && $endTime <= $startTime) {
            return $prefix.($endTime < $startTime ? 'وقت الانتهاء يسبق وقت البداية' : 'وقت الانتهاء يساوي وقت البداية');
        }

        if ($startDate !== null && $startDate !== '') {
            foreach ([['وقت البداية', $startTime], ['وقت الانتهاء', $endTime]] as [$what, $time]) {
                if ($time === null) {
                    continue;
                }
                try {
                    AmsterdamWallClock::toUtc(CarbonImmutable::parse($startDate)->format('Y-m-d'), $time);
                } catch (ScheduleTimeException $e) {
                    return $prefix.$what.': '.$e->getMessage();
                }
            }
        }

        return null;
    }
}
