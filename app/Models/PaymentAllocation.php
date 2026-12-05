<?php

namespace App\Models;

use App\Models\Concerns\HasUserstamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Part of a receipt applied to one invoice.
 *
 * @property int $id
 * @property int $receipt_id
 * @property int $invoice_id
 * @property string $amount
 * @property-read Receipt $receipt
 * @property-read Invoice $invoice
 */
class PaymentAllocation extends Model
{
    use HasUserstamps;

    protected $fillable = ['receipt_id', 'invoice_id', 'amount'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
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
}
