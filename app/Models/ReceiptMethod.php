<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How (part of) a receipt was paid: cash, bKash, Nagad, card or bank, with reference.
 *
 * @property int $id
 * @property int $receipt_id
 * @property PaymentMethod $method
 * @property string $amount
 * @property string|null $reference
 * @property-read Receipt $receipt
 */
class ReceiptMethod extends Model
{
    protected $fillable = ['receipt_id', 'method', 'amount', 'reference'];

    protected function casts(): array
    {
        return ['method' => PaymentMethod::class, 'amount' => 'decimal:2'];
    }

    /** @return BelongsTo<Receipt, $this> */
    public function receipt(): BelongsTo
    {
        return $this->belongsTo(Receipt::class);
    }
}
