<?php

use App\Actions\Lab\LabOrders;
use App\Actions\Lab\SaveLab;
use App\Enums\RoleName;
use App\Models\Doctor;
use App\Models\LabOrder;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;

// Three crowns sent on 1 Dec: one due 5 Dec, one due today (8 Dec), one already back.
beforeEach(function () {
    Carbon::setTestNow('2026-12-01 10:00');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->actingAs(User::factory()->withRole(RoleName::LabCoordinator)->create());
    $lab = app(SaveLab::class)->handle(null, ['name' => 'Smile Dental Lab']);
    $orders = app(LabOrders::class);
    $doctor = Doctor::factory()->create();
    $make = fn (string $due) => $orders->send($orders->create(Patient::factory()->create(), ['lab_id' => $lab->id, 'work_type' => 'crown', 'doctor_id' => $doctor->id]), '2026-12-01', $due);

    $this->late = $make('2026-12-05');
    $this->today = $make('2026-12-08');
    $back = $make('2026-12-04');
    Carbon::setTestNow('2026-12-03 10:00');
    $orders->receive($back);
    Carbon::setTestNow('2026-12-08 09:00');
});

afterEach(fn () => Carbon::setTestNow());

it('🧪 puts an order past its due date in the overdue list', function () {
    expect(LabOrder::overdue()->pluck('id')->all())->toBe([$this->late->id]);

    Volt::test('lab.orders')
        ->set('status', 'overdue')
        ->assertSee($this->late->order_no)
        ->assertDontSee($this->today->order_no)
        ->assertSee('Overdue since 5 Dec');
});

it('🧪 warns on the dashboard, with the way to the list', function () {
    $this->get(route('dashboard'))
        ->assertOk()
        ->assertSee('1 lab order is overdue')
        ->assertSee(route('lab.orders', ['status' => 'overdue']), false)
        ->assertSee('1 due back today')
        ->assertSee('1 back from the lab, waiting to be fitted');
});

it('stops warning once the work is back', function () {
    app(LabOrders::class)->receive($this->late);

    $this->get(route('dashboard'))->assertDontSee('lab order is overdue');
});

it('shows the lab warning to doctors too, not to roles without lab work', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Doctor)->create());
    $this->get(route('dashboard'))->assertSee('1 lab order is overdue');

    $this->actingAs(User::factory()->withRole(RoleName::InventoryStaff)->create());
    $this->get(route('dashboard'))->assertDontSee('lab order is overdue');
});
