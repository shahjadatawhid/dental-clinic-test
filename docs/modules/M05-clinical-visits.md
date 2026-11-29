# M05 — Clinical Visits & Dental Chart

**Phase:** 1 (visit notes, procedures, treatments) / 2 (timeline, chart, plans, files) · **Depends on:** M03, M04 · **Tables:** visits, procedures, procedure_price_history, treatments, treatment_plans, treatment_plan_items, tooth_records, media

## Purpose
What the doctor examined, found, planned, and did — with who/when on every entry.

## Features
### Phase 1
- Visit opens automatically when the doctor presses "Call in" (`StartTreatment` → `OpenVisit::forAppointment`, same transaction, one visit per appointment); the reason reception typed becomes the starting chief complaint. `OpenVisit::direct()` for a patient seen without an appointment.
- Visit screen (opened from queue): chief complaint, examination, diagnosis, notes. `/visits/{id}` (`visits.view`; editing needs `visits.update` and an open visit — `UpdateVisitNotes`). Patient identity always on top; earlier visits listed alongside; readers without edit rights see plain text. Opened from My queue ("Open visit") and the patient profile's Visits tab. Reception has no access (clinical data).
- Procedure catalog (code, name, category, price, tooth-specific flag, settlement-eligible flag) with price history (`/procedures`, `SaveProcedure`): a price change needs a reason and takes effect today; `Procedure::priceOn($date)` for back-dated records; deactivate, never delete. The demo catalog (`ProcedureSeeder`) has **made-up prices** — replace with the clinic's list (P0-04 / Q13).
- Add performed treatments (procedure, tooth, surface, price) → feed the invoice (M07). `RecordTreatment` on the visit screen (`visits.create`, open visit only): price = catalog price on the visit date; another price needs a reason (audited as price_overridden); per-tooth procedures need a valid FDI tooth; mistakes are removed with a reason and stay crossed out (voided), not deleted. Running total uses `Money::add` (exact, in paisa).
- Close visit → "Send to billing": `CloseVisit` (visit screen button with a summary, or "Done" in My queue) closes the visit, completes the appointment and sets `billing_status` = ready (treatments done) or none (nothing to charge); M07 sets billed. Reception sees "Ready for billing" (patient, doctor, amount — no clinical detail) on Today's queue (`invoices.view`). Lock order: appointment, then visit.

### Phase 2
- Patient timeline: dated list of visits, diagnoses, treatments, prescriptions, lab, payments, alerts — each with author. Profile → Timeline (`PatientTimeline`): visits + treatments (visits.view), alerts added/resolved (view_alerts), history (view_clinical), past appointments (appointments.view), bills (invoices.view), payments (payments.view); newest first, links to the visit / bill / receipt; voided and resolved entries greyed. Prescriptions and lab join with M06 / M11.
- Dental chart (FDI numbering, adult + child): click tooth → set condition/surface; history per tooth. Built: `DentalChart` action (record / void with reason / current / history) and the `clinical.dental-chart` Volt component, shown as the "Dental chart" tab on the profile (`visits.view`; recording needs `visits.create`, so doctors only). Each finding is a `tooth_records` row; the tooth's state is its latest valid finding, so "Healthy" clears a problem and removing a mistaken finding brings back the one before. Surfaces are normalised (" m o " → MO). The default view follows age: under 6 milk teeth, 6–12 both, else permanent. Inside a visit the finding is linked to it and takes the visit's date. Clicking a tooth opens a popup with its whole story (`DentalChart::story`): findings and treatments done on that tooth together, newest first, removed entries struck through with the reason, each linked to its visit. Teeth with treatment get a dot on the chart.
- Treatment plans: proposed items with estimate, accept/reject, track progress across visits. Built (M05-11): `TreatmentPlans` action + `clinical.treatment-plans` ("Plans" tab, `visits.view`). Doctors write plans (`visits.create`); only the plan's doctor changes it, others need `visits.amend`. Status proposed → accepted (note: who agreed) / rejected (reason) → in progress (first item done) → done (all items done or cancelled); open plans can be cancelled with a reason. Items start at the catalog price, editable (an estimate, not a bill). While proposed, items are changed or removed freely; after the decision nothing is removed — items are cancelled with a reason, new items are audited. Estimate = items not cancelled. Plans show on the timeline and move with a patient merge (tooth records now move too). Linking (M05-12): the visit's treatment form offers "From treatment plan" — the planned items of accepted plans; picking one fills procedure, tooth, surface and the agreed estimate as the price (no reason needed when it differs from the catalog only because of the plan; the audit entry says so). Recording it sets `treatments.treatment_plan_item_id` and marks the item done (plan → in progress / done); removing the treatment puts the item back to planned. Any doctor who may treat in the visit can carry out the item; the plan shows when and in which visit each item was done.
- Attachments: X-rays, photos, documents on patient/visit (image preview, PDF).

## Business rules
- Only the visit's doctor (or permitted role) edits clinical notes; edits after close are audited with reason. `VisitAccess`: the visit's own doctor (login linked to their staff profile) may write notes / treatments / close; anyone else also needs `visits.amend` (no role has it by default). Other doctors see "Only Dr X can change this visit". A closed visit's notes are corrected with "Correct notes" (`AmendVisitNotes`): reason required; old and new text of each changed field logged once as `amended` and shown under "Corrections after closing". Treatments of a closed visit are not changed (billing).
- Treatment price defaults from catalog; doctor/manager may override (audited).
- System doesn't suggest diagnoses or treatments.

## Screens
Visit workspace (left: alerts + history; centre: notes/treatments; right: chart) · Procedure catalog · Treatment plan · Files gallery

## Acceptance criteria
- Doctor completes a visit with 2 treatments; reception sees them pre-filled on a new invoice.
- Timeline shows items in date order with author name.
