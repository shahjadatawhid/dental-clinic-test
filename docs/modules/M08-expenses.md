# M08 — Expenses & Payment Vouchers (PV)

**Phase:** 3 · **Depends on:** M01, M07 · **Tables:** expense_categories, payees, payment_vouchers

## Purpose
Record every taka paid out with its own voucher series.

## Features
- Expense categories (hierarchical; confirm list — Q12): rent, utilities, salary, lab, supplies, maintenance, doctor settlement, refund, misc.
- Payees/suppliers list.
- Built (M08-01): Expenses → Expense setup (`expenses.view`). Categories two levels deep, unique per level, switched off not deleted, managed by manager/accountant (`expenses.approve` or `expenses.update`). System categories carry a fixed code for automatic vouchers — `refund`, `settlement`, `lab`, `purchase` — they can be renamed but stay in use and top-level. `ExpenseCategorySeeder` runs in every environment with a proposed list (Q12): Rent; Utilities (Electricity, Water, Gas, Internet & phone); Salary & wages; Lab bills; Dental supplies; Maintenance & repairs (Equipment, Building); Doctor settlement; Refund to patient; Office & cleaning; Miscellaneous — re-running never overwrites the clinic's edits. Payees (`expenses.create`): name + type unique (supplier/lab/doctor/utility/staff/other), phone tidied (hotlines allowed), notes, in use.
- Create Payment Voucher: date, payee, category, amount, method, reference, description, attachment (bill photo).
- Workflow: draft → approved → paid; void with reason. Built (M08-03): Expenses → Payment vouchers (`expenses.view`): list by "To approve / pay", Paid, Void, All; "New voucher" form (payee from the list or typed, category, amount, method with reference, what for, paper voucher no., bill photo/PDF); voucher page with amount in words, who wrote / approved / paid it and when. Draft changed by its writer (`expenses.create`) or an accountant (`expenses.update`); approved by `expenses.approve` (manager); marked paid by manager or accountant, on a chosen day that becomes the voucher date (the day cash left; closed days refused, no future); voided with a reason by `expenses.void` (accountant) — a paid one only while its day is open. Each step audited. Bill served from the private disk (`/expenses/vouchers/{id}/bill`).
- PVs automatically created (as draft) from: doctor settlement payout (M10), lab bill (M11), purchase (M12), refund (M07).
- PV print. Built (M08-04): `/expenses/vouchers/{id}/print` (`expenses.view`), clinic header, PV no./date/old no., paid to, category, method + reference, description, amount and in words, signature lines Prepared by / Approved by / Received by; drafts marked "not approved", void marked void; every print audited.
- Expense list with filters (date, category, payee, method). Built (M08-05): Expenses → Expenses (`expenses.view`; `ExpenseReport`): paid vouchers only, by the day the money left; default this month; a main category includes its sub-categories; payee, method, text search (what for, payee, PV no., reference); totals overall, by method and by category; CSV export with the same filters (`expenses.export`, audited).

## Business rules
- PV number assigned when approved/paid (decide: at creation vs. approval — default at creation, voided numbers kept). Built (M08-02) with the default: `PaymentVouchers::create` numbers the voucher when written (PV-YYYY-NNNNNN by its date's year), as a draft. Payee from the list (its name copied onto the voucher) or typed for a one-off; category must be in use; every method except cash needs its reference; closed days refused; optional bill photo/PDF (`bill` media, private disk). Other modules pass their record as `source` (morph) and use their own permission; otherwise `expenses.create`.
- Cash PVs reduce expected cash in daily closing. Built (M08-06): `DaySummary` — expected cash = cash received − cash on vouchers paid that day (voucher date = day paid); vouchers paid by bKash/card/bank are listed but leave the drawer count alone; drafts and void vouchers don't count. Expected cash can go below zero (paid out more than came in); the count cannot, so the difference needs a note. Closing screen: "Cash: X received − Y paid out = Z expected" and "The day’s payments out"; same on the printed day sheet.
- Closed day/period rules apply as in M09.

## Screens
Expense list · PV form · PV view/print · Categories · Payees

## Acceptance criteria
- Cash PV of 500 on a day reduces that day's expected cash by 500 in closing.
