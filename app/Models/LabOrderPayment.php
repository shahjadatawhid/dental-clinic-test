<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Part of a payment voucher that pays one lab order (M11-04).
 *
 * @property int $id
 * @property int $lab_order_id
 * @property int $payment_voucher_id
 * @property string $amount
 * @property-read LabOrder $order
 * @property-read PaymentVoucher $voucher
 */
class LabOrderPayment extends Model
{
    protected $fillable = ['lab_order_id', 'payment_voucher_id', 'amount'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    /** @return BelongsTo<LabOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(LabOrder::class, 'lab_order_id');
    }

    /** @return BelongsTo<PaymentVoucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(PaymentVoucher::class, 'payment_voucher_id');
    }
}
