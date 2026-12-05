<?php

namespace App\Imports\Lookups;

use App\Actions\Staff\SaveStaff;
use App\Enums\StaffType;
use App\Imports\Importers\CommonFields;
use App\Imports\Lookup;
use App\Models\Doctor;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Doctors, matched by name however the file writes it ("DR. RAHMAN " = Dr. Rahman). New
 * doctors may be created by those who manage staff (no login, not bookable until set up).
 */
class DoctorLookup implements Lookup
{
    public function __construct(private SaveStaff $save) {}

    public function options(): array
    {
        return Doctor::query()->with('staff:id,full_name')->get()
            ->sortBy(fn (Doctor $d) => $d->name)
            ->mapWithKeys(fn (Doctor $d) => [$d->id => $d->name])->all();
    }

    public function guess(string $value): int|string|null
    {
        $key = CommonFields::personKey($value);
        if ($key === '') {
            return null;
        }
        foreach ($this->options() as $id => $name) {
            if (CommonFields::personKey($name) === $key) {
                return $id;
            }
        }

        return null;
    }

    public function canCreate(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->can('staff.manage');
    }

    public function create(string $value): int|string
    {
        if (! $this->canCreate()) {
            throw ValidationException::withMessages(['doctor' => __('Only those who manage staff can add a doctor.')]);
        }
        $staff = $this->save->handle(null, ['full_name' => trim($value), 'type' => StaffType::Doctor->value, 'doctor' => ['is_bookable' => false]]);

        return (int) $staff->doctor?->id;
    }
}
