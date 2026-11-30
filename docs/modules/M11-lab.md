# M11 — Lab Orders

**Phase:** 4 · **Depends on:** M03, M05, M08 · **Tables:** labs, lab_orders

## Purpose
Track lab work (crowns, dentures, aligners…) from order to fitting, and what the clinic owes the lab.

## Features
- Labs list (linked to payee). Built (M11-01): Lab → Labs (`lab.view`; changes `lab.update` — manager, doctor, lab coordinator). `SaveLab` adds a payee of type lab for each new lab (reusing one with the same name) and keeps its name, phone and in-use flag in step. Names unique; switched off, not deleted. The list shows how many orders are at each lab now. `lab_orders` table and model are in place (order no. LAB-YYYY-NNNNN, work type, teeth, shade, instructions, status created/sent/received/fitted/cancelled, sent/due/received/fitted dates, cost, paid_total + payment_status, remake_of, cancel reason; `LabOrder::overdue()`); orders move with a patient merge.
- Lab order: patient, doctor, visit/treatment, lab, work type, teeth, shade, sent date, due date, cost, notes, attachments.
- Status: created → sent → received → fitted; remake; cancelled.
- Overdue list (due date passed, not received).
- Lab bills: mark paid → creates PV (M08); payment status unpaid/partial/paid.
- Lab coordinator view shows minimum patient identity only.

## Screens
Lab orders board/list · Lab order form · Lab bills due

## Acceptance criteria
- Order past due date appears in overdue list and dashboard alert.
