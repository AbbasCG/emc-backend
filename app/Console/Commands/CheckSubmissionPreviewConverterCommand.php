<?php

namespace App\Console\Commands;

use App\Services\SubmissionPreviews\OfficeConversionException;
use App\Services\SubmissionPreviews\OfficeToPdfConverter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * The check to run on a server BEFORE enabling Word previews (and after any change to LibreOffice, its fonts or the isolation
 * wrapper): it builds a small Arabic document, converts it the way the queue worker does (same user, same limits, same
 * wrapper) and reports what it found. Nothing is stored and nothing but this server is involved.
 */
class CheckSubmissionPreviewConverterCommand extends Command
{
    protected $signature = 'submissions:check-preview-converter';

    protected $description = 'Verify that this server can convert a Word document to PDF for the submission preview';

    public function handle(OfficeToPdfConverter $converter): int
    {
        $this->line('soffice  : '.(config('submission_previews.soffice') ?: '(not configured)'));
        $this->line('wrapper  : '.(config('submission_previews.wrapper') ?: '(none: network / filesystem isolation must come from the service unit)'));
        $this->line('timeout  : '.config('submission_previews.limits.timeout_seconds').' s   queue: '.config('submission_previews.queue'));
        $this->line('queue drv: '.config('queue.default').($this->laravel->environment('production') && config('queue.default') === 'sync' ? '  <-- "sync" runs the conversion inside the web request' : ''));

        $isolated = trim((string) config('submission_previews.wrapper')) !== '' || (bool) config('submission_previews.isolation_confirmed');
        if (! $isolated) {
            $this->warn($this->laravel->environment('production')
                ? 'NO ISOLATION CONFIGURED: in production previews stay OFF until SUBMISSION_PREVIEW_WRAPPER is set (or SUBMISSION_PREVIEW_ISOLATION_CONFIRMED=true once the worker unit isolates the process).'
                : 'No isolation configured (fine on a developer machine). In production set SUBMISSION_PREVIEW_WRAPPER or SUBMISSION_PREVIEW_ISOLATION_CONFIRMED=true.');
        }

        if (! $converter->isAvailable()) {
            $this->error('LibreOffice was not found. Set SUBMISSION_PREVIEW_SOFFICE (see docs/operations/SUBMISSION_DOCX_PREVIEW.md).');

            return self::FAILURE;
        }

        $work = storage_path('app'.DIRECTORY_SEPARATOR.'tmp'.DIRECTORY_SEPARATOR.'office-preview'.DIRECTORY_SEPARATOR.Str::uuid()->toString());
        File::ensureDirectoryExists($work, 0700);

        try {
            $docx = $work.DIRECTORY_SEPARATOR.'check.docx';
            $this->buildSampleDocument($docx);

            $started = microtime(true);
            $pdf = $converter->convert($docx, $work);
            $seconds = round(microtime(true) - $started, 1);

            $head = (string) file_get_contents($pdf, false, null, 0, 5);
            if ($head !== '%PDF-') {
                $this->error('The converter produced a file that is not a PDF.');

                return self::FAILURE;
            }

            $this->info("OK: a PDF of ".number_format((int) filesize($pdf))." bytes in {$seconds} s.");
            $this->line('Also check by eye that Arabic letters are joined and right-to-left (open the PDF from a real document, see the doc) and that fonts such as Amiri / Noto Naskh Arabic are installed.');

            return self::SUCCESS;
        } catch (OfficeConversionException $e) {
            $this->error('Conversion failed: '.$e->failureCode);

            return self::FAILURE;
        } finally {
            File::deleteDirectory($work);
        }
    }

    private function buildSampleDocument(string $path): void
    {
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:pPr><w:bidi/></w:pPr><w:r><w:rPr><w:rtl/></w:rPr><w:t>اختبار معاينة ملف Word في منصة EMC</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();
    }
}
