<?php

namespace App\Services\SubmissionPreviews;

/**
 * Turns an already-validated Word document into a PDF, locally. The only implementation is LibreOffice headless
 * ({@see LibreOfficePdfConverter}); the interface exists so tests (and a future engine) plug in without touching the job.
 */
interface OfficeToPdfConverter
{
    /** True when the engine is installed and configured on this server. */
    public function isAvailable(): bool;

    /**
     * @param  string  $inputPath  a private copy of the document inside `$workDir`
     * @param  string  $workDir    a private, empty, per-job directory the engine may write in; removed by the caller
     * @return string  path of the produced PDF (inside `$workDir`)
     *
     * @throws OfficeConversionException
     */
    public function convert(string $inputPath, string $workDir): string;
}
