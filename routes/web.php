<?php

use App\Http\Controllers\Billing\PrintController;
use App\Http\Controllers\Clinical\FileController;
use App\Http\Controllers\Expenses\ExpenseExportController;
use App\Http\Controllers\Expenses\VoucherBillController;
use App\Http\Controllers\Expenses\VoucherPrintController;
use App\Http\Controllers\Imports\ImportErrorFileController;
use App\Http\Controllers\Imports\ImportSampleController;
use App\Http\Controllers\Prescriptions\PrescriptionPrintController;
use App\Http\Controllers\Prescriptions\SharedPrescriptionController;
use App\Http\Controllers\Reports\CollectionExportController;
use App\Http\Controllers\Reports\DuesExportController;
use App\Http\Controllers\Settlements\StatementPrintController;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\SignOutIdleSessions;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Livewire\Volt\Volt;

Route::redirect('/', '/dashboard')->name('home');

// Public: a patient's prescription behind an expiring share link (M06-06). No sign-in,
// no session or cookies (nothing to log out of, nothing left on the patient's phone);
// rate-limited so tokens can't be guessed.
Route::get('p/{token}', SharedPrescriptionController::class)
    ->middleware('throttle:30,1')
    ->withoutMiddleware([
        EncryptCookies::class,
        AddQueuedCookiesToResponse::class,
        StartSession::class,
        ShareErrorsFromSession::class,
        ValidateCsrfToken::class,
        EnsureUserIsActive::class,
        SignOutIdleSessions::class,
    ])
    ->name('prescriptions.shared');

Volt::route('dashboard', 'dashboard.home')
    ->middleware(['auth', 'verified'])
    ->name('dashboard');

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', 'settings/profile');

    Volt::route('settings/profile', 'settings.profile')->name('settings.profile');
    Volt::route('settings/password', 'settings.password')->name('settings.password');
    Volt::route('settings/appearance', 'settings.appearance')->name('settings.appearance');
});

// M03 Patients
Route::middleware(['auth', 'verified'])->group(function () {
    Volt::route('patients', 'patients.index')->middleware('permission:patients.view|patients.view_minimal')->name('patients.index');
    Volt::route('patients/register', 'patients.form')->middleware('permission:patients.create')->name('patients.create');
    Volt::route('patients/duplicates', 'patients.duplicates')->middleware('permission:patients.merge')->name('patients.duplicates');
    Volt::route('patients/{patient}', 'patients.show')->middleware('permission:patients.view')->whereNumber('patient')->name('patients.show');
    Volt::route('patients/{patient}/edit', 'patients.form')->middleware('permission:patients.update')->name('patients.edit');
});

// M04 Appointments
Route::middleware(['auth', 'verified'])->group(function () {
    Volt::route('appointments', 'appointments.calendar')->middleware('permission:appointments.view|appointments.view_own')->name('appointments.calendar');
    Volt::route('queue', 'appointments.queue')->middleware('permission:appointments.view')->name('appointments.queue');
    Volt::route('waitlist', 'appointments.waitlist')->middleware('permission:appointments.view')->name('appointments.waitlist');
    Volt::route('my-queue', 'appointments.my-queue')->middleware('permission:appointments.view|appointments.view_own')->name('appointments.my-queue');
});

// M05 Clinical
Route::middleware(['auth', 'verified'])->group(function () {
    Volt::route('stock', 'inventory.items')->middleware('permission:inventory.view')->name('inventory.items');
    Volt::route('stock/purchases', 'inventory.purchases')->middleware('permission:inventory.view')->name('inventory.purchases');
    Volt::route('stock/count', 'inventory.count')->middleware('permission:inventory.adjust')->name('inventory.count');
    Volt::route('stock/alerts', 'inventory.alerts')->middleware('permission:inventory.view')->name('inventory.alerts');
    Volt::route('lab/orders', 'lab.orders')->middleware('permission:lab.view')->name('lab.orders');
    Volt::route('lab/bills', 'lab.bills')->middleware('permission:lab.view_cost')->name('lab.bills');
    Volt::route('lab/labs', 'lab.labs')->middleware('permission:lab.view')->name('lab.labs');
    Volt::route('procedures', 'procedures.index')->middleware('permission:procedures.view')->name('procedures.index');
    Volt::route('medicines', 'medicines.index')->middleware('permission:medicines.view')->name('medicines.index');
    Volt::route('visits/{visit}', 'visits.show')->middleware('permission:visits.view')->name('visits.show');
});

// M07 Billing
Route::middleware(['auth', 'verified'])->group(function () {
    Volt::route('closing', 'closing.index')->middleware('permission:closing.view')->name('closing.index');
    Volt::route('periods', 'closing.periods')->middleware('permission:periods.view')->name('closing.periods');
    Route::get('closing/{date}/print', [PrintController::class, 'day'])->middleware('permission:closing.view')->name('closing.print');
    Volt::route('bills', 'billing.invoices')->middleware('permission:invoices.view')->name('billing.invoices');
    Volt::route('expenses', 'expenses.index')->middleware('permission:expenses.view')->name('expenses.index');
    Route::get('expenses/export', ExpenseExportController::class)->middleware('permission:expenses.export')->name('expenses.export');
    Volt::route('expenses/setup', 'expenses.setup')->middleware('permission:expenses.view')->name('expenses.setup');
    Volt::route('expenses/vouchers', 'expenses.vouchers')->middleware('permission:expenses.view')->name('expenses.vouchers');
    Volt::route('expenses/vouchers/{voucher}', 'expenses.voucher')->middleware('permission:expenses.view')->name('expenses.voucher');
    Route::get('expenses/vouchers/{voucher}/print', VoucherPrintController::class)->middleware('permission:expenses.view')->name('expenses.voucher.print');
    Route::get('expenses/vouchers/{voucher}/bill/{variant?}', VoucherBillController::class)->whereIn('variant', ['thumb'])->middleware('permission:expenses.view')->name('expenses.voucher.bill');
    Volt::route('refunds', 'billing.refunds')->middleware('permission:refunds.request|refunds.approve')->name('billing.refunds');
    Volt::route('dues', 'billing.dues')->middleware('permission:invoices.view')->name('billing.dues');
    Route::get('dues/export', DuesExportController::class)->middleware('permission:reports.export')->name('billing.dues.export');
    Volt::route('bills/{invoice}', 'billing.invoice')->middleware('permission:invoices.view')->name('billing.invoice');
    Route::get('files/{file}/{variant?}', FileController::class)->whereIn('variant', ['thumb', 'download'])->middleware('permission:visits.view|patients.view_alerts|patients.view_clinical')->name('files.show');
    Route::get('bills/{invoice}/print', [PrintController::class, 'invoice'])->middleware('permission:invoices.view')->name('billing.invoice.print');
    Route::get('prescriptions/{prescription}/print', PrescriptionPrintController::class)->middleware('permission:prescriptions.print')->name('prescriptions.print');
    Route::get('receipts/{receipt}/print', [PrintController::class, 'receipt'])->middleware('permission:payments.view')->name('billing.receipt.print');
});

// M13 Reports
Route::middleware(['auth', 'verified'])->prefix('reports')->name('reports.')->group(function () {
    Volt::route('collection', 'reports.collection')->middleware('permission:reports.daily')->name('collection');
    Volt::route('appointments', 'reports.appointments')->middleware('permission:reports.daily')->name('appointments');
    Volt::route('adjustments', 'reports.adjustments')->middleware('permission:reports.finance')->name('adjustments');
    Volt::route('cash-flow', 'reports.cash-flow')->middleware('permission:reports.finance')->name('cash-flow');
    Volt::route('income', 'reports.income')->middleware('permission:reports.finance')->name('income');
    Volt::route('follow-ups', 'reports.follow-ups')->middleware('permission:reports.daily')->name('follow-ups');
    Volt::route('labs', 'reports.labs')->middleware('permission:lab.view')->name('labs');
    Volt::route('stock', 'reports.stock')->middleware('permission:inventory.view')->name('stock');
    Volt::route('before-go-live', 'reports.history')->middleware('permission:reports.finance')->name('history');
    Volt::route('settlements', 'reports.settlements')->middleware('permission:settlements.view')->name('settlements');
    Route::get('collection/export', CollectionExportController::class)->middleware('permission:reports.export')->name('collection.export');
});

// M10 Doctor settlements
Route::middleware(['auth', 'verified'])->prefix('settlements')->name('settlements.')->group(function () {
    Volt::route('settings', 'settlements.settings')->middleware('permission:settlements.view')->name('settings');
    Volt::route('/', 'settlements.statements')->middleware('permission:settlements.view')->name('statements');
    Volt::route('statements/{settlement}', 'settlements.statement')->middleware('permission:settlements.view')->whereNumber('settlement')->name('statement');
    Route::get('statements/{settlement}/print', StatementPrintController::class)->middleware('permission:settlements.view|settlements.view_own')->whereNumber('settlement')->name('print');
    Volt::route('mine', 'settlements.mine')->middleware('permission:settlements.view_own')->name('mine');
    Volt::route('plans', 'settlements.plans')->middleware('permission:settlements.view')->name('plans');
    Volt::route('plans/{doctor}', 'settlements.plan')->middleware('permission:settlements.view')->whereNumber('doctor')->name('plan');
});

// M14 Data import
Route::middleware(['auth', 'verified'])->group(function () {
    Volt::route('imports', 'imports.index')->middleware('permission:imports.view')->name('imports.index');
    Volt::route('imports/{batch}', 'imports.show')->middleware('permission:imports.view')->whereNumber('batch')->name('imports.show');
    Route::get('imports/samples/{importer}', ImportSampleController::class)->middleware('permission:imports.run')->where('importer', '[a-z-]+')->name('imports.sample');
    Route::get('imports/{batch}/errors', ImportErrorFileController::class)->middleware('permission:imports.view')->whereNumber('batch')->name('imports.errors');
});

// M02 Staff & schedules
Route::middleware(['auth', 'verified'])->group(function () {
    Volt::route('staff', 'staff.index')->middleware('permission:staff.view')->name('staff.index');
    Volt::route('staff/create', 'staff.form')->middleware('permission:staff.manage')->name('staff.create');
    Volt::route('staff/{staff}/edit', 'staff.form')->middleware('permission:staff.manage')->name('staff.edit');

    Volt::route('rooms', 'rooms.index')->middleware('permission:staff.view')->name('rooms.index');

    Volt::route('schedules', 'schedules.index')->middleware('permission:schedules.view')->name('schedules.index');
    Volt::route('doctors/{doctor}/hours', 'schedules.edit')->middleware('permission:schedules.view')->name('schedules.edit');
    Volt::route('holidays', 'schedules.holidays')->middleware('permission:schedules.view')->name('holidays.index');
});

// M01 Administration
Route::middleware(['auth', 'verified'])->prefix('admin')->name('admin.')->group(function () {
    Volt::route('users', 'admin.users.index')->middleware('permission:users.view')->name('users.index');
    Volt::route('users/create', 'admin.users.form')->middleware('permission:users.manage')->name('users.create');
    Volt::route('users/{user}/edit', 'admin.users.form')->middleware('permission:users.manage')->name('users.edit');

    Volt::route('roles', 'admin.roles.index')->middleware('permission:roles.view')->name('roles.index');
    Volt::route('roles/{role:name}', 'admin.roles.edit')->middleware('permission:roles.view')->name('roles.edit');

    Volt::route('settings', 'admin.settings.index')->middleware('permission:settings.view')->name('settings.index');

    Volt::route('audit', 'admin.audit.index')->middleware('permission:audit.view')->name('audit.index');
});

require __DIR__.'/auth.php';
