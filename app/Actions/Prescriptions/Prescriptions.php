<?php

namespace App\Actions\Prescriptions;

use App\Authorization\VisitAccess;
use App\Enums\MedicineRoute;
use App\Enums\PrescriptionStatus;
use App\Enums\SequenceSeries;
use App\Models\Medicine;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Models\Visit;
use App\Services\NumberSequenceService;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Writing a prescription in a visit (M06-03).
 *
 *  - Only the visit's own doctor (prescriptions.create; others need visits.amend, as for
 *    every visit record) and only while the visit is open.
 *  - One draft per visit at a time: lines are added, changed, reordered and removed
 *    freely; issuing gives it an RX number and puts it in the patient's history. After
 *    that it is changed only by cancelling or replacing it (M06-04).
 *  - The system never works out a dose: everything on a line is what the doctor typed or
 *    picked from the quick choices.
 */
class Prescriptions
{
    public function __construct(private NumberSequenceService $numbers) {}

    /** The visit's draft, started if there is none. */
    public function draftFor(Visit $visit): Prescription
    {
        $this->authorize($visit);

        return DB::transaction(function () use ($visit) {
            Visit::query()->lockForUpdate()->findOrFail($visit->id); // one draft even on a double click
            $draft = $visit->prescriptions()->where('status', PrescriptionStatus::Draft->value)->first();

            return $draft ?? Prescription::create([
                'visit_id' => $visit->id,
                'patient_id' => $visit->patient_id,
                'doctor_id' => $visit->doctor_id,
            ]);
        });
    }

    /** @param  array<string, mixed>  $input  medicine_id, dose?, frequency?, duration?, quantity?, route?, instructions? */
    public function addItem(Prescription $rx, array $input): PrescriptionItem
    {
        $this->authorizeDraft($rx);
        $data = $this->validItem($input);
        $medicine = Medicine::findOrFail($data['medicine_id']);

        return DB::transaction(function () use ($rx, $data, $medicine) {
            $rx = $this->lockedDraft($rx);

            return PrescriptionItem::create([
                ...$data,
                'prescription_id' => $rx->id,
                'medicine_snapshot' => PrescriptionItem::snapshotOf($medicine),
                'sort' => (int) $rx->items()->max('sort') + 1,
            ]);
        });
    }

    /** @param  array<string, mixed>  $input */
    public function updateItem(PrescriptionItem $item, array $input): PrescriptionItem
    {
        $this->authorizeDraft($item->prescription);
        $data = $this->validItem($input);

        return DB::transaction(function () use ($item, $data) {
            $this->lockedDraft($item->prescription);
            if ((int) $data['medicine_id'] !== $item->medicine_id) {
                $data['medicine_snapshot'] = PrescriptionItem::snapshotOf(Medicine::findOrFail($data['medicine_id']));
            }
            $item->fill($data)->save();

            return $item;
        });
    }

    public function removeItem(PrescriptionItem $item): void
    {
        $this->authorizeDraft($item->prescription);
        DB::transaction(function () use ($item) {
            $this->lockedDraft($item->prescription)->items()->whereKey($item->id)->firstOrFail()->delete();
        });
    }

    /** Move a line one place up (-1) or down (+1). */
    public function moveItem(PrescriptionItem $item, int $direction): void
    {
        $this->authorizeDraft($item->prescription);
        DB::transaction(function () use ($item, $direction) {
            $items = $this->lockedDraft($item->prescription)->items()->get()->values();
            $from = $items->search(fn (PrescriptionItem $i) => $i->id === $item->id);
            $to = $from === false ? false : $from + ($direction < 0 ? -1 : 1);
            if ($from === false || $to < 0 || $to >= $items->count()) {
                return;
            }
            $ordered = $items->all();
            [$ordered[$from], $ordered[$to]] = [$ordered[$to], $ordered[$from]];
            foreach (array_values($ordered) as $i => $line) {
                $line->forceFill(['sort' => $i + 1])->save();
            }
        });
    }

    /** @param  array<string, mixed>  $input  advice?, follow_up_on?, wants_print? */
    public function updateDetails(Prescription $rx, array $input): Prescription
    {
        $this->authorizeDraft($rx);
        $input = $this->trim($input);
        $data = Validator::make($input, [
            'advice' => ['nullable', 'string', 'max:2000'],
            'follow_up_on' => ['nullable', 'date', 'after:'.$rx->visit->visit_date->toDateString()],
            'wants_print' => ['boolean'],
        ], ['follow_up_on.after' => __('The follow-up must be after the visit date.')])->validate();

        return DB::transaction(function () use ($rx, $data) {
            $rx = $this->lockedDraft($rx);
            $rx->fill($data)->save();

            return $rx;
        });
    }

    public function issue(Prescription $rx): Prescription
    {
        $this->authorizeDraft($rx);

        return DB::transaction(function () use ($rx) {
            $rx = $this->lockedDraft($rx);
            if (! $rx->items()->exists()) {
                throw ValidationException::withMessages(['prescription' => __('Add at least one medicine before issuing.')]);
            }
            $rx->forceFill([
                'status' => PrescriptionStatus::Issued,
                'issued_at' => now(),
                'prescription_no' => $this->numbers->next(SequenceSeries::Prescription),
            ])->save();
            Audit::record('issued', $rx, "Prescription {$rx->prescription_no} issued", ['items' => $rx->items()->count()]);

            return $rx;
        });
    }

    /** @param  array<string, mixed>  $input @return array<string, mixed> */
    private function validItem(array $input): array
    {
        $input = $this->trim($input);

        return Validator::make($input, [
            'medicine_id' => ['required', 'integer', Rule::exists('medicines', 'id')->where('is_active', true)],
            'dose' => ['nullable', 'string', 'max:50'],
            'frequency' => ['nullable', 'string', 'max:50'],
            'duration' => ['nullable', 'string', 'max:50'],
            'quantity' => ['nullable', 'string', 'max:50'],
            'route' => ['nullable', Rule::enum(MedicineRoute::class)],
            'instructions' => ['nullable', 'string', 'max:500'],
        ], [
            'medicine_id.required' => __('Choose a medicine.'),
            'medicine_id.exists' => __('Choose a medicine that is in use.'),
        ])->validate();
    }

    private function authorize(Visit $visit): void
    {
        VisitAccess::authorize(auth()->user(), $visit, 'prescriptions.create');
        if (! $visit->fresh()?->isOpen()) {
            throw ValidationException::withMessages(['prescription' => __('This visit is closed. Prescriptions are written during the visit.')]);
        }
    }

    private function authorizeDraft(Prescription $rx): void
    {
        $this->authorize($rx->visit);
    }

    private function lockedDraft(Prescription $rx): Prescription
    {
        $rx = Prescription::query()->lockForUpdate()->findOrFail($rx->id);
        if (! $rx->isDraft()) {
            throw ValidationException::withMessages(['prescription' => __('This prescription was issued; cancel or replace it to change it.')]);
        }

        return $rx;
    }

    /** @param  array<string, mixed>  $input @return array<string, mixed> */
    private function trim(array $input): array
    {
        return array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $input);
    }
}
