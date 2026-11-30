<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A dental lab (M11). Saved through App\Actions\Lab\SaveLab, which keeps its payee.
 *
 * @property int $id
 * @property string $name
 * @property string|null $contact_person
 * @property string|null $phone
 * @property string|null $address
 * @property string|null $notes
 * @property int $payee_id
 * @property bool $is_active
 * @property-read Payee $payee
 */
class Lab extends Model
{
    use Auditable, HasUserstamps;

    protected $fillable = ['name', 'contact_person', 'phone', 'address', 'notes', 'is_active'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** @return BelongsTo<Payee, $this> */
    public function payee(): BelongsTo
    {
        return $this->belongsTo(Payee::class);
    }

    /** @return HasMany<LabOrder, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(LabOrder::class);
    }

    /** @param  Builder<self>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }
}
