<?php

use App\Actions\Billing\InvoiceDrafts;
use App\Actions\Visits\CloseVisit;
use App\Actions\Visits\RecordTreatment;
use App\Enums\RoleName;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Procedure;
use App\Models\Staff;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;

beforeEach(function () {
    $this->artisan('app:sync-sequences');
    $this->artisan('app:sync-permissions');
    $doctorUser = User::factory()->withRole(RoleName::Doctor)->create();
    $doctor = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Farhana Islam', 'user_id' => $doctorUser->id]))->create();
    $procedure = Procedure::factory()->create(['default_price' => '2000']);

    $close = function (string $name, string $when) use ($doctorUser, $doctor, $procedure) {
        Carbon::setTestNow($when);
        $this->actingAs($doctorUser);
        $visit = Visit::factory()->for($doctor)->for(Patient::factory()->state(['full_name' => $name]))->create(['visit_date' => substr($when, 0, 10)]);
        app(RecordTreatment::class)->add($visit, ['procedure_id' => $procedure->id]);

        return app(CloseVisit::class)->handle($visit);
    };
    $this->older = $close('Older Patient', '2026-11-28 18:00');
    $this->today = $close('Today Patient', '2026-11-30 17:30');

    Carbon::setTestNow('2026-11-30 18:00');
    $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());
});

afterEach(fn () => Carbon::setTestNow());

it('lists every visit waiting for a bill, oldest first, flagging the ones left from earlier days', function () {
    Volt::test('billing.ready-list')
        ->assertSeeInOrder(['Older Patient', 'waiting since 28 Nov', 'Today Patient'])
        ->assertSee('৳2,000')
        ->assertSee('Dr. Farhana Islam');
});

it('is on Today\'s queue and on the Bills page', function () {
    $this->get(route('appointments.queue'))->assertSee('Ready for billing')->assertSee('Older Patient');
    $this->get(route('billing.invoices'))->assertSee('Ready for billing')->assertSee('Today Patient');
});

it('drops a visit from the list once its bill is issued', function () {
    app(InvoiceDrafts::class)->issue(app(InvoiceDrafts::class)->fromVisit($this->older));

    Volt::test('billing.ready-list')->assertDontSee('Older Patient')->assertSee('Today Patient');
});

it('cannot start a bill for a visit that is not waiting', function () {
    app(InvoiceDrafts::class)->issue(app(InvoiceDrafts::class)->fromVisit($this->older));

    Volt::test('billing.ready-list')->call('makeBill', $this->older->id)->assertNotFound();
});

it('lets the accountant see the list without making bills', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());

    Volt::test('billing.ready-list')->assertSee('Older Patient')->assertDontSee('Make bill')
        ->call('makeBill', $this->older->id)->assertForbidden();
});
