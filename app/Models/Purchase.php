<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One supplier bill (M12-03): its lines went into stock as batches; a payment voucher
 * pays it. Never deleted — wrong stock is corrected with an adjustment, a wrong voucher
 * is voided and written again.
 *
 * @property int $id
 * @property string $purchase_no
 * @property int $payee_id
 * @property string|null $supplier_bill_no
 * @property Carbon $purchased_on
 * @property string $total
 * @property int|null $payment_voucher_id
 * @property string|null $notes
 * @property int|null $created_by
 * @property-read Payee $payee
 * @property-read PaymentVoucher|null $voucher
 * @property-read Collection<int, PurchaseItem> $items
 */
class Purchase extends Model
{
    use Auditable, HasUserstamps;

    protected $fillable = ['payee_id', 'supplier_bill_no', 'purchased_on', 'total', 'notes'];

    protected function casts(): array
    {
        return ['purchased_on' => 'date', 'total' => 'decimal:2'];
    }

    /** @return BelongsTo<Payee, $this> */
    public function payee(): BelongsTo
    {
        return $this->belongsTo(Payee::class);
    }

    /** @return BelongsTo<PaymentVoucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(PaymentVoucher::class, 'payment_voucher_id');
    }

    /** @return HasMany<PurchaseItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseItem::class)->orderBy('id');
    }
}
