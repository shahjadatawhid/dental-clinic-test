<?php

namespace App\Models;

use App\Enums\SettlementStatus;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A doctor's settlement statement for a period (M10-04). Totals are the sums of its lines.
 * Never deleted: a wrong one is voided with a reason.
 *
 * @property int $id
 * @property string $settlement_no
 * @property int $doctor_id
 * @property Carbon $period_start
 * @property Carbon $period_end
 * @property string $income
 * @property string $deductions_shared
 * @property string $deductions_doctor
 * @property string $share
 * @property string $adjustments
 * @property string $payable
 * @property string $clinic_part
 * @property list<string>|null $notes
 * @property SettlementStatus $status
 * @property Carbon|null $calculated_at
 * @property Carbon|null $approved_at
 * @property int|null $approved_by
 * @property int|null $payment_voucher_id
 * @property Carbon|null $voided_at
 * @property string|null $void_reason
 * @property int|null $created_by
 * @property-read Doctor $doctor
 * @property-read Collection<int, SettlementLine> $lines
 * @property-read PaymentVoucher|null $voucher
 */
class Settlement extends Model
{
    use Auditable, HasUserstamps;

    protected $fillable = ['doctor_id', 'period_start', 'period_end'];

    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return [
            'period_start' => 'date', 'period_end' => 'date', 'notes' => 'array', 'status' => SettlementStatus::class,
            'income' => 'decimal:2', 'deductions_shared' => 'decimal:2', 'deductions_doctor' => 'decimal:2', 'share' => 'decimal:2',
            'adjustments' => 'decimal:2', 'payable' => 'decimal:2', 'clinic_part' => 'decimal:2',
            'calculated_at' => 'datetime', 'approved_at' => 'datetime', 'voided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Doctor, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    /** @return HasMany<SettlementLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(SettlementLine::class)->orderBy('occurred_on')->orderBy('id');
    }

    /** @return BelongsTo<PaymentVoucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(PaymentVoucher::class, 'payment_voucher_id');
    }

    public function isDraft(): bool
    {
        return $this->status === SettlementStatus::Draft;
    }

    public function periodLabel(): string
    {
        return $this->period_start->isSameMonth($this->period_end)
            ? $this->period_start->format('j').' – '.$this->period_end->format('j M Y')
            : $this->period_start->format('j M').' – '.$this->period_end->format('j M Y');
    }

    /** Auditing every recalculated total would drown the history; the actions log what matters. */
    protected function auditExcept(): array
    {
        return ['income', 'deductions_shared', 'deductions_doctor', 'share', 'adjustments', 'clinic_part', 'notes', 'calculated_at'];
    }
}
