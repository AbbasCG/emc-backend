<?php

namespace App\Http\Controllers;

use App\Models\Course;
use App\Models\ProgramOccurrence;
use App\Models\ProgramScheduleState;
use App\Services\CalendarService;
use App\Services\ProgramMailBuilder;
use App\Support\ProgramPublication;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * The calendar (.ics) links in program mail. Public on purpose (a mail client opens them with no session) and protected by a signed URL
 * (the `signed` middleware), so only a link EMC built works. A file never carries the external meeting link: its URL is the program's
 * page in EMC.
 */
class ProgramCalendarController extends Controller
{
    public function __construct(private readonly CalendarService $calendar) {}

    /** One meeting. Served for a published, finance-approved program (a cancelled meeting is served as STATUS:CANCELLED). */
    public function occurrence(int $course, int $occurrence): Response
    {
        $program = $this->publicProgram($course);
        $meeting = ProgramOccurrence::query()->where('course_id', $program->id)->find($occurrence);
        abort_if($meeting === null, 404);

        return $this->download(
            $program,
            [$meeting],
            ProgramMailBuilder::calendarFileName($program, $meeting),
            ProgramMailBuilder::legacyCalendarFileName($program, $meeting),
        );
    }

    /** Every meeting of the program, once its schedule is CONFIRMED (404 before that). */
    public function course(int $course): Response
    {
        $program = $this->publicProgram($course);
        abort_unless(ProgramScheduleState::query()->where('course_id', $program->id)->whereNotNull('confirmed_at')->exists(), 404);

        $meetings = ProgramOccurrence::query()->where('course_id', $program->id)->orderBy('starts_at')->orderBy('id')->get();
        abort_if($meetings->isEmpty(), 404);

        return $this->download(
            $program,
            $meetings,
            ProgramMailBuilder::calendarFileName($program, null, ProgramMailBuilder::kind($program) === 'workshop' ? '' : 'schedule'),
            ProgramMailBuilder::legacyCalendarFileName($program),
        );
    }

    private function publicProgram(int $id): Course
    {
        $program = Course::query()->whereKey($id)->whereIn('status', ProgramPublication::PUBLISHED_STATUSES)->financeApprovedForPublic()->first();
        abort_if($program === null, 404);

        return $program;
    }

    /**
     * @param  iterable<ProgramOccurrence>  $meetings
     * @param  string  $filename       the readable name (may be Arabic): sent as RFC 6266 `filename*`
     * @param  string  $asciiFallback  the old ASCII name, for a client that cannot read `filename*`
     */
    private function download(Course $course, iterable $meetings, string $filename, string $asciiFallback): Response
    {
        $body = $this->calendar->programIcs($course, $meetings, ProgramMailBuilder::instructorName($course));

        return response($body, 200, [
            'Content-Type'        => 'text/calendar; charset=utf-8; method=PUBLISH',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename, $asciiFallback),
            'Cache-Control'       => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
