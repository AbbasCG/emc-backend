<?php

namespace App\Console\Commands;

use App\Mail\ProgramMailBase;
use App\Models\Course;
use App\Models\ProgramOccurrence;
use App\Models\User;
use App\Services\ProgramMailBuilder;
use App\Support\AmsterdamWallClock;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Renders the three program messages to local files so their look (and their time wording) can be checked in a browser. LOCAL ONLY: it
 * refuses to run anywhere but local / testing, writes no database row, sends nothing, and uses a made-up program, instructor and recipient.
 *
 *   php artisan programs:preview-mail {confirmed|updated|registration} [--kind=workshop|course] [--cover | --no-cover] [--tz=Asia/Riyadh]
 *       [--cause=publish|finance_approval|instructor_assigned] [--out=path]
 *
 * Writes <out>.html and <out>.txt (default: storage/app/previews/program-<type>-<kind>). `--tz=` is the recipient's timezone (empty or
 * `none` previews the Netherlands-time fallback of a recipient who never chose one). A local cover is inlined (data URI) so the page
 * looks right offline.
 */
class PreviewProgramMailCommand extends Command
{
    protected $signature = 'programs:preview-mail
                            {type : confirmed | updated | registration}
                            {--kind=workshop : workshop (one meeting) or course (several meetings)}
                            {--cover : show a cover image (the placeholder in storage/app/previews, when it exists)}
                            {--no-cover : preview a program without a cover image}
                            {--tz=Asia/Riyadh : the recipient timezone (IANA id); empty or "none" = a recipient with no timezone (Netherlands time)}
                            {--cause=publish : confirmed only: publish | finance_approval | instructor_assigned}
                            {--out= : base path of the files to write (without extension)}';

    protected $description = 'Render a program message (schedule confirmed / updated / registration) to local HTML + text files (local environments only; sends nothing).';

    public function handle(ProgramMailBuilder $builder): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('This preview is for local development only; it does not run in '.app()->environment().'.');

            return self::FAILURE;
        }

        $type = strtolower(trim((string) $this->argument('type')));
        $kind = strtolower(trim((string) $this->option('kind'))) ?: 'workshop';
        if (! in_array($type, ['confirmed', 'updated', 'registration'], true) || ! in_array($kind, ['workshop', 'course'], true)) {
            $this->error('type must be confirmed|updated|registration and --kind must be workshop|course.');

            return self::FAILURE;
        }

        $tz = trim((string) $this->option('tz'));
        if ($tz !== '' && strtolower($tz) !== 'none' && ! in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
            $this->error("Unknown timezone {$tz}.");

            return self::FAILURE;
        }
        $hasZone = $tz !== '' && strtolower($tz) !== 'none';

        $oneSession = $kind === 'workshop';
        $course = new Course([
            'title'          => $oneSession ? 'ورشة التسويق الرقمي' : 'دورة التسويق الرقمي المتقدم',
            'slug'           => 'preview-program',
            'program_type'   => $oneSession ? 'one_session' : 'course',
            'session_format' => $oneSession ? 'workshop_single_session' : null,
            'location_type'  => 'online',
        ]);
        $course->id = 900001;
        $course->setAttribute('_preview_instructor', 'د. منى الخالدي');

        $user = new User(['name' => 'سارة العتيبي', 'email' => 'demo.recipient@emc.test']);
        $user->forceFill(['id' => 900002, 'timezone' => $hasZone ? $tz : null]);

        $base = CarbonImmutable::now('UTC')->addDays(14)->setTime(17, 0);
        $meetings = $this->meetings($oneSession, $base);

        $mail = match ($type) {
            'confirmed'    => $builder->confirmed($course, $meetings, $user, (string) $user->name, (string) $this->option('cause') ?: 'publish'),
            'updated'      => $this->updated($builder, $course, $meetings, $user, $oneSession, $base),
            'registration' => $builder->registration($course, $meetings, $user, (string) $user->name, true),
        };

        $mail = $this->withLocalPictures($mail);

        $out = (string) $this->option('out') ?: storage_path('app/previews/program-'.$type.'-'.$kind);
        $dir = dirname($out);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            $this->error("Cannot create {$dir}.");

            return self::FAILURE;
        }

        try {
            file_put_contents($out.'.html', $mail->render());
            file_put_contents($out.'.txt', $mail->renderText());
        } catch (Throwable $e) {
            $this->error('Rendering failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Subject : '.$mail->program['subject']);
        $this->line('To      : demo.recipient@emc.test (sample only, nothing is sent)');
        $this->line('HTML    : '.$out.'.html');
        $this->line('Text    : '.$out.'.txt');
        $this->line('ICS     : '.implode(', ', array_keys($mail->icsFiles)));

        return self::SUCCESS;
    }

    /** @return Collection<int, ProgramOccurrence> */
    private function meetings(bool $oneSession, CarbonImmutable $base): Collection
    {
        $count = $oneSession ? 1 : 3;
        $list  = collect();
        for ($i = 0; $i < $count; $i++) {
            $start = $base->addDays(7 * $i);
            $list->push($this->occurrence(900100 + $i, $i + 1, $oneSession ? null : 'اللقاء '.($i + 1).': '.['الأساسيات', 'التطبيق العملي', 'المشروع الختامي'][$i], $start, $start->addHours(2), (int) ($i > 0)));
        }

        return $list;
    }

    private function occurrence(int $id, int $sequence, ?string $title, CarbonImmutable $start, CarbonImmutable $end, int $revision = 0, string $status = ProgramOccurrence::STATUS_SCHEDULED): ProgramOccurrence
    {
        $o = new ProgramOccurrence();
        $o->forceFill([
            'id' => $id, 'course_id' => 900001, 'code' => 'prev'.$sequence, 'sequence' => $sequence, 'title' => $title,
            'starts_at' => $start->utc()->format('Y-m-d H:i:s'), 'ends_at' => $end->utc()->format('Y-m-d H:i:s'),
            'schedule_timezone' => AmsterdamWallClock::zoneName(), 'status' => $status, 'revision' => $revision,
        ]);

        return $o;
    }

    /** @param  Collection<int, ProgramOccurrence>  $meetings */
    private function updated(ProgramMailBuilder $builder, Course $course, Collection $meetings, User $user, bool $oneSession, CarbonImmutable $base): ProgramMailBase
    {
        // what the schedule WAS: the first meeting a day earlier and an hour earlier; for a course also a third meeting that is now gone
        // and a fourth that did not exist
        $previous = [];
        foreach ($meetings as $i => $m) {
            if ($i === 2) {
                continue;   // the third is «new» in the current schedule
            }
            $shift = $i === 0 ? -1 : 0;
            $previous[] = [
                'occurrence_id' => $m->id, 'code' => $m->code, 'sequence' => $m->sequence, 'title' => $m->title,
                'starts_at' => $m->starts_at->clone()->addDays($shift)->subHour()->format('Y-m-d H:i:s'),
                'ends_at'   => $m->ends_at->clone()->addDays($shift)->subHour()->format('Y-m-d H:i:s'),
                'status'    => 'scheduled', 'revision' => 0,
            ];
        }
        $all = $meetings->values();
        if (! $oneSession) {
            $previous[] = ['occurrence_id' => 900199, 'code' => 'gone', 'sequence' => 9, 'title' => 'لقاء إضافي', 'starts_at' => $base->addDays(30)->format('Y-m-d H:i:s'), 'ends_at' => $base->addDays(30)->addHours(2)->format('Y-m-d H:i:s'), 'status' => 'scheduled', 'revision' => 0];
        }

        return $builder->updated($course, $all, $previous, $user, (string) $user->name, false);
    }

    /** The preview shows the placeholder cover and the logo inline, so the page looks right offline (the real message uses public URLs). */
    private function withLocalPictures(ProgramMailBase $mail): ProgramMailBase
    {
        $data = $mail->program;
        $data['cover_embed'] = null;
        $data['cover_url']   = $this->option('no-cover') ? null : $this->asSource(storage_path('app/previews/placeholder-cover.png'));
        if ($this->option('cover') && $data['cover_url'] === null) {
            $this->warn('storage/app/previews/placeholder-cover.png does not exist, so there is no cover to show.');
        }
        $logo = $this->asSource(base_path('../emc-frontend/public/brand/logos/logo_full_white.png'));

        $class = $mail::class;

        return new $class($data, $mail->icsFiles, $logo);
    }

    private function asSource(string $path): ?string
    {
        if (! is_file($path)) {
            return null;
        }
        $mime = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'webp'        => 'image/webp',
            'gif'         => 'image/gif',
            default       => 'image/png',
        };

        return 'data:'.$mime.';base64,'.base64_encode((string) file_get_contents($path));
    }
}
