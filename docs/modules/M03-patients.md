# M03 — Patients

**Phase:** 1 (core) / 2 (alerts, history, consent) · **Depends on:** M01 · **Tables:** patients, patient_alerts, patient_medical_history, patient_consents

## Purpose
Register, find, and maintain patient records; the patient profile is the hub that links to everything else.

## Features
- Register patient → auto `patient_code` (`FD-MM-YY-NNNNNN`, e.g. FD-11-26-000001); optional `legacy_code` for old IDs like FD-01-23-0208.
- Fast search: name, phone, patient code, legacy code (one search box; also in top bar).
  - Name: every typed word must appear, any order. Phone: any format (`+880 1711-000000`, `0171`), matches phone or second phone, lists the whole family on a number. Code: full or part of the new or old code; exact code match first.
  - Active patients by default; inactive / all (incl. merged) on request.
  - `patients.view_minimal` (lab coordinator) sees and searches only name + code, never phone.
- One phone can belong to several patients (family); each still gets their own code. Registration shows possible duplicates (`PossibleDuplicates::check`): same phone + same name, similar name + age, family on the number. Never blocks.
- Register / edit form: duplicate panel updates while typing (probably the same person · same name and age · others on this number); "probably the same person" needs an explicit tick before registering.
- Parent/guardian name + relation, highlighted when the patient is under 18.
- Edit demographics (code and registration date never change; age typed earlier keeps growing unless corrected); deactivate; merge duplicates (manager, audited; merged record points to survivor; codes never reused). `MergePatients` (`patients.merge`; "Merge duplicate" on the profile): moves appointments, visits, treatments, bills, receipts, alerts, history and waitlist entries to the kept record, fills its empty details from the duplicate, closes the duplicate (inactive, merged_into_id); reason required; one `merged` audit entry with counts; both rows locked in id order.
- Patient profile (`patients.view`; lab staff with only `patients.view_minimal` cannot open it): header always shows code, name, gender, age, old ID, phone, guardian. Each tab is visible only with its module's permission (Appointments: appointments.view/_own, Visits: visits.view, Billing: invoices.view/_own). Opening a merged record goes to the patient it was merged into.
- Patient profile page with tabs: Overview · Timeline · Appointments · Visits · Dental chart · Prescriptions · Billing · Lab · Files.
- Alerts banner (allergies, conditions) on profile and visit screens, each with date + who recorded + source. *(Phase 2)* — `patients.alert-banner` (red strip, high severity first; source/date/author as tooltip; refreshes on `alerts-changed`) on the profile and visit screen; `<x-alert-chips>` (⚠ title) next to the patient in Today's queue and My queue (eager-load `patient.activeAlerts`). Only for `patients.view_alerts`.
- Medical history and consent records. *(Phase 2)* Consents built (M03-10): "Consents" tab (`patients.view_alerts` or `patients.view_clinical`); recorded by the front desk (`patients.update`) or a doctor (`patients.update_clinical`) via `App\Actions\Patients\Consents`. Types: general treatment, specific procedure (details required, optional link to a treatment plan), clinical photos, sharing records, SMS/phone reminders. Given by the patient, or for anyone under 18 by a guardian (relation + name, prefilled from the patient's guardian). How: signed form, thumbprint, verbal. The scanned form is kept as a "document" in the patient's files (front desk may open only these files); it can be added later ("Form not scanned"). Withdrawn with a date and reason, never deleted (audited). Badges show which kinds are in force. Consents move with a patient merge.
  - Profile → Medical tab (`patients.medical`): alerts for `patients.view_alerts` (reception too, for safety), history for `patients.view_clinical`; adding / resolving / editing / removing needs `patients.update_clinical` (doctors). `MedicalRecords` action; alerts resolved and history removed with a reason, never deleted; active alerts sorted high → low.

## Business rules
- Age can be entered when DOB unknown; store `age_years` + date recorded.
- Phone stored normalised (`01XXXXXXXXX`).
- Receptionists see alerts (for safety) but not detailed clinical notes.

## Screens
Patient search/list · Register/edit form · Patient profile (tabbed) · Merge screen

## Acceptance criteria
- Searching "0171" or partial name returns matches within 1s on 20k fictional patients.
- Registering a child on a parent's phone lists the family on that number and allows continue; the child gets their own code and own history.
- Same phone + same name is shown first as "probably the same person".
- Searching by phone shows every patient on that number; the profile header always shows code + name + age + gender so staff confirm the right person.
- Merging moves appointments/visits/invoices to the survivor and logs it.
