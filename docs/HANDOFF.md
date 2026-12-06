# Handoff: Dental Clinic Management System

For a Claude (or developer) taking over this project. Read this file in full, then the docs it points to.
Last updated: 2026-12-06.

---

## 1. What this is

- A browser-based dental clinic management system, built in Laravel. It replaces a clinic's spreadsheets.
- It covers:
  - patients, appointments and the reception queue
  - visits, the dental chart and treatment plans
  - prescriptions, billing, receipts and dues
  - expenses, daily cash closing and accounting periods
  - doctor settlements, lab orders and inventory
  - reports, spreadsheet import and the audit trail
- **It is a product the owner will sell to many clinics.**
  - Each clinic gets its own install and its own database. It is not multi-tenant, so never add tenant scoping.
  - Clinic-specific rules (settlement commission, voucher prefixes, periods, categories) are settings or presets, never hard-coded.
- **Status:** feature work for phases 1–5 is done, plus the M14 import. Whole-app testing finished on 2026-12-05: 15 phases, 204 walkthrough tests, all passing.
- **Still to do:** the launch work under M15: first-admin command, 2FA, training guides, hosting, backups.
- **Hosting is on hold.** The app runs locally only until the owner starts selling it. Don't propose deployment, staging or server setup unless they ask.

## 2. Working with the owner (important)

- **Language:**
  - Reply in **Banglish** (Bangla written in Latin script).
  - If they ask for Bangla script, use Bangla script.
  - Code, commits and docs stay in English, except the test report, which is in Bangla.
- **Not a developer:**
  - Explain things simply and give examples.
  - When they must decide something, give concrete options with sample answers and say which one you recommend.
- **Fictional data only:**
  - Factories, seeders and test files use invented patients, phone numbers and prices.
  - Never use real patient data.
  - Mark made-up prices or catalogs as made up.
- **The pilot clinic's real spreadsheets:**
  - The owner's Google Drive has three Google Sheets with one clinic's real legacy data, including real patients.
  - Don't download, import, test with or copy them.
  - The owner decided the app must not be shaped around one clinic. Test imports with your own invented files in varied layouts (see `tests/Support/Imports/DemoClinics`).
- **Pace:**
  - After finishing a step, report briefly and wait about 2 minutes for a reply. If none comes, continue with the next step.
  - Wait for an answer only when it really needs the owner:
    - business or money rules
    - new features or suggestions (💡)
    - anything destructive or outward-facing
- **Bugs and suggestions:** bugs you find are fixed straight away. Suggestions and new features are asked first, never built unasked.
- **Git:**
  - Commit and push after every task. End commit messages with the co-author line your tool asks for.
  - Branch: **work on `main` directly.** Until 2026-12-06 all work was on `feature/M01-foundation`. That day it was merged into `main` and deleted, at the owner's request.

## 3. Run it locally (Windows + XAMPP)

- **MySQL:** XAMPP MySQL (MariaDB) is often stopped after a reboot. Start it hidden:
  `C:\xampp\mysql\bin\mysqld.exe --defaults-file=C:\xampp\mysql\bin\my.ini --standalone`
- **Databases:**

  | Database | Used for |
  |---|---|
  | `dental_clinic` | dev, the browser |
  | `dental_clinic_test` | `composer test` / Pest feature tests (see `phpunit.xml`) |
  | `dental_clinic_qa` | seeded demo data for the walkthrough tests |

- **Start the app:** `composer dev` runs the server, queue and vite. Or run `php artisan serve` and `php artisan queue:work` separately.
  - Imports need the queue worker.
  - Open http://127.0.0.1:8000.
- **Logins:**
  - Password `password` for all.
  - Accounts: `system-admin@clinic.test`, `owner@`, `manager@`, `receptionist@`, `doctor@`, `accountant@`, `lab-coordinator@`, `inventory-staff@` (all `@clinic.test`).
- **Checks before every commit:**
  - Pest tests for what you touched: `vendor/bin/pest tests/Feature/<Module>`
  - `composer lint` (Pint)
  - `composer analyse` (Larastan)
- **Walkthroughs** (end-to-end, one file per test phase, rolled back):
  ```
  DB_DATABASE=dental_clinic_qa php artisan migrate:fresh --seed     # once, or after seeder changes
  DB_DATABASE=dental_clinic_qa vendor/bin/pest tests/Walkthrough
  ```
- **Demo data:**
  - `DemoDataSeeder` builds a lived-in clinic:
    - patients, appointments and visits
    - 14 medical alerts on patients
    - activity
    - past days closed by reception with ৳2,000 left in the drawer each night (yesterday and today stay open)
  - Seeders refuse to run in production (`GuardsAgainstProduction`) and are safe to run twice.

## 4. Stack and code rules

- **Stack:**
  - Laravel 12, PHP 8.3+, Livewire 4 + Volt (single-file components in `resources/views/livewire`), Flux UI, Tailwind 4.
  - MySQL (`utf8mb4`), timezone `Asia/Dhaka`.
  - Pest 4, Pint, Larastan.
  - spatie/permission, spatie/activitylog v5 (use `getProperty()`, not `getExtraProperty()`), OpenSpout for spreadsheets.
- **Code rules:** the full list is in [docs/02-tech-stack-architecture.md](02-tech-stack-architecture.md). The key ones:
  - Business logic lives in `app/Actions/*` and `app/Services/*`. Components only call them.
  - Every money change runs in `DB::transaction()`, with `lockForUpdate()` for numbers and slots.
  - Money is `decimal(12,2)` and goes through `App\Support\Money`. Never use float math.
  - **Never delete** financial or clinical records. Void them with a reason; history is kept.
  - Audited models use `Auditable` and `HasUserstamps`.
  - New screen checklist:
    - a route with `permission:` middleware
    - `Gate::authorize()` in each action
    - a menu entry in `app/Navigation/Menu.php` with the same permission
  - `tests/Feature/Authorization/RouteAccessTest.php` enforces this checklist.
  - Closed days and periods lock money (`ClosedPeriodGuard`). Tests that post money must use an open day.
  - Volt gotchas:
    - Don't glue Blade directives to output on one line.
    - Don't name view data `$slots`.
    - Pint may reformat Volt class braces; revert that.
  - Wrap UI text in `__()` so a Bangla translation can come later.
- **Tests that move the clock:**
  - "Today" in the walkthroughs is `Carbon::parse('saturday')`. On a Saturday, `'next saturday'` is a week ahead.
  - Walkthrough helper functions need unique names across files (`p13…`, `p14…`).

## 5. Where everything is documented

| File | What |
|---|---|
| [README.md](../README.md) | Setup, logins, module list (its "Status: Planning" line is out of date) |
| [docs/01-project-overview.md](01-project-overview.md) | Goal, principles, patient journey, release scope |
| [docs/02-tech-stack-architecture.md](02-tech-stack-architecture.md) | Stack, folders, code rules |
| [docs/03-business-rules.md](03-business-rules.md) | Agreed rules (IDs, vouchers, dues, settlements, periods), questions for the clinic |
| [docs/04-roles-permissions.md](04-roles-permissions.md) | Roles and the permission matrix |
| [docs/05-database-design.md](05-database-design.md) | Tables and relationships |
| [docs/06-roadmap.md](06-roadmap.md) / [docs/07-tasks.md](07-tasks.md) | Phases; every task with status. **Work from 07-tasks.md, top to bottom.** |
| [docs/modules/](modules/) | M01–M15, one doc per module |
| [docs/guides/importing-data.md](guides/importing-data.md) | How a clinic imports its spreadsheets |
| [docs/guides/install-on-another-computer.md](guides/install-on-another-computer.md) | Installing and running the app on a new Windows PC (in Bangla). There is no SQL file: `migrate --seed` builds the database |
| [docs/testing/test-plan.md](testing/test-plan.md) | The 15-phase manual/walkthrough test plan |
| [docs/testing/test-report.md](testing/test-report.md) | Results, bugs fixed, owner decisions (in Bangla) |

## 6. Decisions the owner has made (don't re-ask)

- **2026-12-02:**
  - One install per clinic.
  - **M10 settlements** are a configurable rule system with presets. The pilot clinic's rule (50/50 after lab and fixed costs) is just one preset and a test case.
  - **M14 import** is a generic wizard: upload Excel/CSV, map columns and values with dropdowns, save mappings as templates.
  - Pre-go-live history goes into a separate `legacy_transactions` ledger plus opening balances. It never becomes real receipts or vouchers.
- **Refunds:** refunds come out of patient credit. Refund approval is for the manager; the accountant approves write-offs.
- **Testing decisions (2026-12-05):**
  - **P3-a:** no future-dated procedure prices for now.
  - **P4-a:** demo patients have medical alerts.
  - **P8-a** (the owner's own design): at day close, staff enter "cash left in the drawer for tomorrow". It becomes the next day's opening cash and is added to that day's expected cash; the rest shows as "taken away". This is in `CloseDay`, `DaySummary::openingCash()`, and the `opening_cash` / `cash_left` columns.
  - **P8-b:** the demo's past days are closed except yesterday and today.
  - **P13-a:** an import finds the column-name row under a title by itself (`SpreadsheetReader::guessHeaderRow`), and it can still be changed by hand.
  - **Walk-in:** if the doctor is busy, the patient gets the next free time today, with an estimated time.

## 7. Still open (ask the owner; don't build unasked)

- **Next work.** The owner paused after testing. Ask which comes next:
  1. `app:create-admin`: a command to create the first admin on a fresh install
  2. 2FA for privileged roles (M15-05)
  3. Short training guides for reception, doctors and the accountant (M15-07)
  4. A patient booking page (see below)

  Hosting, backups, deploy and the parallel run (M15-01…04, 08–10) wait until the owner starts selling.
- **Patient self-booking (BL-01).**
  - Patients have no login; reception books by phone or walk-in.
  - Options given:
    - a **login-free booking page**: pick doctor and date, see free slots, send name and mobile as a *pending* request that reception confirms. This is the recommendation.
    - a full patient login with SMS OTP: needs an SMS provider and has a cost.
  - Either needs hosting, and 2FA and strong passwords first.
- **Credit note / "release payment from a paid bill":** not decided.
- **"Money brought from the bank into the drawer" entry:** not decided. Expected cash can go negative when cash vouchers exceed cash taken in.
- **M01-12:** clinic logo upload is pending. The rest of the clinic profile is done.
- **Visual check by the owner** in the browser:
  - A4 prints
  - phone view
  - dark mode
  - the new drawer-cash field at day close
