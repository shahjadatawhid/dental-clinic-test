<?php

namespace App\Actions\Appointments;

use App\Models\Appointment;
use App\Models\Chair;
use App\Models\Doctor;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * The double-booking guard. Call claim() inside the same DB::transaction() that saves
 * the appointment:
 *
 *   DB::transaction(function () {
 *       $guard->claim($doctorId, $chairId, $start, $end);
 *       $appointment->save();
 *   });
 *
 * claim() locks the doctor row (and the chair row) FOR UPDATE, so two receptionists
 * booking the same doctor or chair queue up: the second one waits until the first
 * transaction commits, then sees the new booking and gets SlotTaken. Rows are always
 * locked in the same order (doctor, then chair) so two bookings can't deadlock.
 */
final class SlotGuard
{
    /**
     * @param  int|null  $ignoreAppointmentId  the appointment being moved (rescheduling)
     *
     * @throws SlotTaken when the doctor or chair is already booked in [start, end)
     */
    public function claim(int $doctorId, ?int $chairId, CarbonInterface $start, CarbonInterface $end, ?int $ignoreAppointmentId = null): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('SlotGuard::claim() must run inside the transaction that saves the appointment.');
        }
        if ($end->lessThanOrEqualTo($start)) {
            throw ValidationException::withMessages(['ends_at' => __('The appointment must end after it starts.')]);
        }

        // Only locking reads until the checks are done: a plain SELECT would fix this
        // transaction's REPEATABLE READ snapshot before we finish waiting for the locks,
        // and the overlap check would then miss a booking committed while we waited.
        $doctor = Doctor::query()->lockForUpdate()->findOrFail($doctorId);
        $chair = $chairId !== null ? Chair::query()->lockForUpdate()->findOrFail($chairId) : null;

        $clash = $this->firstClash('doctor_id', $doctorId, $start, $end, $ignoreAppointmentId);
        if ($clash) {
            throw SlotTaken::for(__(':doctor is already booked :from–:to.', [
                'doctor' => $doctor->staff()->value('full_name') ?? __('This doctor'),
                'from' => $clash->starts_at->format('H:i'),
                'to' => $clash->ends_at->format('H:i'),
            ]), $clash);
        }

        if ($chair !== null) {
            $clash = $this->firstClash('chair_id', $chair->id, $start, $end, $ignoreAppointmentId);
            if ($clash) {
                throw SlotTaken::for(__(':chair is already in use :from–:to.', [
                    'chair' => $chair->label,
                    'from' => $clash->starts_at->format('H:i'),
                    'to' => $clash->ends_at->format('H:i'),
                ]), $clash);
            }
        }
    }

    private function firstClash(string $column, int $id, CarbonInterface $start, CarbonInterface $end, ?int $ignoreId): ?Appointment
    {
        return Appointment::query()
            ->where($column, $id)
            ->holdingSlot()
            ->overlapping($start, $end)
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->orderBy('starts_at')
            ->sharedLock() // locking read: sees bookings committed by whoever held the lock before us
            ->first();
    }
}
