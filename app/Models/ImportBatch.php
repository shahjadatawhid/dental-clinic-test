<?php

namespace App\Models;

use App\Enums\ImportBatchStatus;
use App\Imports\Importer;
use App\Imports\ImporterRegistry;
use App\Models\Concerns\HasUserstamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One uploaded file and what importing it did (M14). Progress counters change on every
 * chunk, so batches are not Auditable; uploading, running and undoing are recorded with
 * Audit::record instead. Never deleted: the file itself is removed after a while, the
 * counts and mapping stay.
 *
 * @property int $id
 * @property string $importer
 * @property string $file_name
 * @property string|null $file_path
 * @property int $file_size
 * @property int $sheet_index
 * @property string|null $sheet_name
 * @property int $header_row
 * @property list<string>|null $headers
 * @property array<int, string>|null $mapping
 * @property array<string, array<string, mixed>>|null $value_map
 * @property array<string, mixed>|null $options
 * @property ImportBatchStatus $status
 * @property int $total_rows
 * @property int $processed_rows
 * @property int $created_count
 * @property int $updated_count
 * @property int $skipped_count
 * @property int $failed_count
 * @property string|null $error_file_path
 * @property string|null $failure
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $files_removed_at
 * @property Carbon|null $reverted_at
 * @property int|null $reverted_by
 * @property string|null $revert_reason
 * @property int|null $created_by
 * @property Carbon $created_at
 * @property-read User|null $creator
 */
class ImportBatch extends Model
{
    use HasUserstamps;

    protected $fillable = ['importer', 'file_name', 'file_path', 'file_size', 'sheet_index', 'sheet_name', 'header_row', 'headers', 'mapping', 'value_map', 'options'];

    protected $attributes = ['status' => 'uploaded'];

    protected function casts(): array
    {
        return [
            'headers' => 'array',
            'mapping' => 'array',
            'value_map' => 'array',
            'options' => 'array',
            'status' => ImportBatchStatus::class,
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'files_removed_at' => 'datetime',
            'reverted_at' => 'datetime',
        ];
    }

    public function importerInstance(): Importer
    {
        return app(ImporterRegistry::class)->get($this->importer);
    }

    /** @return HasMany<ImportRecord, $this> */
    public function records(): HasMany
    {
        return $this->hasMany(ImportRecord::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Share of rows done, 0–100. */
    public function progress(): int
    {
        return $this->total_rows > 0 ? (int) min(100, floor($this->processed_rows * 100 / $this->total_rows)) : 0;
    }

    public function option(string $key, mixed $default = null): mixed
    {
        return ($this->options ?? [])[$key] ?? $default;
    }
}
