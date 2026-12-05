<?php

namespace App\Models;

use App\Enums\ReceiptStatus;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Database\Factories\ReceiptFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Money received: a Receipt Voucher (RV). Recorded through RecordPayment (M07-04) so the
 * number, method lines and allocations are made together. Voided, never deleted.
 *
 * @property int $id
 * @property string $voucher_no
 * @property string|null $legacy_voucher_no
 * @property int $patient_id
 * @property Carbon $receipt_date
 * @property string $amount
 * @property ReceiptStatus $status
 * @property string|null $notes
 * @property int|null $received_by
 * @property int|null $closing_id
 * @property Carbon|null $voided_at
 * @property int|null $voided_by
 * @property string|null $void_reason
 * @property-read Patient $patient
 */
class Receipt extends Model
{
    /** @use HasFactory<ReceiptFactory> */
    use Auditable, HasFactory, HasUserstamps;

    protected $fillable = ['voucher_no', 'legacy_voucher_no', 'patient_id', 'receipt_date', 'amount', 'notes', 'received_by'];

    protected $attributes = ['status' => 'issued'];

    protected function casts(): array
    {
        return [
            'receipt_date' => 'date',
            'amount' => 'decimal:2',
            'status' => ReceiptStatus::class,
            'voided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /** @return HasMany<ReceiptMethod, $this> */
    public function methods(): HasMany
    {
        return $this->hasMany(ReceiptMethod::class);
    }

    /** @return HasMany<Refund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    /** @return HasMany<PaymentAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class)->orderBy('id');
    }

    /** @return BelongsTo<User, $this> */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /** @param  Builder<self>  $query */
    public function scopeIssued(Builder $query): void
    {
        $query->where('status', ReceiptStatus::Issued->value);
    }
}
