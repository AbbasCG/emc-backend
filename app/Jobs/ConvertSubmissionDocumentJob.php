<?php

namespace App\Jobs;

use App\Services\SubmissionPreviews\DocumentPreviewService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Converts ONE Word attachment to a PDF in the background (LibreOffice headless, see DocumentPreviewService). It carries only
 * ids and a storage path, never the file. One attempt: the service's own state machine decides when a failed preview may be
 * tried again, so the queue must not retry a conversion behind its back.
 */
class ConvertSubmissionDocumentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    /** Set from the config in the constructor; declared so it is not a dynamic property. */
    public int $timeout = 150;

    public function __construct(
        public readonly int $previewId,
        public readonly string $disk,
        public readonly string $path,
    ) {
        // the worker's own limit sits above the converter's timeout so the converter times out first and says why
        $this->timeout = (int) config('submission_previews.limits.timeout_seconds', 90) + 60;
    }

    public function handle(DocumentPreviewService $previews): void
    {
        $previews->convert($this->previewId, $this->disk, $this->path);
    }

    public function failed(?Throwable $e): void
    {
        // killed by the worker's timeout or crashed outside the service: never leave the row «processing» forever
        app(DocumentPreviewService::class)->abandon($this->previewId);
    }
}
