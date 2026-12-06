<?php

namespace App\Http\Resources;

use App\Support\ProgramAccess;
use App\Support\ProgramLinks;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CourseSessionResource extends JsonResource
{
    /** Primes the join-path lookups of the whole list once, so a row costs no query of its own. */
    public static function collection($resource)
    {
        if (is_iterable($resource)) {
            ProgramAccess::primeJoinPaths('course_session', $resource instanceof \Illuminate\Pagination\AbstractPaginator ? $resource->getCollection() : $resource);
        }

        return parent::collection($resource);
    }

    public function toArray(Request $request): array
    {
        // A course meeting's external link is never part of a participant payload: the EMC join page replaces it (staff keep the link)
        $concealed    = ProgramAccess::concealsCourseSessionLink($request->user(), $this->course_id !== null ? (int) $this->course_id : null, (int) $this->id);   // only with an EMC join path
        $canSee       = ! $concealed && $this->canSeeMeetingLink($request);
        $meetingLink  = $canSee ? $this->meeting_link : null;
        // free text may hold a pasted link: a viewer who does not get the link column does not get it there either (program sessions)
        $hideText     = $concealed || ($this->course_id !== null && ! $canSee);
        $joinUrl      = null;
        if ($concealed && ($joinCourse = ProgramAccess::courseById((int) $this->course_id)) !== null) {
            $joinUrl = ProgramLinks::joinPageUrl($joinCourse, ProgramLinks::occurrenceCodes('course_session', [$this->id])[(int) $this->id] ?? null);
        }
        $now          = now();
        $startAt      = $this->start_at;
        $endAt        = $this->end_at;
        $status       = $this->status ?? 'draft';

        $isEnded    = $status === 'completed' || ($endAt && $endAt->lt($now));
        $isCancelled = $status === 'cancelled';
        $isLive     = $status === 'live' || (
            $startAt && $endAt &&
            $startAt->lte($now) && $endAt->gte($now) &&
            ! $isEnded && ! $isCancelled
        );
        $isUpcoming  = ! $isEnded && ! $isCancelled && ! $isLive && $startAt && $startAt->gt($now);

        $statusLabelAr = match (true) {
            $isCancelled        => 'ملغاة',
            $isEnded            => 'منتهية',
            $isLive             => 'مباشرة الآن',
            $isUpcoming         => 'قادمة',
            $status === 'draft' => 'مسودة',
            $status === 'published' => 'منشورة',
            $startAt === null   => 'بدون موعد',
            default             => 'قادمة',
        };

        return [
            'id'            => $this->id,
            'source_type'   => 'course_session',
            'course_id'     => $this->course_id,
            'module_id'     => $this->module_id,
            'title'         => $this->title,
            'description'   => $hideText ? ProgramAccess::concealText($this->description, 'description') : $this->description,
            // ISO datetime
            'start_at'      => $startAt?->toISOString(),
            'end_at'        => $endAt?->toISOString(),
            // Aliases
            'starts_at'     => $startAt?->toISOString(),
            'ends_at'       => $endAt?->toISOString(),
            // session_date/start_time/end_time are wall-clock values: the
            // controller builds start_at/end_at as a naive "{date} {time}:00"
            // string with no real timezone conversion (see store()/update()),
            // so Carbon's own components already ARE the entered Amsterdam
            // wall-clock time. Calling ->setTimezone('Europe/Amsterdam') here
            // re-interpreted that naive value as a UTC instant (app.timezone
            // is UTC) and shifted it by the DST offset — the actual root
            // cause of the admin session card's +2-hour display bug. Do not
            // reintroduce a timezone conversion on these three fields.
            'session_date'  => $startAt?->toDateString(),
            'start_time'    => $startAt?->format('H:i'),
            'end_time'      => $endAt?->format('H:i'),
            // Location
            'location_type' => $this->location_type,
            'location'      => $hideText ? ProgramAccess::concealText($this->location, 'location') : $this->location,
            // Meeting (gated)
            'meeting_link'  => $meetingLink,
            'meeting_url'   => $meetingLink,
            'join_url'      => $joinUrl,
            // Computed status
            'status'           => $status,
            'status_label_ar'  => $statusLabelAr,
            'is_ended'         => $isEnded,
            'is_cancelled'     => $isCancelled,
            'is_live'          => $isLive,
            'is_upcoming'      => $isUpcoming,
            // Meta
            'sort_order'    => $this->sort_order,
            'is_visible'    => $this->is_visible,
            // Course / instructor
            'course_title'     => $this->whenLoaded('course', fn () => $this->course?->title),
            'instructor_id'    => $this->whenLoaded('course', fn () => $this->course?->instructor?->id),
            'instructor_name'  => $this->whenLoaded('course', function () {
                $instr = $this->course?->instructor;
                return $instr?->user?->name ?? $instr?->name ?? null;
            }),
            // Attendance
            'attendance_count' => $this->when(
                isset($this->attendances_count),
                fn () => (int) $this->attendances_count
            ),
            // Link open tracking
            'link_open_count'    => $this->when(
                isset($this->link_opens_count),
                fn () => (int) $this->link_opens_count
            ),
            'link_open_students' => $this->whenLoaded('linkOpens', function () {
                return $this->linkOpens->map(fn ($lo) => [
                    'id'        => $lo->user?->id,
                    'name'      => $lo->user?->name,
                    'email'     => $lo->user?->email,
                    'opened_at' => $lo->opened_at?->toISOString(),
                ])->values();
            }),
            // Sub-resources
            'materials'     => CourseMaterialResource::collection($this->whenLoaded('materials')),
            'assignments'   => CourseAssignmentResource::collection($this->whenLoaded('assignments')),
            'created_at'    => $this->created_at,
            'updated_at'    => $this->updated_at,
        ];
    }

    private function canSeeMeetingLink(Request $request): bool
    {
        $user = $request->user();
        if (! $user) {
            return false;
        }
        $courseId = $this->course_id !== null ? (int) $this->course_id : null;
        // Staff and the instructor assigned to THIS course (being an instructor elsewhere grants nothing)
        if (ProgramAccess::seesRawMeetingLink($user, ProgramAccess::courseById($courseId))) {
            return true;
        }
        // A learner outside the session's audience (hidden session, another class group) never gets its link
        if ($courseId === null || ProgramAccess::withholdsSessionFromAudience($user, $courseId, $this->class_group_id !== null ? (int) $this->class_group_id : null, $this->is_visible)) {
            return false;
        }
        // Enrolled learners (whatever their role) whose registration grants access (asked once per course per request).
        $key = 'course_session_resource.enrolled.'.$user->id.'.'.$courseId;
        if (! $request->attributes->has($key)) {
            $request->attributes->set($key, $user->registrations()
                ->where('course_id', $courseId)
                ->whereIn('status', \App\Enums\RegistrationStatus::activeEnrollment())
                ->exists());
        }

        return (bool) $request->attributes->get($key);
    }
}
