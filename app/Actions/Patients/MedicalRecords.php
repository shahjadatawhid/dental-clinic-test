<?php

namespace App\Actions\Patients;

use App\Enums\AlertSeverity;
use App\Enums\AlertType;
use App\Enums\InfoSource;
use App\Models\MedicalHistoryEntry;
use App\Models\Patient;
use App\Models\PatientAlert;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Alerts and medical history (patients.update_clinical). Every entry keeps when the
 * information was given, where it came from (patient, doctor, document) and who
 * recorded it. Nothing is deleted: alerts are resolved and history entries removed with
 * a reason, and every change is in the (clinical-only) audit log.
 */
class MedicalRecords
{
    /** @param  array<string, mixed>  $input  type, title, severity, source, recorded_on?, notes? */
    public function addAlert(Patient $patient, array $input): PatientAlert
    {
        $this->assertUsable($patient);
        $data = Validator::make($this->clean($input), [
            'type' => ['required', Rule::enum(AlertType::class)],
            'title' => ['required', 'string', 'min:2', 'max:255'],
            'severity' => ['required', Rule::enum(AlertSeverity::class)],
            'source' => ['required', Rule::enum(InfoSource::class)],
            'recorded_on' => ['nullable', 'date', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], ['title.required' => __('Say what the alert is, e.g. “Penicillin”.')])->validate();

        return PatientAlert::create([...$data, 'patient_id' => $patient->id, 'recorded_on' => $data['recorded_on'] ?? today()]);
    }

    /** No longer applies, or was entered by mistake: kept, with the reason. */
    public function resolveAlert(PatientAlert $alert, ?string $reason): PatientAlert
    {
        $reason = $this->reason($reason, 'resolve_reason');

        return DB::transaction(function () use ($alert, $reason) {
            $alert = PatientAlert::query()->lockForUpdate()->findOrFail($alert->id);
            if (! $alert->isActive()) {
                throw ValidationException::withMessages(['resolve_reason' => __('This alert is already resolved.')]);
            }
            $alert->forceFill(['resolved_at' => now(), 'resolved_by' => auth()->id(), 'resolve_reason' => $reason])->save();
            Audit::record('resolved', $alert, 'Alert resolved: '.$alert->title, reason: $reason);

            return $alert;
        });
    }

    /** @param  array<string, mixed>  $input  condition, details?, since?, is_current?, source, recorded_on? */
    public function addHistory(Patient $patient, array $input): MedicalHistoryEntry
    {
        $this->assertUsable($patient);
        $data = $this->validateHistory($input);

        return MedicalHistoryEntry::create([...$data, 'patient_id' => $patient->id, 'recorded_on' => $data['recorded_on'] ?? today()]);
    }

    /** Corrections are edits; the audit log keeps the earlier text. */
    public function updateHistory(MedicalHistoryEntry $entry, array $input): MedicalHistoryEntry
    {
        if ($entry->removed_at !== null) {
            throw ValidationException::withMessages(['condition' => __('This entry was removed.')]);
        }
        $entry->fill($this->validateHistory($input))->save();

        return $entry;
    }

    public function removeHistory(MedicalHistoryEntry $entry, ?string $reason): MedicalHistoryEntry
    {
        $reason = $this->reason($reason, 'remove_reason');
        if ($entry->removed_at !== null) {
            throw ValidationException::withMessages(['remove_reason' => __('This entry was already removed.')]);
        }
        $entry->forceFill(['removed_at' => now(), 'removed_by' => auth()->id(), 'remove_reason' => $reason])->save();
        Audit::record('removed', $entry, 'History entry removed: '.$entry->condition, reason: $reason);

        return $entry;
    }

    /** @return array<string, mixed> */
    private function validateHistory(array $input): array
    {
        $input = $this->clean($input);
        $input['is_current'] = filter_var($input['is_current'] ?? true, FILTER_VALIDATE_BOOLEAN);

        return Validator::make($input, [
            'condition' => ['required', 'string', 'min:2', 'max:255'],
            'details' => ['nullable', 'string', 'max:1000'],
            'since' => ['nullable', 'string', 'max:50'],
            'is_current' => ['boolean'],
            'source' => ['required', Rule::enum(InfoSource::class)],
            'recorded_on' => ['nullable', 'date', 'before_or_equal:today'],
        ])->validate();
    }

    /** @return array<string, mixed> */
    private function clean(array $input): array
    {
        return array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $input);
    }

    private function reason(?string $reason, string $field): string
    {
        $reason = trim((string) $reason);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages([$field => __('Give a reason.')]);
        }

        return mb_substr($reason, 0, 255);
    }

    private function assertUsable(Patient $patient): void
    {
        if ($patient->merged_into_id !== null) {
            throw ValidationException::withMessages(['patient_id' => __('This record was merged into another patient.')]);
        }
    }
}
