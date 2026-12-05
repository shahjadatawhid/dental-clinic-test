<?php

namespace App\Actions\Medicines;

use App\Enums\MedicineForm;
use App\Enums\MedicineRoute;
use App\Models\Medicine;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Adds or edits a catalog medicine (medicines.manage). The same generic + brand +
 * strength + form can be in the catalog only once.
 */
class SaveMedicine
{
    /** @param  array<string, mixed>  $input  generic_name, brand_name?, strength?, form, route?, manufacturer?, is_active?, notes? */
    public function handle(?Medicine $medicine, array $input): Medicine
    {
        $data = $this->validate($input);

        $key = Medicine::keyFor($data['generic_name'], $data['brand_name'] ?? null, $data['strength'] ?? null, $data['form']);
        $duplicate = Medicine::query()->where('dedupe_key', $key)->when($medicine, fn ($q) => $q->whereKeyNot($medicine->id))->first();
        if ($duplicate !== null) {
            throw ValidationException::withMessages(['generic_name' => __(':medicine is already in the catalog.', ['medicine' => $duplicate->label()])]);
        }

        $medicine ??= new Medicine;
        $medicine->fill($data)->save();

        return $medicine;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validate(array $input): array
    {
        $input = array_map(fn ($v) => is_string($v) ? (trim(preg_replace('/\s+/', ' ', $v) ?? '') ?: null) : $v, $input);

        return Validator::make($input, [
            'generic_name' => ['required', 'string', 'max:150'],
            'brand_name' => ['nullable', 'string', 'max:150'],
            'strength' => ['nullable', 'string', 'max:50'],
            'form' => ['required', Rule::enum(MedicineForm::class)],
            'route' => ['nullable', Rule::enum(MedicineRoute::class)],
            'manufacturer' => ['nullable', 'string', 'max:150'],
            'is_active' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'generic_name.required' => __('Enter the generic name, e.g. Amoxicillin.'),
            'form.required' => __('Choose the form (tablet, capsule…).'),
            'form.enum' => __('Unknown form. Use tablet, capsule, syrup, suspension, mouthwash, gel, ointment, paste, drops, injection or spray.'),
            'route.enum' => __('Unknown route. Use oral, topical, rinse, sublingual, im, iv or local.'),
        ])->validate();
    }
}
