<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * A record an import created or filled in, and the row it came from, so the import can
 * be undone and traced back to the file.
 *
 * @property int $id
 * @property int $import_batch_id
 * @property string $record_type
 * @property int $record_id
 * @property string $action
 * @property int $row_number
 * @property Carbon|null $reverted_at
 * @property string|null $kept_reason
 * @property-read ImportBatch $batch
 * @property-read Model|null $record
 */
class ImportRecord extends Model
{
    public const CREATED = 'created';

    public const UPDATED = 'updated';

    protected $fillable = ['import_batch_id', 'record_type', 'record_id', 'action', 'row_number'];

    protected function casts(): array
    {
        return ['reverted_at' => 'datetime'];
    }

    /** @return BelongsTo<ImportBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class, 'import_batch_id');
    }

    /** @return MorphTo<Model, $this> */
    public function record(): MorphTo
    {
        return $this->morphTo();
    }
}
