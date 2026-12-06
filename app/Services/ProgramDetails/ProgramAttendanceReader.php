<?php

namespace App\Services\ProgramDetails;

use App\Models\Attendance;
use App\Models\ProgramAttendance;
use App\Models\ProgramOccurrence;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * READ-ONLY view of «الحضور المؤكد» for the program details page.
 *
 * The program tables win: for a meeting that has at least one program_attendances row, only those rows are read. A course meeting with
 * no program rows yet falls back to the legacy `attendances` rows of its curriculum session (status as written there, no confirmer),
 * so the history recorded before the program journey still shows. Nothing here writes.
 */
final class ProgramAttendanceReader
{
    /**
     * Every confirmed-attendance row of the given meetings: [occurrence_id, user_id, status, source, confirmed_by, confirmed_at].
     *
     * @param  Collection<int, ProgramOccurrence>  $occurrences
     * @param  array<int, int>|null  $userIds  restrict to these users (null = everybody)
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(Collection $occurrences, ?array $userIds = null): Collection
    {
        if ($occurrences->isEmpty() || ($userIds !== null && $userIds === [])) {
            return collect();
        }

        $occurrenceIds = $occurrences->pluck('id')->all();

        $withProgramRows = ProgramAttendance::query()->whereIn('occurrence_id', $occurrenceIds)->distinct()->pluck('occurrence_id')->all();

        $program = ProgramAttendance::query()
            ->whereIn('occurrence_id', $occurrenceIds)
            ->when($userIds !== null, fn ($q) => $q->whereIn('user_id', $userIds))
            ->get(['occurrence_id', 'user_id', 'status', 'source', 'confirmed_by', 'confirmed_at'])
            ->map(fn (ProgramAttendance $a) => [
                'occurrence_id' => (int) $a->occurrence_id,
                'user_id'       => (int) $a->user_id,
                'status'        => (string) $a->status,
                'source'        => $a->source,
                'confirmed_by'  => $a->confirmed_by ? (int) $a->confirmed_by : null,
                'confirmed_at'  => $a->confirmed_at ? Carbon::make($a->confirmed_at) : null,
            ]);

        // legacy fallback: only meetings WITHOUT program rows, and only the ones tied to a curriculum session
        $sessionToOccurrence = $occurrences
            ->filter(fn (ProgramOccurrence $o) => $o->course_session_id && ! in_array($o->id, $withProgramRows, true))
            ->mapWithKeys(fn (ProgramOccurrence $o) => [(int) $o->course_session_id => (int) $o->id]);

        $legacy = collect();
        if ($sessionToOccurrence->isNotEmpty()) {
            $legacy = Attendance::query()
                ->whereIn('course_session_id', $sessionToOccurrence->keys()->all())
                ->when($userIds !== null, fn ($q) => $q->whereIn('user_id', $userIds))
                ->get(['course_session_id', 'user_id', 'status', 'checked_in_at'])
                ->map(fn (Attendance $a) => [
                    'occurrence_id' => $sessionToOccurrence[(int) $a->course_session_id],
                    'user_id'       => (int) $a->user_id,
                    'status'        => (string) $a->status,
                    'source'        => 'legacy',
                    'confirmed_by'  => null,
                    'confirmed_at'  => $a->checked_in_at ? Carbon::make($a->checked_in_at) : null,
                ]);
        }

        return $program->concat($legacy)->values();
    }

    /**
     * Users who count as «حضور مؤكد» (present or late) per meeting.
     *
     * @param  Collection<int, ProgramOccurrence>  $occurrences
     * @return array<int, array<int, int>> occurrence_id => [user_id, ...]
     */
    public function attendedByOccurrence(Collection $occurrences): array
    {
        $out = [];
        foreach ($this->rows($occurrences) as $row) {
            if (in_array($row['status'], ProgramAttendance::ATTENDED, true)) {
                $out[$row['occurrence_id']][] = $row['user_id'];
            }
        }

        return array_map(fn (array $ids) => array_values(array_unique($ids)), $out);
    }

    /**
     * Name lookup for the people who confirmed attendance, in one query.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<int, string>
     */
    public function confirmerNames(Collection $rows): array
    {
        $ids = $rows->pluck('confirmed_by')->filter()->unique()->values()->all();

        return $ids === [] ? [] : User::withTrashed()->whereIn('id', $ids)->pluck('name', 'id')->map(fn ($n) => (string) $n)->all();
    }
}
