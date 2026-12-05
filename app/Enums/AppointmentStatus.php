<?php

namespace App\Enums;

/**
 * Where an appointment is in its day. Only the moves listed in next() are allowed,
 * e.g. a completed appointment can never go back to "arrived".
 *
 *   Requested ─► Confirmed ─► Arrived ─► In treatment ─► Completed
 *       │            │  ▲         │  │
 *       ▼            ▼  │(undo)   ▼  └─► Confirmed (check-in undone)
 *   Cancelled    No-show       Cancelled (left before treatment)
 *
 * The waitlist is kept separately (M04-09: waitlist_entries), because a waitlisted
 * patient has no time slot yet.
 */
enum AppointmentStatus: string
{
    case Requested = 'requested';      // asked for by phone/portal, not yet confirmed
    case Confirmed = 'confirmed';
    case Arrived = 'arrived';          // checked in, waiting (has a queue number)
    case InTreatment = 'in_treatment'; // with the doctor; opens a visit (M05)
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case NoShow = 'no_show';

    /** @return list<self> statuses this one may change to */
    public function next(): array
    {
        return match ($this) {
            self::Requested => [self::Confirmed, self::Cancelled],
            self::Confirmed => [self::Arrived, self::Cancelled, self::NoShow],
            self::Arrived => [self::InTreatment, self::Confirmed, self::Cancelled],
            self::InTreatment => [self::Completed],
            self::NoShow => [self::Confirmed], // marked by mistake, or the patient came late
            self::Completed, self::Cancelled => [],
        };
    }

    public function canChangeTo(self $to): bool
    {
        return in_array($to, $this->next(), true);
    }

    /** True while the appointment holds its doctor and chair (cancelled/no-show free the slot). */
    public function holdsSlot(): bool
    {
        return ! in_array($this, [self::Cancelled, self::NoShow], true);
    }

    public function isFinal(): bool
    {
        return $this->next() === [];
    }

    /** @return list<string> */
    public static function slotHoldingValues(): array
    {
        return array_values(array_map(
            fn (self $s) => $s->value,
            array_filter(self::cases(), fn (self $s) => $s->holdsSlot()),
        ));
    }

    public function label(): string
    {
        return match ($this) {
            self::Requested => __('Requested'),
            self::Confirmed => __('Confirmed'),
            self::Arrived => __('Arrived'),
            self::InTreatment => __('In treatment'),
            self::Completed => __('Completed'),
            self::Cancelled => __('Cancelled'),
            self::NoShow => __('No-show'),
        };
    }

    /** Flux badge colour. */
    public function color(): string
    {
        return match ($this) {
            self::Requested => 'amber',
            self::Confirmed => 'sky',
            self::Arrived => 'violet',
            self::InTreatment => 'indigo',
            self::Completed => 'green',
            self::Cancelled => 'zinc',
            self::NoShow => 'red',
        };
    }
}
