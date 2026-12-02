<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * A clinic cost doctors share in their settlements (M10-01). Taken out of use, never
 * deleted, so old statements can still name it.
 *
 * @property int $id
 * @property string $name
 * @property string $amount
 * @property string $per week|month
 * @property string $split equal|by_income
 * @property bool $is_active
 * @property string|null $notes
 */
class SettlementSharedCost extends Model
{
    use Auditable, HasUserstamps;

    public const PER = ['week' => 'per week', 'month' => 'per month'];

    public const SPLIT = ['equal' => 'equally among the doctors', 'by_income' => 'by each doctor\'s income'];

    protected $fillable = ['name', 'amount', 'per', 'split', 'is_active', 'notes'];

    protected $attributes = ['split' => 'equal', 'is_active' => true];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'is_active' => 'boolean'];
    }

    /**
     * The cost for a period of any length: whole weeks or months count in full; other
     * spans are pro-rated by day (a month as 30 days, a week as 7).
     */
    public function forPeriod(CarbonInterface $from, CarbonInterface $to): string
    {
        $days = (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1;
        $paisa = Money::toPaisa((string) $this->amount);
        if ($this->per === 'month') {
            $isWholeMonth = $from->isSameDay($from->copy()->startOfMonth()) && $to->isSameDay($from->copy()->endOfMonth());

            return Money::fromPaisa($isWholeMonth ? $paisa : (int) round($paisa * $days / 30));
        }

        return Money::fromPaisa((int) round($paisa * $days / 7));
    }
}
