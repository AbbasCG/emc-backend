<?php

namespace App\Console\Commands;

use App\Mail\InstructorCourseInvitationMail;
use App\Models\Course;
use App\Services\InstructorInvitationService;
use App\Support\InstructorInvitationMailData;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Renders the «دعوة مدرب جديد» message to local files so its look can be checked in a browser. LOCAL ONLY: it refuses to run anywhere but
 * the local / testing environments, writes no database row, sends nothing, and uses a made-up program, a made-up address and a link that
 * carries a random placeholder (never a real token).
 *
 *   php artisan instructor-invitation:preview-mail [--kind=workshop|course] [--course="التسويق الرقمي"] [--email=demo.instructor@emc.test]
 *       [--cover=<local file or URL> | --no-cover] [--date=2026-12-17] [--end-date=2027-01-14] [--start=18:00] [--end=20:00]
 *       [--mode=online|offline|hybrid] [--location="..."] [--logo=<local file or URL>] [--out=path]
 *
 * Writes <out>.html and <out>.txt (default: storage/app/previews/instructor-invitation). A local cover / logo file is inlined into the HTML
 * (data URI) so the page looks right offline; the real message uses public URLs.
 */
class PreviewInstructorInvitationMailCommand extends Command
{
    protected $signature = 'instructor-invitation:preview-mail
                            {--course=التسويق الرقمي : the program name shown in the message}
                            {--kind=workshop : workshop (one session) or course (several days)}
                            {--email=demo.instructor@emc.test : the sample address (only shown in the output, never mailed)}
                            {--cover= : a local image file or a URL for the cover (default: storage/app/previews/placeholder-cover.png when it exists)}
                            {--no-cover : preview a program without a cover image}
                            {--date= : start date, Y-m-d (default: two weeks from today)}
                            {--end-date= : end date for a course, Y-m-d (default: four weeks from today)}
                            {--start= : start time, HH:mm (default 18:00)}
                            {--end= : end time, HH:mm (default 20:00)}
                            {--mode=offline : online, offline or hybrid}
                            {--location=قاعة التدريب — مركز EMC، أمستردام : where it takes place (shown for offline / hybrid)}
                            {--description= : the program description (default: a short sample)}
                            {--logo= : a local image file or a URL for the logo (default: the white logo of the sibling frontend checkout when found)}
                            {--out= : base path of the files to write (without extension)}';

    protected $description = 'Render the instructor invitation message to local HTML + text files for a visual check (local environments only; sends nothing).';

    public function handle(InstructorInvitationService $service): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('This preview is for local development only; it does not run in '.app()->environment().'.');

            return self::FAILURE;
        }

        $title = trim((string) $this->option('course')) ?: 'التسويق الرقمي';
        $email = trim((string) $this->option('email')) ?: 'demo.instructor@emc.test';
        $kind = strtolower(trim((string) $this->option('kind'))) ?: 'workshop';
        if (! in_array($kind, ['workshop', 'course'], true)) {
            $this->error('--kind must be workshop or course.');

            return self::FAILURE;
        }
        $url = rtrim((string) config('app.frontend_url', config('app.url')), '/').'/instructor-invitation#t='.Str::random(64);

        $base = (string) $this->option('out') ?: storage_path('app/previews/instructor-invitation');
        $dir = dirname($base);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            $this->error("Cannot create {$dir}.");

            return self::FAILURE;
        }

        // an UNSAVED course: the same builder the real send uses reads it, so the preview cannot drift from what is mailed
        $oneSession = $kind === 'workshop';
        $date = trim((string) $this->option('date')) ?: now()->addDays(14)->toDateString();
        $course = new Course([
            'title'          => $title,
            'program_type'   => $oneSession ? 'one_session' : 'course',
            'session_format' => $oneSession ? 'workshop_single_session' : null,
            'location_type'  => in_array($this->option('mode'), ['online', 'offline', 'hybrid'], true) ? $this->option('mode') : 'offline',
            'location'       => (string) $this->option('location'),
            'description'    => trim((string) $this->option('description')) ?: '<p>برنامج تدريبي عملي يتناول أساسيات الموضوع وتطبيقاته، ويناسب المبتدئين والمهتمين بتطوير مهاراتهم.</p>',
            'start_date'     => $date,
            'end_date'       => $oneSession ? $date : (trim((string) $this->option('end-date')) ?: now()->addDays(28)->toDateString()),
            'start_time'     => trim((string) $this->option('start')) ?: '18:00',
            'end_time'       => trim((string) $this->option('end')) ?: '20:00',
        ]);

        $program = InstructorInvitationMailData::fromCourse($course);
        $program['cover_embed'] = null;
        $program['cover_url'] = $this->option('no-cover') ? null : $this->asSource($this->option('cover') ?: storage_path('app/previews/placeholder-cover.png'));

        $logo = $this->asSource($this->option('logo') ?: base_path('../emc-frontend/public/brand/logos/logo_full_white.png'));

        $mail = new InstructorCourseInvitationMail($title, $url, $service->expiresText(), null, null, $program, $logo);

        $html = $mail->render();
        $text = view($mail->content()->text, $mail->viewData() + [
            'courseTitle' => $title,
            'inviteUrl'   => $url,
            'expiresText' => $service->expiresText(),
        ])->render();

        file_put_contents($base.'.html', $html);
        file_put_contents($base.'.txt', $text);

        $this->info('Subject : '.$mail->envelope()->subject);
        $this->line("To      : {$email} (sample only, nothing is sent)");
        $this->line('HTML    : '.$base.'.html');
        $this->line('Text    : '.$base.'.txt');

        return self::SUCCESS;
    }

    /** A URL stays as it is; an existing local image becomes a data URI; anything else is null (the page then shows its text fallback). */
    private function asSource(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        if (preg_match('#^https?://#i', $value) === 1) {
            return $value;
        }
        if (! is_file($value)) {
            return null;
        }

        $mime = match (strtolower(pathinfo($value, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'webp'        => 'image/webp',
            'gif'         => 'image/gif',
            default       => 'image/png',
        };

        return 'data:'.$mime.';base64,'.base64_encode((string) file_get_contents($value));
    }
}
