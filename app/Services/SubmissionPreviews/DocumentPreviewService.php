<?php

namespace App\Services\SubmissionPreviews;

use App\Jobs\ConvertSubmissionDocumentJob;
use App\Models\SubmissionDocumentPreview as Preview;
use App\Services\AssignmentUploads\UploadedFileInspector;
use App\Services\AssignmentUploads\UploadRejectedException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;
use ZipArchive;

/**
 * The state machine behind «معاينة» of a Word document: request a preview (creating and queueing the conversion the first
 * time), and the conversion itself, which runs inside {@see ConvertSubmissionDocumentJob}.
 *
 * A preview belongs to a document's CONTENT (sha256), so:
 *  - the same bytes are converted once, however many times or by however many requests they are opened;
 *  - a replaced attachment has other bytes, hence another row: the old PDF can never be shown for it;
 *  - this class never decides who may see a preview. The caller has already authorised access to the ATTACHMENT, and only
 *    then asks for the preview of that attachment's bytes.
 */
class DocumentPreviewService
{
    /** failure code => [Arabic message for the instructor, whether trying again can help] */
    public const FAILURES = [
        'CORRUPT'            => ['الملف تالف أو ليس مستند Word سليمًا، فتعذّرت معاينته. يمكنك تنزيل الأصل.', false],
        'PASSWORD_PROTECTED' => ['الملف محمي بكلمة مرور فلا يمكن معاينته. نزّل الأصل أو اطلب من الطالب إعادة رفعه دون حماية.', false],
        'UNSAFE_CONTENT'     => ['يحتوي الملف على محتوى لا تُعرض معاينته (ماكرو أو ارتباط خارجي). يمكنك تنزيل الأصل.', false],
        'TOO_LARGE'          => ['حجم الملف أكبر من الحد المسموح لمعاينته. يمكنك تنزيل الأصل.', false],
        'TIMEOUT'            => ['استغرق تجهيز المعاينة وقتًا أطول من المسموح. أعد المحاولة بعد قليل أو نزّل الأصل.', true],
        'CONVERSION_FAILED'  => ['تعذّر تجهيز المعاينة. أعد المحاولة بعد قليل أو نزّل الأصل.', true],
        'SOURCE_MISSING'     => ['تعذّر قراءة الملف الأصلي لتجهيز معاينته. أعد المحاولة بعد قليل أو نزّل الأصل.', true],
        'UNAVAILABLE'        => ['معاينة ملفات Word غير متاحة حاليًا على الخادم. يمكنك تنزيل الأصل.', true],
        'BUSY'               => ['الخادم مشغول بتجهيز معاينات أخرى. أعد المحاولة بعد لحظات أو نزّل الأصل.', true],
        'NOT_READY'          => ['لم تُجهَّز معاينة هذا الملف بعد. يمكنك تنزيل الملف.', false],
    ];

    /** Upload-rule rejection reasons that mean «the content itself is unsafe», not «the file is broken». */
    private const UNSAFE_REASONS = ['macros', 'active_content', 'embedded_executable', 'external_relationship', 'doctype_forbidden'];

    /** Field instructions that make a word processor read from (or call out to) somewhere else. */
    private const FORBIDDEN_FIELDS = '/^\s*(INCLUDEPICTURE|INCLUDETEXT|LINK|DDE|DDEAUTO|IMPORT|AUTOTEXT|DATABASE|SUBSCRIBER)\b/i';

    public function __construct(private readonly OfficeToPdfConverter $converter)
    {
    }

    /**
     * True when previews can be produced here: the converter is installed AND, in production, it runs isolated. The
     * isolation (no network, read-only filesystem, memory limits) cannot be enforced by PHP, so production refuses to convert
     * student-supplied files without either a configured wrapper or an explicit confirmation that the service unit provides it.
     */
    public function isAvailable(): bool
    {
        if (! $this->converter->isAvailable()) {
            return false;
        }

        return ! app()->environment('production')
            || trim((string) config('submission_previews.wrapper')) !== ''
            || (bool) config('submission_previews.isolation_confirmed');
    }

    /**
     * Who may cost the server a conversion: instructors and admins reviewing the work. The student who submitted the file may
     * see a preview that already exists but never starts one (a student could otherwise queue endless distinct documents).
     */
    public static function mayStartFor(object $user, \App\Models\AssignmentSubmission $submission): bool
    {
        return (int) $user->id !== (int) $submission->user_id || in_array((string) ($user->role ?? ''), ['admin', 'super_admin'], true);
    }

    public function disk(): string
    {
        return (string) (config('submission_previews.disk') ?: config('assignment_uploads.disk', 'private'));
    }

    /**
     * @param  bool  $mayStart  false for a requester who may SEE a finished preview but must not cost the server a conversion
     *                          (the student who submitted the file): nothing is queued for them.
     * @return array{state:'ready', preview:Preview}|array{state:'preparing', preview:Preview}|array{state:'failed', code:string, message:string, retryable:bool}
     */
    public function request(string $sourceDisk, string $sourcePath, string $sha256, int $sourceSize, bool $mayStart = true): array
    {
        if (! $this->isAvailable()) {
            return $this->failed('UNAVAILABLE');
        }

        $recovery = (array) config('submission_previews.recovery');
        $max = (int) $recovery['max_attempts'];
        $preview = Preview::query()->where('sha256', $sha256)->first();

        if ($preview?->status === Preview::READY && $preview->pdf_path && Storage::disk($this->disk())->exists($preview->pdf_path)) {
            return ['state' => 'ready', 'preview' => $preview];
        }

        if (! $mayStart) {
            return $this->failed('NOT_READY');
        }

        if ($preview === null) {
            if ($this->busy()) {
                return $this->failed('BUSY');
            }
            try {
                $preview = Preview::create(['sha256' => $sha256, 'status' => Preview::PENDING, 'source_size' => $sourceSize, 'queued_at' => now()]);
            } catch (QueryException $e) {
                // Two requests for a brand-new document arrived together and the other one won: it dispatches the conversion.
                $preview = Preview::query()->where('sha256', $sha256)->first() ?? throw $e;

                return $this->describe($preview);
            }

            return $this->dispatch($preview, $sourceDisk, $sourcePath) ?? ['state' => 'preparing', 'preview' => $preview];
        }

        if ($preview->status === Preview::READY) {
            // the stored PDF vanished (pruned, disk replaced): build it again, but only a few times
            if ($preview->attempts >= $max) {
                return $this->failed('CONVERSION_FAILED', $preview);
            }
            if ($this->busy()) {
                return $this->failed('BUSY');
            }
            if ($this->transition($preview, Preview::READY, Preview::PENDING, ['queued_at' => now()])) {
                return $this->dispatch($preview, $sourceDisk, $sourcePath) ?? ['state' => 'preparing', 'preview' => $preview->refresh()];
            }

            return ['state' => 'preparing', 'preview' => $preview->refresh()];
        }

        if ($preview->status === Preview::PENDING && $preview->queued_at?->lt(now()->subSeconds((int) $recovery['pending_after_seconds']))) {
            // queued long ago and nobody took it (worker down / queue flushed): queue it again
            if (Preview::query()->whereKey($preview->id)->where('status', Preview::PENDING)->where('queued_at', $preview->queued_at)->update(['queued_at' => now()]) === 1) {
                return $this->dispatch($preview, $sourceDisk, $sourcePath) ?? ['state' => 'preparing', 'preview' => $preview->refresh()];
            }

            return ['state' => 'preparing', 'preview' => $preview->refresh()];
        }

        if ($preview->status === Preview::PROCESSING && $preview->started_at?->lt(now()->subSeconds((int) $recovery['processing_after_seconds']))) {
            // the worker died in the middle of it
            if ($preview->attempts >= $max) {
                $this->transition($preview, Preview::PROCESSING, Preview::FAILED, ['failure_code' => 'CONVERSION_FAILED', 'finished_at' => now()]);
            } elseif ($this->transition($preview, Preview::PROCESSING, Preview::PENDING, ['queued_at' => now()])) {
                return $this->dispatch($preview, $sourceDisk, $sourcePath) ?? ['state' => 'preparing', 'preview' => $preview->refresh()];
            }

            return $this->describe($preview->refresh());
        }

        if ($preview->status === Preview::FAILED) {
            $retryable = (self::FAILURES[$preview->failure_code][1] ?? false) === true;
            $cooled = $preview->finished_at === null || $preview->finished_at->lt(now()->subSeconds((int) $recovery['failed_retry_seconds']));

            if ($retryable && $cooled && $preview->attempts < $max) {
                if ($this->busy()) {
                    return $this->failed('BUSY');
                }
                if ($this->transition($preview, Preview::FAILED, Preview::PENDING, ['failure_code' => null, 'queued_at' => now()])) {
                    return $this->dispatch($preview, $sourceDisk, $sourcePath) ?? ['state' => 'preparing', 'preview' => $preview->refresh()];
                }

                return ['state' => 'preparing', 'preview' => $preview->refresh()];
            }
        }

        return $this->describe($preview);
    }

    /**
     * sha256 and size of a stored file that has no attachment row (a submission from before multi-file uploads): the
     * content is hashed as a stream, never loaded whole, and the result is remembered for as long as the file keeps the same
     * size and modification time, so a viewer polling every couple of seconds does not re-read the file each time.
     *
     * @return array{0:string,1:int}|null
     */
    public function fingerprint(string $disk, string $path): ?array
    {
        if (str_contains($path, '..') || ! Storage::disk($disk)->exists($path)) {
            return null;
        }

        $key = 'docpreview:fp:'.sha1($disk.'|'.$path.'|'.Storage::disk($disk)->size($path).'|'.Storage::disk($disk)->lastModified($path));
        $known = Cache::get($key);
        if (is_array($known) && isset($known[0], $known[1])) {
            return [(string) $known[0], (int) $known[1]];
        }

        $stream = Storage::disk($disk)->readStream($path);
        if (! is_resource($stream)) {
            return null;
        }

        try {
            $ctx = hash_init('sha256');
            $size = 0;
            while (! feof($stream)) {
                $chunk = fread($stream, 1048576);
                if ($chunk === false) {
                    return null;
                }
                $size += strlen($chunk);
                hash_update($ctx, $chunk);
            }
        } finally {
            fclose($stream);
        }

        $result = [hash_final($ctx), $size];
        Cache::put($key, $result, now()->addDay());

        return $result;
    }

    /** Counts a download of the finished PDF (at most once an hour per document) so unused previews can be pruned. */
    public function touchServed(Preview $preview): void
    {
        if ($preview->last_served_at === null || $preview->last_served_at->lt(now()->subHour())) {
            Preview::query()->whereKey($preview->id)->update(['last_served_at' => now()]);
        }
    }

    // ── the conversion (runs in the queue worker) ──────────────────────────────────────────────────────────────

    public function convert(int $previewId, string $sourceDisk, string $sourcePath): void
    {
        $claimed = Preview::query()->whereKey($previewId)->where('status', Preview::PENDING)->update([
            'status' => Preview::PROCESSING, 'started_at' => now(), 'failure_code' => null, 'attempts' => DB::raw('attempts + 1'),
        ]);
        if ($claimed !== 1) {
            return; // another worker has it, or it is already done
        }

        $work = null;

        try {
            $preview = Preview::query()->findOrFail($previewId);
            $work = $this->newWorkDir();

            $input = $work.DIRECTORY_SEPARATOR.'in.docx';
            $this->copySource($sourceDisk, $sourcePath, $input);

            // The bytes read now must be the bytes this preview stands for, or the PDF would be filed under the wrong content.
            if (! hash_equals($preview->sha256, (string) hash_file('sha256', $input))) {
                throw new OfficeConversionException('SOURCE_MISSING');
            }

            $this->assertSafeDocument($input);

            $pdf = $this->converter->convert($input, $work);
            $this->assertPdf($pdf);

            $path = trim((string) config('submission_previews.directory'), '/').'/'.substr($preview->sha256, 0, 2).'/'.$preview->sha256.'.pdf';
            $stream = fopen($pdf, 'rb');
            try {
                // `private` is configured not to throw: a failed write comes back as false and must not be reported as «ready»
                $written = is_resource($stream) && Storage::disk($this->disk())->writeStream($path, $stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
            if (! $written || ! Storage::disk($this->disk())->exists($path)) {
                throw new OfficeConversionException('CONVERSION_FAILED', 'The PDF could not be stored.');
            }

            // only the run that still owns the row may finish it
            Preview::query()->whereKey($preview->id)->where('status', Preview::PROCESSING)->update([
                'status' => Preview::READY, 'pdf_path' => $path, 'pdf_size' => (int) filesize($pdf), 'failure_code' => null, 'finished_at' => now(),
            ]);
        } catch (OfficeConversionException $e) {
            $this->markFailed($previewId, $e->failureCode);
        } catch (Throwable $e) {
            Log::error('Word preview conversion crashed.', ['preview' => $previewId, 'error' => $e->getMessage()]);
            $this->markFailed($previewId, 'CONVERSION_FAILED');
        } finally {
            if ($work !== null) {
                File::deleteDirectory($work);
            }
        }
    }

    /**
     * Called by the job when the queue gives up on it (killed by a deploy, worker timeout, crash outside the service) so the
     * row is never left «processing» forever. The cause is unknown, so the failure is the retryable «conversion failed», not
     * a verdict about the document.
     */
    public function abandon(int $previewId): void
    {
        Preview::query()->whereKey($previewId)->where('status', Preview::PROCESSING)
            ->update(['status' => Preview::FAILED, 'failure_code' => 'CONVERSION_FAILED', 'finished_at' => now()]);
    }

    /**
     * Deletes previews nobody opened for `prune_after_days` (and their PDFs); they are only a cache, the next open rebuilds
     * them. Failed rows are forgotten after a day so a document that failed under load gets a fresh chance. Returns how many
     * were removed.
     */
    public function prune(): int
    {
        $cutoff = now()->subDays(max(1, (int) config('submission_previews.prune_after_days')));
        $failedCutoff = now()->subDay();
        $removed = 0;

        $stale = fn ($q) => $q
            ->where(fn ($r) => $r->where('status', Preview::READY)
                ->where(fn ($s) => $s->where('last_served_at', '<', $cutoff)->orWhere(fn ($t) => $t->whereNull('last_served_at')->where('updated_at', '<', $cutoff))))
            ->orWhere(fn ($r) => $r->where('status', Preview::FAILED)->where('updated_at', '<', $failedCutoff));

        Preview::query()->where($stale)->chunkById(200, function ($rows) use (&$removed) {
            foreach ($rows as $p) {
                if ($p->pdf_path) {
                    Storage::disk($this->disk())->delete($p->pdf_path);
                }
                $p->delete();
                $removed++;
            }
        });

        return $removed;
    }

    // ── helpers ────────────────────────────────────────────────────────────────────────────────────────────────

    /** Too many conversions already waiting or running: new ones are refused for a moment instead of piling up. */
    private function busy(): bool
    {
        $cap = (int) config('submission_previews.max_in_flight', 20);

        return $cap > 0 && Preview::query()->whereIn('status', [Preview::PENDING, Preview::PROCESSING])->count() >= $cap;
    }

    /**
     * Queues the conversion. Returns null when it was queued, or the «failed» answer when the queue backend refused it
     * (the row is marked failed-and-retryable instead of sitting «pending» for minutes with nothing behind it).
     *
     * @return array{state:'failed', code:string, message:string, retryable:bool}|null
     */
    private function dispatch(Preview $preview, string $disk, string $path): ?array
    {
        try {
            ConvertSubmissionDocumentJob::dispatch($preview->id, $disk, $path)->onQueue((string) config('submission_previews.queue', 'default'));
        } catch (Throwable $e) {
            Log::error('Word preview could not be queued.', ['preview' => $preview->id, 'error' => $e->getMessage()]);
            Preview::query()->whereKey($preview->id)->where('status', Preview::PENDING)
                ->update(['status' => Preview::FAILED, 'failure_code' => 'CONVERSION_FAILED', 'finished_at' => now()]);

            return $this->failed('CONVERSION_FAILED');
        }

        return null;
    }

    /** Moves a row from one status to another only if it still is in the first (the guard against two requests racing). */
    private function transition(Preview $preview, string $from, string $to, array $extra = []): bool
    {
        return Preview::query()->whereKey($preview->id)->where('status', $from)->update(['status' => $to] + $extra) === 1;
    }

    /** @return array{state:'ready', preview:Preview}|array{state:'preparing', preview:Preview}|array{state:'failed', code:string, message:string, retryable:bool} */
    private function describe(Preview $preview): array
    {
        return match ($preview->status) {
            Preview::READY => ['state' => 'ready', 'preview' => $preview],
            Preview::FAILED => $this->failed((string) ($preview->failure_code ?: 'CONVERSION_FAILED'), $preview),
            default => ['state' => 'preparing', 'preview' => $preview],
        };
    }

    /**
     * «Retryable» is what the page tells the instructor, so it must be true only when a retry can really start: the kind of
     * failure allows it AND the attempts are not used up.
     *
     * @return array{state:'failed', code:string, message:string, retryable:bool}
     */
    private function failed(string $code, ?Preview $preview = null): array
    {
        [$message, $retryable] = self::FAILURES[$code] ?? self::FAILURES['CONVERSION_FAILED'];
        if ($retryable && $preview !== null && $preview->attempts >= (int) config('submission_previews.recovery.max_attempts')) {
            $retryable = false;
        }

        return ['state' => 'failed', 'code' => $code, 'message' => $message, 'retryable' => $retryable];
    }

    private function markFailed(int $id, string $code): void
    {
        Preview::query()->whereKey($id)->where('status', Preview::PROCESSING)
            ->update(['status' => Preview::FAILED, 'failure_code' => $code, 'finished_at' => now()]);
    }

    private function newWorkDir(): string
    {
        $dir = storage_path('app'.DIRECTORY_SEPARATOR.'tmp'.DIRECTORY_SEPARATOR.'office-preview'.DIRECTORY_SEPARATOR.Str::uuid()->toString());
        File::ensureDirectoryExists($dir, 0700);

        return $dir;
    }

    /** Copies the stored attachment into the job directory, refusing anything over the size limit. */
    private function copySource(string $disk, string $path, string $target): void
    {
        if (str_contains($path, '..') || ! Storage::disk($disk)->exists($path)) {
            throw new OfficeConversionException('SOURCE_MISSING');
        }

        $max = (int) config('submission_previews.limits.max_source_bytes');
        $in = Storage::disk($disk)->readStream($path);
        $out = fopen($target, 'wb');
        if (! is_resource($in) || ! is_resource($out)) {
            throw new OfficeConversionException('SOURCE_MISSING');
        }

        try {
            $copied = stream_copy_to_stream($in, $out, $max + 1);
        } finally {
            fclose($in);
            fclose($out);
        }

        if ($copied === false || $copied === 0) {
            throw new OfficeConversionException('SOURCE_MISSING');
        }
        if ($copied > $max) {
            throw new OfficeConversionException('TOO_LARGE');
        }
    }

    /**
     * Re-runs the upload rules on the stored copy (files stored before those rules existed were never checked by them), then
     * checks what those rules do not look at but the converter DOES read: every XML part (no DOCTYPE / ENTITY), the field
     * instructions of the text parts (nothing that reads from elsewhere) and the unpacked size. A password-protected document
     * is not a zip at all: it is an OLE container.
     *
     * @throws OfficeConversionException
     */
    private function assertSafeDocument(string $path): void
    {
        $head = (string) file_get_contents($path, false, null, 0, 8);
        if ($head === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") {
            throw new OfficeConversionException('PASSWORD_PROTECTED');
        }
        if (! str_starts_with($head, 'PK')) {
            throw new OfficeConversionException('CORRUPT');
        }

        try {
            app(UploadedFileInspector::class)->inspect(new UploadedFile($path, 'document.docx', null, null, true));
        } catch (UploadRejectedException $e) {
            throw new OfficeConversionException(match (true) {
                in_array($e->reason, self::UNSAFE_REASONS, true) => 'UNSAFE_CONTENT',
                $e->reason === 'too_large' => 'TOO_LARGE',
                default => 'CORRUPT',
            });
        }

        $this->assertPartsAreSafe($path);
    }

    /** @throws OfficeConversionException */
    private function assertPartsAreSafe(string $path): void
    {
        $limits = (array) config('submission_previews.limits');
        $maxTotal = (int) ($limits['max_unpacked_bytes'] ?? 104857600);
        $maxPart = (int) ($limits['max_part_bytes'] ?? 62914560);

        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new OfficeConversionException('CORRUPT');
        }

        try {
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = strtolower((string) $zip->getNameIndex($i));
                if ($stat === false) {
                    throw new OfficeConversionException('CORRUPT');
                }

                $total += (int) $stat['size'];
                if ($stat['size'] > $maxPart || $total > $maxTotal) {
                    throw new OfficeConversionException('TOO_LARGE');
                }

                $isXml = str_ends_with($name, '.xml') || str_ends_with($name, '.rels');
                if (! $isXml || $stat['size'] === 0) {
                    continue;
                }

                // the prolog is where a DOCTYPE / ENTITY has to be; UTF-16 parts are read as what they are
                $prolog = (string) $zip->getFromIndex($i, 65536);
                if (str_starts_with($prolog, "\xFF\xFE") || str_starts_with($prolog, "\xFE\xFF")) {
                    $prolog = (string) mb_convert_encoding($prolog, 'UTF-8', 'UTF-16');
                }
                if (preg_match('/<!\s*(DOCTYPE|ENTITY)/i', $prolog) === 1) {
                    throw new OfficeConversionException('UNSAFE_CONTENT');
                }

                // text parts: fields that read from elsewhere, and chunks of foreign markup, are not previewed
                if (str_starts_with($name, 'word/') && ! str_contains($name, '/_rels/') && $stat['size'] <= 20 * 1048576) {
                    $xml = (string) $zip->getFromIndex($i);
                    if (str_contains($xml, '<w:altChunk')) {
                        throw new OfficeConversionException('UNSAFE_CONTENT');
                    }
                    if (preg_match_all('/<w:instrText[^>]*>([^<]*)</', $xml, $m) > 0) {
                        foreach ($m[1] as $instruction) {
                            if (preg_match(self::FORBIDDEN_FIELDS, html_entity_decode($instruction)) === 1) {
                                throw new OfficeConversionException('UNSAFE_CONTENT');
                            }
                        }
                    }
                    if (preg_match_all('/<w:fldSimple[^>]*\sw:instr="([^"]*)"/', $xml, $m) > 0) {
                        foreach ($m[1] as $instruction) {
                            if (preg_match(self::FORBIDDEN_FIELDS, html_entity_decode($instruction)) === 1) {
                                throw new OfficeConversionException('UNSAFE_CONTENT');
                            }
                        }
                    }
                }
            }
        } finally {
            $zip->close();
        }
    }

    /** @throws OfficeConversionException */
    private function assertPdf(string $pdf): void
    {
        $size = @filesize($pdf);
        $head = $size ? (string) file_get_contents($pdf, false, null, 0, 5) : '';

        if ($size === false || $size < 100 || $head !== '%PDF-') {
            throw new OfficeConversionException('CONVERSION_FAILED');
        }
        if ($size > (int) config('submission_previews.limits.max_pdf_bytes')) {
            throw new OfficeConversionException('TOO_LARGE');
        }
    }
}
