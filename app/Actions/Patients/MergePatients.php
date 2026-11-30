<?php

namespace App\Actions\Patients;

use App\Models\Appointment;
use App\Models\Invoice;
use App\Models\LabOrder;
use App\Models\MedicalHistoryEntry;
use App\Models\OpeningBalance;
use App\Models\Patient;
use App\Models\PatientAlert;
use App\Models\PatientConsent;
use App\Models\PatientFile;
use App\Models\Prescription;
use App\Models\Receipt;
use App\Models\Refund;
use App\Models\ToothRecord;
use App\Models\Treatment;
use App\Models\TreatmentPlan;
use App\Models\Visit;
use App\Models\WaitlistEntry;
use App\Models\WriteOff;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Two records turned out to be one person (patients.merge, managers). Everything of the
 * duplicate moves to the record that is kept — appointments, visits, treatments, bills,
 * receipts, alerts, history, waitlist, dental chart, treatment plans, files, consents, prescriptions, opening balances, refunds, write-offs, lab orders — and the duplicate is closed: inactive and
 * pointing to the kept record. Its code is never reused; opening it leads to the kept
 * record. Empty details on the kept record (phone, birthday…) are filled from the
 * duplicate. One audited entry lists what moved and why.
 */
class MergePatients
{
    /** Details copied from the duplicate when the kept record has none. */
    private const FILL_BLANKS = [
        'gender', 'date_of_birth', 'age_years', 'age_recorded_on', 'phone', 'alt_phone', 'email', 'address',
        'occupation', 'guardian_name', 'guardian_relation', 'emergency_contact_name', 'emergency_contact_phone',
        'referred_by', 'legacy_code',
    ];

    /** Records that belong to a patient and move with the merge. @var list<class-string<\Illuminate\Database\Eloquent\Model>> */
    private const OWNED = [
        Appointment::class, Visit::class, Treatment::class, Invoice::class, Receipt::class,
        PatientAlert::class, MedicalHistoryEntry::class, WaitlistEntry::class, ToothRecord::class, TreatmentPlan::class, PatientFile::class, PatientConsent::class, Prescription::class, OpeningBalance::class, Refund::class, WriteOff::class, LabOrder::class,
    ];

    /** @return array<string, int> how many records of each kind moved */
    public function handle(Patient $duplicate, Patient $keep, ?string $reason): array
    {
        $reason = trim((string) $reason);
        if (mb_strlen($reason) < 5) {
            throw ValidationException::withMessages(['reason' => __('Say why these are the same person.')]);
        }
        if ($duplicate->is($keep)) {
            throw ValidationException::withMessages(['keep_id' => __('Choose a different record to keep.')]);
        }

        return DB::transaction(function () use ($duplicate, $keep, $reason) {
            // Lock both patients in id order so two merges can't deadlock.
            $locked = Patient::query()->whereIn('id', [$duplicate->id, $keep->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $duplicate = $locked[$duplicate->id];
            $keep = $locked[$keep->id];
            if ($duplicate->merged_into_id !== null || $keep->merged_into_id !== null) {
                throw ValidationException::withMessages(['keep_id' => __('One of these records has already been merged.')]);
            }

            $moved = [];
            foreach (self::OWNED as $model) {
                $count = $model::query()->where('patient_id', $duplicate->id)->update(['patient_id' => $keep->id]);
                if ($count > 0) {
                    $moved[(new $model)->getTable()] = $count;
                }
            }

            $filled = [];
            foreach (self::FILL_BLANKS as $field) {
                if (blank($keep->{$field}) && filled($duplicate->{$field})) {
                    $keep->{$field} = $duplicate->{$field};
                    $filled[] = $field;
                }
            }
            // A typed age only makes sense with the day it was given.
            if (in_array('age_years', $filled, true) && $keep->date_of_birth !== null) {
                $keep->age_years = $keep->age_recorded_on = null;
            }
            $keep->save();

            $duplicate->forceFill(['merged_into_id' => $keep->id, 'is_active' => false])->save();

            Audit::record('merged', $keep, "{$duplicate->patient_code} merged into {$keep->patient_code}", [
                'duplicate' => $duplicate->patient_code, 'moved' => $moved, 'filled' => $filled,
            ], reason: $reason);

            return $moved;
        });
    }
}
