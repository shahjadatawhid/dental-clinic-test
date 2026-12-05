<?php

namespace App\Actions\Visits;

use App\Authorization\VisitAccess;
use App\Enums\AppointmentStatus;
use App\Enums\BillingStatus;
use App\Enums\VisitStatus;
use App\Models\Appointment;
use App\Models\Visit;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The doctor is done: the visit closes, its appointment (if still with the doctor) is
 * completed, and the visit is flagged for billing — "ready" if treatments were done,
 * "none" if nothing is charged. All in one transaction.
 */
class CloseVisit
{
    public function handle(Visit $visit): Visit
    {
        VisitAccess::authorize(auth()->user(), $visit, 'visits.update');

        return DB::transaction(function () use ($visit) {
            // Lock order as in StartTreatment: appointment, then visit.
            $appointment = $visit->appointment_id !== null
                ? Appointment::query()->lockForUpdate()->find($visit->appointment_id)
                : null;
            $visit = Visit::query()->lockForUpdate()->findOrFail($visit->id);
            if (! $visit->isOpen()) {
                throw ValidationException::withMessages(['visit' => __('This visit is already closed.')]);
            }

            $billable = $visit->doneTreatments()->exists();
            $visit->forceFill([
                'status' => VisitStatus::Closed,
                'closed_at' => now(),
                'closed_by' => auth()->id(),
                'billing_status' => $billable ? BillingStatus::Ready : BillingStatus::None,
            ])->save();

            if ($appointment?->status === AppointmentStatus::InTreatment) {
                $appointment->forceFill(['status' => AppointmentStatus::Completed, 'completed_at' => now()])->save();
                Audit::record('completed', $appointment, 'Appointment completed', [
                    'minutes_with_doctor' => $appointment->started_at ? (int) $appointment->started_at->diffInMinutes(now()) : null,
                ]);
            }

            Audit::record('closed', $visit, $billable ? 'Visit closed, ready for billing' : 'Visit closed, nothing to bill');

            return $visit;
        });
    }
}
