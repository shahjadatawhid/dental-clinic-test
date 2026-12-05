# M13 — Reports & Dashboard

**Phase:** grows with each phase · **Depends on:** the modules it reports on

## Dashboard (role-aware)
- Reception: today's appointments, queue, today's collection.
- Doctor: my queue today, my upcoming appointments.
- Manager/owner: today & month collection, dues total, no-shows, lab overdue, stock alerts.

## Reports
| Report | Phase | Filters |
|--------|-------|---------|
| Daily collection (by method, by receptionist) | 1 | date |
| Appointments (booked/completed/cancelled/no-show) | 1 | date range, doctor |
| New vs returning patients | 1 | date range |
| Income by doctor / procedure / payment method | 3 | period — built (M13-05): Reports → Income (`reports.finance`; `IncomeReport`). Billed = active lines of treatment bills issued in the range (after discounts; opening balances and void bills out). Collected = money put on treatment bills in the range (receipt day, or the day an advance is used), shared over the bill's lines by amount (last line takes the paisa), per doctor (line doctor, else bill doctor) and per procedure. Also: money received per method, advances not on a bill, collected on old dues, refunds paid, write-offs approved. |
| Expenses by category / payee | 3 | period |
| Income vs expense summary (daily/monthly/custom) | 3 | period — built (M13-06): Reports → Income vs expenses (`reports.finance`; `CashFlowReport`): came in = issued receipts by receipt date, went out = paid vouchers (refunds included) by the day paid, left = in − out; per month or per day (up to two months), every period listed even when empty; totals by method and money out by category. The expenses page (M08-05) also totals by payee. |
| Patient dues & aging | 3 | as of date |
| Discounts, refunds, write-offs, voids | 3 | period, user — built (M13-07): Reports → Discounts, refunds & voids (`reports.finance`; `AdjustmentsReport`). Discounts on bills issued in the range (by whoever issued the bill; approver noted), refunds and write-offs asked for (status, who asked, who decided and why), voided bills / receipts / payment vouchers (reason, who voided; for receipts who took the money) — each with totals, links, and a per-person summary (voids and discounts with amounts, refunds, write-offs). |
| Doctor settlement summary | 3 | period |
| Missed visits / follow-ups due | 2 | date range — built (M13-04): Reports → Follow-ups (`reports.daily`; `FollowUpsReport`). Follow-ups = current prescriptions with a follow-up date in the range, each **missed** (date passed, no later visit or booking), **due**, **booked** (appointment after the prescription; shows when) or **came** (later visit); default view "to call" = missed + due, default range last 30 days to next 7. No-shows = patients whose latest no-show in the range has no later visit or booking. Doctor filter; name, code, phone, doctor only (no clinical detail); "Book" opens the booking form for that patient and doctor. |
| Lab bills due, lab turnaround | 4 | period, lab — built (M13-10): Reports → Lab report (`lab.view`; `LabReport`). Per lab: orders sent in the range; work that came back in the range (count, average and longest days sent → received, how many after the due date); out and overdue now. Bills (only with `lab.view_cost`): charged, paid (by paid vouchers), due and "since" the oldest unpaid order — as of today, whatever the range. Cancelled orders are left out; labs with nothing to show are hidden. |
| Stock levels, expiry, usage | 4 | item, date — built (M13-11): Reports → Stock report (`inventory.view`; `StockReport`). Per item for the range: opening (balance after the last movement before it), received, used (of which on visits), adjusted (net), expired (written off), closing (balance after the last movement in it) — opening + movements = closing. As of today: value on hand (batch qty × batch cost; * marks batches with no cost) and stock past its expiry (badge, count, link to Stock alerts). Category filter; closing in red when at/below the reorder level. |
| Audit report | 1 | user, model, date |

## Rules
- Every report: on-screen table + export to Excel/PDF (export permission + audit log).
- Report queries read only non-void records unless "include void" chosen.
- Finance report numbers must reconcile with daily closing totals (test).

## Reconciliation (M13-09)
`tests/Feature/Reports/ReconciliationTest.php` plays three weeks of mixed activity (fixed seed: split payments, advances, voided receipts, refunds, cash/bank vouchers, a voided voucher, advances used on bills, write-offs) and checks: per day and per method, the daily closing (`DaySummary`) = the collection report = income vs expenses; expected cash = cash in − cash paid out on vouchers; over the range, income vs expenses = the income report = the collection report (money in) and = the expense list (money out); patients' credit = issued receipts − allocations − refunds in progress; every bill's balance = total − paid − written off. Any report change that breaks these fails the build.
