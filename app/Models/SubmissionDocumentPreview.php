<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The PDF generated from one Word document's content (keyed by the content's sha256).
 *
 * @property int $id
 * @property string $sha256
 * @property string $status pending|processing|ready|failed
 * @property string|null $failure_code
 * @property string|null $pdf_path
 */
class SubmissionDocumentPreview extends Model
{
    public const PENDING = 'pending';
    public const PROCESSING = 'processing';
    public const READY = 'ready';
    public const FAILED = 'failed';

    protected $guarded = [];

    protected $casts = [
        'queued_at'      => 'datetime',
        'started_at'     => 'datetime',
        'finished_at'    => 'datetime',
        'last_served_at' => 'datetime',
    ];
}
