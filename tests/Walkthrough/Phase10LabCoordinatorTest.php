<?php

use App\Enums\RoleName;
use App\Models\Doctor;
use App\Models\Lab;
use App\Models\LabOrder;
use App\Models\Patient;
use App\Models\User;
use Database\Seeders\DevUsersSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Tests\TestCase;

/*
 * Test plan, phase 10 (docs/testing/test-plan.md): the lab coordinator tracks lab work from
 * order to fitting, sees patients by name and code only, and never sees what labs charge.
 * On the QA database, rolled back.
 */
uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    expect(config('database.connections.mysql.database'))->toBe('dental_clinic_qa', 'Run the walkthrough on the QA database (see Phase01CommonTest).');
    $this->travelTo(Carbon::parse('saturday')->setTime(11, 0));
    $this->coordinator = User::query()->where('email', DevUsersSeeder::emailFor(RoleName::LabCoordinator))->firstOrFail();
    $this->actingAs($this->coordinator);
});

function p10NewOrder(): LabOrder
{
    $patient = Patient::query()->whereNull('merged_into_id')->where('is_active', true)->firstOrFail();

    Volt::test('lab.order-form')->call('open')->call('pickPatient', $patient->id)
        ->set('form.lab_id', (string) Lab::query()->where('is_active', true)->value('id'))->set('form.work_type', 'crown')
        ->set('form.doctor_id', (string) Doctor::query()->value('id'))->set('form.tooth_numbers', '26')->set('form.shade', 'A3')
        ->set('form.due_on', today()->addDays(7)->toDateString())->set('form.instructions', 'Zirconia crown')
        ->call('save')->assertHasNoErrors();

    return LabOrder::query()->where('patient_id', $patient->id)->latest('id')->firstOrFail();
}

it('10.1 lists the orders and filters by status, lab and overdue', function () {
    $this->get(route('lab.orders'))->assertOk();
    $lab = Lab::query()->whereHas('orders')->firstOrFail();

    foreach (['open', 'created', 'sent', 'received', 'fitted', 'cancelled', 'overdue', 'all'] as $status) {
        Volt::test('lab.orders')->set('status', $status)->assertOk();
    }
    Volt::test('lab.orders')->set('status', 'all')->set('lab', (string) $lab->id)
        ->assertViewHas('orders', fn ($orders) => $orders->total() === LabOrder::query()->where('lab_id', $lab->id)->count());
});

it('10.2–10.3 creates an order, sends it, receives it and fits it', function () {
    $order = p10NewOrder();
    expect($order->status->value)->toBe('created')->and($order->tooth_numbers)->toBe('26')->and($order->shade)->toBe('A3');

    Volt::test('lab.orders')->call('ask', 'send', $order->id)->set('dueOn', today()->addDays(5)->toDateString())->call('confirm')->assertHasNoErrors();
    expect($order->fresh()->status->value)->toBe('sent')->and($order->fresh()->due_on->toDateString())->toBe(today()->addDays(5)->toDateString());

    Volt::test('lab.orders')->call('ask', 'receive', $order->id)->call('confirm')->assertHasNoErrors();
    Volt::test('lab.orders')->call('ask', 'fit', $order->id)->call('confirm')->assertHasNoErrors();
    expect($order->fresh()->status->value)->toBe('fitted');
});

it('10.4 cancels with a reason, and a remake is a new order linked to the first', function () {
    $order = p10NewOrder();
    Volt::test('lab.orders')->call('ask', 'cancel', $order->id)->set('text', '')->call('confirm')->assertHasErrors('step')
        ->call('ask', 'cancel', $order->id)->set('text', 'Patient wants to wait')->call('confirm')->assertHasNoErrors();
    expect($order->fresh()->status->value)->toBe('cancelled');

    $back = LabOrder::query()->where('status', 'received')->firstOrFail();
    Volt::test('lab.orders')->call('ask', 'remake', $back->id)->set('text', 'Shade does not match')->call('confirm')->assertHasNoErrors()->assertSee('Remake');
    $remake = LabOrder::query()->where('remake_of_id', $back->id)->sole();
    expect($remake->status->value)->toBe('created');
});

it('10.5 marks overdue work and warns on the dashboard', function () {
    $order = LabOrder::query()->where('status', 'sent')->firstOrFail();
    $order->forceFill(['due_on' => today()->subDays(2)])->save();

    Volt::test('lab.orders')->set('status', 'overdue')->assertSee($order->order_no);
    $this->get(route('dashboard'))->assertOk()->assertSee('overdue');
});

it('10.6 views and edits the labs', function () {
    $lab = Lab::query()->where('is_active', true)->firstOrFail();

    Volt::test('lab.labs')->assertSee($lab->name)->call('edit', $lab->id)->set('form.phone', '01711000899')->call('save')->assertHasNoErrors();
    expect($lab->fresh()->phone)->toBe('01711000899');
});

it('10.7 sees a patient\'s name and code only', function () {
    $patient = Patient::query()->whereNotNull('phone')->whereHas('labOrders')->firstOrFail();

    Volt::test('lab.order-form')->call('open')->set('patientSearch', $patient->full_name)->assertSee($patient->patient_code)->assertDontSee($patient->phone);
    Volt::test('lab.orders')->set('status', 'all')->assertDontSee($patient->phone);
    $this->get(route('patients.show', $patient))->assertForbidden();
    Volt::test('lab.order-form')->call('open')->set('patientSearch', substr($patient->phone, -6))->assertDontSee($patient->patient_code);
});

it('10.8 never sees what labs charge', function () {
    $priced = LabOrder::query()->whereNotNull('cost')->firstOrFail();

    $this->get(route('lab.bills'))->assertForbidden();
    Volt::test('lab.orders')->set('status', 'all')->assertViewHas('canCost', false)->assertDontSee('Lab charge');
    Volt::test('lab.order-form')->call('open', null, null, $priced->id)->assertDontSee('Lab charge');
    $this->get(route('reports.labs'))->assertOk()->assertDontSee('Lab charge')->assertDontSee(number_format((float) $priced->cost));
});

it('10.9 reads the lab report for turnaround only', function () {
    $this->get(route('reports.labs'))->assertOk();
});
