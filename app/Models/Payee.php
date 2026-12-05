<?php

namespace App\Models;

use App\Enums\PayeeType;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Someone the clinic pays (M08): supplier, lab, doctor, utility, staff…
 *
 * @property int $id
 * @property string $name
 * @property PayeeType $type
 * @property string|null $phone
 * @property string|null $notes
 * @property bool $is_active
 */
class Payee extends Model
{
    use Auditable, HasUserstamps;

    protected $fillable = ['name', 'type', 'phone', 'notes', 'is_active'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['type' => PayeeType::class, 'is_active' => 'boolean'];
    }

    /** @param  Builder<self>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }
}
