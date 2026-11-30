<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Dues carried over from the old records (M07-15), paid through its own invoice of kind
 * opening_balance. Enter through App\Actions\Billing\OpeningBalances.
 *
 * @property int $id
 * @property int $patient_id
 * @property int $invoice_id
 * @property string $amount
 * @property Carbon $as_of
 * @property string|null $source_ref
 * @property string|null $notes
 * @property-read Patient $patient
 * @property-read Invoice $invoice
 * @property-read User|null $creator
 */
class OpeningBalance extends Model
{
    use Auditable, HasUserstamps;

    protected $fillable = ['patient_id', 'invoice_id', 'amount', 'as_of', 'source_ref', 'notes'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'as_of' => 'date'];
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
