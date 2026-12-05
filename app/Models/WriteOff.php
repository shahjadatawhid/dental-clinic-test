<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Part or all of a bill's balance the clinic gives up on (M07-14).
 * Changed only through App\Actions\Billing\WriteOffs.
 *
 * @property int $id
 * @property int|null $created_by
 * @property int $patient_id
 * @property int $invoice_id
 * @property string $amount
 * @property string $reason
 * @property string $status requested | approved | rejected
 * @property Carbon|null $decided_at
 * @property int|null $decided_by
 * @property string|null $decision_note
 * @property Carbon $created_at
 * @property-read Patient $patient
 * @property-read Invoice $invoice
 * @property-read User|null $creator
 * @property-read User|null $decider
 */
class WriteOff extends Model
{
    use Auditable, HasUserstamps;

    public const REQUESTED = 'requested';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    protected $fillable = ['patient_id', 'invoice_id', 'amount', 'reason'];

    protected $attributes = ['status' => self::REQUESTED];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'decided_at' => 'datetime'];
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

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
