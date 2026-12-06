<?php

namespace App\Console\Commands;

use App\Models\CourseSession;
use App\Models\SessionLinkOpen;
use App\Support\AmsterdamWallClock;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * READ-ONLY. Tells the operator which `--convention` to give `programs:backfill-occurrences`, from data that is KNOWN to be real.
 *
 * Course sessions written before the program journey are ambiguous: one admin screen stored a naive Amsterdam wall-clock value as if
 * it were UTC (`wall`), the content screens stored a real UTC instant (`utc`). Nothing in the row says which. But a student who
 * opened the meeting link left `session_link_opens.opened_at`, which is a REAL instant, and people open a meeting around its start.
 * For every session that has such evidence this command asks: «if start_at were wall clock, does an opening fall inside
 * [start - lead, start + tail]? and if it were UTC?». A session is DECISIVE when exactly one reading fits.
 *
 *   verdict `wall` / `utc`  every decisive session agrees: run the backfill with that convention
 *   verdict `mixed`         decisive sessions disagree: NO single flag is right; split the run (by the date the screens changed, or
 *                           fix the listed sessions by hand) before executing
 *   verdict `unknown`       no session has usable evidence: pick by inspecting a few sessions with their real-world time, using the
 *                           table below (it prints each session under both readings in Amsterdam time)
 *
 * The two readings differ by 1-2 hours (Amsterdam is UTC+1/+2) and the window is narrower than one hour (lead + tail < 60), so one
 * opening can never fit both readings of a session by more than the overlap; an opening late after the start fits neither and is
 * ignored. Writes nothing.
 */
class ProbeProgramSessionConventionCommand extends Command
{
    protected $signature = 'programs:probe-session-convention
                            {--lead=15 : Minutes before the start an opening is still plausible}
                            {--tail=40 : Minutes after the start an opening is still plausible (lead + tail must stay under 60)}
                            {--limit=25 : How many sessions to print}';

    protected $description = 'Read-only: decide whether legacy course sessions were stored as Amsterdam wall clock or as UTC, from real link-open times.';

    public function handle(): int
    {
        $lead = max(0, (int) $this->option('lead'));
        $tail = max(1, (int) $this->option('tail'));
        if ($lead + $tail >= 60) {
            $this->error('--lead plus --tail must stay under 60 minutes, or one opening could fit both readings.');

            return self::INVALID;
        }
        $limit = max(1, (int) $this->option('limit'));

        $rows  = [];
        $tally = ['wall' => 0, 'utc' => 0, 'both' => 0, 'neither' => 0, 'noevidence' => 0, 'invalid' => 0];

        CourseSession::query()->whereNotNull('start_at')->whereNotNull('end_at')->where('status', '!=', 'cancelled')->orderBy('id')
            ->each(function (CourseSession $session) use ($lead, $tail, &$rows, &$tally) {
                $opens = SessionLinkOpen::query()->where('session_type', 'course_session')->where('session_id', $session->id)->pluck('opened_at');
                if ($opens->isEmpty()) {
                    $tally['noevidence']++;

                    return;
                }

                $start = $session->start_at->format('Y-m-d H:i:s');
                try {
                    $wall = AmsterdamWallClock::toUtc($start);
                } catch (\Throwable) {
                    $tally['invalid']++;

                    return;
                }
                $utc = CarbonImmutable::parse($start, 'UTC');

                $fits = fn (CarbonImmutable $startsAt): int => $opens->filter(function ($openedAt) use ($startsAt, $lead, $tail) {
                    $t = CarbonImmutable::parse($openedAt)->utc();

                    return $t->gte($startsAt->subMinutes($lead)) && $t->lte($startsAt->addMinutes($tail));
                })->count();

                $wallFits = $fits($wall);
                $utcFits  = $fits($utc);
                $verdict  = match (true) {
                    $wallFits > 0 && $utcFits === 0 => 'wall',
                    $utcFits > 0 && $wallFits === 0 => 'utc',
                    $wallFits > 0 && $utcFits > 0   => 'both',
                    default                         => 'neither',
                };
                $tally[$verdict]++;

                $rows[] = [
                    $session->id,
                    $session->course_id,
                    $start,
                    AmsterdamWallClock::toLocal($wall)->format('Y-m-d H:i').' (if wall)',
                    AmsterdamWallClock::toLocal($utc)->format('Y-m-d H:i').' (if utc)',
                    $opens->count(),
                    $verdict,
                ];
            });

        $verdict = match (true) {
            $tally['wall'] > 0 && $tally['utc'] > 0 => 'mixed',
            $tally['wall'] > 0                      => 'wall',
            $tally['utc'] > 0                       => 'utc',
            default                                 => 'unknown',
        };

        $this->table(['session', 'course', 'stored start_at', 'Amsterdam start if wall', 'Amsterdam start if utc', 'opens', 'fits'], array_slice($rows, 0, $limit));
        $this->line(sprintf(
            'Sessions: decisive wall %d, decisive utc %d, fit both %d, fit neither %d, no link-open evidence %d, invalid wall time %d',
            $tally['wall'], $tally['utc'], $tally['both'], $tally['neither'], $tally['noevidence'], $tally['invalid'],
        ));
        $this->line('VERDICT: '.$verdict);
        $this->line(match ($verdict) {
            'wall'    => 'Run: php artisan programs:backfill-occurrences --convention=wall --dry-run   (then without --dry-run)',
            'utc'     => 'Run: php artisan programs:backfill-occurrences --convention=utc --dry-run   (then without --dry-run)',
            'mixed'   => 'Do NOT run with one flag: the data holds both. Split by the sessions listed above before executing.',
            default   => 'No evidence: compare the printed «if wall» / «if utc» times with what the instructor really scheduled for a few sessions.',
        });

        return self::SUCCESS;
    }
}
