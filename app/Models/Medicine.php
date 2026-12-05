<?php

namespace App\Models;

use App\Enums\MedicineForm;
use App\Enums\MedicineRoute;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Database\Factories\MedicineFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A medicine in the catalog (M06-01). Save through App\Actions\Medicines\SaveMedicine.
 *
 * @property int $id
 * @property string $generic_name
 * @property string|null $brand_name
 * @property string|null $strength
 * @property MedicineForm $form
 * @property MedicineRoute|null $route
 * @property string|null $manufacturer
 * @property bool $is_active
 * @property string|null $notes
 * @property string $dedupe_key
 */
class Medicine extends Model
{
    /** @use HasFactory<MedicineFactory> */
    use Auditable, HasFactory, HasUserstamps;

    protected $fillable = ['generic_name', 'brand_name', 'strength', 'form', 'route', 'manufacturer', 'is_active', 'notes'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return [
            'form' => MedicineForm::class,
            'route' => MedicineRoute::class,
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Medicine $m) {
            $m->dedupe_key = self::keyFor($m->generic_name, $m->brand_name, $m->strength, $m->form);
        });
    }

    /** Same medicine = same generic, brand, strength and form, ignoring case and spaces. */
    public static function keyFor(string $generic, ?string $brand, ?string $strength, MedicineForm|string $form): string
    {
        $norm = fn (?string $s) => preg_replace('/\s+/', '', mb_strtolower((string) $s));
        $form = $form instanceof MedicineForm ? $form->value : $form;

        return mb_substr(implode('|', [$norm($generic), $norm($brand), $norm($strength), $form]), 0, 191);
    }

    /** "Tab. Amoxicillin 500 mg (BrandX)" — how it reads on a prescription. */
    public function label(): string
    {
        return trim(implode(' ', array_filter([
            $this->form->abbreviation(),
            $this->brand_name ?: $this->generic_name,
            $this->strength,
            $this->brand_name ? '('.$this->generic_name.')' : null,
        ])));
    }

    /** @param  Builder<self>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * Generic or brand name containing every word typed ("amox 500" finds
     * "Amoxicillin 500 mg").
     *
     * @param  Builder<self>  $query
     */
    public function scopeSearch(Builder $query, string $term): void
    {
        foreach (preg_split('/\s+/', trim($term), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $word).'%';
            $query->where(fn ($q) => $q->where('generic_name', 'like', $like)
                ->orWhere('brand_name', 'like', $like)
                ->orWhere('strength', 'like', $like));
        }
    }
}
