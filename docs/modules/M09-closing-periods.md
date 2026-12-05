# M09 — Daily Closing & Accounting Periods

**Phase:** 1 (daily closing) / 3 (accounting periods) · **Depends on:** M07, M08 · **Tables:** daily_closings, accounting_periods

## Purpose
Make sure recorded money matches money actually received, and lock past records.

## Features
### Daily closing (Phase 1)
- Day summary: receipts by method, refunds, cash PVs, expected cash in hand, expected per digital method. `DaySummary::for($day)`: issued receipts dated that day, summed per payment method (every method listed, zero if unused), total, receipt count; voided receipts listed and counted separately, not in the money. Refunds and cash PVs join when M07 phase 3 / M08 exist.
- Cashier enters counted cash and confirmed digital totals → difference shown; note required if difference ≠ 0. `/closing` (`closing.view`; closing needs `closing.create`): per-method Recorded / Counted / Difference (live), the day's receipts (void ones crossed out), recent closings. `CloseDay`: amounts as typed, blank = 0; a note is required if any method differs (even when the total matches); not for future days; once per day (re-close after reopen updates the same row); links the day's issued receipts (`closing_id`); audited as `day_closed`.
- Close day → that date's receipts/PVs locked for routine edits.
- Manager reopens with reason (audited). `ReopenDay` (`closing.reopen`, reason required; status → reopened; audited as `day_reopened`) — "Reopen day" on the closing screen. Count and close again afterwards (same row).
- Print day-end summary. `/closing/{date}/print` (`closing.view`): per-method recorded / counted / difference, total, note, earlier reopen reason, the day's receipts (void crossed out), signature lines; a day not yet closed is printed with a warning.

### Accounting periods (Phase 3)
- Admin defines periods (default monthly; cutoff configurable — Q7).
- Accountant closes period; closed period blocks edits/voids dated in it.
- Reopen (privileged) or post correction in the current period with reason.
- Built (M09-06): Billing → Accounting periods (`periods.view`; `AccountingPeriods`). The accountant (`periods.manage`) adds calendar months with one click (the last three months offered) or a custom start/end (cutoff open, Q7); periods never overlap. Close only after the period has ended and every day with money in it (issued receipts, paid vouchers) has its daily closing ("Close these days first: …"); optional note. Reopen with a reason by `periods.manage` or `closing.reopen` (manager). Close/reopen audited. Blocking money in closed periods is M09-07.

## Business rules
- A `ClosedPeriodGuard` checked in every money action: if date is in a closed day/period and user lacks override permission → reject. Implemented as `App\Support\ClosedPeriodGuard::assertOpen($date)` in `RecordPayment` (receipt date) and `VoidBilling::receipt()`. No override: the day must be reopened (as the acceptance criterion describes). New money actions (refunds, PVs, …) must call it too.
- Can't close a period while any day in it is still open (warning list).
- Built (M09-07): `ClosedPeriodGuard::assertOpen($date)` (cash money: receipts, payment vouchers — create, change, pay, void) refuses a closed day **or** a closed period; `assertPeriodOpen($date)` (no cash count) refuses a closed period for: issuing and voiding bills (bill date), opening balances (as-of date), using an advance and approving a write-off (today), and closing or reopening a day. Today's work on old bills (new payments, advances, write-offs) goes on; reopening the period lifts the block.

## Screens
Daily closing · Closing history · Accounting periods

## Acceptance criteria
- After closing today, receptionist can't void a receipt dated today; manager can after reopening.
