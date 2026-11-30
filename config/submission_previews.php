<?php

/*
|--------------------------------------------------------------------------
| In-browser preview of Word (.docx) submission attachments
|--------------------------------------------------------------------------
|
| A .docx cannot be shown by a browser, so the instructor's review window asks for a PDF of it. The PDF is produced ON
| EMC's OWN SERVER by LibreOffice in headless mode, in a background job, and kept on the PRIVATE disk. Nothing is sent to
| an outside service and there is no public link. Server requirements and the pre-deployment check:
| docs/operations/SUBMISSION_DOCX_PREVIEW.md.
|
| With no soffice binary configured (the default) the feature is simply OFF: the window says the preview is unavailable and
| offers the download, exactly as before.
*/

$env = static fn (string $key, mixed $default = null): mixed => env($key, $default);

return [
    /** Path (or command name) of LibreOffice's `soffice`. Empty = conversion disabled. */
    'soffice' => $env('SUBMISSION_PREVIEW_SOFFICE'),

    /**
     * Optional command prefix that isolates the conversion at OS level, space separated, e.g.
     *   "bwrap --unshare-all --die-with-parent --ro-bind /usr /usr --ro-bind /lib /lib --ro-bind /lib64 /lib64 --ro-bind /etc/fonts /etc/fonts --bind {workdir} {workdir} --dev /dev --proc /proc"
     *   "prlimit --as=2000000000 --cpu=90 --nproc=64 --"
     * `{workdir}` is replaced with the job's private temporary directory. Network isolation (no route out) is the one
     * thing the application cannot guarantee by itself: provide it here or with the service unit (see the doc).
     */
    'wrapper' => $env('SUBMISSION_PREVIEW_WRAPPER', ''),

    /**
     * Production only converts when the conversion is isolated. Either `wrapper` above is set, or this is true to confirm that
     * the queue worker's service unit already provides it (no network, read-only filesystem apart from the job directory,
     * memory / CPU / process limits). Anything else keeps previews OFF in production: a student's file is untrusted input.
     */
    'isolation_confirmed' => filter_var($env('SUBMISSION_PREVIEW_ISOLATION_CONFIRMED', false), FILTER_VALIDATE_BOOLEAN),

    /** At most this many conversions waiting or running at once; more are told «busy, try again in a moment». 0 = no cap. */
    'max_in_flight' => (int) $env('SUBMISSION_PREVIEW_MAX_IN_FLIGHT', 20),

    /** Disk for the generated PDFs. Empty = the private disk the attachments live on (assignment_uploads.disk). */
    'disk'      => $env('SUBMISSION_PREVIEW_DISK'),
    'directory' => 'submission-previews',

    /** Queue the conversion job runs on, and the worker has to listen to (`queue:work --queue=default,previews`). */
    'queue' => $env('SUBMISSION_PREVIEW_QUEUE', 'default'),

    'limits' => [
        'max_source_bytes' => (int) $env('SUBMISSION_PREVIEW_MAX_SOURCE_MB', 15) * 1048576,
        'max_pdf_bytes'    => (int) $env('SUBMISSION_PREVIEW_MAX_PDF_MB', 60) * 1048576,
        'timeout_seconds'  => (int) $env('SUBMISSION_PREVIEW_TIMEOUT', 90),
        // what the document may unpack to (the upload rules allow far more; the converter must not be fed a bomb)
        'max_unpacked_bytes' => (int) $env('SUBMISSION_PREVIEW_MAX_UNPACKED_MB', 100) * 1048576,
        'max_part_bytes'     => (int) $env('SUBMISSION_PREVIEW_MAX_PART_MB', 60) * 1048576,
    ],

    /** How long a preview may sit in a state before another request is allowed to start it again. */
    'recovery' => [
        'pending_after_seconds'    => 600,
        'processing_after_seconds' => 360,
        'failed_retry_seconds'     => 300,
        'max_attempts'             => 3,
    ],

    /** Previews nobody opened for this many days are deleted (they are rebuilt on demand). */
    'prune_after_days' => (int) $env('SUBMISSION_PREVIEW_PRUNE_DAYS', 30),
];
