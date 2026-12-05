<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Database\Factories\AppointmentTypeFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A kind of appointment and its usual length. Deactivate instead of deleting:
 * past appointments refer to it.
 *
 * @property int $id
 * @property string $name
 * @property int $default_minutes
 * @property string $color
 * @property bool $is_active
 * @property int $sort_order
 */
class AppointmentType extends Model
{
    /** @use HasFactory<AppointmentTypeFactory> */
    use Auditable, HasFactory, HasUserstamps;

    protected $fillable = ['name', 'default_minutes', 'color', 'is_active', 'sort_order'];

    protected $attributes = ['is_active' => true, 'color' => '#0ea5e9', 'sort_order' => 0];

    protected function casts(): array
    {
        return [
            'default_minutes' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /** @param  Builder<self>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true)->orderBy('sort_order')->orderBy('name');
    }
}
