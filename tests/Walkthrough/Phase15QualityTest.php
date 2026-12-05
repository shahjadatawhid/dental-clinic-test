<?php

use App\Actions\Appointments\CheckInAppointment;
use App\Actions\Appointments\StartTreatment;
use App\Actions\Billing\InvoiceDrafts;
use App\Actions\Billing\RecordPayment;
use App\Enums\AppointmentStatus;
use App\Enums\RoleName;
use App\Models\Appointment;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Medicine;
use App\Models\Patient;
use App\Models\PaymentVoucher;
use App\Models\Prescription;
use App\Models\Receipt;
use App\Models\Settlement;
use App\Models\User;
use App\Models\Visit;
use App\Navigation\Menu;
use Database\Seeders\DevUsersSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/*
 * Test plan, phase 15 (docs/testing/test-plan.md): general quality — printouts, small
 * screens, Bangla text, speed, error messages, nothing deleted, the audit trail and role
 * pages refused to other roles. Dark mode and the look of a printout need an eye in the
 * browser; here the pages are checked for what makes them work.
 * On the QA database, rolled back.
 */
uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    expect(config('database.connections.mysql.database'))->toBe('dental_clinic_qa', 'Run the walkthrough on the QA database (see Phase01CommonTest).');
    $this->travelTo(Carbon::parse('saturday')->setTime(19, 0));
    $this->user = fn (RoleName $role): User => User::query()->where('email', DevUsersSeeder::emailFor($role))->firstOrFail();
    $this->as = fn (RoleName $role) => $this->actingAs(($this->user)($role));
});

/** Dr. Nusrat sees her first patient today and issues a prescription with Bangla advice. */
function p15Prescription(): Prescription
{
    $doctor = User::query()->where('email', DevUsersSeeder::emailFor(RoleName::Doctor))->firstOrFail();
    $a = Appointment::onDate(today())->where('status', AppointmentStatus::Confirmed)->whereNotNull('patient_id')
        ->whereHas('doctor.staff', fn ($q) => $q->where('user_id', $doctor->id))->orderBy('starts_at')->firstOrFail();
    app(CheckInAppointment::class)->handle($a);
    test()->actingAs($doctor);
    app(StartTreatment::class)->handle($a);
    $visit = Visit::query()->where('appointment_id', $a->id)->sole();
    Volt::test('prescriptions.panel', ['visit' => $visit])->call('pick', Medicine::query()->active()->firstOrFail()->id)
        ->set('line.dose', '১টা')->call('saveLine')->set('details.advice', 'গরম পানিতে লবণ দিয়ে দিনে তিনবার কুলি করবেন।')
        ->set('details.wants_print', true)->call('issue')->assertHasNoErrors();

    return Prescription::query()->where('visit_id', $visit->id)->sole();
}

it('15.1 prints bills, receipts, vouchers, prescriptions, the day and statements on a page of their own', function () {
    $rx = p15Prescription();
    $pages = [
        [RoleName::Receptionist, route('billing.invoice.print', Invoice::query()->whereNotNull('invoice_no')->firstOrFail())],
        [RoleName::Receptionist, route('billing.receipt.print', Receipt::query()->firstOrFail())],
        [RoleName::Accountant, route('expenses.voucher.print', PaymentVoucher::query()->firstOrFail())],
        [RoleName::Doctor, route('prescriptions.print', $rx)],
        [RoleName::Manager, route('closing.print', today()->toDateString())],
        [RoleName::Accountant, route('settlements.print', Settlement::query()->firstOrFail())],
    ];

    foreach ($pages as [$role, $url]) {
        ($this->as)($role);
        $this->get($url)->assertOk()
            ->assertSee('Print / Save as PDF')
            ->assertSee('.actions { display: none; }', false)     // the button stays off the paper
            ->assertDontSee('data-flux-sidebar', false);          // no menus on the page
    }
});

it('15.2 works on a phone: the menu folds into a button', function () {
    ($this->as)(RoleName::Receptionist);

    $this->get(route('appointments.queue'))->assertOk()
        ->assertSee('name="viewport" content="width=device-width', false)
        ->assertSee('data-flux-sidebar-toggle', false);
});

it('15.3 keeps Bangla names, addresses, notes and advice, on screen and on paper', function () {
    ($this->as)(RoleName::Receptionist);
    Volt::test('patients.form')->set('form', [
        'full_name' => 'মোছাম্মৎ রহিমা খাতুন', 'gender' => 'female', 'date_of_birth' => '1979-01-20', 'age_years' => '', 'phone' => '01799151001',
        'alt_phone' => '', 'email' => '', 'address' => 'বাড়ি ১২, রোড ৫, ধানমন্ডি, ঢাকা', 'occupation' => 'গৃহিণী', 'preferred_language' => 'bn',
        'guardian_name' => '', 'guardian_relation' => '', 'emergency_contact_name' => '', 'emergency_contact_phone' => '',
        'referred_by' => '', 'legacy_code' => '', 'notes' => 'ডান দিকে চিবোতে ব্যথা হয়', 'is_active' => true,
    ])->call('save')->assertHasNoErrors();
    $p = Patient::query()->where('phone', '01799151001')->sole();
    expect($p->full_name)->toBe('মোছাম্মৎ রহিমা খাতুন');
    $this->get(route('patients.show', $p))->assertOk()->assertSee('মোছাম্মৎ রহিমা খাতুন')->assertSee('বাড়ি ১২, রোড ৫, ধানমন্ডি, ঢাকা');
    Volt::test('patients.index')->set('search', 'রহিমা')->assertSee($p->patient_code);

    $doctorRx = p15Prescription();
    $this->get(route('prescriptions.print', $doctorRx))->assertOk()->assertSee('গরম পানিতে লবণ দিয়ে দিনে তিনবার কুলি করবেন।')->assertSee('<meta charset="utf-8">', false);
});

it('15.4 finds a patient among 2,000 at once', function () {
    ($this->as)(RoleName::Receptionist);
    $missing = 2000 - Patient::query()->count();
    if ($missing > 0) {
        Patient::factory()->count($missing)->create();
    }
    $p = Patient::query()->whereNotNull('phone')->latest('id')->firstOrFail();
    Volt::test('patients.index')->set('search', 'warm-up');

    foreach ([$p->full_name, substr($p->phone, -6), $p->patient_code] as $term) {
        $start = microtime(true);
        Volt::test('patients.index')->set('search', $term)->assertSee($p->patient_code);
        expect(microtime(true) - $start)->toBeLessThan(1.0, "Searching for $term");
    }
    $start = microtime(true);
    $this->get(route('patients.index'))->assertOk();
    expect(microtime(true) - $start)->toBeLessThan(2.0);
});

it('15.6 says what is wrong, in red, next to the field', function () {
    ($this->as)(RoleName::Receptionist);
    Volt::test('patients.form')->set('form.full_name', '')->set('form.phone', '0171')->call('save')
        ->assertHasErrors(['form.full_name', 'form.phone'])->assertSee('Enter an 11-digit Bangladeshi mobile number');
    $page = Volt::test('patients.form')->set('form.full_name', '')->call('save')->html();
    expect($page)->toContain('data-flux-error');

    $bill = Invoice::query()->whereIn('status', ['issued', 'partially_paid'])->firstOrFail();
    Volt::test('billing.take-payment')->call('open', $bill->patient_id, $bill->id)->set('methods.0.amount', '0')->call('save')->assertHasErrors();

    ($this->as)(RoleName::Accountant);
    Volt::test('expenses.voucher-form')->call('open')->call('save')->assertHasErrors()->assertSee('data-flux-error', false);
});

it('15.7 deletes nothing: bills, receipts, vouchers, visits, prescriptions and statements are voided with a reason', function () {
    ($this->as)(RoleName::Manager);
    $bill = Invoice::query()->where('status', 'issued')->firstOrFail();
    foreach ([
        route('billing.invoice', $bill), route('expenses.voucher', PaymentVoucher::query()->firstOrFail()),
        route('visits.show', Visit::query()->firstOrFail()), route('settlements.statement', Settlement::query()->firstOrFail()),
        route('patients.show', ['patient' => $bill->patient_id, 'tab' => 'prescriptions']),
    ] as $url) {
        $this->get($url)->assertOk()->assertDontSee('>Delete<', false)->assertDontSee("'Delete'", false);
    }

    // A line can only come off a bill while it is a draft.
    expect(fn () => app(InvoiceDrafts::class)->removeItem(InvoiceItem::query()->where('invoice_id', $bill->id)->firstOrFail()))
        ->toThrow(ValidationException::class);
    expect(InvoiceItem::query()->where('invoice_id', $bill->id)->count())->toBeGreaterThan(0);
});

it('15.8 records who voided what, when and why', function () {
    ($this->as)(RoleName::Manager);
    // Reception takes money today (earlier days are closed); the manager voids it.
    $bill = Invoice::query()->whereIn('status', ['issued', 'partially_paid'])->firstOrFail();
    ($this->as)(RoleName::Receptionist);
    $receipt = app(RecordPayment::class)->handle($bill->patient, ['methods' => [['method' => 'cash', 'amount' => '300']], 'allocations' => [['invoice_id' => $bill->id, 'amount' => '300']]]);
    ($this->as)(RoleName::Manager);

    Volt::test('billing.invoice', ['invoice' => $bill])->call('askVoidReceipt', $receipt->id)
        ->set('voidReason', '')->call('voidReceipt')->assertHasErrors('voidReason')
        ->set('voidReason', 'Entered twice by mistake')->call('voidReceipt')->assertHasNoErrors();

    $log = Activity::query()->where('subject_type', $receipt->getMorphClass())->where('subject_id', $receipt->id)->where('event', 'voided')->sole();
    expect($log->causer_id)->toBe(auth()->id())->and($log->getProperty('reason'))->toBe('Entered twice by mistake');
    $this->get(route('admin.audit.index'))->assertOk()->assertSee("Receipt {$receipt->voucher_no} voided");
});

it('15.9 refuses every other role\'s pages', function () {
    $all = collect(RoleName::cases())->flatMap(function (RoleName $role) {
        $u = ($this->user)($role);

        return collect(Menu::for($u))->flatMap(fn ($s) => $s['items']);
    })->unique(fn ($item) => $item->route)->values();

    $wrong = [];
    foreach (RoleName::cases() as $role) {
        $u = ($this->user)($role);
        $this->actingAs($u);
        foreach ($all as $item) {
            if ($item->visibleTo($u)) {
                continue;
            }
            $status = $this->get($item->url())->status();
            if ($status !== 403) {
                $wrong[] = "{$role->value}: {$item->label} ({$item->route}) gave $status";
            }
        }
    }

    expect($wrong)->toBe([]);
});
