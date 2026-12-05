<?php

namespace App\Models;

use App\Enums\ClosingStatus;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * The end-of-day count for one date. Closed through CloseDay (M09-03), reopened with a
 * reason; while closed, money dated that day is locked (ClosedPeriodGuard, M09-04).
 *
 * @property int $id
 * @property Carbon $closing_date
 * @property ClosingStatus $status
 * @property array<string, string> $expected per payment method
 * @property array<string, string> $counted per payment method
 * @property string $expected_total
 * @property string $counted_total
 * @property string $opening_cash cash in the drawer when the day began (left at the last closing)
 * @property string $cash_left cash left in the drawer for the next day
 * @property string $difference counted − expected
 * @property int $receipt_count
 * @property string|null $notes
 * @property Carbon|null $closed_at
 * @property int|null $closed_by
 * @property Carbon|null $reopened_at
 * @property int|null $reopened_by
 * @property string|null $reopen_reason
 * @property-read User|null $closer
 */
class DailyClosing extends Model
{
    use Auditable, HasUserstamps;

    protected $fillable = ['closing_date', 'expected', 'counted', 'expected_total', 'counted_total', 'difference', 'receipt_count', 'notes', 'opening_cash', 'cash_left'];

    protected function casts(): array
    {
        return [
            'closing_date' => 'date',
            'status' => ClosingStatus::class,
            'expected' => 'array',
            'counted' => 'array',
            'expected_total' => 'decimal:2',
            'counted_total' => 'decimal:2',
            'difference' => 'decimal:2',
            'opening_cash' => 'decimal:2',
            'cash_left' => 'decimal:2',
            'receipt_count' => 'integer',
            'closed_at' => 'datetime',
            'reopened_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /** @return HasMany<Receipt, $this> */
    public function receipts(): HasMany
    {
        return $this->hasMany(Receipt::class, 'closing_id');
    }

    public function isClosed(): bool
    {
        return $this->status === ClosingStatus::Closed;
    }

    /** Is money dated on this day locked? */
    public static function isDayClosed(CarbonInterface $day): bool
    {
        return self::query()->whereDate('closing_date', $day->toDateString())
            ->where('status', ClosingStatus::Closed->value)->exists();
    }
}
