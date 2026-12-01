<?php

namespace App\Imports;

use App\Imports\Importers\CommonFields;
use App\Models\Patient;
use App\Support\Phone;

/**
 * Finds the patient a row of money is about, the way clinics refer to patients: the app's
 * patient number, the old ID kept from an earlier patient import, or the mobile number
 * (with the name to tell family members apart). Merged-away records are never returned.
 */
final class PatientFinder
{
    /** @var array<string, int|null> */
    private array $cache = [];

    public function find(?string $ref, ?string $phone = null, ?string $name = null): ?Patient
    {
        $key = mb_strtoupper(trim((string) $ref)).'|'.$phone.'|'.CommonFields::personKey($name);
        if (! array_key_exists($key, $this->cache)) {
            $this->cache[$key] = $this->search($ref, $phone, $name)?->id;
        }

        return $this->cache[$key] === null ? null : Patient::query()->find($this->cache[$key]);
    }

    private function search(?string $ref, ?string $phone, ?string $name): ?Patient
    {
        $live = fn () => Patient::query()->whereNull('merged_into_id');
        $ref = mb_strtoupper(trim((string) $ref));
        if ($ref !== '') {
            $found = $live()->where('patient_code', $ref)->first() ?? $live()->where('legacy_code', $ref)->orderBy('id')->first();
            if ($found !== null) {
                return $found;
            }
        }

        $phone = Phone::normalize($phone);
        if ($phone === null) {
            return null;
        }
        if (strlen($phone) === 10 && str_starts_with($phone, '1')) {
            $phone = '0'.$phone;
        }
        $sharing = $live()->where('phone', $phone)->get(['id', 'full_name']);
        if ($name !== null && trim($name) !== '') {
            $wanted = CommonFields::personKey($name);

            return $sharing->first(fn (Patient $p) => CommonFields::personKey($p->full_name) === $wanted);
        }

        // A phone alone is enough only when one patient has it.
        return $sharing->count() === 1 ? $sharing->first() : null;
    }
}
