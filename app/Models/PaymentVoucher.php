<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Enums\PaymentVoucherStatus;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Database\Factories\PaymentVoucherFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Money paid out: one Payment Voucher (M08). Created and moved along only through
 * App\Actions\Expenses\PaymentVouchers. The bill / receipt photo is its "bill" media
 * (private disk).
 *
 * @property int $id
 * @property int|null $created_by
 * @property string $voucher_no
 * @property string|null $legacy_voucher_no
 * @property Carbon $voucher_date
 * @property int|null $payee_id
 * @property string $payee_name
 * @property int $expense_category_id
 * @property string $amount
 * @property PaymentMethod $method
 * @property string|null $reference
 * @property string $description
 * @property PaymentVoucherStatus $status
 * @property Carbon|null $approved_at
 * @property int|null $approved_by
 * @property Carbon|null $paid_at
 * @property int|null $paid_by
 * @property Carbon|null $voided_at
 * @property int|null $voided_by
 * @property string|null $void_reason
 * @property string|null $source_type
 * @property int|null $source_id
 * @property-read Payee|null $payee
 * @property-read ExpenseCategory $category
 * @property-read User|null $approver
 * @property-read User|null $payer
 * @property-read User|null $creator
 */
class PaymentVoucher extends Model implements HasMedia
{
    /** @use HasFactory<PaymentVoucherFactory> */
    use Auditable, HasFactory, HasUserstamps, InteractsWithMedia;

    protected $fillable = ['legacy_voucher_no', 'voucher_date', 'payee_id', 'payee_name', 'expense_category_id', 'amount', 'method', 'reference', 'description'];

    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return [
            'voucher_date' => 'date',
            'amount' => 'decimal:2',
            'method' => PaymentMethod::class,
            'status' => PaymentVoucherStatus::class,
            'approved_at' => 'datetime',
            'paid_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('bill')->singleFile()->acceptsMimeTypes(PatientFile::MIMES);
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('thumb')->nonQueued()->fit(Fit::Max, 480, 480);
    }

    /** @return BelongsTo<Payee, $this> */
    public function payee(): BelongsTo
    {
        return $this->belongsTo(Payee::class);
    }

    /** @return BelongsTo<ExpenseCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** @return BelongsTo<User, $this> */
    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    /** The refund, settlement, lab order or purchase this voucher pays, if any. @return MorphTo<Model, $this> */
    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    public function isDraft(): bool
    {
        return $this->status === PaymentVoucherStatus::Draft;
    }

    /** Money has left the clinic. @param  Builder<self>  $query */
    public function scopePaid(Builder $query): void
    {
        $query->where('status', PaymentVoucherStatus::Paid->value);
    }
}
