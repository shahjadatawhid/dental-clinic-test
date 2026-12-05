# M11 — Lab Orders

**Phase:** 4 · **Depends on:** M03, M05, M08 · **Tables:** labs, lab_orders

## Purpose
Track lab work (crowns, dentures, aligners…) from order to fitting, and what the clinic owes the lab.

## Features
- Labs list (linked to payee). Built (M11-01): Lab → Labs (`lab.view`; changes `lab.update` — manager, doctor, lab coordinator). `SaveLab` adds a payee of type lab for each new lab (reusing one with the same name) and keeps its name, phone and in-use flag in step. Names unique; switched off, not deleted. The list shows how many orders are at each lab now. `lab_orders` table and model are in place (order no. LAB-YYYY-NNNNN, work type, teeth, shade, instructions, status created/sent/received/fitted/cancelled, sent/due/received/fitted dates, cost, paid_total + payment_status, remake_of, cancel reason; `LabOrder::overdue()`); orders move with a patient merge.
- Lab order: patient, doctor, visit/treatment, lab, work type, teeth, shade, sent date, due date, cost, notes, attachments.
- Status: created → sent → received → fitted; remake; cancelled. Built (M11-02): `LabOrders`. Written (`lab.create`) from the visit ("Send to lab": patient, doctor and visit fixed, a treatment of that visit can be picked and its tooth fills in) or from Lab → Lab orders (patient found by name/ID only, doctor chosen). Teeth list tidied and checked as FDI; changed only before sending. Moved along by `lab.update`: sent (date, due back) → back from lab → fitted, each dated (no future dates, not back before sent) and audited; cancelled with a reason; work back from the lab can be sent for a remake — a new order with the same details pointing back (one live remake per order). Cost seen and set only with `lab.view_cost`. Orders page: open / overdue / by status, by lab, overdue highlighted with its due date.
- Overdue list (due date passed, not received). Built (M11-03): `LabOrder::overdue()` (sent, due date before today); Lab orders → "Overdue (n)" filter and a red "n orders overdue" button; the dashboard (`lab.view`) shows a red warning "n lab orders are overdue" linking to the overdue list, and a line with how many are due back today and how many are back waiting to be fitted.
- Lab bills: mark paid → creates PV (M08); payment status unpaid/partial/paid. Built (M11-04): Lab → Lab bills due (`lab.view_cost`; writing needs `expenses.create` too — the accountant). Per lab, orders with a charge not yet covered (charge − paid − on vouchers waiting); tick and optionally part-pay, then one draft voucher (category `lab`, payee = the lab's payee, source = the lab) with `lab_order_payments` lines per order. Approve → pay as usual; when paid or voided `LabBills::voucherChanged` updates each order's `paid_total` and payment status. Never beyond the charge; cancelled orders and orders without a charge are refused.
- Lab coordinator view shows minimum patient identity only. Built (M11-05): `App\Authorization\PatientVisibility` — `patients.view` = full record; `patients.view_minimal` only = name and patient code, found by name/code (never by phone), no profile link. Used by the patient list and quick search (name only, no age/sex/phone) and by the lab pages. Tested end to end: the coordinator sees name + code on lab orders, no phone/address/age/sex/alerts/costs, gets 403 on the profile, visits, bills, dues, follow-ups, calendar, vouchers, lab bills and audit log, and can still do all lab work.

- Lab tab on the patient profile (M11-06): `lab.patient-orders` (`lab.view`) — the patient's lab work newest first: order no., doctor, work / teeth / shade, lab, status (overdue flagged, cancel reason), sent/due/back/fitted dates, remake links both ways, and the charge with payment status for `lab.view_cost`; "Send to lab" with the patient chosen.

## Screens
Lab orders board/list · Lab order form · Lab bills due

## Acceptance criteria
- Order past due date appears in overdue list and dashboard alert.
