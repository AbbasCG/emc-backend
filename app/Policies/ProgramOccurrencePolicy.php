<?php

namespace App\Policies;

use App\Models\ProgramAttendanceSheet;
use App\Models\ProgramOccurrence;
use App\Models\User;
use App\Services\ProgramAttendanceService;
use App\Support\ProgramAccess;
use Illuminate\Auth\Access\Response;

/**
 * Attendance of one program meeting (auto-discovered for App\Models\ProgramOccurrence).
 *
 *   - programs managers (the admin-courses gate, or the delegated manage_programs permission): read, confirm, approve, and edit even an
 *     approved sheet, for every program;
 *   - the instructor assigned to a COURSE: read, confirm and approve the sheet of his own course's meetings; once approved the sheet is
 *     locked for him;
 *   - a one-session WORKSHOP: nobody but managers, and they only READ it (round 4: its attendance is recorded by the accepted join, so
 *     record / approve are refused for everybody with WORKSHOP_ATTENDANCE_AUTOMATIC). Its own instructor is refused with
 *     WORKSHOP_ATTENDANCE_RESTRICTED;
 *   - any other instructor / user: refused.
 *
 * The deny responses carry a stable string code (Response::code()) the controller puts in the JSON body.
 */
class ProgramOccurrencePolicy
{
    public const FORBIDDEN = 'FORBIDDEN';

    public const SHEET_APPROVED = 'ATTENDANCE_SHEET_APPROVED';

    public function viewAttendance(User $user, ProgramOccurrence $occurrence): Response
    {
        return $this->decide($user, $occurrence);
    }

    public function recordAttendance(User $user, ProgramOccurrence $occurrence): Response
    {
        $decision = $this->decide($user, $occurrence);
        if (! $decision->allowed()) {
            return $decision;
        }
        if ($this->isWorkshop($occurrence)) {
            return $this->automatic();
        }

        if (! ProgramAccess::canManage($user) && $this->approved($occurrence)) {
            return Response::deny('تم اعتماد كشف الحضور ولا يمكن تعديله إلا من فريق البرامج.', self::SHEET_APPROVED);
        }

        return Response::allow();
    }

    public function approveAttendance(User $user, ProgramOccurrence $occurrence): Response
    {
        $decision = $this->decide($user, $occurrence);
        if (! $decision->allowed()) {
            return $decision;
        }

        return $this->isWorkshop($occurrence) ? $this->automatic() : Response::allow();
    }

    /**
     * A workshop's attendance is recorded by the accepted join itself (round 4): nobody writes or approves its sheet, managers included.
     * Whoever may not even read it keeps his own refusal above (403 WORKSHOP_ATTENDANCE_RESTRICTED / FORBIDDEN).
     */
    private function automatic(): Response
    {
        return Response::deny(ProgramAttendanceService::WORKSHOP_ATTENDANCE_AUTOMATIC_AR, ProgramAttendanceService::WORKSHOP_ATTENDANCE_AUTOMATIC);
    }

    private function isWorkshop(ProgramOccurrence $occurrence): bool
    {
        $course = $occurrence->course;

        return $course !== null && ProgramAccess::isOneSession($course);
    }

    private function decide(User $user, ProgramOccurrence $occurrence): Response
    {
        if (ProgramAccess::canManage($user)) {
            return Response::allow();
        }

        $course = $occurrence->course;
        if ($course === null) {
            return Response::deny('غير مصرّح لك بهذا الإجراء.', self::FORBIDDEN);
        }

        $teaches = ProgramAccess::teachesProgram($user, $course, $occurrence);

        if (ProgramAccess::isOneSession($course)) {
            return $teaches
                ? Response::deny(ProgramAccess::WORKSHOP_ATTENDANCE_RESTRICTED_AR, ProgramAccess::WORKSHOP_ATTENDANCE_RESTRICTED)
                : Response::deny('غير مصرّح لك بهذا الإجراء.', self::FORBIDDEN);
        }

        return $teaches ? Response::allow() : Response::deny('غير مصرّح لك بحضور هذه الدورة.', self::FORBIDDEN);
    }

    private function approved(ProgramOccurrence $occurrence): bool
    {
        return ProgramAttendanceSheet::query()->where('occurrence_id', $occurrence->id)->where('status', ProgramAttendanceSheet::APPROVED)->exists();
    }
}
