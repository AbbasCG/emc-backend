<?php

namespace App\Console\Commands;

use App\Mail\InstructorCourseInvitationMail;
use App\Services\InstructorInvitationService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Renders the «دعوة مدرب جديد» message to local files so its look can be checked in a browser. LOCAL ONLY: it refuses to run anywhere but
 * the local / testing environments, writes no database row, sends nothing, and uses a made-up course, a made-up address and a link that
 * carries a random placeholder (never a real token).
 *
 *   php artisan instructor-invitation:preview-mail [--course="التسويق الرقمي"] [--email=demo.instructor@emc.test] [--out=path]
 *
 * Writes <out>.html and <out>.txt (default: storage/app/previews/instructor-invitation).
 */
class PreviewInstructorInvitationMailCommand extends Command
{
    protected $signature = 'instructor-invitation:preview-mail
                            {--course=التسويق الرقمي : the course name shown in the message}
                            {--email=demo.instructor@emc.test : the sample address (only shown in the output, never mailed)}
                            {--out= : base path of the files to write (without extension)}';

    protected $description = 'Render the instructor invitation message to local HTML + text files for a visual check (local environments only; sends nothing).';

    public function handle(InstructorInvitationService $service): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('This preview is for local development only; it does not run in '.app()->environment().'.');

            return self::FAILURE;
        }

        $course = trim((string) $this->option('course')) ?: 'التسويق الرقمي';
        $email = trim((string) $this->option('email')) ?: 'demo.instructor@emc.test';
        $url = rtrim((string) config('app.frontend_url', config('app.url')), '/').'/instructor-invitation#t='.Str::random(64);

        $mail = new InstructorCourseInvitationMail($course, $url, $service->expiresText());

        $base = (string) $this->option('out') ?: storage_path('app/previews/instructor-invitation');
        $dir = dirname($base);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            $this->error("Cannot create {$dir}.");

            return self::FAILURE;
        }

        $html = $mail->render();
        $text = view('emails.instructor-course-invitation-text', [
            'courseTitle'  => $course,
            'inviteUrl'    => $url,
            'expiresText'  => $service->expiresText(),
            'supportEmail' => (string) config('mail.support_email', 'support@edumc.nl'),
            'supportName'  => (string) config('mail.support_name', 'EMC Support'),
        ])->render();

        file_put_contents($base.'.html', $html);
        file_put_contents($base.'.txt', $text);

        $this->info('Subject : '.InstructorCourseInvitationMail::subjectFor($course));
        $this->line("To      : {$email} (sample only, nothing is sent)");
        $this->line('HTML    : '.$base.'.html');
        $this->line('Text    : '.$base.'.txt');

        return self::SUCCESS;
    }
}
