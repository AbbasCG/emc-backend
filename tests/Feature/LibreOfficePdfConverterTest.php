<?php

namespace Tests\Feature;

use App\Services\SubmissionPreviews\LibreOfficePdfConverter;
use App\Services\SubmissionPreviews\OfficeConversionException;
use Tests\TestCase;

/**
 * What the LibreOffice runner puts on the command line and in the environment (the engine itself is exercised by
 * `submissions:check-preview-converter` on the server). Nothing here starts LibreOffice.
 */
class LibreOfficePdfConverterTest extends TestCase
{
    private function converter(): LibreOfficePdfConverter
    {
        return new LibreOfficePdfConverter();
    }

    public function test_it_is_off_until_a_binary_is_configured_and_exists(): void
    {
        config(['submission_previews.soffice' => '']);
        $this->assertFalse($this->converter()->isAvailable());

        config(['submission_previews.soffice' => 'definitely-not-installed-soffice']);
        $this->assertFalse($this->converter()->isAvailable());

        config(['submission_previews.soffice' => PHP_BINARY]);   // any real file stands in for the binary
        $this->assertTrue($this->converter()->isAvailable());

        config(['submission_previews.soffice' => '']);
        $this->expectException(OfficeConversionException::class);
        $this->converter()->convert('x.docx', sys_get_temp_dir());
    }

    public function test_the_command_is_an_argument_list_with_headless_flags_and_a_private_profile_and_output(): void
    {
        config(['submission_previews.wrapper' => '']);
        $cmd = $this->converter()->commandFor('/usr/bin/soffice', '/w/job-1/in.docx', '/w/job-1');

        $this->assertSame('/usr/bin/soffice', $cmd[0]);
        foreach (['--headless', '--norestore', '--nolockcheck', '--nodefault', '--nologo', '--convert-to'] as $flag) {
            $this->assertContains($flag, $cmd);
        }
        $this->assertContains('pdf:writer_pdf_Export', $cmd);
        $this->assertContains('-env:UserInstallation=file:///w/job-1/profile', $cmd);
        $this->assertSame('/w/job-1'.DIRECTORY_SEPARATOR.'out', $cmd[array_search('--outdir', $cmd, true) + 1]);
        $this->assertSame('/w/job-1/in.docx', end($cmd));
        // nothing is a shell string: every element is one argument
        $this->assertNotContains('sh', $cmd);
    }

    public function test_the_wrapper_comes_first_and_gets_the_job_directory(): void
    {
        config(['submission_previews.wrapper' => 'prlimit --as=2000000000 --  bwrap --bind {workdir} {workdir}']);
        $cmd = $this->converter()->commandFor('/usr/bin/soffice', '/w/job-1/in.docx', '/w/job-1');

        $this->assertSame(['prlimit', '--as=2000000000', '--', 'bwrap', '--bind', '/w/job-1', '/w/job-1', '/usr/bin/soffice'], array_slice($cmd, 0, 8));
    }

    public function test_a_directory_with_spaces_or_a_hash_still_makes_a_valid_profile_url_and_windows_drive_letters_keep_their_colon(): void
    {
        config(['submission_previews.wrapper' => '']);

        $linux = $this->converter()->commandFor('soffice', '/srv/my app/#1/in.docx', '/srv/my app/#1');
        $this->assertContains('-env:UserInstallation=file:///srv/my%20app/%231/profile', $linux);

        $windows = $this->converter()->commandFor('soffice', 'D:\\xampp\\store 1\\in.docx', 'D:\\xampp\\store 1');
        $this->assertContains('-env:UserInstallation=file:///D:/xampp/store%201/profile', $windows);
    }

    public function test_the_environment_drops_every_secret_and_points_home_and_temp_inside_the_job(): void
    {
        putenv('APP_KEY_LEAK_PROBE=base64:secret');
        putenv('DB_PASSWORD_LEAK_PROBE=hunter2');
        $_ENV['STRIPE_SECRET_LEAK_PROBE'] = 'sk_live_x';
        $_SERVER['AWS_SECRET_ACCESS_KEY_LEAK_PROBE'] = 'aws';

        try {
            $env = $this->converter()->environment('/w/job-1', '/w/job-1/tmp');
        } finally {
            putenv('APP_KEY_LEAK_PROBE');
            putenv('DB_PASSWORD_LEAK_PROBE');
            unset($_ENV['STRIPE_SECRET_LEAK_PROBE'], $_SERVER['AWS_SECRET_ACCESS_KEY_LEAK_PROBE']);
        }

        foreach (['APP_KEY_LEAK_PROBE', 'DB_PASSWORD_LEAK_PROBE', 'STRIPE_SECRET_LEAK_PROBE', 'AWS_SECRET_ACCESS_KEY_LEAK_PROBE'] as $secret) {
            $this->assertArrayHasKey($secret, $env);
            $this->assertFalse($env[$secret], "{$secret} must be removed from the child's environment");
        }
        $this->assertSame('/w/job-1', $env['HOME']);
        $this->assertSame('/w/job-1/tmp', $env['TMPDIR']);
        $this->assertSame('/w/job-1/tmp', $env['TEMP']);
        $this->assertSame('C.UTF-8', $env['LANG']);
        // what is left of the parent's environment is only the allow-list
        $kept = array_keys(array_filter($env, fn ($v) => $v !== false));
        $this->assertEmpty(array_diff($kept, ['PATH', 'Path', 'SystemRoot', 'SYSTEMROOT', 'windir', 'WINDIR', 'COMSPEC', 'PATHEXT', 'HOME', 'USERPROFILE', 'TMPDIR', 'TEMP', 'TMP', 'LANG', 'LC_ALL']));
    }
}
