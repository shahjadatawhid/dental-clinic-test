# M06 — Medicine Catalog & Prescriptions

**Phase:** 2 · **Depends on:** M05 · **Tables:** medicines, prescriptions, prescription_items, prescription_shares

## Purpose
Help the doctor find and record medicines; save every prescription to the patient's history; print or share on request.

## Features
- Medicine catalog: generic, brand, strength, form, route, manufacturer, active flag. Maintained by authorised staff. CSV import. Built (M06-01): `/medicines` (Clinical menu; `medicines.view` — doctors, manager, accountant; editing `medicines.manage` — manager). `SaveMedicine`; the same generic + brand + strength + form is stored once (`dedupe_key`, case and spaces ignored). Taken out of use, never deleted. Search matches every word in generic/brand/strength ("amox 500"). Reads as on a prescription: "Cap. Amoxicillin 500 mg", with a brand "Cap. Brand 500 mg (Amoxicillin)". CSV import (`ImportMedicines`): header row with generic_name and form required (brand_name, strength, route, manufacturer optional; "Tab", "caps", "PO" understood), comma or semicolon, Excel BOM ok, up to 5,000 rows; preview first (new / already in catalog / problems by line), then only new lines are added, with one audit entry; sample file downloadable. Demo seeder: generic names only.
- Prescription entry inside visit: search medicine → add line → doctor enters dose, frequency (e.g. 1+0+1), duration, quantity, instructions (Bangla/English free text). Built (M06-03): `App\Actions\Prescriptions\Prescriptions` + `prescriptions.panel` in the visit workspace (below treatments). Only the visit's doctor writes (`prescriptions.create` via `VisitAccess`), only while the visit is open. One draft per visit, started by the first line (opening a visit creates nothing); lines are edited, moved up/down and removed while a draft. Quick buttons (1+0+1, 5 days, "খাবারের পরে"…) only put text in the field — nothing is calculated. Advice and follow-up (after the visit date) and "patient wants a printed copy" save as they are typed. Issue → RX number, audited, frozen (changes only by cancel/replace, M06-04); a later draft in the same visit is a new prescription. Allergy and medication alerts show above the panel (`patients.view_alerts`). Issued prescriptions appear on the patient timeline (`prescriptions.view`; visit link only with `visits.view`).
- Advice & follow-up date.
- Templates/favourites per doctor (*nice to have*): reuse a saved set of lines, still reviewed.
- Correct / cancel / replace: original stays with status `replaced`/`cancelled` and link to new one. Built (M06-04): needs `prescriptions.void` and the visit's own doctor (others `visits.amend`). **Cancel** an issued prescription with a reason, also after the visit closed. **Replace** with a reason: a draft copy (same lines, advice, follow-up; `replaces_id`, `replace_reason`) that can be edited even after the visit closed; the original stays issued until the copy is issued, then it becomes `replaced` ("replaced by RX-…", audited with the reason). One copy at a time; not while another draft is open; cancelling waits until an open copy is issued or discarded. **Discard draft**: a never-issued draft (no number, never given) is deleted, with an audit entry listing its lines. Panel shows statuses, "replaces / replaced by" and cancel reasons; timeline lists both.
- Print: only if clinic setting enabled **and** `wants_print` checked. Print layout: clinic header, doctor name/reg no/signature, patient name/code/age/sex, date, Rx lines, advice, follow-up. Built (M06-05): `PrintPrescription` decides (setting `prescriptions.printing_enabled`, `prescriptions.print`, status issued, `wants_print`) and gives the reason when not; `/prescriptions/{id}/print` (`PrescriptionPrintController`) returns 403 with that reason, otherwise the print page (doctor qualifications, reg. no., signature embedded from the private disk; patient age at issue and sex; lines with quantity and directions; advice; next visit). Each opening is logged in `prescription_shares` (channel print, who, when) and sets `printed_at/by`; the panel shows "Printed N times · last … by …". If the patient asks later, staff who print tick "Patient wants a printed copy" (audited). The 403 page now shows a specific reason when the app gives one.
- Share: generate expiring signed link (default 7 days), log share; later SMS/WhatsApp.

## Business rules
- No dose calculation or auto-selection by the system.
- Item stores a snapshot of medicine name/strength so later catalog edits don't change old prescriptions. Built (M06-02): `prescriptions` (status draft → issued → cancelled/replaced, `replaces_id` / `replacement`, number from the `prescription` series `RX-YYYY-NNNNNN` when issued) and `prescription_items` (`PrescriptionItem::snapshotOf()` copies the medicine; `medicineLabel()` and `directions()` read only the copy). Database refuses deleting a prescription or a medicine used on one. Prescriptions move with a patient merge.
- Prescriptions are never hard-deleted.
- Printing/sharing events logged (who, when).

## Screens
Medicine catalog · Prescription panel (in visit) · Print preview · Share link page (public, minimal, no other patient data)

## Acceptance criteria
- Printing disabled in settings → print button hidden and print route returns 403.
- Replacing a prescription shows both in history with clear status.
- Expired share link shows "link expired".
