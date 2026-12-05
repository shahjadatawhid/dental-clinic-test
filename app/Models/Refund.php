<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Enums\RefundStatus;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Money given back to a patient (M07-13). Changed only through App\Actions\Billing\Refunds.
 *
 * @property int $id
 * @property int|null $created_by
 * @property int $patient_id
 * @property int $receipt_id
 * @property int|null $invoice_id
 * @property string $amount
 * @property PaymentMethod $method
 * @property string $reason
 * @property RefundStatus $status
 * @property Carbon $requested_on
 * @property Carbon|null $decided_at
 * @property int|null $decided_by
 * @property string|null $decision_note
 * @property int|null $payment_voucher_id
 * @property Carbon $created_at
 * @property-read Patient $patient
 * @property-read Receipt $receipt
 * @property-read Invoice|null $invoice
 * @property-read PaymentVoucher|null $voucher
 * @property-read User|null $creator
 * @property-read User|null $decider
 */
class Refund extends Model
{
    use Auditable, HasUserstamps;

    protected $fillable = ['patient_id', 'receipt_id', 'invoice_id', 'amount', 'method', 'reason', 'requested_on'];

    protected $attributes = ['status' => 'requested'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'method' => PaymentMethod::class,
            'status' => RefundStatus::class,
            'requested_on' => 'date',
            'decided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /** @return BelongsTo<Receipt, $this> */
    public function receipt(): BelongsTo
    {
        return $this->belongsTo(Receipt::class);
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** @return BelongsTo<PaymentVoucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(PaymentVoucher::class, 'payment_voucher_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** Refunds that take money out of the patient's credit. @param  Builder<self>  $query */
    public function scopeHolding(Builder $query): void
    {
        $query->whereIn('status', RefundStatus::holdingValues());
    }
}
