# M02 — Staff, Doctors, Rooms & Schedules

**Phase:** 1 · **Depends on:** M01 · **Tables:** staff, doctors, rooms, chairs, doctor_schedules, doctor_schedule_blocks, doctor_time_off, clinic_holidays

## Purpose
Who works, where, and when — the input for appointment availability.

## Features
- Staff profiles (doctor & non-doctor), link to user account.
- Doctor details: registration no, specialty, qualifications, signature image (for prescriptions), calendar color, default slot length.
- Rooms and dental chairs.
- Weekly working hours per doctor (multiple blocks per day, e.g. 10–1 and 5–9), optionally tied to a chair, with effective dates.
- Leave / blocked time / clinic holidays.

## Business rules
- Working-hour changes have `effective_from` so past schedules stay correct.
- Adding leave/blocked time (hours page) or a clinic holiday (holidays page) shows a warning listing the open appointments in that period (`AffectedAppointments`); they are not moved automatically — reception calls and reschedules. Patient names are listed only for users with `appointments.view`; others see the count.
- Availability for a date = `DoctorAvailability::workingPeriods()` (routine − holiday − leave − blocked time). M04-03 builds on it and subtracts existing bookings.

## Screens
Staff list/form · Doctor profile (tabs: info, working hours, leave) · Rooms & chairs · Holidays

## Acceptance criteria
- Doctor with hours Sat–Thu 17:00–21:00 and leave on a date → no availability that date (verified via M04 AvailabilityService test).
