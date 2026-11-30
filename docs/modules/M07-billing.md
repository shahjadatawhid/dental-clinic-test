# M07 — Billing, Receipts & Payments

**Phase:** 1 (invoice, RV, payment, split) / 3 (refund, write-off, opening balance, deposit, discount approval) · **Depends on:** M01, M03, M05 · **Tables:** invoices, invoice_items, receipts, receipt_methods, payment_allocations, refunds, write_offs, opening_balances

## Purpose
Show clearly what was billed, what was paid, and what remains due — with a reliable trail.

## Features
### Phase 1
- Create invoice from visit (treatments pre-filled) or standalone; add/remove items before issuing.
- Issue invoice → number assigned, items locked.
  - `InvoiceDrafts`: `fromVisit()` (closed visits only; one line per treatment done and not yet on an issued bill, at the treatment's price, with its doctor; reuses an open draft), `standalone()`, `addItem()` (catalog procedure or free text, qty, price typed as staff type it), `removeItem()` (drafts only), `issue()` (INV-YYYY-NNNNNN from NumberSequenceService in the same transaction; refuses an empty bill or a treatment already on another issued bill; visit → billed when nothing is left unbilled).
  - `BalanceService::refreshInvoice()` recalculates subtotal / discount / total / paid / balance and the paid status (Unpaid → Partly paid → Paid) after every change.
- Record payment → **Receipt Voucher (RV)**: amount, one or more methods (cash/bKash/Nagad/card/bank + reference), allocation to invoices (default: oldest unpaid first).
  - `RecordPayment`: amount = sum of method lines (blank rows ignored); every method except cash needs its reference; chosen bills must be the patient's issued unpaid bills, each paid at most what is due, and the chosen amounts at most what was received; no bills chosen → oldest unpaid first; the rest stays as credit (advance). Patient row and bills locked (patient, then invoices); RV number, methods, allocations and bill totals in one transaction. `tests/Concurrency/PaymentConcurrencyTest`: four desks at once never over-pay a bill.
- Print/PDF: invoice, money receipt. `/bills/{id}/print` (issued or void bills; `invoices.view`) and `/receipts/{id}/print` (`payments.view`): clinic header from Clinic settings (name, address, phone, email, reg. no.; logo when M01-12 adds it), patient name + ID, lines / methods with references / bills paid, totals, amount in words (lakh/crore, `Money::inWords`), still due and advance, VOID stamp with reason, signature lines. "Print / Save as PDF" uses the browser's print dialog (no PDF library). Links on the bill page, per payment, and after taking a payment.
- Patient billing tab: invoices, receipts, running balance. Profile → Billing: Due and Advance held (`BalanceService::forPatient`), bills (link to each), receipts (print), "New bill" (empty draft → bill page) and "Take payment". A doctor with only `invoices.view_own` sees just their own issued bills — no amounts owed, no receipts.
- Void receipt / invoice with reason (permission-based); voided number stays. `VoidBilling` (reason ≥ 5 chars, who/when kept, audited): voiding a receipt makes the bills it paid due again (allocation rows kept for history; `payments.void`); a bill can be voided only when nothing is paid on it (`invoices.void`), and its visit goes back to "ready for billing". Lock order: patient, then money rows.

### Phase 3
- Item and invoice discounts with reason; above limit needs approval. Built (M07-11): `App\Actions\Billing\Discounts`, drafts only (`invoices.update`). Line discount in taka or %, reason required, never above the line; 0 removes it. A whole-bill discount is spread over the lines by price (last line takes the leftover paisa) and replaces earlier line discounts, so settlements can work per line. If any line is discounted above `billing.discount_approval_percent` (default 10%, Q3 to confirm), issuing is blocked until someone with `invoices.approve_discount` (manager) approves (`invoices.discount_approved_by/at`, lines' `discount_approved_by`); a discount given by an approver counts as approved; any later change clears the approval. Every discount and approval is audited with its reason. Bill screen: "Discount" per line, "Discount on the whole bill", a warning with "Approve discount" for managers, "Discount approved by …".
- Advances / deposits (M07-12): "As advance" on the payment form keeps the whole receipt as the patient's credit even when older bills are unpaid (otherwise leftovers become credit as before). `ApplyCredit` uses it later — oldest receipts first, on the chosen bill or the oldest unpaid bills, never beyond what is due; adds to an existing receipt→bill line; audited (`credit_applied`). No money moves: receipt dates and the day's collection stay the same, only the bills' paid amounts change. Buttons: "Use advance (৳X)" on a bill, "Use advance on bills" on the patient's Billing tab (`payments.create`). The receipt print already shows the advance held.
- Deposit/advance (receipt with no allocation → patient credit; allocate later).
- Refund linked to receipt + invoice (creates PV when cash leaves — M08). Built (M07-13): `App\Actions\Billing\Refunds`. Only money not on a bill (advance/overpayment) is refunded, picked by the receipt it came in on, optionally naming the bill it is about. Asked for (`refunds.request` — front desk, manager) from the patient's Billing tab: the amount is held at once (`BalanceService::freeOnReceipts` = receipt − allocations − holding refunds; used by credit, ApplyCredit and the dues list), so it can't be refunded twice or used on a bill. Approved (`refunds.approve` — manager, accountant) on Billing → Refunds: a draft payment voucher is written (category `refund`, paid to the patient, same method; a bKash/bank TrxID is added before it is paid); refund → paid when the voucher is paid (cash leaves the day's expected cash, M08-06); voucher voided → refund cancelled, money back to credit. Rejected with a reason → money back to credit. A receipt with a refund in progress can't be voided. All steps audited; refunds move with a patient merge. **Not yet:** giving back money that is already on a paid bill — that needs a credit note / "release payment from bill" step (proposed follow-up).
- Write-off with approval.
- Opening balance (from migration). Built (M07-15): `OpeningBalances::record` (`invoices.opening_balance` — manager, accountant): amount, owed-as-of date, source reference, note. Stored in `opening_balances` and paid through its own bill of kind `opening_balance` (`invoices.kind`; numbered OB-YYYY-NNNNNN by the as-of year; one line "Opening balance from old records (ref)"), so it is in the patient's dues, paid oldest-first, takes advances and appears in the dues list. Same patient + amount + date twice is refused (unless the first was voided). A wrong one is voided like any bill. Marked "Opening balance" in bill lists. Reports and settlements built from treatments must use `kind = treatment`. Bulk import from the spreadsheets is M14.
- Dues with aging (M07-16): Billing → Dues (`invoices.view`; `DuesReport`). One line per patient who owes: the balance of each unpaid bill (opening balances included) in buckets 0–30 / 31–60 / 61–90 / over 90 days by bill date, total due, oldest bill, number of bills, last payment, advance held (shown beside the due, not subtracted). Totals per bucket. Search by name / ID / phone; "owing more than 30 / 60 / 90 days"; sort by largest or oldest due. "Take payment" per line. CSV export (`reports.export`, audited).
- Dues list: patients with outstanding balance, aging (0–30, 31–60, 60+ days).

## Business rules
- Charges, payments, refunds, write-offs are separate records; nothing edited in place after issue.
- Allocation total ≤ receipt amount; allocation to an invoice ≤ its balance.
- Every money action in one DB transaction; invoice cached totals recalculated.
- Can't record or void payments for a closed day/period without the reopen permission (M09).
- `invoice_items.doctor_id` kept for settlements.

Screens built: `/bills` (search by bill no. / patient, filter by state) and `/bills/{id}` (draft: add lines from the catalog or free text, take lines out, "Issue bill" with confirmation; issued: fixed lines, totals, paid and due). "Make bill" on Today's queue → Ready for billing starts the bill from the visit. Accountant: read only. Doctors: no access to bills (they have `invoices.view_own`, used later).

Take-payment modal (`billing.take-payment`, opened with the `take-payment` event; `payments.create`): method lines (split up to 4; reference box for non-cash), "Oldest bills first" or "Choose bills" with an amount per bill, live Received / To bills / Advance totals, then the RV number and what the patient now owes. From a bill page it opens with that bill's due amount filled in; the bill page lists its payments.

## Screens
Invoice create/edit · Invoice view/print · Take payment modal · Receipt view/print · Patient billing tab · Dues list · Refund / write-off forms

## Acceptance criteria (tests required)
- Invoice 3,000; pay 1,000 cash + 500 bKash → balance 1,500, one RV, two method lines.
- Payment 2,000 with no invoice chosen and two unpaid invoices (1,500 older, 1,000 newer) → 1,500 + 500 allocated.
- Voiding a receipt restores invoice balances and keeps the RV number as void.
