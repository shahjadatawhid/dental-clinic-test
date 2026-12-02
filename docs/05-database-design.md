# 05 — Database Design

Conventions:
- Every table: `id` (bigint PK), `created_at`, `updated_at`. Most also `created_by`, `updated_by` (FK `users`).
- Money: `decimal(12,2)`. Business dates: `date`. Moments: `timestamp` (UTC).
- Statuses: `string` backed by PHP enums.
- FKs with `restrict` on delete for anything financial/clinical.
- `notes` = `text nullable` where shown.

Legend: **PK** primary key · **FK** foreign key · **UQ** unique · **IDX** index

---

## M01 Foundation

| Table | Key columns |
|-------|-------------|
| `users` | name, email UQ, phone, password, is_active, deactivated_at, last_login_at (staff profile links back via `staff.user_id`) |
| `roles`, `permissions`, `model_has_roles`, ... | from spatie/laravel-permission |
| `settings` | key UQ, value json, effective_from date nullable, updated_by |
| `activity_log` | from spatie/laravel-activitylog (who, what model, old/new values, reason) |
| `number_sequences` | series UQ (patient, invoice, RV, PV, lab, purchase, prescription), prefix, year nullable, next_value, padding, reset_yearly bool |
| `clinic_profile` | name, address, phone, logo_path, bin/registration no (singleton row) |

## M02 Staff & schedules

| Table | Key columns |
|-------|-------------|
| `staff` | user_id FK UQ nullable, full_name, type (doctor/staff), designation, gender, phone IDX, email, joined_on, left_on, is_active, notes — never deleted |
| `doctors` | staff_id FK UQ, registration_no UQ nullable (BMDC), specialty, qualifications, signature_path, default_slot_minutes nullable (→ setting), calendar_color, is_bookable |
| `rooms` | name UQ, notes, sort_order, is_active |
| `chairs` | room_id FK, name (UQ per room), sort_order, is_active — usable only if its room is active |
| `doctor_schedules` | doctor_id FK, effective_from (UQ per doctor), effective_to nullable, note — one version of the weekly routine; versions never overlap |
| `doctor_schedule_blocks` | doctor_schedule_id FK (cascade), weekday (0=Sun…6=Sat), start_time, end_time, chair_id FK nullable — no overlapping blocks on a day |
| `doctor_time_off` | doctor_id FK, starts_at, ends_at, type (leave/blocked/holiday), reason |
| `clinic_holidays` | date UQ, name |

## M03 Patients

| Table | Key columns |
|-------|-------------|
| `patients` | patient_code UQ (FD-MM-YY-NNNNNN), legacy_code IDX nullable (not unique), registered_on, full_name IDX, gender, date_of_birth nullable, age_years + age_recorded_on (if DOB unknown), phone IDX (may be shared by a family), alt_phone IDX, email, address, occupation, preferred_language (bn/en), emergency_contact_name/phone, guardian_name + guardian_relation (mother/father/grandparent/sibling/spouse/other; for children), referred_by, notes, is_active, merged_into_id FK nullable — never deleted |
| `patient_consents` | patient_id, type (treatment/procedure/photos/sharing/communication), details, given_on, given_by_name, given_by_relation (null = patient), method (signed/thumbprint/verbal), patient_file_id (scanned form), treatment_plan_id, withdrawn_on/by + withdraw_reason, userstamps |
| `patient_alerts` | patient_id, type (allergy/condition/medication/pregnancy/other), title, severity (high/medium/low), notes, source (patient/doctor/document/other), recorded_on, created_by (recorded by), resolved_at/by + resolve_reason — never deleted |
| `patient_medical_history` | patient_id, condition, details, since (as told), is_current, source, recorded_on, created_by, removed_at/by + remove_reason (entered by mistake) — never deleted |

## M04 Appointments

| Table | Key columns |
|-------|-------------|
| `appointment_types` | name UQ, default_minutes, color, is_active, sort_order (defaults seeded in every environment, never overwritten) |
| `appointments` | patient_id FK nullable (request before registration), requested_name/phone (if no patient yet), doctor_id FK, chair_id FK nullable, appointment_type_id FK, starts_at, ends_at (exclusive), status (`AppointmentStatus`), source (phone/in_person/walk_in/portal), reason, checked_in_at, queue_no, started_at, completed_at, cancelled_at, cancelled_reason, created_by (= booked by) — never deleted; IDX (doctor_id, starts_at), (chair_id, starts_at), (patient_id, starts_at), (starts_at, status) |
| `waitlist_entries` | patient_id nullable / requested_name+phone, doctor_id nullable (any), appointment_type_id, preferred_from/to, preferred_time (any/morning/afternoon/evening), notes, status (waiting/booked/removed), appointment_id, removed_reason, closed_at — never deleted |

Double-booking guard (MySQL) — `App\Actions\Appointments\SlotGuard::claim()`, called inside the transaction that saves the appointment (it refuses to run outside one):
1. Lock the doctor row, then the chair row (always this order → no deadlocks) `FOR UPDATE`, so concurrent bookings for that doctor/chair wait in line.
2. Check overlap: `starts_at < :new_end AND ends_at > :new_start AND status NOT IN ('cancelled','no_show')`, skipping the appointment being moved. The connection is READ COMMITTED (see docs/02), so the check sees bookings committed while we waited for the lock; under REPEATABLE READ it did not, and gap locks caused deadlocks — both caught by tests/Concurrency/DoubleBookingTest.
   BookAppointment / RescheduleAppointment then lock the patient row and refuse a patient already booked at that time (lock order: doctor → chair → appointment → patient).
3. If none, save; otherwise throw `SlotTaken` (a ValidationException on `starts_at`, e.g. "Dr. Farhana Islam is already booked 10:00–10:30.").

## M05 Clinical

| Table | Key columns |
|-------|-------------|
| `visits` | patient_id, appointment_id nullable UQ (one visit per appointment), doctor_id, visit_date, chief_complaint, examination, diagnosis, notes, status (open/closed), closed_at, closed_by, billing_status (ready/none/billed) — never deleted |
| `procedures` | code UQ, name, category (`ProcedureCategory`), default_price decimal(12,2), is_tooth_specific, is_settlement_eligible, is_active, notes — never deleted |
| `procedure_price_history` | procedure_id, price, effective_from, reason, created_by (who changed it) — rows only added |
| `treatment_plans` | patient_id, doctor_id, title, notes, status (proposed/accepted/rejected/in_progress/done/cancelled), estimated_total (items not cancelled), decided_at/by + decision_note, cancelled_at/by + cancel_reason, completed_at, userstamps |
| `treatment_plan_items` | treatment_plan_id, procedure_id, tooth_number nullable, surface, notes, estimated_price, sequence, status (planned/done/cancelled), completed_at, cancel_reason, userstamps |
| `treatments` (performed) | visit_id, patient_id, doctor_id, procedure_id, tooth_number (FDI, `App\Support\Tooth`), surface (MODBLIF letters), notes, catalog_price + price (override audited), status (done/voided), void_reason, voided_at, treatment_plan_item_id nullable (FK in M05-11) — never deleted |
| `tooth_records` | patient_id, tooth_number (FDI 11–48, 51–85), condition (healthy/caries/filled/root_canal/crown/bridge/implant/missing/to_extract/fractured/sealant/mobile), surfaces (MODBLIF letters), notes, visit_id, recorded_on, voided_at/by + void_reason, created_by/updated_by. Latest valid row per tooth = current state |
| `patient_files` | patient_id, visit_id nullable, kind (xray/photo/document/report), caption, taken_on, tooth_number, removed_at/by + remove_reason, userstamps — one media file each |
| `media` | spatie medialibrary; files of `patient_files` (collection `file`, private `local` disk, `thumb` conversion for images) |

## M06 Prescriptions

| Table | Key columns |
|-------|-------------|
| `medicines` | generic_name IDX, brand_name IDX, strength, form (tablet/capsule/syrup/suspension/mouthwash/gel/ointment/paste/drops/injection/spray/other), route (oral/topical/rinse/sublingual/im/iv/local/other), manufacturer, is_active, notes, dedupe_key UQ (generic+brand+strength+form), userstamps |
| `prescriptions` | prescription_no UQ (RX-YYYY-NNNNNN, given when issued), patient_id, visit_id, doctor_id, status (draft/issued/cancelled/replaced), issued_at, replaces_id FK nullable, replace_reason, advice, follow_up_on, wants_print bool, printed_at, printed_by, cancelled_at/by + cancel_reason, userstamps |
| `prescription_items` | prescription_id, medicine_id (restrict delete), medicine_snapshot json (generic_name, brand_name, strength, form, route, label — copied when the line is written), dose, frequency, duration, quantity, route (only if not the usual), instructions, sort |
| `prescription_templates` | doctor_id, name (UQ per doctor), lines json (medicine_id, dose, frequency, duration, quantity, route, instructions), advice, times_used — a doctor's working aid, deletable |
| `prescription_shares` | prescription_id, channel (print/link), token_hash UQ (links), expires_at, shared_by, shared_at, first_opened_at, last_opened_at, open_count, revoked_at — the print/share log |

## M07 Billing

| Table | Key columns |
|-------|-------------|
| `invoices` (M07-11 adds discount_approved_by, discount_approved_at; M07-15 adds kind treatment/opening_balance) | invoice_no UQ nullable (given on issue), patient_id, visit_id nullable, doctor_id nullable, invoice_date, status (draft/issued/partially_paid/paid/void), cached subtotal / discount_total / total / paid_total / balance, notes, issued_at/by, voided_at/by, void_reason (refunded_total comes with refunds, phase 3) |
| `invoice_items` | invoice_id, procedure_id nullable, treatment_id nullable, doctor_id (for settlement), description, tooth_number, qty, unit_price, discount_amount, discount_reason, discount_approved_by, line_total, status (active/void) |
| `receipts` (Receipt Voucher RV) | voucher_no UQ, legacy_voucher_no IDX, patient_id, receipt_date, amount, status (issued/void), notes, received_by, closing_id nullable (FK in M09), voided_at/by, void_reason |
| `receipt_methods` | receipt_id, method (cash/bkash/nagad/card/bank), amount, reference |
| `payment_allocations` | receipt_id, invoice_id, amount (sum ≤ receipt amount; remainder = patient credit); UQ (receipt_id, invoice_id) |
| `write_offs` | patient_id, invoice_id, amount, reason, status (requested/approved/rejected), decided_at/by, decision_note, userstamps (invoices get written_off_total and status written_off) |
| `refunds` | patient_id, receipt_id, invoice_id nullable, amount, method, reason, status (requested/approved/paid/rejected/cancelled), requested_on, decided_at/by, decision_note, payment_voucher_id UQ nullable, userstamps |
| `opening_balances` | patient_id (several allowed: dues from different dates), invoice_id UQ (its OB bill), amount, as_of, source_ref, notes, created_by (who entered the verified figure) |

Balance = opening_balance + Σ invoice totals (non-void) − Σ allocations − write-offs + refunds. Store `paid_total/balance` on invoices as cached values recalculated by `BalanceService` inside the same transaction.

Implemented (phase 1): `BalanceService::refreshInvoice()` (per bill) and `forPatient()` → `due` (Σ balances of issued unpaid bills), `credit` (issued receipts − their allocations: advances and overpayments), `net` = due − credit. Opening balances, write-offs and refunds are added in phase 3.

## M08 Expenses

| Table | Key columns |
|-------|-------------|
| `expense_categories` | name (UQ per parent), parent_id nullable (two levels), code UQ nullable (system: refund/settlement/lab/purchase), is_active, sort_order, userstamps |
| `payees` | name (UQ per type), type (supplier/lab/doctor/utility/staff/other), phone, notes, is_active, userstamps |
| `payment_vouchers` (PV) | voucher_no UQ (given when written), legacy_voucher_no, voucher_date, payee_id nullable, payee_name, expense_category_id, amount, method, reference, description, status (draft/approved/paid/void), approved_at/by, paid_at/by, voided_at/by, void_reason, source_type/source_id (morph: settlement, lab_order, purchase, refund), userstamps; bill photo as media |

## M09 Closing & periods

| Table | Key columns |
|-------|-------------|
| `daily_closings` | closing_date UQ, status (closed/reopened), expected json + counted json (per payment method), expected_total, counted_total, difference (counted − expected), receipt_count, notes, closed_at/by, reopened_at/by, reopen_reason — one row per day, updated on re-close; history in the audit log. `receipts.closing_id` → FK |
| `accounting_periods` | name, starts_on UQ, ends_on UQ (no overlaps), status (open/closed), closed_at/by, close_note, reopened_at/by, reopen_reason (latest; every reopen in the activity log), userstamps |

## M10 Settlements

| Table | Key columns |
|-------|-------------|
| `settlement_plans` | doctor_id, effective_from, effective_to nullable, preset, basis (collected/billed), scope (all/only/except) + scope_categories json, lab_cost / materials / payment_charges / shared_costs (each shared/doctor/clinic), minimum_amount + minimum_per, notes, userstamps — one row per version |
| `settlement_plan_rules` | settlement_plan_id, type (percent / per_visit / per_procedure / per_period), category nullable, procedure_id nullable, rate (percent), amount, per (week/month, per_period) |
| `settlement_shared_costs` | name, amount, per (week/month), split (equal/by_income), is_active, userstamps |
| `settlements` | settlement_no UQ, doctor_id, period_start, period_end, income, deductions, share, adjustments, payable, clinic_part, status (draft/approved/paid/void), approved_by/at, payment_voucher_id, void_reason, userstamps |
| `settlement_lines` | settlement_id, section (income/deduction/share/adjustment), source morph (invoice item, refund, lab order, stock movement, shared cost, visit…), occurred_on, description, base, rate, amount, settlement_plan_id |

## M11 Lab

| Table | Key columns |
|-------|-------------|
| `labs` | name UQ, contact_person, phone, address, notes, payee_id FK (type lab), is_active, userstamps |
| `lab_order_payments` | lab_order_id, payment_voucher_id (UQ pair), amount — which orders a voucher pays (only paid vouchers count) |
| `lab_orders` | order_no UQ (LAB-YYYY-NNNNN), patient_id, doctor_id, visit_id nullable, treatment_id nullable, lab_id, work_type, tooth_numbers, shade, instructions, status (created/sent/received/fitted/cancelled), sent_on, due_on, received_on, fitted_on, cost, paid_total, payment_status (unpaid/partial/paid; vouchers link back as source), remake_of_id + remake_reason, cancelled_at + cancel_reason, userstamps |

## M12 Inventory

| Table | Key columns |
|-------|-------------|
| `inventory_items` | sku UQ nullable, name UQ, category, unit, reorder_level, track_expiry bool, qty_on_hand (cached Σ movements), notes, is_active, userstamps |
| `stock_batches` | inventory_item_id, batch_no, expiry_on, received_on, unit_cost, qty_on_hand (cached) |
| `stock_movements` | inventory_item_id, stock_batch_id nullable, type (receive/use/adjust/expire/return), qty (+/−), balance_after, reason, visit_id nullable, purchase_id nullable (FK in M12-03), moved_by, moved_at — never edited or deleted |
| `suppliers` | (or reuse `payees` with type=supplier) |
| `purchases` | purchase_no UQ, supplier_id, purchase_date, total, status, payment_voucher_id |
| `purchase_items` | purchase_id, item_id, qty, unit_cost, batch_no, expiry_date |

`qty_on_hand` is cached; source of truth is Σ `stock_movements`.

---

## M14 Import

| Table | Key columns |
|-------|-------------|
| `import_batches` | importer, file_name, file_path (private, removed after 30 days), sheet_index/name, header_row, headers json, mapping json (column → field), value_map json, options json, status (uploaded/previewed/queued/running/done/failed/reverted), total/processed/created/updated/skipped/failed counts, error_file_path, failure, started/finished/files_removed/reverted at, reverted_by, revert_reason, userstamps |
| `import_records` | import_batch_id, record (morph), action (created/updated), row_number, reverted_at, kept_reason |
| `import_templates` | importer + name UQ, headers json, mapping json, value_map json, options json, userstamps |
| `legacy_transactions` | (M14-07) direction income/expense, date, amount, doctor_id, patient_id, category, account text, method, voucher_no, note, import_batch_id |

---

## Relationship summary

```
patients ─┬─< appointments >── doctors ──< doctor_schedules ──< doctor_schedule_blocks
          ├─< visits ─┬─< treatments >── procedures
          │           ├─< prescriptions ─< prescription_items >── medicines
          │           └─< lab_orders >── labs
          ├─< invoices ─< invoice_items
          ├─< receipts ─< receipt_methods
          │      └─< payment_allocations >── invoices
          ├─< refunds
          ├─< patient_alerts / medical_history / tooth_records
          └── opening_balances
payment_vouchers >── expense_categories, payees, (settlements | lab_orders | purchases | refunds)
```
