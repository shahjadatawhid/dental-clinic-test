# M14 — Data Import (any clinic's spreadsheets)

**Phase:** 5 · **Depends on:** M02, M03, M06, M07, M08, M11, M12

## Purpose
Let any clinic bring its existing records in from Excel (.xlsx) or CSV files. Clinics name their own
columns differently, so the app never expects a fixed layout. Staff map the columns to the app's fields
themselves, and those mappings are saved for reuse.

The app is sold as **one install per clinic** (no multi-tenancy). Each install imports only its own data.

## How an import works (wizard)
1. **Choose what to import.** Patients, doctors, procedures, … (see *Importers*). Each importer has its
   own permission.
2. **Upload the file.** .xlsx or .csv (UTF-8, comma or semicolon), up to 12 MB. The file is stored
   privately and never shown to other users.
3. **Pick the sheet** (xlsx) and the **header row**. The default is row 1, and blank rows above the
   header are skipped.
4. **Map columns.** Each column in the file gets a dropdown of the importer's fields, plus "Don't
   import". The app suggests a match from the header name and known aliases. Required fields must be
   mapped before continuing. One field can't be mapped twice.
5. **Map values.** For fields that point at something in the app (doctor, expense category, payment
   method, gender, …), every distinct value in the file is listed with a dropdown of the app's records:
   "DR. RAHMAN" → *Dr. Rahman*, "BKASH CHARGE" → *Bank & mobile charges*. Where the importer allows it,
   a value can also be set to "Create new" or "Skip rows with this value".
6. **Options.**
   - Date format: auto, d/m/Y, m/d/Y, Y-m-d or d-M-Y. Excel date cells are always read correctly.
   - Rows to skip: rows where a column equals or contains a value, e.g. patient name = "NO PATIENT".
   - When a row already exists: skip it, or update the empty fields.
7. **Preview (dry run).** Every row is checked and nothing is written. The preview shows counts (new /
   already there / errors) and the first 50 rows of each, each error with its row number and reason.
8. **Import.** Runs in the background (queue) in chunks of 200 rows inside transactions, with a
   progress bar. Rows with errors are left out. Correct rows still go in.
9. **Result.**
   - Counts are shown, and an **error file** (the original columns plus an "Error" column) can be
     downloaded, fixed and imported again.
   - The mapping can be **saved as a template** and picked next time.
10. **Undo.** A finished import can be reverted (with a reason) by whoever may run that importer:
    - Records it created are voided or deactivated, never deleted.
    - Updated records keep their new values, and the revert says so.
    - Undo is refused for records that have been used since. For example, a patient who now has a
      visit stays.

## Importers
Each importer declares its fields: key, label, type, required, aliases and lookup target. It also
declares the field it uses to recognise an existing record, and saves each row **through the app's
normal action**, so numbering, validation, audit and every business rule still apply.

| Importer | Recognised by | Fields (required in **bold**) | Notes |
|---|---|---|---|
| Patients | legacy code, else phone + name | **name**, phone, legacy code, gender, date of birth / age, address, occupation, blood group, registered on, notes | Patient number from the sequence. Duplicates go to the review list. |
| Doctors | name | **name**, phone, email, speciality, registration no | No login is created. |
| Staff | name | **name**, phone, designation, joined on | |
| Procedures | code, else name | **name**, code, category, **price**, active | The price becomes a price record dated today. |
| Medicines | generic + brand + strength + form | **generic name**, **form**, brand, strength, route, manufacturer | Replaces the old fixed-column CSV import. |
| Labs | name | **name**, phone, address, contact person | |
| Suppliers / payees | name | **name**, type, phone, address | |
| Stock items | name | **name**, category, unit, reorder level, track expiry, opening qty, unit cost, expiry | Opening qty is received as stock. |
| Patient dues (opening balances) | patient + amount + date | **amount**, patient (number / old ID / mobile + name), owed since (blank = today), reference, note | Uses M07-15: needs `invoices.opening_balance` (manager, accountant). Rows with no due are left out. Undo voids the bill unless something was paid. |
| Income history | legacy voucher + line | **date**, **amount**, doctor, patient, account / source, method, voucher no, note | Goes to the *history ledger*, not receipts. |
| Expense history | legacy voucher + line | **date**, **amount**, **account / category**, payee, method, voucher no, note | Goes to the *history ledger*, not vouchers. |

### Income and expenses from before go-live: the history ledger
The clinic's old income and expenses are **not** turned into receipts or payment vouchers. Real receipts
need a bill, and vouchers would disturb the cash drawer, daily closings and locked periods. Instead:
- Each old row goes into **`legacy_transactions`** with: direction (income / expense), date, amount,
  doctor, patient, category, account text as written in the file, method, voucher no, note and import
  batch.
- Reports get a clearly marked **"Before go-live (imported)"** section or filter: income and expense by
  month, by doctor and by category. Live figures are never mixed with history.
  Built as its own page, Reports → Before go-live (`reports.finance`).
- Identical rows in one file are two real payments, not a duplicate. Each row is fingerprinted with its
  values and how many identical rows came before it, so re-importing the same file adds nothing.
- A file value can be matched to "Leave blank", e.g. a doctor column that says "Clinic".
- What is still owed carries into the live system as **opening balances**: patient dues (M07-15) and
  the cash / bank balance at cut-over (M09).

### Rows that hold two things
Some sheets put income and an expense on the same row (fee + lab bill). The rule is **one importer per
run**: import the same file twice, once as income history with the income columns mapped, once as
expense history with the expense columns mapped. Rows where the mapped amount is blank or zero are
skipped.

## Tables
- `import_batches`
  - What was imported: importer, original file name, stored path, sheet, header row.
  - The settings used: mapping (json), value map (json), options (json).
  - Progress: status (`uploaded · previewed · queued · running · done · failed · reverted`), counts
    (rows, created, updated, skipped, failed), error file path, started / finished at.
  - Undo: reverted at / by / reason. Plus userstamps.
- `import_records`: batch, morph target, action (created / updated) and the row number. Undo works
  from these.
- `import_templates`: importer, name, mapping, value map, options, userstamps.
- `legacy_transactions`: as above, plus `import_batch_id`.

## Rules
- Dry run writes nothing.
- Imports are **idempotent**: re-running the same file recognises rows already in and skips or
  updates them.
- Closed days don't block history or opening-balance imports, because those never touch the cash
  drawer. An opening balance dated in a closed accounting period is refused (as when entered by hand):
  date old dues on or after the first open period, or reopen it. Every batch is in the audit log
  (who, file, counts).
- Uploaded files and error files are private and removed 30 days after the batch finishes. Counts and
  mappings stay.
- No more than 50,000 rows per file.
- Imports run on the queue: a worker must be running (`php artisan queue:work`; on a server, kept alive by
  Supervisor or a Windows service). Without it an import stays "Waiting to start".
- "Create new" lookup values (e.g. a new doctor) are created once per distinct value and stay when a row
  later fails; undo does not remove them.
- Phones are normalised to the app's format. Money accepts "23,635.00", "৳ 500" and "500/-". Dates
  accept Excel serials and the formats above.

## Screens
- Import home: the list of importers, recent batches, templates.
- The wizard (steps 1–9).
- Batch detail: counts, error file, undo.
- Patient duplicate review.
- Reconciliation per batch: rows in the file vs created / skipped / failed, and totals by month for
  money importers. On the batch page ("Check against the file"); for money imports:
  in the file = left out + with errors + added now + already in the app. Totals only, so `imports.view` is enough.

## Acceptance criteria
- A clinic can import patients from a file with its own header names. The columns are mapped in the
  UI, and re-running the file adds nothing new.
- Income history from a sheet with fee and lab bill on one row imports as income and expense in two
  runs, and the monthly totals match the file.
- The error file contains exactly the rows that failed, with reasons, and importing it after fixing
  adds only those rows.
- Undo voids what a batch created, except records used since, which are listed.

## Testing with made-up clinics
The importers are tested end to end on invented records (`tests/Support/Imports/DemoClinics`), not on any
one clinic's real sheets, so no clinic's habits are built in:
- **Smile Care**: one Excel workbook, with doctors, procedures, a patient list under a title (header on
  row 3), mobiles Excel turned into numbers, real date cells, and a daily register with the fee and a lab
  bill on the same row (imported twice). It also has expenses and dues written as "৳ 1,200", plus repeats,
  bad rows and "NO PATIENT" lines.
- **Bright Dental**: semicolon CSV files with Bangla headings, month/day/year dates, Bangla digits, no
  patient IDs, families sharing a phone, and repeated lines.

The tests compare counts and monthly money with what the generator knows the files contain, and check that
importing again adds nothing. Speed: 3,000 patients check in ~2 s and import in ~10 s on a desktop PC.
Bangla headings (রোগীর নাম, মোবাইল, তারিখ, টাকা, খাত…), Bangla digits and "ডা." before doctors' names are
understood.

