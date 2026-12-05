# How to bring your old records in

This guide is for the clinic staff who set the app up: usually the manager, the accountant or
the stock keeper. It explains how to move the clinic's existing lists from Excel or Google Sheets
into the app.

You need the right to import and the right to add that kind of record. For example, to import
patients you must also be allowed to register patients. The **Import data** page (in the menu under
Administration) only shows what you may import.

---

## Before you start

1. **Work on a copy.** In Google Sheets, use *File → Download → Microsoft Excel (.xlsx)*. In Excel,
   use *Save As*. Never edit the only copy of your records.
2. **One header row.** One row must hold the column names, like *Name*, *Mobile*, *Date*. The names
   can be anything you like; you will match them to the app's fields. A title above them is fine:
   the app finds the column names by itself and says on which row. If it picked the wrong row,
   change *Row with column names* under **File**.
3. **One kind of record per import.** Import patients, then their dues, then the money history.
   If one sheet holds income and expenses side by side, import it twice (see step 7).
4. Files up to 12 MB and 50,000 rows. Split bigger files.

Each import has a **Download a sample** link: a small file showing the columns the app recognises
and how to write each value. If you are building a sheet from scratch, start from the sample.

## Which order

Some imports find records brought in by an earlier one, so go in this order:

| Order | Import | Why first |
|---|---|---|
| 1 | Doctors, Staff | Income history is matched to doctors |
| 2 | Procedures & prices, Medicines, Labs, Suppliers & payees, Stock items | Independent lists |
| 3 | Patients | Dues and income history are matched to patients |
| 4 | Patient dues (old records) | Needs the patients |
| 5 | Income / Expenses before go-live | Needs doctors and patients to link them (optional) |

## The steps

1. **Import data → choose what → Import**, then pick the file.
2. **File**: if the workbook has several sheets, choose the right one, and the row with the column
   names (row 1 unless your sheet has a title above it).
3. **Columns**: each column of your file has a drop-down, *Goes to*. The app has already guessed
   most of them from the column names, so check them. Fields marked * must have a column. Set
   columns you don't need to *Don't import*. Example values are shown beside each column to help.
4. **Values**: where your file names things its own way, say what each one is. Each different
   value is listed once, with how many rows have it:
   - *DR. RAHMAN* → the doctor *Dr. Rahman*
   - *BKASH CHARGE* → the expense category *Bank & mobile charges*
   - *M* / *F* → *Male* / *Female*. Common short forms are understood on their own.
   - **+ Create new** adds the doctor or category if it isn't in the app yet.
   - **Leave blank** imports the row without that value, e.g. a doctor column that says *Clinic*.
   - **Skip these rows** leaves out every row with that value.
5. **Options**
   - **Dates**: say how your file writes them if the app guesses wrong (day/month/year is assumed).
   - **Rows to leave out**: add rules for rows that aren't real records, e.g. *Name is "NO PATIENT"*
     or *Patient ID starts with "FD-00-00"*.
   - **Records already in the app**: for some imports, choose whether to *fill in what is blank* on
     records that already exist. Nothing you typed into the app is ever overwritten.
6. **Check**: the app reads every row and tells you how many will be added, how many are already
   in the app, how many are repeated, left out, or have errors. It lists each error with its row
   number. **Nothing is saved at this step.** Fix the matching above, or fix the file and upload it
   again, until you are happy.
   - **Save this mapping** with a name if you will import files like this again. Next time, choose
     it under *Use a saved mapping*.
7. **Start import**: the import runs in the background, so you can leave the page. Then:
   - **Download the rows with errors**: your original columns plus the reason for each row. Correct
     them and import that file. Rows already in are recognised, so only the corrected rows go in.
   - **Check against the file**: confirms every row is accounted for. For money imports it also
     totals the file by month and shows where each taka went: left out, with errors, added now, or
     already in the app. Compare these totals with your sheet's own monthly totals before you sign off.
   - For patients: **Check the new patients for duplicates** opens the duplicate review for just
     this import.

**A sheet with income and expenses on the same row** (fee and lab bill side by side): import it
once as *Income before go-live*, mapping the income column to *Amount*, and once as *Expenses before
go-live*, mapping the expense columns. Rows with no amount for that import are left out on their own.

## Importing again is safe

Each import recognises what is already in the app:

| Import | Recognised by |
|---|---|
| Patients | Old patient ID, or mobile + name |
| Doctors | Registration number, or name |
| Staff | Name |
| Procedures, Medicines, Labs, Payees, Stock items | Code or name |
| Patient dues | Same patient, amount and date |
| Income / expense history | The same row in the same position |

Matching ignores capitals, spaces, dots and *Dr.* / *Md.*.

So you can import a corrected file, or next month's file, without making doubles. Stock is never
added twice, and prices already in the app are not changed. A price change needs a reason and is
made on the Procedures page.

## If something went wrong: Undo

On a finished import, **Undo this import** (give a reason):
- Records it added are cancelled or made inactive. Nothing is deleted.
- Records used since (a patient with a visit, a due already being paid, a stock item already used)
  stay, and are listed with the reason.
- Records it only filled in keep their new details.
- Doctors or categories made with *+ Create new* are not removed.

## Good to know

- **History is for reports only.** *Income / Expenses before go-live* never become receipts or
  vouchers. They don't change any patient's balance, the cash drawer, daily closings or doctor
  settlements. See them under **Reports → Before go-live**.
- **What patients still owe** goes in with *Patient dues*. Each due becomes a bill the patient can
  pay at the desk.
- **Dues dated in a closed accounting period** are refused, as when entered by hand. Date them in
  an open period, or ask the accountant to reopen it.
- **Files are private and temporary.** Uploaded files and error files are removed after 30 days.
  The record of what each import did stays.
- **Background work.** Imports need the app's background worker running. If an import stays
  *Waiting to start*, tell whoever looks after the computer the app runs on.
