<?php

namespace App\Console\Commands;

use App\Mail\SessionReminderMail;
use App\Models\ClassGroupStudent;
use App\Models\CourseSession;
use App\Models\LmsSession;
use App\Models\NotificationLog;
use App\Models\Registration;
use App\Models\User;
use App\Services\EmailService;
use App\Support\ProgramAccess;
use App\Support\ProgramLinks;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class SendSessionRemindersCommand extends Command
{
    protected $signature   = 'emc:send-session-reminders';
    protected $description = 'Send 24h and 1h session reminder emails for CourseSession and LmsSession';

    public function handle(): int
    {
        $now = Carbon::now();

        // Window definitions: [label, hoursAhead, lower_offset_minutes, upper_offset_minutes]
        $windows = [
            ['24h', 24, -30, 30],
            ['1h',   1, -15, 15],
        ];

        $sent = 0;

        foreach ($windows as [$windowKey, $hoursAhead, $lowerOffset, $upperOffset]) {
            $windowStart = $now->copy()->addHours($hoursAhead)->addMinutes($lowerOffset);
            $windowEnd   = $now->copy()->addHours($hoursAhead)->addMinutes($upperOffset);

            // ── CourseSession ─────────────────────────────────────────────────
            $courseSessions = CourseSession::whereBetween('start_at', [$windowStart, $windowEnd])
                ->whereNotNull('start_at')
                ->with(['course'])
                ->get();

            foreach ($courseSessions as $session) {
                if (!$session->course) {
                    continue;
                }

                if (in_array($session->status, ['cancelled', 'archived'], true) || $session->is_visible === false) {   // a hidden session is not the learners' to be reminded of
                    continue;
                }

                $students = $this->enrolledStudents((int) $session->course_id, $session->class_group_id !== null ? (int) $session->class_group_id : null);
                $startsAt = $session->start_at?->format('Y-m-d H:i');
                // a meeting with an EMC join path is reached through its EMC page (the external link is only released by «انضمام»);
                // a session the journey could not link keeps sending its own link, as before
                $joinPage = ProgramAccess::concealsCourseSessionLink(null, (int) $session->course_id, (int) $session->id)
                    ? ProgramLinks::joinPageUrl($session->course, ProgramLinks::occurrenceCodes('course_session', [$session->id])[(int) $session->id] ?? null)
                    : $session->meeting_link;

                foreach ($students as $student) {
                    if ($this->alreadySent($student->email, $session->id, 'course_session', $windowKey)) {
                        continue;
                    }

                    EmailService::dispatch(
                        'session_reminder',
                        $student->email,
                        $student->name,
                        $student->id,
                        new SessionReminderMail(
                            $student->name,
                            $session->title,
                            $session->course->title ?? '',
                            $startsAt ?? '',
                            $joinPage,
                            $hoursAhead
                        ),
                        "تذكير بجلستك: {$session->title}",
                        ['session_id' => $session->id, 'session_type' => 'course_session', 'window' => $windowKey]
                    );
                    $sent++;
                }
            }

            // ── LmsSession ────────────────────────────────────────────────────
            $lmsSessions = LmsSession::with(['course'])
                ->get()
                ->filter(function (LmsSession $s) use ($windowStart, $windowEnd) {
                    if (!$s->session_date || !$s->start_time) {
                        return false;
                    }
                    try {
                        $dt = Carbon::parse($s->session_date->format('Y-m-d') . ' ' . $s->start_time);
                        return $dt->between($windowStart, $windowEnd);
                    } catch (\Throwable) {
                        return false;
                    }
                });

            foreach ($lmsSessions as $session) {
                $courseId = $session->course_id ?? $session->workshop?->course_id;
                if (!$courseId) {
                    continue;
                }

                if (in_array($session->status, ['cancelled', 'archived'], true)) {
                    continue;
                }

                $joinCourse = ProgramAccess::courseOfLmsSession($session);
                if ($joinCourse === null) {
                    continue;
                }

                $students = $this->enrolledStudents((int) $courseId, $session->class_group_id !== null ? (int) $session->class_group_id : null);
                $startsAt = $session->session_date->format('Y-m-d') . ' ' . $session->start_time;
                $joinPage = ProgramAccess::concealsLmsSessionLink(null, $session)
                    ? ProgramLinks::joinPageUrl($joinCourse, ProgramLinks::occurrenceCodes('lms_session', [$session->id])[(int) $session->id] ?? null)
                    : $session->meeting_url;

                foreach ($students as $student) {
                    if ($this->alreadySent($student->email, $session->id, 'lms_session', $windowKey)) {
                        continue;
                    }

                    EmailService::dispatch(
                        'session_reminder',
                        $student->email,
                        $student->name,
                        $student->id,
                        new SessionReminderMail(
                            $student->name,
                            $session->title,
                            $session->course?->title ?? '',
                            $startsAt,
                            $joinPage,
                            $hoursAhead
                        ),
                        "تذكير بجلستك: {$session->title}",
                        ['session_id' => $session->id, 'session_type' => 'lms_session', 'window' => $windowKey]
                    );
                    $sent++;
                }
            }
        }

        $this->info("Session reminder emails dispatched: {$sent}");
        return self::SUCCESS;
    }

    /**
     * The accounts that hold an enrollment granting access (the platform's one definition, RegistrationStatus::activeEnrollment): a
     * registration waiting for payment, cancelled or no-show gets no reminder. A guest registration counts through the verified account
     * that has its email. A session scoped to a class group is that group's only: its active members, nobody else in the course.
     *
     * @return \Illuminate\Support\Collection<int, User>
     */
    private function enrolledStudents(int $courseId, ?int $classGroupId = null): \Illuminate\Support\Collection
    {
        $registrations = Registration::query()->where('course_id', $courseId)->activeEnrollment()->get(['id', 'user_id', 'email']);
        $userIds       = collect(ProgramAccess::effectiveUserIds($registrations))->filter()->unique()->values()->all();
        if ($classGroupId !== null) {
            $members = ClassGroupStudent::query()->where('class_group_id', $classGroupId)->whereIn('status', ClassGroupStudent::ACTIVE_STATUSES)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
            $userIds = array_values(array_intersect(array_map('intval', $userIds), $members));
        }

        return User::whereIn('id', $userIds)->whereNotNull('email')->get();
    }

    private function alreadySent(string $email, int $sessionId, string $sessionType, string $window): bool
    {
        return NotificationLog::where('channel', 'email')
            ->where('type', 'session_reminder')
            ->where('recipient', $email)
            ->where('created_at', '>=', now()->subMinutes(20))
            ->whereJsonContains('payload->session_id', $sessionId)
            ->whereJsonContains('payload->session_type', $sessionType)
            ->whereJsonContains('payload->window', $window)
            ->exists();
    }
}
