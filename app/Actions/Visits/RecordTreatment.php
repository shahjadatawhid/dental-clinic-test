<?php

namespace App\Actions\Visits;

use App\Authorization\VisitAccess;
use App\Enums\TreatmentStatus;
use App\Models\Procedure;
use App\Models\Treatment;
use App\Models\Visit;
use App\Support\Audit;
use App\Support\Money;
use App\Support\Tooth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Treatments done in a visit: add one (procedure, tooth, surface, price) or void one
 * entered by mistake. Only while the visit is open; closed visits are corrected through
 * the reasoned edit policy (M05-07).
 *
 * The price defaults to the catalog price on the visit date. Charging something else
 * needs a reason and is written to the audit log.
 */
class RecordTreatment
{
    /** @param  array<string, mixed>  $input  procedure_id, tooth_number?, surface?, notes?, price?, price_reason? */
    public function add(Visit $visit, array $input): Treatment
    {
        VisitAccess::authorize(auth()->user(), $visit, 'visits.create');
        $this->assertOpen($visit);

        $input = array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $input);
        $rawSurface = $input['surface'] ?? null;
        $input['surface'] = $rawSurface === null ? null : (Tooth::normalizeSurface((string) $rawSurface) ?? 'invalid');
        $rawPrice = $input['price'] ?? null;
        $input['price'] = $rawPrice === null ? null : (Money::normalize((string) $rawPrice) ?? 'invalid');

        $data = Validator::make($input, [
            'procedure_id' => ['required', 'integer', Rule::exists('procedures', 'id')->where('is_active', true)],
            'tooth_number' => ['nullable', function ($attr, $value, $fail) {
                if (! Tooth::isValid((string) $value)) {
                    $fail(__('Use an FDI tooth number: 11–48, or 51–85 for milk teeth.'));
                }
            }],
            'surface' => ['nullable', 'not_in:invalid'],
            'notes' => ['nullable', 'string', 'max:500'],
            'price' => ['nullable', 'not_in:invalid', 'numeric', 'min:0'],
            'price_reason' => ['nullable', 'string', 'max:255'],
        ], [
            'procedure_id.required' => __('Choose a procedure.'),
            'procedure_id.exists' => __('Choose a procedure that is in use.'),
            'surface.not_in' => __('Use surface letters M, O, D, B, L, I, F (each once), e.g. MO.'),
            'price.not_in' => __('Enter a price in taka, e.g. 1500.'),
        ])->validate();

        $procedure = Procedure::findOrFail($data['procedure_id']);
        if ($procedure->is_tooth_specific && empty($data['tooth_number'])) {
            throw ValidationException::withMessages(['tooth_number' => __(':procedure is done per tooth — enter the tooth number.', ['procedure' => $procedure->name])]);
        }

        $catalogPrice = $procedure->priceOn($visit->visit_date);
        $price = $data['price'] ?? $catalogPrice;
        $overridden = $price !== $catalogPrice;
        if ($overridden && mb_strlen((string) ($data['price_reason'] ?? '')) < 3) {
            throw ValidationException::withMessages(['price_reason' => __('Say why the price differs from the catalog price (:price).', ['price' => Money::format($catalogPrice)])]);
        }

        return DB::transaction(function () use ($visit, $procedure, $data, $catalogPrice, $price, $overridden) {
            $treatment = Treatment::create([
                'visit_id' => $visit->id,
                'patient_id' => $visit->patient_id,
                'doctor_id' => $visit->doctor_id,
                'procedure_id' => $procedure->id,
                'tooth_number' => $data['tooth_number'] ?? null,
                'surface' => $data['surface'] ?? null,
                'notes' => $data['notes'] ?? null,
                'catalog_price' => $catalogPrice,
                'price' => $price,
            ]);

            if ($overridden) {
                Audit::record('price_overridden', $treatment, 'Price differs from catalog', [
                    'catalog_price' => $catalogPrice, 'price' => $price,
                ], reason: $data['price_reason']);
            }

            return $treatment;
        });
    }

    public function void(Treatment $treatment, ?string $reason): Treatment
    {
        $reason = trim((string) $reason);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['void_reason' => __('Say why this treatment is being removed.')]);
        }

        return DB::transaction(function () use ($treatment, $reason) {
            $treatment = Treatment::query()->with('visit')->lockForUpdate()->findOrFail($treatment->id);
            VisitAccess::authorize(auth()->user(), $treatment->visit, 'visits.create');
            $this->assertOpen($treatment->visit);
            if ($treatment->status === TreatmentStatus::Voided) {
                throw ValidationException::withMessages(['void_reason' => __('This treatment was already removed.')]);
            }

            $treatment->forceFill(['status' => TreatmentStatus::Voided, 'void_reason' => mb_substr($reason, 0, 255), 'voided_at' => now()])->save();
            Audit::record('voided', $treatment, 'Treatment voided', reason: $reason);

            return $treatment;
        });
    }

    private function assertOpen(Visit $visit): void
    {
        if (! $visit->fresh()?->isOpen()) {
            throw ValidationException::withMessages(['visit' => __('This visit is closed. Treatments can no longer be changed here.')]);
        }
    }
}
