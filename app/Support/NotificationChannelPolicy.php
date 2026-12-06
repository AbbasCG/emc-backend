<?php

namespace App\Support;

/**
 * Ticket 8 channel-policy completion pass.
 *
 * Product-level, code-controlled defaults for which channels a given
 * NotificationService notification `type` is allowed to use, on top of the
 * per-user NotificationPreference toggle (database-controlled — a channel
 * enabled here can still be silenced by preference; a channel absent here
 * is never sent regardless of preference).
 *
 * Design principle (conservative by default — see ADR §21): in-app is the
 * only channel every scenario gets automatically. Push is added only where
 * missing the notification for a few hours would materially reduce its
 * usefulness. SMS is reserved for a small, explicitly time-sensitive
 * subset and is never enabled merely because the event is "important".
 * `urgent` (quiet-hours bypass) defaults to false everywhere — none of the
 * 49 scenario methods carry a verified, unambiguous "this is an immediate
 * operational emergency" signal, so none are marked urgent; see ADR §21
 * for the specific scenarios considered and rejected.
 */
class NotificationChannelPolicy
{
    public const CHANNEL_IN_APP = 'in_app';
    public const CHANNEL_PUSH = 'push';
    public const CHANNEL_SMS = 'sms';

    public const KNOWN_CHANNELS = [self::CHANNEL_IN_APP, self::CHANNEL_PUSH, self::CHANNEL_SMS];

    /** Reschedule/cancellation within this many hours of start is "imminent" enough to add SMS. */
    public const IMMINENT_THRESHOLD_HOURS = 24;

    /**
     * @return array{channels: string[], urgent: bool, email: string, whatsapp: string, rationale: string}
     */
    private const POLICY = [
        // ── In-app only — routine, non-actionable, or already covered elsewhere ──
        'course_created' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Admin-facing catalog event, not time-sensitive.'],
        'instructor_assigned' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Assignment is visible in the instructor dashboard; not urgent to push.'],
        'workshop_instructor_assigned' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Same as instructor_assigned.'],
        'registration_opened' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Admin-only informational event.'],
        'new_registration' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'existing_separate', 'whatsapp' => 'none', 'rationale' => 'Admin notification of a new signup; AdminNewRegistrationMail already covers email awareness.'],
        'student_registered' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'existing_separate', 'whatsapp' => 'none', 'rationale' => 'CourseEnrollmentMail already sent from the same method — push would duplicate the "you are enrolled" signal.'],
        'workshop_request_submitted' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Admin queue item, reviewed asynchronously.'],
        'workshop_request_step' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Internal workflow step notification for reviewers.'],
        'account_created' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'existing_separate', 'whatsapp' => 'none', 'rationale' => 'WelcomeMail/AccountCreatedMail already delivers the first-access signal by email.'],
        'volunteer_request' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'existing_separate', 'whatsapp' => 'none', 'rationale' => 'VolunteerApplicationAdminMail already covers admin email awareness.'],
        'volunteer_hr_profile_submitted' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'HR review-queue event; visible in the operations workspace and not time-sensitive.'],
        'volunteer_hr_profile_approved' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Volunteer-facing outcome retained in-app; no verified need for paid or interruptive channels.'],
        'volunteer_hr_profile_rejected' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Volunteer-facing outcome retained in-app; no verified need for paid or interruptive channels.'],
        'member_converted' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Internal admin/HR record update.'],
        'placement_test_completed' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Instructor reviews on their own schedule from the placement queue.'],
        'oral_assessment_completed' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Result is visible in the student dashboard; not time-critical to push.'],
        'oral_assessment_status_changed' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Status-only update; no verified urgency signal in the method.'],
        'oral_assessment_message' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Free-text instructor message — conservative default, no push (Class B, legitimately repeats).'],
        'class_group_assigned' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Visible on next dashboard visit; not actionable within hours.'],
        'class_group_student_assigned' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Instructor-facing roster update.'],
        'report_ready' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Reports are pulled on demand; no verified strong time-sensitivity.'],
        'assignment_created' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Routine content addition, visible next dashboard visit.'],
        'assignment_deadline_changed' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Method receives only the new deadline string, no "is this imminent" signal safe to parse — kept in-app only rather than guessing from free text.'],
        'assignment_submitted' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Instructor-facing, reviewed asynchronously.'],
        'assignment_resubmitted' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Same as assignment_submitted.'],
        'resubmission_requested' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Student-facing but not time-critical within hours.'],
        'attendance_marked' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Routine per-session confirmation.'],
        'attendance_repeated_absence' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Warning is informational, not actionable within hours.'],
        'attendance_recovered' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Positive/informational update.'],
        'class_attendance_completed' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Instructor-facing summary, not time-critical.'],
        'attendance_low_warning' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Warning is informational; escalating to push/SMS for an attendance percentage was judged disproportionate.'],
        'class_announcement_published' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Announcement content varies too widely to default to push for every one.'],
        'learning_path_enrolled' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'existing_separate', 'whatsapp' => 'none', 'rationale' => 'LearningPathEnrollmentMail already covers email awareness.'],
        'learning_path_completed' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'existing_separate', 'whatsapp' => 'none', 'rationale' => 'LearningPathCompletionMail already covers email awareness.'],
        'course_completed_student' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'existing_separate', 'whatsapp' => 'none', 'rationale' => 'CourseCompletionMail already covers email awareness.'],
        'course_completed' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Achievement-type event, not time-critical.'],
        'ambassador_application' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'existing_separate', 'whatsapp' => 'none', 'rationale' => 'AmbassadorApplicationAdminMail already covers admin email awareness.'],
        'ambassador_status_changed' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Admin-facing status log; the applicant email is dispatched separately by the controller, not this method.'],
        'module_activated' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Routine content publication.'],
        'lesson_activated' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Routine content publication.'],
        'lesson_content_updated' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Routine content update, legitimately repeats (Class B).'],
        'material_visible' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Routine content publication.'],
        'ticket_resolved' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'existing_separate', 'whatsapp' => 'none', 'rationale' => 'Outcome of a report the user submitted; informational, so in-app plus the logged email sent separately by EmailService (TicketStatusUpdateMail). No push/SMS cost for a non-urgent outcome.'],
        'suggestion_approved' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'existing_separate', 'whatsapp' => 'none', 'rationale' => 'Positive progress on a suggestion the user submitted; in-app plus the logged email sent separately by EmailService.'],
        'suggestion_implemented' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'existing_separate', 'whatsapp' => 'none', 'rationale' => 'The suggestion was added to the platform; in-app plus the logged email sent separately by EmailService.'],
        'operations_ticket_assigned' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'existing_separate', 'whatsapp' => 'none', 'rationale' => 'An operations ticket (report/suggestion) was handed to this employee to review and accept/decline; in-app plus the logged TicketAssignedMail sent separately. Each channel has its own admin switch and user preference (App\\Support\\TicketAssignmentNotifications). Class C.'],
        'ticket_assigned' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'existing_separate', 'whatsapp' => 'none', 'rationale' => 'A support ticket was assigned to this staff member (original key). In-app as before; the logged SupportTicketAssignedMail is separate and starts off until an admin enables it. Class C.'],
        'ticket_completion_approved' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Final approval of an operations ticket: the assignee is told it is closed and what was credited. In-app only (no new email or preference key); informational, so no push/SMS. Class A.'],
        'ticket_live_verification_required' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'The change is on the live site and the assignee must verify it there (the step that closes the ticket and credits it). In-app only (no new email or preference key); one per ticket and review round. Class C.'],
        'task_assigned' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'A task was handed to this member (create with an assignee, edit, reassign): the new assignee is told, once per assignment round, never the person assigning to themselves. In-app only (no email, no new preference key); visible in «مهامي ومسؤولياتي». Class C.'],
        'task_accepted' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'The assignee accepted a task: whoever assigned it in the CURRENT round is told, only when the acceptance state really changed. In-app only. Class C.'],
        'task_rejected' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'The assignee declined a task: whoever assigned it in the CURRENT round is told, with the reason only when that person may read it. In-app only. Class C.'],
        'ticket_accepted' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'The assignee accepted an operations ticket (not the completion approval, not a suggestion approval): the person who assigned it in the current round is told. In-app only. Class C.'],
        'ticket_rejected_by_assignee' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => "The assignee declined an operations ticket: the person who assigned it in the current round is told, with the reason only when they may read the ticket's internal rows. In-app only. Class C."],
        'ticket_rejected_by_admin' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Management rejected a ticket: its submitter is told, with the reason the head wrote for them. In-app only. Class A (REJECTED_BY_ADMIN is final).'],
        'instructor_invitation_completed' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'A new instructor completed their invitation and was assigned to the draft course: the staff member who sent it is told once (Class A); in-app only, the course stays a draft.'],
        'ticket_returned_for_rework' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'The reviewer sent the submitted work back to the assignee with a reason; actionable but visible in «مهامي». In-app only. Class C (can repeat).'],
        'form_response_received' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Smart Forms: a new response for the form owner / department reviewers who switched it on. Responses are reviewed from a queue; a public form can receive many, so push would be noise. Never carries an answer.'],
        'form_submission_confirmed' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'existing_separate', 'whatsapp' => 'none', 'rationale' => 'Smart Forms: receipt for the signed-in respondent; FormAutomationService sends the logged confirmation email separately (EmailSettingsController key `form_submission_confirmation`).'],
        'form_response_assigned' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Smart Forms: a response assigned to an employee for review; actionable but not within hours. Legitimately repeats (Class C) when a response is re-assigned.'],
        'form_responses_pending' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Smart Forms: at most one daily reminder per person and form about responses still open after the delay set on the form; a digest, never urgent.'],
        'program_schedule_confirmed' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'existing_separate', 'whatsapp' => 'none', 'rationale' => 'Program journey: the schedule of a program was confirmed (its instructor, or a participant who registered before the confirmation); the time is shown in the recipient\'s own zone with a link to the EMC program page. In-app next to the logged email (key `program_schedule_confirmed`, which the personal email choice and the central pause govern; the bell does not follow them). One per announced version and recipient (Class C).'],
        'workshop_request_rejected' => ['channels' => [self::CHANNEL_IN_APP], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Admin-facing outcome, reviewed asynchronously — kept in-app only rather than the recommended-default push, since no student/requester-facing urgency was verified for this admin queue event.'],

        // ── In-app + push — timely, actionable, user-relevant ──────────────────
        'program_schedule_updated' => ['channels' => [self::CHANNEL_IN_APP, self::CHANNEL_PUSH], 'urgent' => false, 'email' => 'existing_separate', 'whatsapp' => 'none', 'rationale' => 'Program journey: the schedule of a confirmed program moved; actionable, so push like course_schedule_updated. The new time is in the recipient\'s own zone; the logged email (key `program_schedule_updated`) is separate and governed by the personal email choice and the central pause, the bell and push are not. One per announced version and recipient (Class C).'],
        'course_date_updated' => ['channels' => [self::CHANNEL_IN_APP, self::CHANNEL_PUSH], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'A real schedule change is actionable; push helps students notice before their next dashboard visit.'],
        'course_schedule_updated' => ['channels' => [self::CHANNEL_IN_APP, self::CHANNEL_PUSH], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Same reasoning as course_date_updated.'],
        'registration_confirmed' => ['channels' => [self::CHANNEL_IN_APP, self::CHANNEL_PUSH], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Confirms a paid action succeeded — timely reassurance is genuinely useful.'],
        'oral_assessment_booked' => ['channels' => [self::CHANNEL_IN_APP, self::CHANNEL_PUSH], 'urgent' => false, 'email' => 'existing_separate', 'whatsapp' => 'none', 'rationale' => 'A scheduled appointment is actionable information both recipients benefit from promptly. OralAssessmentSchedulingService now also sends a booking-confirmation email (with ICS) separately, plus a calendar event for both attendees.'],
        'oral_assessment_meeting_link_updated' => ['channels' => [self::CHANNEL_IN_APP, self::CHANNEL_PUSH], 'urgent' => false, 'email' => 'existing_separate', 'whatsapp' => 'none', 'rationale' => 'The join link changing shortly before an already-scheduled interview is actionable and time-sensitive enough for push; OralAssessmentSchedulingService sends a matching email separately.'],
        'assignment_graded' => ['channels' => [self::CHANNEL_IN_APP, self::CHANNEL_PUSH], 'urgent' => false, 'email' => 'existing_separate', 'whatsapp' => 'none', 'rationale' => 'A grade is a genuinely useful timely result; EmailService already sends assignment_graded email separately, push adds immediacy without SMS cost.'],
        'certificate_issued' => ['channels' => [self::CHANNEL_IN_APP, self::CHANNEL_PUSH], 'urgent' => false, 'email' => 'existing_separate', 'whatsapp' => 'none', 'rationale' => 'A completed achievement worth a timely nudge; SMS judged disproportionate cost for a non-time-critical event.'],

        // ── Context-dependent — see resolveWithContext() ────────────────────────
        'course_cancelled' => ['channels' => [self::CHANNEL_IN_APP, self::CHANNEL_PUSH], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'A cancellation is actionable; SMS would be justified only if the cancellation is imminent, but courseCancelled(courseId, courseTitle) carries no start-time parameter to verify that safely — kept push-only, documented limitation (see ADR §21).'],
        'session_scheduled' => ['channels' => [self::CHANNEL_IN_APP, self::CHANNEL_PUSH], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Base policy; resolveWithContext() adds SMS when the session starts within IMMINENT_THRESHOLD_HOURS and this is an update (reschedule), using the method\'s own real $startsAt/$isUpdate parameters.'],
        'oral_assessment_rescheduled' => ['channels' => [self::CHANNEL_IN_APP, self::CHANNEL_PUSH], 'urgent' => false, 'email' => 'none', 'whatsapp' => 'none', 'rationale' => 'Base policy; resolveWithContext() adds SMS when the new slot is within IMMINENT_THRESHOLD_HOURS, using the method\'s own real $newSlotDatetime parameter.'],
    ];

    /** @return array{channels: string[], urgent: bool, email: string, whatsapp: string, rationale: string} */
    public static function for(string $type): array
    {
        return self::POLICY[$type] ?? [
            'channels' => [self::CHANNEL_IN_APP],
            'urgent' => false,
            'email' => 'none',
            'whatsapp' => 'none',
            'rationale' => 'No explicit policy registered for this type — safe in-app-only default, never silently escalated to push/SMS.',
        ];
    }

    /** @return string[] */
    public static function channelsFor(string $type): array
    {
        return self::for($type)['channels'];
    }

    public static function isUrgent(string $type): bool
    {
        return self::for($type)['urgent'];
    }

    /**
     * Every type this policy has an explicit entry for — used by the
     * completeness test to assert no scenario silently falls through to
     * the safe default above without a deliberate, documented decision.
     *
     * @return array<string, array{channels: string[], urgent: bool, email: string, whatsapp: string, rationale: string}>
     */
    public static function all(): array
    {
        return self::POLICY;
    }

    /**
     * Context-dependent resolution for the handful of scenarios whose own
     * method signature already carries real timing data. Never parses
     * title/message text — only real typed parameters the caller already
     * has. Falls back to the static policy (safer, less disruptive channel
     * set) when context is absent, per the explicit instruction to prefer
     * the safe default rather than guessing.
     *
     * @param  array{starts_at?: string|null, is_update?: bool}  $context
     * @return string[]
     */
    public static function resolveWithContext(string $type, array $context = []): array
    {
        $base = self::channelsFor($type);

        if (! in_array($type, ['session_scheduled', 'oral_assessment_rescheduled'], true)) {
            return $base;
        }

        $startsAt = $context['starts_at'] ?? null;
        if (! $startsAt) {
            return $base;
        }

        if ($type === 'session_scheduled' && ! ($context['is_update'] ?? false)) {
            // A brand-new session being scheduled is useful to know about,
            // but not urgent enough for SMS even if it happens to be soon —
            // only a *change* to an existing plan warrants the extra channel.
            return $base;
        }

        try {
            $hoursUntil = now()->diffInHours(\Illuminate\Support\Carbon::parse($startsAt), false);
        } catch (\Throwable) {
            return $base;
        }

        if ($hoursUntil >= 0 && $hoursUntil <= self::IMMINENT_THRESHOLD_HOURS) {
            return array_values(array_unique([...$base, self::CHANNEL_SMS]));
        }

        return $base;
    }
}
