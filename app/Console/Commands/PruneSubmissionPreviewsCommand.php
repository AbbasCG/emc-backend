<?php

namespace App\Console\Commands;

use App\Services\SubmissionPreviews\DocumentPreviewService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class PruneSubmissionPreviewsCommand extends Command
{
    protected $signature = 'submissions:prune-previews';

    protected $description = 'Delete Word-attachment previews nobody opened for a while (they are rebuilt on demand) and leftover conversion directories';

    public function handle(DocumentPreviewService $previews): int
    {
        $removed = $previews->prune();
        $this->info("Removed {$removed} unused preview(s).");

        // A conversion directory is removed by the job itself, success or failure; one still here after an hour was left by a killed worker.
        $base = storage_path('app'.DIRECTORY_SEPARATOR.'tmp'.DIRECTORY_SEPARATOR.'office-preview');
        $stale = 0;
        if (is_dir($base)) {
            foreach (File::directories($base) as $dir) {
                if (filemtime($dir) < now()->subHour()->getTimestamp()) {
                    File::deleteDirectory($dir);
                    $stale++;
                }
            }
        }
        $this->info("Removed {$stale} leftover conversion folder(s).");

        return self::SUCCESS;
    }
}
