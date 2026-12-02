# M10 — Doctor Settlements

**Phase:** 3 · **Depends on:** M02, M05, M07, M08, M09, M11, M12 · **Tables:** settlement_plans, settlement_plan_rules, settlement_shared_costs, settlements, settlement_lines

## Purpose
Work out what each doctor is owed for a period. The result is a clear statement the clinic can
check line by line, approve and pay.

The app is sold to many clinics and each pays its doctors differently. So nothing is built in:
- each clinic sets **its own rules per doctor**;
- **presets** cover the common arrangements and can be adjusted.

*(Q4–Q6 decided 2026-12-02: configurable rules with presets, not one clinic's formula.)*

## The settlement plan
Each doctor has a plan. A plan has **versions with effective dates**: changing the rules starts a
new version from a date. Statements already approved keep their figures; a rate change never
alters them.

A plan answers five questions.

### 1. Which income counts
- **Basis:** money *collected* in the period (default) or money *billed* in the period.
  - *Collected:* payments dated in the period, shared out over the bill's lines in proportion to
    each line's amount. The doctor gets the share of the lines they did. Refunds paid in the period
    are taken off.
  - *Billed:* issued bill lines dated in the period, less discounts. Bills voided later drop out.
- **Which procedures:**
  - Only those marked *Counts for doctor share* in the procedure list.
  - The plan can narrow further: all of them, only some categories, or all except some categories
    (e.g. leave out *Consultation*).
- **Never counted:** opening-balance bills (old dues), and history imported from before go-live.

### 2. What comes off before sharing — and who bears it
Each deduction is switched on per plan, with who bears it:
- **Shared:** taken off the income before the doctor's percentage, so doctor and clinic each bear
  their part.
- **Doctor:** taken off the doctor's share in full.
- **Clinic:** ignored (the clinic bears it).

| Deduction | Amount |
|---|---|
| Lab work | Cost of this doctor's lab orders that came back in the period |
| Materials used | Cost of stock used on this doctor's visits in the period (batch cost) |
| Payment charges | A % per payment method on the doctor's collected income (e.g. bKash 1.85%, card 2%); set per clinic |
| Clinic running costs | Shared costs the clinic defines (see below) |

**Shared clinic costs.** Fixed amounts per period the clinic wants doctors to share, e.g. a
director's fixed share or rent. Each is defined once by the clinic, with:
- its amount per week or per month;
- how it is split among the doctors whose plans include it: **equally** among those with income in
  the period, or **by income**.

### 3. What the doctor gets
Any mix of:
- **Percentage** of what is left, with overrides per category or per procedure (e.g. 50%, but 40% on
  orthodontics).
- **Fixed per visit:** an amount for each completed visit.
- **Fixed per procedure:** an amount for each treatment of a given procedure (e.g. 500 per
  extraction).
- **Fixed per period:** a salary or retainer.
- **Minimum guarantee:** the doctor gets at least this much (e.g. *salary or commission, whichever is
  higher*).

### 4. How often
The clinic default is weekly (with the week's start day), monthly, or any dates. A statement can be
made for any range. Two non-void statements for one doctor can't overlap.

### 5. Manual adjustments
Lines added by hand with a reason: an advance to recover, a bonus, a correction.

## Calculation (in order)
1. **Income:** the eligible lines per basis, each line kept for the statement.
2. **Deductions borne "shared"** are taken off the income → **net income**.
3. **Doctor's share** = percentage rules on the net income (per line, with overrides) + fixed per
   visit + fixed per procedure + fixed per period.
4. **Deductions borne by the doctor** are taken off.
5. **Minimum guarantee:** raise to the minimum if below.
6. **Adjustments** are added → **amount payable**.

Money is in paisa throughout; rounding is per line, and the statement total is the sum of its lines.

The **clinic's part** of the income is shown beside the doctor's, so a statement reads like the
clinics' own sheets: income, costs, doctor, clinic.

## Presets
Picking a preset fills the plan; everything stays editable.

| Preset | Rules |
|---|---|
| **Half after costs** | 50% of collected income after lab, materials and shared clinic costs (all *shared*) |
| **Commission** | 30% of collected income; lab borne by the doctor |
| **Salary** | Fixed per month only |
| **Salary or commission** | 30% commission with the monthly salary as the minimum guarantee |
| **Per procedure** | Fixed amounts per procedure, nothing else |

## Statement workflow
`draft → approved → paid`, or `void` with a reason.
- **Draft:** made for a doctor and period. Can be made again (recalculated) and adjusted.
- **Approved** (`settlements.approve`): figures frozen.
- **Paid:** creates a payment voucher (category *Doctor settlement*, payee the doctor) through
  PaymentVouchers; the statement is paid when the voucher is.
- **Void:** with a reason, unless its voucher is paid (void the voucher first).

Doctors see their own statements (`settlements.view_own`) when the clinic setting allows.

## Screens
- **Settlement plans:** list of doctors with their current plan; plan form with presets and the
  five sections; version history.
- **Settlement settings:** period default, week start, payment charge %, shared clinic costs.
- **Statements:** list (doctor, period, status, amount); generate (doctor + period, or all doctors
  for a period); statement view with lines grouped (income, deductions, share, adjustments) and the
  clinic's part.
- **Statement print**
- **My settlements** for doctors

## Business rules
- Rate changes never alter approved statements; recalculating a draft uses the plan version in
  force on each line's date.
- A doctor with no plan for a date gets nothing for that date, and the statement says so.
- Void statements free their period for a new one.
- Everything is audited; nothing is deleted.

## Acceptance criteria
- Each preset gives the hand-worked result on a made-up sample week (feature tests).
- A clinic's 50/50-after-costs arrangement with lab bills and a fixed weekly cost shared by two
  doctors reproduces a hand-calculated statement to the paisa.
- Changing a rate mid-period applies the old rate before and the new rate after; approved statements
  don't change.
