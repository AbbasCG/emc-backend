<?php

namespace App\Services\SubmissionPreviews;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * LibreOffice in headless mode, run as a child process of the queue worker with:
 *  - a PRIVATE per-job profile directory whose settings switch macros OFF (security level "very high" + execution disabled).
 *    (Remote pictures / INCLUDEPICTURE fields were tried against a local listener with LibreOffice 26.8 in headless
 *    conversion: no request was made with any link-update setting. That is an observation about one version, not a guarantee,
 *    so NETWORK ISOLATION below stays the control that matters);
 *  - an environment stripped of EVERYTHING but what the engine needs: the application's secrets (APP_KEY, DB_*, API keys,
 *    cloud credentials) never reach it;
 *  - a hard wall-clock timeout (the process is killed when it expires);
 *  - an optional OS-level wrapper (`submission_previews.wrapper`) for the isolation PHP cannot give: no network, a
 *    read-only filesystem except the job directory, memory / CPU / process limits.
 * The input is a copy that was already validated as a macro-free OOXML package with no external relationships
 * ({@see DocumentPreviewService}); this class does not trust that and still gives the engine no network and no secrets.
 */
final class LibreOfficePdfConverter implements OfficeToPdfConverter
{
    /** Variables the engine may inherit; everything else is removed. */
    private const ENV_ALLOW = ['PATH', 'Path', 'SystemRoot', 'SYSTEMROOT', 'windir', 'WINDIR', 'COMSPEC', 'PATHEXT'];

    private const REGISTRY = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<oor:items xmlns:oor="http://openoffice.org/2001/registry" xmlns:xs="http://www.w3.org/2001/XMLSchema" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
<item oor:path="/org.openoffice.Office.Common/Security/Scripting"><prop oor:name="MacroSecurityLevel" oor:op="fuse"><value>3</value></prop></item>
<item oor:path="/org.openoffice.Office.Common/Security/Scripting"><prop oor:name="DisableMacrosExecution" oor:op="fuse"><value>true</value></prop></item>
<item oor:path="/org.openoffice.Office.Common/Security/Scripting"><prop oor:name="WarnAlienFormatOpen" oor:op="fuse"><value>false</value></prop></item>
<item oor:path="/org.openoffice.Office.Common/Misc"><prop oor:name="FirstRun" oor:op="fuse"><value>false</value></prop></item>
</oor:items>
XML;

    /** Resolved once per instance (the container keeps one): a page listing many attachments must not search the PATH for each. */
    private ?string $resolved = null;

    private bool $resolvedDone = false;

    public function isAvailable(): bool
    {
        return $this->binary() !== null;
    }

    public function convert(string $inputPath, string $workDir): string
    {
        $binary = $this->binary() ?? throw new OfficeConversionException('UNAVAILABLE');

        $profile = $workDir.DIRECTORY_SEPARATOR.'profile';
        $out = $workDir.DIRECTORY_SEPARATOR.'out';
        $tmp = $workDir.DIRECTORY_SEPARATOR.'tmp';
        foreach ([$profile.DIRECTORY_SEPARATOR.'user', $out, $tmp] as $dir) {
            if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
                throw new OfficeConversionException('CONVERSION_FAILED', 'Cannot create the job directory.');
            }
        }
        file_put_contents($profile.DIRECTORY_SEPARATOR.'user'.DIRECTORY_SEPARATOR.'registrymodifications.xcu', self::REGISTRY);

        $command = $this->commandFor($binary, $inputPath, $workDir);

        $limits = (array) config('submission_previews.limits');
        $timeout = max(10, (int) ($limits['timeout_seconds'] ?? 90));

        $process = new Process($command, $workDir, $this->environment($workDir, $tmp), null, $timeout);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            $process->stop(0);
            throw new OfficeConversionException('TIMEOUT');
        } finally {
            // Process::stop() signals only the process it started; LibreOffice starts helper processes of its own that can
            // outlive it. Everything that was started for THIS job carries its unique directory on its command line.
            $this->sweep($workDir);
        }

        $pdf = $out.DIRECTORY_SEPARATOR.pathinfo($inputPath, PATHINFO_FILENAME).'.pdf';

        if (! $process->isSuccessful() || ! is_file($pdf)) {
            Log::warning('Word preview: the converter produced no PDF.', [
                'exit'   => $process->getExitCode(),
                'stderr' => mb_substr($process->getErrorOutput(), 0, 500),
            ]);

            throw new OfficeConversionException('CONVERSION_FAILED');
        }

        return $pdf;
    }

    private function binary(): ?string
    {
        if ($this->resolvedDone) {
            return $this->resolved;
        }

        $configured = trim((string) config('submission_previews.soffice'));
        $found = match (true) {
            $configured === '' => null,
            is_file($configured) => $configured,
            default => (new ExecutableFinder())->find($configured),
        };
        $this->resolved = $found;
        $this->resolvedDone = true;

        return $found;
    }

    /**
     * The exact command line (array form: no shell, nothing is interpreted).
     *
     * @internal public for tests
     * @return list<string>
     */
    public function commandFor(string $binary, string $inputPath, string $workDir): array
    {
        return [
            ...$this->wrapper($workDir),
            $binary,
            '--headless', '--norestore', '--nolockcheck', '--nodefault', '--nologo', '--nofirststartwizard',
            '-env:UserInstallation='.$this->fileUrl($workDir.DIRECTORY_SEPARATOR.'profile'),
            '--convert-to', 'pdf:writer_pdf_Export',
            '--outdir', $workDir.DIRECTORY_SEPARATOR.'out',
            $inputPath,
        ];
    }

    /** Ends whatever is still running with this job's directory on its command line (best effort, never throws). */
    private function sweep(string $workDir): void
    {
        try {
            if (PHP_OS_FAMILY === 'Windows') {
                $needle = str_replace("'", "''", $workDir);
                $script = "Get-CimInstance Win32_Process | Where-Object { \$_.ProcessId -ne \$PID -and \$_.CommandLine -and \$_.CommandLine.Contains('{$needle}') } | ForEach-Object { Stop-Process -Id \$_.ProcessId -Force -ErrorAction SilentlyContinue }";
                (new Process(['powershell', '-NoProfile', '-NonInteractive', '-Command', $script], null, null, null, 20))->run();
            } else {
                (new Process(['pkill', '-KILL', '-f', $workDir], null, null, null, 10))->run();
            }
        } catch (\Throwable) {
            // nothing more can be done from here; the prune command also removes leftover directories
        }
    }

    /** @return list<string> */
    private function wrapper(string $workDir): array
    {
        $wrapper = trim((string) config('submission_previews.wrapper'));
        if ($wrapper === '') {
            return [];
        }

        return array_values(array_filter(
            array_map(fn (string $part) => str_replace('{workdir}', $workDir, $part), preg_split('/\s+/', $wrapper) ?: []),
            fn (string $part) => $part !== '',
        ));
    }

    /**
     * Symfony merges this array over the parent's environment and REMOVES a variable whose value is `false`: every inherited
     * variable that is not on the allow-list is removed, and the home / temp locations point inside the job directory.
     *
     * @return array<string, string|false>
     */
    public function environment(string $workDir, string $tmp): array
    {
        $inherited = array_keys(array_merge(getenv() ?: [], $_ENV, $_SERVER));
        $env = array_fill_keys($inherited, false);

        foreach (self::ENV_ALLOW as $key) {
            $value = getenv($key);
            if ($value !== false) {
                $env[$key] = $value;
            }
        }

        // array_replace, not `+`: the job's own values must win over the `false` markers above.
        return array_replace($env, [
            'HOME' => $workDir, 'USERPROFILE' => $workDir, 'TMPDIR' => $tmp, 'TEMP' => $tmp, 'TMP' => $tmp,
            'LANG' => 'C.UTF-8', 'LC_ALL' => 'C.UTF-8',
        ]);
    }

    /** `file:///` URL of a directory, every path segment percent-encoded (a space, `#` or `%` in the path must not break it). */
    private function fileUrl(string $path): string
    {
        $segments = array_map('rawurlencode', explode('/', ltrim(str_replace('\\', '/', $path), '/')));
        // the Windows drive letter keeps its colon: file:///D:/dir
        if (isset($segments[0]) && preg_match('/^[A-Za-z]%3A$/', $segments[0]) === 1) {
            $segments[0] = substr($segments[0], 0, 1).':';
        }

        return 'file:///'.implode('/', $segments);
    }
}
