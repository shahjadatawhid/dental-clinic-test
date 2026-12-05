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
            $original = null;
            if ($rx->replaces_id !== null) {
                $original = Prescription::query()->lockForUpdate()->findOrFail($rx->replaces_id);
                if ($original->status !== PrescriptionStatus::Issued) {
                    throw ValidationException::withMessages(['prescription' => __(':no is no longer current; it cannot be replaced.', ['no' => $original->prescription_no])]);
                }
            }
            $rx->forceFill([
                'status' => PrescriptionStatus::Issued,
                'issued_at' => now(),
                'prescription_no' => $this->numbers->next(SequenceSeries::Prescription),
            ])->save();
            Audit::record('issued', $rx, "Prescription {$rx->prescription_no} issued", ['items' => $rx->items()->count()]);
            if ($original !== null) {
                $original->forceFill(['status' => PrescriptionStatus::Replaced, 'cancelled_at' => now(), 'cancelled_by' => auth()->id()])->save();
                Audit::record('replaced', $original, "Prescription {$original->prescription_no} replaced by {$rx->prescription_no}", reason: $rx->replace_reason);
            }

            return $rx;
        });
    }

    /**
     * Cancel an issued prescription (M06-04): it stays in the history, marked cancelled.
     * Allowed after the visit closed — a mistake may be noticed later.
     */
    public function cancel(Prescription $rx, ?string $reason): Prescription
    {
        VisitAccess::authorize(auth()->user(), $rx->visit, 'prescriptions.void');
        $reason = $this->reason($reason, 'cancel_reason');

        return DB::transaction(function () use ($rx, $reason) {
            $rx = Prescription::query()->lockForUpdate()->findOrFail($rx->id);
            if ($rx->status !== PrescriptionStatus::Issued) {
                throw ValidationException::withMessages(['cancel_reason' => __('Only an issued prescription can be cancelled.')]);
            }
            if ($rx->replacement()->where('status', PrescriptionStatus::Draft->value)->exists()) {
                throw ValidationException::withMessages(['cancel_reason' => __('A replacement is being written; issue or discard it first.')]);
            }
            $rx->forceFill(['status' => PrescriptionStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => auth()->id(), 'cancel_reason' => $reason])->save();
            Audit::record('cancelled', $rx, "Prescription {$rx->prescription_no} cancelled", reason: $reason);

            return $rx;
        });
    }

    /**
     * Start a corrected copy of an issued prescription (M06-04): a draft in the same visit
     * with the same lines, pointing back to it. The original stays current until the
     * replacement is issued; then it is marked replaced.
     */
    public function replace(Prescription $rx, ?string $reason): Prescription
    {
        VisitAccess::authorize(auth()->user(), $rx->visit, 'prescriptions.void');
        $reason = $this->reason($reason, 'replace_reason');

        return DB::transaction(function () use ($rx, $reason) {
            Visit::query()->lockForUpdate()->findOrFail($rx->visit_id);
            $rx = Prescription::query()->with('items')->findOrFail($rx->id);
            if ($rx->status !== PrescriptionStatus::Issued) {
                throw ValidationException::withMessages(['replace_reason' => __('Only an issued prescription can be replaced.')]);
            }
            $existing = Prescription::query()->where('replaces_id', $rx->id)->where('status', PrescriptionStatus::Draft->value)->first();
            if ($existing !== null) {
                return $existing;
            }
            if ($rx->visit->prescriptions()->where('status', PrescriptionStatus::Draft->value)->exists()) {
                throw ValidationException::withMessages(['replace_reason' => __('Issue or discard the prescription being written in this visit first.')]);
            }

            $copy = Prescription::create([
                'visit_id' => $rx->visit_id, 'patient_id' => $rx->patient_id, 'doctor_id' => $rx->doctor_id,
                'advice' => $rx->advice, 'follow_up_on' => $rx->follow_up_on, 'wants_print' => $rx->wants_print,
            ]);
            $copy->forceFill(['replaces_id' => $rx->id, 'replace_reason' => $reason])->save();
            foreach ($rx->items as $item) {
                // Same medicine as written; lines are edited on the draft as usual.
                PrescriptionItem::create([
                    ...$item->only(['medicine_id', 'medicine_snapshot', 'dose', 'frequency', 'duration', 'quantity', 'route', 'instructions', 'sort']),
                    'prescription_id' => $copy->id,
                ]);
            }

            return $copy;
        });
    }

    /** Throw away a draft that was never issued (it has no number and was never given). */
    public function discard(Prescription $rx): void
    {
        $this->authorizeDraft($rx);
        DB::transaction(function () use ($rx) {
            $rx = $this->lockedDraft($rx);
            Audit::record('discarded', $rx, 'Draft prescription discarded', ['items' => $rx->items()->get()->map->medicineLabel()->all()]);
            activity()->withoutLogging(function () use ($rx) {
                $rx->items()->delete();
                $rx->delete();
            });
        });
    }

    private function reason(?string $reason, string $field): string
    {
        $reason = trim((string) $reason);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages([$field => __('Give a reason.')]);
        }

        return mb_substr($reason, 0, 255);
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

    /** A replacement may be written after the visit closed; a new prescription may not. */
    private function authorizeDraft(Prescription $rx): void
    {
        if ($rx->replaces_id !== null) {
            VisitAccess::authorize(auth()->user(), $rx->visit, 'prescriptions.void');

            return;
        }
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
