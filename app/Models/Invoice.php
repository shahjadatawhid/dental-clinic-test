<?php

namespace App\Models;

use App\Enums\InvoiceItemStatus;
use App\Enums\InvoiceStatus;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Database\Factories\InvoiceFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * A bill. Built as a draft, then issued (numbered, items locked). Totals are cached and
 * recalculated by BalanceService; never edited by hand. Voided, never deleted.
 *
 * @property int $id
 * @property string|null $invoice_no
 * @property string $kind treatment | opening_balance (M07-15)
 * @property int $patient_id
 * @property int|null $visit_id
 * @property int|null $doctor_id
 * @property Carbon $invoice_date
 * @property InvoiceStatus $status
 * @property string $subtotal
 * @property string $discount_total
 * @property int|null $discount_approved_by
 * @property Carbon|null $discount_approved_at
 * @property string $total
 * @property string $paid_total
 * @property string $written_off_total
 * @property string $balance
 * @property string|null $notes
 * @property Carbon|null $issued_at
 * @property int|null $issued_by
 * @property Carbon|null $voided_at
 * @property int|null $voided_by
 * @property string|null $void_reason
 * @property-read Patient $patient
 * @property-read Visit|null $visit
 * @property-read Doctor|null $doctor
 * @property-read User|null $discountApprover
 * @property-read OpeningBalance|null $openingBalance
 */
class Invoice extends Model
{
    /** @use HasFactory<InvoiceFactory> */
    use Auditable, HasFactory, HasUserstamps;

    /** Number, status, totals and issue/void details are set by the M07 actions only. */
    protected $fillable = ['patient_id', 'visit_id', 'doctor_id', 'invoice_date', 'notes'];

    protected $attributes = ['status' => 'draft', 'kind' => self::KIND_TREATMENT];

    public const KIND_TREATMENT = 'treatment';

    /** Dues carried over from the old records (M07-15). */
    public const KIND_OPENING_BALANCE = 'opening_balance';

    protected function casts(): array
    {
        return [
            'invoice_date' => 'date',
            'status' => InvoiceStatus::class,
            'subtotal' => 'decimal:2',
            'discount_total' => 'decimal:2',
            'discount_approved_at' => 'datetime',
            'total' => 'decimal:2',
            'paid_total' => 'decimal:2',
            'written_off_total' => 'decimal:2',
            'balance' => 'decimal:2',
            'issued_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /** @return BelongsTo<Visit, $this> */
    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class);
    }

    /** @return BelongsTo<Doctor, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    /** @return HasMany<InvoiceItem, $this> all lines, including voided */
    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class)->orderBy('sort_order')->orderBy('id');
    }

    public function isOpeningBalance(): bool
    {
        return $this->kind === self::KIND_OPENING_BALANCE;
    }

    /** @return HasOne<OpeningBalance, $this> */
    public function openingBalance(): HasOne
    {
        return $this->hasOne(OpeningBalance::class);
    }

    /** @return BelongsTo<User, $this> */
    public function discountApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'discount_approved_by');
    }

    /** @return HasMany<WriteOff, $this> */
    public function writeOffs(): HasMany
    {
        return $this->hasMany(WriteOff::class);
    }

    /** @return HasMany<InvoiceItem, $this> */
    public function activeItems(): HasMany
    {
        return $this->items()->where('status', InvoiceItemStatus::Active->value);
    }

    /** @return HasMany<PaymentAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class)->orderBy('id');
    }

    /**
     * Issued and not void: what the patient owes is made of these.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOwed(Builder $query): void
    {
        $query->whereIn('status', InvoiceStatus::owedValues());
    }

    public function isDraft(): bool
    {
        return $this->status === InvoiceStatus::Draft;
    }
}
