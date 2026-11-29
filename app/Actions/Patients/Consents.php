<?php

namespace App\Actions\Patients;

use App\Actions\Clinical\PatientFiles;
use App\Enums\ConsentMethod;
use App\Enums\ConsentType;
use App\Models\Patient;
use App\Models\PatientConsent;
use App\Support\Audit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Patient consents (M03-10). Recorded by the front desk (patients.update) or a doctor
 * (patients.update_clinical). For a patient under 18 a guardian gives consent. A signed
 * or thumbprinted form can be scanned in: it is kept as a "document" in the patient's
 * files. Withdrawing needs a date and reason; nothing is deleted.
 */
class Consents
{
    public function __construct(private PatientFiles $files) {}

    public static function mayRecord(): bool
    {
        return Gate::any(['patients.update', 'patients.update_clinical']);
    }

    /** @param  array<string, mixed>  $input  type, details?, given_on?, given_by_name?, given_by_relation?, method, treatment_plan_id? */
    public function record(Patient $patient, array $input, ?UploadedFile $scan = null): PatientConsent
    {
        if (! self::mayRecord()) {
            throw new AuthorizationException;
        }
        if ($patient->merged_into_id !== null) {
            throw ValidationException::withMessages(['type' => __('This record was merged into another patient.')]);
        }

        $input = array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $input);
        $age = $patient->age();
        $minor = $age !== null && $age < Patient::ADULT_AGE;
        // An adult signs for themselves unless a relation is given; a child's guardian signs.
        if (($input['given_by_relation'] ?? null) === null && ! $minor) {
            $input['given_by_name'] ??= $patient->full_name;
        }

        $data = Validator::make($input, [
            'type' => ['required', Rule::enum(ConsentType::class)],
            'details' => [Rule::requiredIf(($input['type'] ?? null) === ConsentType::Procedure->value), 'nullable', 'string', 'max:500'],
            'given_on' => ['nullable', 'date', 'before_or_equal:today'],
            'given_by_name' => ['required', 'string', 'max:150'],
            'given_by_relation' => [Rule::requiredIf($minor), 'nullable', Rule::in(Patient::GUARDIAN_RELATIONS)],
            'method' => ['required', Rule::enum(ConsentMethod::class)],
            'treatment_plan_id' => ['nullable', 'integer', Rule::exists('treatment_plans', 'id')->where('patient_id', $patient->id)],
        ], [
            'details.required' => __('Say which procedure, e.g. "Extraction of 48".'),
            'given_by_name.required' => __('Who gave consent?'),
            'given_by_relation.required' => __(':name is under :age — a parent or guardian gives consent.', ['name' => $patient->full_name, 'age' => Patient::ADULT_AGE]),
            'treatment_plan_id.exists' => __('Choose one of this patient\'s plans.'),
        ])->validate();

        return DB::transaction(function () use ($patient, $data, $scan) {
            $consent = PatientConsent::create([...$data, 'patient_id' => $patient->id, 'given_on' => $data['given_on'] ?? today()]);
            if ($scan !== null) {
                $this->attachScan($consent, $scan);
            }

            return $consent;
        });
    }

    /** Scan the form in after the consent was recorded (or replace a bad scan). */
    public function attachScan(PatientConsent $consent, UploadedFile $scan): PatientConsent
    {
        if (! self::mayRecord()) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($consent, $scan) {
            try {
                $file = $this->files->store($consent->patient, $scan, [
                    'kind' => 'document',
                    'caption' => __('Consent: :type', ['type' => $consent->type->label()]),
                    'taken_on' => $consent->given_on->toDateString(),
                ]);
            } catch (ValidationException $e) {
                throw ValidationException::withMessages(['scan' => collect($e->errors())->flatten()->first()]);
            }
            $consent->forceFill(['patient_file_id' => $file->id])->save();

            return $consent;
        });
    }

    public function withdraw(PatientConsent $consent, ?string $reason, ?string $on = null): PatientConsent
    {
        if (! self::mayRecord()) {
            throw new AuthorizationException;
        }
        $reason = trim((string) $reason);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['withdraw_reason' => __('Give a reason.')]);
        }
        $on = $on ?: today()->toDateString();
        Validator::make(['withdrawn_on' => $on], ['withdrawn_on' => ['date', 'before_or_equal:today', 'after_or_equal:'.$consent->given_on->toDateString()]])->validate();

        return DB::transaction(function () use ($consent, $reason, $on) {
            $consent = PatientConsent::query()->lockForUpdate()->findOrFail($consent->id);
            if ($consent->withdrawn_on !== null) {
                throw ValidationException::withMessages(['withdraw_reason' => __('This consent was already withdrawn.')]);
            }
            $consent->forceFill(['withdrawn_on' => $on, 'withdrawn_by' => auth()->id(), 'withdraw_reason' => mb_substr($reason, 0, 255)])->save();
            Audit::record('withdrawn', $consent, "Consent withdrawn: {$consent->type->label()}", reason: $reason);

            return $consent;
        });
    }
}
