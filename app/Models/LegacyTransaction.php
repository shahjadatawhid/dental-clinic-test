<?php

namespace App\Models;

use App\Models\Concerns\HasUserstamps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One line of income or expense from the clinic's records before go-live (M14-07). Not
 * Auditable row by row — thousands arrive at once and the import batch is audited — and
 * never deleted: undoing the import voids it.
 *
 * @property int $id
 * @property string $direction
 * @property Carbon $occurred_on
 * @property string $amount
 * @property int|null $doctor_id
 * @property int|null $patient_id
 * @property string|null $patient_name
 * @property int|null $expense_category_id
 * @property string|null $account
 * @property string|null $payee
 * @property string|null $method
 * @property string|null $voucher_no
 * @property string|null $description
 * @property string $fingerprint
 * @property Carbon|null $voided_at
 * @property-read Doctor|null $doctor
 * @property-read Patient|null $patient
 * @property-read ExpenseCategory|null $category
 */
class LegacyTransaction extends Model
{
    use HasUserstamps;

    public const INCOME = 'income';

    public const EXPENSE = 'expense';

    protected $fillable = ['direction', 'occurred_on', 'amount', 'doctor_id', 'patient_id', 'patient_name', 'expense_category_id',
        'account', 'payee', 'method', 'voucher_no', 'description', 'fingerprint'];

    protected function casts(): array
    {
        return ['occurred_on' => 'date', 'amount' => 'decimal:2', 'voided_at' => 'datetime'];
    }

    /** @param Builder<LegacyTransaction> $query */
    public function scopeLive(Builder $query): void
    {
        $query->whereNull('voided_at');
    }

    /** @return BelongsTo<Doctor, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /** @return BelongsTo<ExpenseCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }
}
