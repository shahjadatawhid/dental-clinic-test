# M04 — Appointments & Reception Queue

**Phase:** 1 · **Depends on:** M02, M03 · **Tables:** appointment_types, appointments, waitlist_entries

## Purpose
Book, reschedule, cancel; check patients in; run the day's queue.

## Features
- Appointment types with default duration (consultation 15m, scaling 30m, RCT 60m…).
- `AvailabilityService`: free slots = working hours − time off − holidays − existing bookings, by type duration and chair.
  - Start times on a grid (doctor's slot length, from the start of each working block); a slot lasts the appointment type's minutes; past times today are not offered.
  - Chair: the one named in the doctor's routine block, otherwise the first free usable chair (by sort order); no chairs set up → booked without a chair.
  - `otherDoctors()` lists other bookable doctors with free slots that day (suggestions only). `withinWorkingHours()` for booking checks.
  - Showing a slot is not a promise: booking re-checks with `SlotGuard` inside its transaction.
- Booking flow: choose doctor (or "any") → date → free slot → find/register patient (or quick name+phone for request) → confirm.
- If preferred doctor has no slot: show other doctors' slots as options.
- Booking modal (`appointments.book`, on the calendar): "New appointment" button or click an empty time in a doctor's column; free times as buttons, or any other time; patient = registered (search) / register now (name + phone + gender, same transaction as the booking) / phone request (status Requested); "outside working hours — book anyway?" asked inline. "Move" on an appointment opens the same modal (its own current time counts as free).
- Calendar views: day/week, by doctor or by chair (`/appointments`, `AppointmentCalendar`).
  - Day: a column per doctor who works or has bookings that day (or per chair, plus "No chair"); working hours white, the rest shaded; red line = now. Week: Saturday → Friday for one doctor.
  - Cancelled hidden unless "Show cancelled"; no-shows faded. Click a booking → details, patient profile link, mark no-show / cancel with reason (`appointments.cancel`).
  - Doctors with only `appointments.view_own` see only their own column (their login must be linked to their staff profile).
- Reschedule (drag or form), cancel with reason, mark no-show.
  - `BookAppointment`: patient or phone-request name+phone; length = type's minutes unless given; chair = routine's / first free; refuses past times (15 min grace), a patient already booked then, merged records, doctors not taking appointments, inactive types; outside working hours returns an `outside_hours` question ("Book anyway?") and books with `outside_hours_ok`.
  - `RescheduleAppointment`: only Requested/Confirmed; keeps the chair if still free; old/new time + reason in the audit log.
  - `CancelAppointment` (reason required, slot freed, kept forever) and `MarkNoShow` (only once the time has started); both audited.
- Waitlist (`/waitlist`, `Waitlist` action): patient or caller (name + phone), doctor or any, type, date range, time of day (morning < 12, afternoon 12–17, evening ≥ 17), notes. Each waiting row shows the first free slot that fits (looking up to 14 days ahead) with a one-click Book; Remove needs a reason; booked/removed entries are kept ("Booked / removed" view). Dates passed → marked.
- Status flow: Requested → Confirmed → Arrived → In treatment → Completed; Cancelled, No-show. Allowed moves live in `AppointmentStatus::next()`: Requested → Confirmed/Cancelled; Confirmed → Arrived/Cancelled/No-show; Arrived → In treatment/Cancelled, or back to Confirmed (check-in undone); In treatment → Completed; No-show → Confirmed (marked by mistake / came late); Completed and Cancelled are final. Cancelled and No-show free the slot.
- Waitlist is a separate list (`waitlist_entries`, M04-09), not an appointment status: a waitlisted patient has no time yet.
- Reception queue (today): arrived patients in order with queue no, waiting time, doctor; doctor's "My queue" view.
- Walk-in: create appointment + check-in in one step.
- Today's queue (`/queue`, `appointments.view`): Waiting (queue no., minutes waiting, undo check-in), Expected today (late badge, Check in / Register & check in for phone requests / Move / No-show), With the doctor, Finished counts; refreshes every 30 s; Walk-in modal (registered or new patient, asks "book anyway?" outside hours).
  - `CheckInAppointment`: today only; Requested is confirmed by arriving; a phone request needs a patient first. Queue numbers 1, 2, 3… per day for the whole clinic from `queue_counters` (one upsert, row-locked) + unique (queue_date, queue_no). `UndoCheckIn` never reuses the number. `RegisterWalkIn`: register (optional) + book from now + check in, all or nothing.
- Reminders: *later* (channel decision pending).

## Business rules
- No overlap for same doctor or same chair (MySQL: row lock on doctor/chair + overlap query inside the booking transaction).
- Status transitions validated by enum (e.g. can't go Completed → Arrived).
- "In treatment" automatically opens a visit (M05) — hook point: `StartTreatment`.
- A doctor sees one patient at a time: "Call in" is refused until the current patient is marked Done.
- My queue (`/my-queue`): Now (current patient, patient link, Done), Waiting by queue number (Call in), Later today; refreshes every 20 s. Doctors see their own; staff with `appointments.view` choose a doctor.

- Patient profile → Appointments tab: counts (completed / no-show / cancelled), waitlist note, Upcoming, History with cancel reasons, "Book appointment" (opens the booking modal with the patient chosen). Doctors with `view_own` see only appointments with them.

## Screens
Calendar · Book/edit appointment modal · Today's queue (reception) · My queue (doctor) · Waitlist

## Acceptance criteria
- Two receptionists booking the same slot at the same time → one succeeds, one gets a clear error.
- Check-in assigns the next queue number for the day.
