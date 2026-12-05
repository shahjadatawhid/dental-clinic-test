<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An accounting period (M09-06). Changed only through App\Actions\Closing\AccountingPeriods.
 *
 * @property int $id
 * @property string $name
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 * @property string $status open | closed
 * @property Carbon|null $closed_at
 * @property int|null $closed_by
 * @property string|null $close_note
 * @property Carbon|null $reopened_at
 * @property int|null $reopened_by
 * @property string|null $reopen_reason
 * @property-read User|null $closer
 * @property-read User|null $reopener
 */
class AccountingPeriod extends Model
{
    use Auditable, HasUserstamps;

    public const OPEN = 'open';

    public const CLOSED = 'closed';

    protected $fillable = ['name', 'starts_on', 'ends_on'];

    protected $attributes = ['status' => self::OPEN];

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'closed_at' => 'datetime',
            'reopened_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /** @return BelongsTo<User, $this> */
    public function reopener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reopened_by');
    }

    public function isClosed(): bool
    {
        return $this->status === self::CLOSED;
    }

    /** @param  Builder<self>  $query */
    public function scopeContaining(Builder $query, CarbonInterface $date): void
    {
        $query->whereDate('starts_on', '<=', $date->toDateString())->whereDate('ends_on', '>=', $date->toDateString());
    }

    /** The closed period that holds this date, if any. */
    public static function closedOn(CarbonInterface $date): ?self
    {
        return self::query()->containing($date)->where('status', self::CLOSED)->first();
    }
}
