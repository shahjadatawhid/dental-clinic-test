<?php

namespace App\Models;

use App\Enums\ShareChannel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One print or share of a prescription (M06-05 / M06-06). This table is the log itself,
 * so rows are only ever added (and, for links, their open counts updated).
 *
 * @property int $id
 * @property int $prescription_id
 * @property ShareChannel $channel
 * @property string|null $token_hash
 * @property Carbon|null $expires_at
 * @property int|null $shared_by
 * @property Carbon $shared_at
 * @property Carbon|null $first_opened_at
 * @property Carbon|null $last_opened_at
 * @property int $open_count
 * @property Carbon|null $revoked_at
 * @property-read Prescription $prescription
 * @property-read User|null $sharer
 */
class PrescriptionShare extends Model
{
    protected $fillable = ['prescription_id', 'channel', 'token_hash', 'expires_at', 'shared_by', 'shared_at'];

    protected function casts(): array
    {
        return [
            'channel' => ShareChannel::class,
            'expires_at' => 'datetime',
            'shared_at' => 'datetime',
            'first_opened_at' => 'datetime',
            'last_opened_at' => 'datetime',
            'revoked_at' => 'datetime',
            'open_count' => 'integer',
        ];
    }

    /** @return BelongsTo<Prescription, $this> */
    public function prescription(): BelongsTo
    {
        return $this->belongsTo(Prescription::class);
    }

    /** @return BelongsTo<User, $this> */
    public function sharer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'shared_by');
    }
}
