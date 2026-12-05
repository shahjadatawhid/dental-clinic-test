<?php

namespace App\Actions\Appointments;

use App\Enums\TimeOfDay;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\WaitlistEntry;
use App\Services\AvailabilityService;
use App\Support\Audit;
use App\Support\Phone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The waitlist: add someone, find the first free slot that suits them, book it, or
 * remove them with a reason. Entries are kept (status) — never deleted.
 */
class Waitlist
{
    /** How far ahead to look for a free slot. */
    public const LOOK_AHEAD_DAYS = 14;

    public function __construct(private BookAppointment $book, private AvailabilityService $availability) {}

    /** @param  array<string, mixed>  $input */
    public function add(array $input): WaitlistEntry
    {
        $input = array_map(fn ($v) => is_string($v) && trim($v) === '' ? null : (is_string($v) ? trim($v) : $v), $input);
        if (array_key_exists('requested_phone', $input)) {
            $input['requested_phone'] = Phone::normalize($input['requested_phone']);
        }

        $data = Validator::make($input, [
            'patient_id' => ['nullable', 'integer', Rule::exists('patients', 'id')->whereNull('merged_into_id')],
            'requested_name' => ['required_without:patient_id', 'nullable', 'string', 'min:2', 'max:255'],
            'requested_phone' => ['required_without:patient_id', 'nullable', 'regex:'.Phone::BD_MOBILE],
            'doctor_id' => ['nullable', 'integer', Rule::exists('doctors', 'id')],
            'appointment_type_id' => ['required', 'integer', Rule::exists('appointment_types', 'id')->where('is_active', true)],
            'preferred_from' => ['required', 'date', 'after_or_equal:today'],
            'preferred_to' => ['required', 'date', 'after_or_equal:preferred_from'],
            'preferred_time' => ['nullable', Rule::enum(TimeOfDay::class)],
            'notes' => ['nullable', 'string', 'max:500'],
        ], AppointmentInput::messages())->validate();

        $entry = new WaitlistEntry($data);
        if ($entry->patient_id) {
            $entry->requested_name = $entry->requested_phone = null;
        }
        $entry->preferred_time = TimeOfDay::from($data['preferred_time'] ?? 'any');
        $entry->save();

        return $entry;
    }

    /**
     * The first free slot that fits the entry: its doctor (or any bookable doctor), date
     * range (from today, at most LOOK_AHEAD_DAYS ahead) and time of day.
     *
     * @return array{doctor: Doctor, start: CarbonImmutable, end: CarbonImmutable}|null
     */
    public function firstFreeSlot(WaitlistEntry $entry): ?array
    {
        $from = CarbonImmutable::parse($entry->preferred_from->max(today()));
        $to = CarbonImmutable::parse($entry->preferred_to->min(today()->addDays(self::LOOK_AHEAD_DAYS)));
        $doctors = $entry->doctor_id
            ? Doctor::with('staff:id,full_name')->whereKey($entry->doctor_id)->get()
            : Doctor::bookable()->with('staff:id,full_name')->get();

        for ($day = $from; $day <= $to; $day = $day->addDay()) {
            $best = null;
            foreach ($doctors as $doctor) {
                foreach ($this->availability->freeSlots($doctor, $day, $entry->type->default_minutes) as $slot) {
                    if ($entry->preferred_time->includesHour($slot['start']->hour)
                        && ($best === null || $slot['start'] < $best['start'])) {
                        $best = ['doctor' => $doctor, 'start' => $slot['start'], 'end' => $slot['end']];
                    }
                }
            }
            if ($best !== null) {
                return $best;
            }
        }

        return null;
    }

    /** Book the entry at a time with a doctor; the entry is closed as booked. */
    public function book(WaitlistEntry $entry, int $doctorId, string $startsAt): Appointment
    {
        return DB::transaction(function () use ($entry, $doctorId, $startsAt) {
            $entry = WaitlistEntry::query()->lockForUpdate()->findOrFail($entry->id);
            $this->assertWaiting($entry);

            $appointment = $this->book->handle([
                'patient_id' => $entry->patient_id,
                'requested_name' => $entry->requested_name,
                'requested_phone' => $entry->requested_phone,
                'status' => $entry->patient_id ? 'confirmed' : 'requested',
                'doctor_id' => $doctorId,
                'appointment_type_id' => $entry->appointment_type_id,
                'starts_at' => $startsAt,
                'reason' => $entry->notes,
            ]);

            $entry->forceFill(['status' => WaitlistEntry::BOOKED, 'appointment_id' => $appointment->id, 'closed_at' => now()])->save();

            return $appointment;
        });
    }

    public function remove(WaitlistEntry $entry, ?string $reason): WaitlistEntry
    {
        $reason = trim((string) $reason);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['removed_reason' => __('Please give a reason.')]);
        }

        return DB::transaction(function () use ($entry, $reason) {
            $entry = WaitlistEntry::query()->lockForUpdate()->findOrFail($entry->id);
            $this->assertWaiting($entry);

            $entry->forceFill(['status' => WaitlistEntry::REMOVED, 'removed_reason' => mb_substr($reason, 0, 255), 'closed_at' => now()])->save();
            Audit::record('removed', $entry, 'Removed from waitlist', reason: $reason);

            return $entry;
        });
    }

    private function assertWaiting(WaitlistEntry $entry): void
    {
        if ($entry->status !== WaitlistEntry::WAITING) {
            throw ValidationException::withMessages(['status' => __('This person is no longer on the waitlist.')]);
        }
    }
}
