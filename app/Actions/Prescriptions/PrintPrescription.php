<?php

namespace App\Actions\Prescriptions;

use App\Enums\PrescriptionStatus;
use App\Enums\ShareChannel;
use App\Models\Prescription;
use App\Models\PrescriptionShare;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Printing a prescription (M06-05). Only when all of these hold:
 *  - the clinic allows printing (setting prescriptions.printing_enabled);
 *  - the patient asked for a printed copy (wants_print — ticked by the doctor while
 *    writing, or later by staff who print);
 *  - it is the current prescription (issued; not a draft, cancelled or replaced one);
 *  - the user may print (prescriptions.print).
 * Every print is logged in prescription_shares (who, when).
 */
class PrintPrescription
{
    /** Why this user may not print it now, or null if they may. */
    public function refusal(?User $user, Prescription $rx): ?string
    {
        return match (true) {
            ! setting('prescriptions.printing_enabled') => __('Printing prescriptions is turned off in Clinic settings.'),
            $user === null || ! $user->can('prescriptions.print') => __('You may not print prescriptions.'),
            $rx->status !== PrescriptionStatus::Issued => __('Only the current prescription is printed (this one is :status).', ['status' => mb_strtolower($rx->status->label())]),
            ! $rx->wants_print => __('The patient has not asked for a printed copy.'),
            default => null,
        };
    }

    public function mayPrint(?User $user, Prescription $rx): bool
    {
        return $this->refusal($user, $rx) === null;
    }

    /** Log one print. */
    public function record(Prescription $rx): PrescriptionShare
    {
        $user = auth()->user();
        if ($reason = $this->refusal($user instanceof User ? $user : null, $rx)) {
            throw new AuthorizationException($reason);
        }

        return DB::transaction(function () use ($rx) {
            $rx->forceFill(['printed_at' => now(), 'printed_by' => auth()->id()])->saveQuietly();

            return PrescriptionShare::create([
                'prescription_id' => $rx->id,
                'channel' => ShareChannel::Print,
                'shared_by' => auth()->id(),
                'shared_at' => now(),
            ]);
        });
    }

    /** The patient asks for (or no longer wants) a printed copy after it was issued. */
    public function setWantsPrint(Prescription $rx, bool $wants): Prescription
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->can('prescriptions.print')) {
            throw new AuthorizationException;
        }
        if ($rx->status !== PrescriptionStatus::Issued) {
            throw ValidationException::withMessages(['wants_print' => __('Only the current prescription can be printed.')]);
        }
        if ($rx->wants_print !== $wants) {
            $rx->forceFill(['wants_print' => $wants])->saveQuietly();
            Audit::record('print_requested', $rx, $wants ? "Patient asked for a printed copy of {$rx->prescription_no}" : "Printed copy of {$rx->prescription_no} no longer wanted");
        }

        return $rx;
    }
}
