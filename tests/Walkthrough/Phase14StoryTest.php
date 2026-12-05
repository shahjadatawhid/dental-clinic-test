<?php

use App\Actions\Closing\AccountingPeriods;
use App\Actions\Closing\CloseDay;
use App\Enums\AppointmentStatus;
use App\Enums\RoleName;
use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\DailyClosing;
use App\Models\Doctor;
use App\Models\ImportBatch;
use App\Models\Invoice;
use App\Models\Lab;
use App\Models\LabOrder;
use App\Models\LegacyTransaction;
use App\Models\Medicine;
use App\Models\Patient;
use App\Models\PaymentVoucher;
use App\Models\Prescription;
use App\Models\Procedure;
use App\Models\Settlement;
use App\Models\User;
use App\Models\Visit;
use App\Services\AvailabilityService;
use App\Services\CashFlowReport;
use App\Services\CollectionReport;
use App\Services\DaySummary;
use App\Services\SettlementReport;
use App\Support\Money;
use Database\Seeders\DevUsersSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\TestCase;

/*
 * Test plan, phase 14 (docs/testing/test-plan.md): the whole story across roles — one
 * patient from registration to the lab's bill being paid, a whole day to its closing, the
 * month's end to the doctors' statements being paid, two receptionists booking the same
 * time, and a new clinic's lists imported in the guide's order.
 * On the QA database, rolled back. Saturday, when Dr. Nusrat works in the evening.
 */
uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    expect(config('database.connections.mysql.database'))->toBe('dental_clinic_qa', 'Run the walkthrough on the QA database (see Phase01CommonTest).');
    Storage::fake('local');
    Storage::fake(config('filesystems.default'));
    $this->travelTo(Carbon::parse('saturday')->setTime(16, 30));
    foreach (RoleName::cases() as $role) {
        $this->users[$role->value] = User::query()->where('email', DevUsersSeeder::emailFor($role))->first();
    }
    $this->as = fn (RoleName $role) => $this->actingAs($this->users[$role->value]);
    $this->nusrat = Doctor::query()->whereHas('staff', fn ($q) => $q->where('user_id', $this->users[RoleName::Doctor->value]->id))->firstOrFail();
});

function p14Book(int $patientId, string $time)
{
    return Volt::test('appointments.book')
        ->call('open', test()->nusrat->id, today()->toDateString(), null, null, $patientId)
        ->set('typeId', AppointmentType::query()->where('default_minutes', 15)->value('id'))
        ->call('pickSlot', $time);
}

function p14FreeTime(): string
{
    return app(AvailabilityService::class)->freeSlots(test()->nusrat, today(), 15)[0]['start']->format('H:i');
}

it('14.1 follows one patient from registration to the lab\'s bill being paid', function () {
    // Reception: register, book, check in.
    ($this->as)(RoleName::Receptionist);
    Volt::test('patients.form')->set('form', [
        'full_name' => 'Nasrin Sultana', 'gender' => 'female', 'date_of_birth' => '1987-06-02', 'age_years' => '', 'phone' => '01799140001',
        'alt_phone' => '', 'email' => '', 'address' => 'Lalmatia, Dhaka', 'occupation' => 'Banker', 'preferred_language' => 'bn',
        'guardian_name' => '', 'guardian_relation' => '', 'emergency_contact_name' => '', 'emergency_contact_phone' => '',
        'referred_by' => '', 'legacy_code' => '', 'notes' => '', 'is_active' => true,
    ])->call('save')->assertHasNoErrors();
    $patient = Patient::query()->where('phone', '01799140001')->sole();

    $time = p14FreeTime();
    p14Book($patient->id, $time)->call('save')->assertHasNoErrors();
    $a = Appointment::query()->where('patient_id', $patient->id)->sole();
    $this->travelTo(today()->setTimeFromTimeString($time)->subMinutes(5));
    Volt::test('appointments.queue')->call('checkIn', $a->id)->assertHasNoErrors();
    expect($a->fresh()->status)->toBe(AppointmentStatus::Arrived);

    // Doctor: treatment, prescription, lab order, close.
    $this->travel(10)->minutes();
    ($this->as)(RoleName::Doctor);
    Volt::test('appointments.my-queue')->call('start', $a->id)->assertHasNoErrors();
    $visit = Visit::query()->where('appointment_id', $a->id)->sole();
    $crown = Procedure::active()->where('name', 'like', '%rown%')->firstOrFail();
    Volt::test('visits.show', ['visit' => $visit])->set('form.diagnosis', 'Fractured cusp 26')->call('save')
        ->set('treatment.procedure_id', (string) $crown->id)->set('treatment.tooth_number', '26')->call('addTreatment')->assertHasNoErrors();
    Volt::test('prescriptions.panel', ['visit' => $visit])->call('pick', Medicine::query()->active()->firstOrFail()->id)
        ->set('line.dose', '1 tab')->call('quick', 'frequency', '1+0+1')->call('quick', 'duration', '3 days')->call('saveLine')->call('issue')->assertHasNoErrors();
    Volt::test('lab.order-form')->call('open', null, $visit->id, null, $visit->treatments()->sole()->id)
        ->set('form.lab_id', (string) Lab::query()->where('is_active', true)->value('id'))->set('form.shade', 'A2')
        ->set('form.instructions', 'Zirconia crown')->set('form.due_on', today()->addWeek()->toDateString())->call('save')->assertHasNoErrors();
    Volt::test('visits.show', ['visit' => $visit])->call('closeVisit')->assertHasNoErrors();
    $order = LabOrder::query()->where('visit_id', $visit->id)->sole();

    // Reception: bill and part-pay today.
    ($this->as)(RoleName::Receptionist);
    Volt::test('billing.ready-list')->assertSee('Nasrin Sultana')->call('makeBill', $visit->id)->assertHasNoErrors();
    $invoice = Invoice::query()->where('visit_id', $visit->id)->sole();
    Volt::test('billing.invoice', ['invoice' => $invoice])->call('issue')->assertHasNoErrors();
    $total = $invoice->fresh()->total;
    $half = Money::fromPaisa(intdiv(Money::toPaisa($total), 2));
    Volt::test('billing.take-payment')->call('open', $patient->id, $invoice->id)->set('methods.0.amount', $half)->set("toBill.{$invoice->id}", $half)->call('save')->assertHasNoErrors();
    expect($invoice->fresh()->status->value)->toBe('partially_paid');

    // The next day: the rest.
    $this->travelTo(today()->addDay()->setTime(11, 0));
    Volt::test('billing.take-payment')->call('open', $patient->id, $invoice->id)->call('save')->assertHasNoErrors();
    expect($invoice->fresh()->status->value)->toBe('paid')->and($patient->receipts()->count())->toBe(2);

    // Lab coordinator: sent, back.
    ($this->as)(RoleName::LabCoordinator);
    Volt::test('lab.orders')->call('ask', 'send', $order->id)->call('confirm')->assertHasNoErrors();
    Volt::test('lab.orders')->call('ask', 'receive', $order->id)->call('confirm')->assertHasNoErrors();

    // The accountant enters the lab's charge from its bill and writes a voucher; approved and paid.
    ($this->as)(RoleName::Accountant);
    Volt::test('lab.orders')->set('status', 'all')->call('ask', 'cost', $order->id)->set('text', '4200')->call('confirm')->assertHasNoErrors();
    Volt::test('lab.bills')->set('lab', (string) $order->lab_id)->set("pick.{$order->id}", true)->call('write')->assertHasNoErrors()->assertSee('PV');
    $pv = PaymentVoucher::query()->latest('id')->firstOrFail();
    expect($pv->amount)->toBe('4200.00');
    ($this->as)(RoleName::Manager);
    Volt::test('expenses.voucher', ['voucher' => $pv])->call('approve')->assertHasNoErrors();
    ($this->as)(RoleName::Accountant);
    Volt::test('expenses.voucher', ['voucher' => $pv->fresh()])->set('paidOn', today()->toDateString())->call('pay')->assertHasNoErrors();
    expect($order->fresh()->payment_status)->toBe('paid');

    // Every step is on the patient's profile and timeline.
    ($this->as)(RoleName::Manager);
    $rx = Prescription::query()->where('visit_id', $visit->id)->sole();
    Volt::test('patients.show', ['patient' => $patient])->set('tab', 'timeline')->assertOk()
        ->assertSee($invoice->fresh()->invoice_no)->assertSee($rx->prescription_no)->assertSee($order->order_no)
        ->assertSee($patient->receipts()->oldest('id')->value('voucher_no'));
});

it('14.2 runs a whole day; the collection report matches the day\'s closing', function () {
    $this->travelTo(today()->setTime(21, 0));
    ($this->as)(RoleName::Receptionist);
    foreach (Invoice::query()->whereIn('status', ['issued', 'partially_paid'])->limit(3)->get() as $i => $bill) {
        Volt::test('billing.take-payment')->call('open', $bill->patient_id, $bill->id)
            ->set('methods.0.method', $i === 1 ? 'bkash' : 'cash')->set('methods.0.reference', $i === 1 ? 'TRX14DAY0'.$i : '')
            ->set('methods.0.amount', '300')->set("toBill.{$bill->id}", '300')->call('save')->assertHasNoErrors();
    }

    $collected = app(CollectionReport::class)->between(today(), today());
    $day = app(DaySummary::class)->for(today());
    expect($collected['grand_total'])->toBe(Money::add(...array_values($day['received'])))
        ->and($collected['receipt_count'])->toBe($day['receipt_count']);

    Volt::test('closing.index')->set('counted', $day['expected'])->call('closeDay')->assertHasNoErrors();
    $closing = DailyClosing::query()->whereDate('closing_date', today())->sole();
    ($this->as)(RoleName::Manager);
    $this->get(route('reports.collection', ['from' => today()->toDateString(), 'to' => today()->toDateString()]))->assertOk()->assertSee(Money::format($collected['grand_total']));
    expect($closing->expected_total)->toBe($day['expected_total']);
});

it('14.3 closes the month, pays the doctors\' statements and the reports agree', function () {
    $this->travelTo(today()->setTime(19, 30));
    $month = today()->subMonthNoOverflow()->startOfMonth();
    [$from, $to] = [$month, $month->copy()->endOfMonth()];

    // Every day with money is closed, then the accountant closes November.
    ($this->as)(RoleName::Accountant);
    $period = app(AccountingPeriods::class)->defineMonth($month);
    ($this->as)(RoleName::Receptionist);
    foreach (app(AccountingPeriods::class)->openDaysWithMoney($period) as $d) {
        app(CloseDay::class)->handle(Carbon::parse($d), app(DaySummary::class)->for(Carbon::parse($d))['expected'], null);
    }
    ($this->as)(RoleName::Accountant);
    Volt::test('closing.periods')->call('ask', 'close', $period->id)->set('note', 'November checked')->call('confirm')->assertHasNoErrors();

    // This month's statement for Dr. Nusrat: drafted, approved, paid.
    Volt::test('settlements.statements')->set('from', today()->startOfMonth()->toDateString())->set('to', today()->subDay()->toDateString())->call('generate')->assertHasNoErrors();
    $s = Settlement::query()->where('doctor_id', $this->nusrat->id)->where('status', 'draft')->latest('id')->firstOrFail();
    ($this->as)(RoleName::Owner);
    Volt::test('settlements.statement', ['settlement' => $s])->call('approve')->assertHasNoErrors();
    ($this->as)(RoleName::Accountant);
    Volt::test('settlements.statement', ['settlement' => $s])->set('method', 'cash')->call('writeVoucher')->assertHasNoErrors();
    $pv = PaymentVoucher::query()->findOrFail($s->fresh()->payment_voucher_id);
    ($this->as)(RoleName::Manager);
    Volt::test('expenses.voucher', ['voucher' => $pv])->call('approve')->assertHasNoErrors();
    ($this->as)(RoleName::Accountant);
    Volt::test('expenses.voucher', ['voucher' => $pv->fresh()])->set('paidOn', today()->toDateString())->call('pay')->assertHasNoErrors();
    expect($s->fresh()->status->value)->toBe('paid');

    $summary = app(SettlementReport::class)->between(today()->startOfMonth(), today(), $this->nusrat->id);
    expect($summary['totals']['paid'])->toBe($s->fresh()->payable);
    $this->get(route('reports.settlements'))->assertOk();

    // Income vs expenses for November: money in is what the receipts say, money out is the paid vouchers.
    $flow = app(CashFlowReport::class)->between($from, $to);
    expect($flow['in'])->toBe(app(CollectionReport::class)->between($from, $to)['grand_total'])
        ->and($flow['out'])->toBe(Money::add('0.00', ...PaymentVoucher::query()->where('status', 'paid')->whereBetween('voucher_date', [$from->toDateString(), $to->toDateString()])->pluck('amount')->all()));
    $this->get(route('reports.cash-flow', ['from' => $from->toDateString(), 'to' => $to->toDateString()]))->assertOk()->assertSee(Money::format($flow['in']));
});

it('14.4 two receptionists book the same time: one gets it, the other is told it is taken', function () {
    ($this->as)(RoleName::Receptionist);
    $time = p14FreeTime();
    [$p1, $p2] = Patient::query()->whereNull('merged_into_id')->where('is_active', true)->limit(2)->pluck('id')->all();

    $first = p14Book($p1, $time);
    $second = p14Book($p2, $time);   // both windows show the time as free
    $first->call('save')->assertHasNoErrors();
    $second->call('save')->assertHasErrors();

    expect(Appointment::query()->where('doctor_id', $this->nusrat->id)->where('starts_at', today()->setTimeFromTimeString($time))->whereNotIn('status', ['cancelled'])->count())->toBe(1);
});

it('14.5 imports a new clinic in the guide\'s order: doctors, patients, dues, old income', function () {
    $run = function (string $importer, string $csv, array $values = []): ImportBatch {
        Volt::test('imports.index')->call('start', $importer)->set('file', UploadedFile::fake()->createWithContent("$importer.csv", $csv))->call('upload')->assertHasNoErrors();
        $batch = ImportBatch::query()->where('importer', $importer)->latest('id')->firstOrFail();
        $c = Volt::test('imports.show', ['batch' => $batch])->call('saveColumns')->assertHasNoErrors();
        if ($c->get('step') === 'values') {
            $list = $c->get('values');
            foreach ($values as $field => $choices) {
                foreach ($list[$field] as $i => $v) {
                    $list[$field][$i]['choice'] = $choices[$v['key']] ?? $v['choice'];
                }
            }
            $c->set('values', $list)->call('saveValues')->assertHasNoErrors();
        }
        $c->call('saveOptions')->assertHasNoErrors()->call('start')->assertHasNoErrors();

        return $batch->fresh();
    };

    ($this->as)(RoleName::Manager);
    expect($run('doctors', "Doctor name,Mobile,BMDC reg no\nDr. Shirin Akhter,01799150001,A-77123\n")->created_count)->toBe(1);
    expect($run('patients', "Patient ID,Patient name,Mobile,Sex\nGD-0001,Monir Hossain,01799150101,M\nGD-0002,Rokeya Begum,01799150102,F\n")->created_count)->toBe(2);

    ($this->as)(RoleName::Accountant);
    expect($run('patient-dues', "Patient ID,Previous due\nGD-0002,2500\n")->created_count)->toBe(1);
    expect(Invoice::query()->where('patient_id', Patient::query()->where('legacy_code', 'GD-0002')->value('id'))->where('kind', Invoice::KIND_OPENING_BALANCE)->sole()->balance)->toBe('2500.00');

    $income = $run('income-history', "Date,Doctor,Patient ID,Patient name,Earnings\n10-Mar-2024,Dr. Shirin Akhter,GD-0001,Monir Hossain,1800\n");
    expect($income->created_count)->toBe(1);
    $row = LegacyTransaction::query()->where('patient_name', 'Monir Hossain')->latest('id')->firstOrFail();
    expect($row->doctor?->name)->toBe('Dr. Shirin Akhter')
        ->and($row->patient_id)->toBe(Patient::query()->where('legacy_code', 'GD-0001')->value('id'));
});
