<?php

use App\Enums\RoleName;
use App\Models\Chair;
use App\Models\Doctor;
use App\Models\ExpenseCategory;
use App\Models\Lab;
use App\Models\Medicine;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\Staff;
use App\Models\User;
use App\Models\Visit;
use App\Services\AvailabilityService;
use Database\Seeders\DevUsersSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Tests\TestCase;

/*
 * Test plan, phase 3 (docs/testing/test-plan.md): the manager sets the clinic up — staff and
 * doctors, rooms and chairs, working hours, leave and holidays, procedures and prices,
 * medicines, labs, expense categories and payees. On the QA database, rolled back.
 */
uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    expect(config('database.connections.mysql.database'))->toBe('dental_clinic_qa', 'Run the walkthrough on the QA database (see Phase01CommonTest).');
    $this->actingAs(User::query()->where('email', DevUsersSeeder::emailFor(RoleName::Manager))->firstOrFail());
});

function newDoctorForm(array $more = []): array
{
    return array_replace_recursive([
        'full_name' => 'Dr. Sabrina Haque', 'type' => 'doctor', 'designation' => 'Consultant', 'gender' => 'female', 'phone' => '01711000881',
        'email' => '', 'joined_on' => '', 'left_on' => '', 'is_active' => true, 'notes' => '', 'user_id' => '',
        'doctor' => ['registration_no' => 'A-77881', 'specialty' => 'Orthodontics', 'qualifications' => 'BDS, FCPS', 'default_slot_minutes' => '30', 'calendar_color' => '#16a34a', 'is_bookable' => true],
    ], $more);
}

describe('3.A staff and doctors', function () {
    it('3.1 lists the clinic\'s seven people', function () {
        $page = $this->get(route('staff.index'))->assertOk();
        foreach (Staff::query()->get() as $s) {
            $page->assertSee($s->full_name);
        }
    });

    it('3.2 adds a doctor with their details', function () {
        Volt::test('staff.form')->set('form', newDoctorForm())->call('save')->assertHasNoErrors();

        $doctor = Staff::query()->where('full_name', 'Dr. Sabrina Haque')->sole()->doctor;
        expect($doctor->registration_no)->toBe('A-77881')->and($doctor->specialty)->toBe('Orthodontics')->and($doctor->default_slot_minutes)->toBe(30);
    });

    it('3.3 refuses a wrong mobile and a registration number used twice', function () {
        Volt::test('staff.form')->set('form', newDoctorForm(['phone' => '12345']))->call('save')->assertHasErrors('form.phone');

        $taken = Doctor::query()->whereNotNull('registration_no')->value('registration_no');
        Volt::test('staff.form')->set('form', newDoctorForm(['doctor' => ['registration_no' => $taken]]))->call('save')->assertHasErrors();
    });

    it('3.5 links a login to a staff profile', function () {
        $login = User::factory()->withRole(RoleName::Receptionist)->create();
        $staff = Staff::query()->where('type', 'staff')->whereNull('user_id')->firstOrFail();

        Volt::test('staff.form', ['staff' => $staff])->set('form.user_id', (string) $login->id)->call('save')->assertHasNoErrors();
        expect($staff->fresh()->user_id)->toBe($login->id);
    });

    it('3.6 takes an inactive doctor out of booking', function () {
        $doctor = Doctor::query()->whereHas('schedules')->with('staff')->firstOrFail();
        $day = Carbon::parse('next monday');
        expect(app(AvailabilityService::class)->freeSlots($doctor, $day, 30))->not->toBeEmpty();

        Volt::test('staff.form', ['staff' => $doctor->staff])->set('form.is_active', false)->call('save')->assertHasNoErrors();

        expect(app(AvailabilityService::class)->otherDoctors($day, 30)->pluck('id')->all())->not->toContain($doctor->id);
    });

    it('3.7 keeps a doctor with visits a doctor', function () {
        $doctor = Doctor::query()->whereHas('staff')->whereIn('id', Visit::query()->select('doctor_id'))->with('staff')->firstOrFail();

        Volt::test('staff.form', ['staff' => $doctor->staff])->set('form.type', 'staff')->call('save')->assertHasErrors('form.type');
    });
});

describe('3.B rooms and chairs', function () {
    it('3.8 adds a room and a chair, renames and retires them', function () {
        Volt::test('rooms.index')->set('newRoom', 'Surgery 3')->call('addRoom')->assertHasNoErrors();
        $room = Room::query()->where('name', 'Surgery 3')->sole();

        Volt::test('rooms.index')->set("newChair.{$room->id}", 'Chair 3A')->call('addChair', $room->id)->assertHasNoErrors();
        $chair = Chair::query()->where('room_id', $room->id)->sole();

        Volt::test('rooms.index')->call('edit', 'chair', $chair->id)->set('editing.name', 'Chair 3-A')->call('saveEdit')->assertHasNoErrors();
        expect($chair->fresh()->name)->toBe('Chair 3-A');

        Volt::test('rooms.index')->call('setActive', 'chair', $chair->id, false);
        expect($chair->fresh()->is_active)->toBeFalse();
    });
});

describe('3.C working hours, leave, holidays', function () {
    it('3.9–3.10 sets split hours and refuses overlapping blocks', function () {
        $doctor = Doctor::query()->with('staff')->firstOrFail();
        $component = Volt::test('schedules.edit', ['doctor' => $doctor]);
        $component->set('days.0', [['start_time' => '10:00', 'end_time' => '13:00', 'chair_id' => ''], ['start_time' => '16:00', 'end_time' => '20:00', 'chair_id' => '']])
            ->set('effectiveFrom', today()->addDay()->toDateString())->call('save')->assertHasNoErrors();

        Volt::test('schedules.edit', ['doctor' => $doctor])
            ->set('days.0', [['start_time' => '10:00', 'end_time' => '13:00', 'chair_id' => ''], ['start_time' => '12:00', 'end_time' => '15:00', 'chair_id' => '']])
            ->set('effectiveFrom', today()->addDays(2)->toDateString())->call('save')->assertHasErrors();
    });

    it('3.11 closes a doctor\'s slots for their leave', function () {
        $doctor = Doctor::query()->whereHas('schedules')->with('staff')->firstOrFail();
        $day = Carbon::parse('next monday');
        expect(app(AvailabilityService::class)->freeSlots($doctor, $day, 30))->not->toBeEmpty();

        Volt::test('schedules.edit', ['doctor' => $doctor])
            ->set('off', ['type' => 'leave', 'from_date' => $day->toDateString(), 'to_date' => $day->toDateString(), 'start_time' => '', 'end_time' => '', 'reason' => 'Conference'])
            ->call('addTimeOff')->assertHasNoErrors();

        expect(app(AvailabilityService::class)->freeSlots($doctor, $day, 30))->toBeEmpty();
    });

    it('3.12 closes every slot on a clinic holiday', function () {
        $doctor = Doctor::query()->whereHas('schedules')->with('staff')->firstOrFail();
        $day = Carbon::parse('next tuesday');

        Volt::test('schedules.holidays')->set('name', 'Founders\' day')->set('fromDate', $day->toDateString())->call('add')->assertHasNoErrors();

        expect(app(AvailabilityService::class)->freeSlots($doctor, $day, 30))->toBeEmpty();
    });
});

describe('3.D procedures and prices', function () {
    it('3.13 finds procedures by name and category', function () {
        $p = Procedure::query()->where('is_active', true)->firstOrFail();

        Volt::test('procedures.index')->set('search', $p->name)->assertSee($p->name);
        Volt::test('procedures.index')->set('category', $p->category->value)->assertSee($p->name);
    });

    it('3.14–3.15 adds a procedure, and a price change needs a reason and keeps history', function () {
        Volt::test('procedures.index')->call('create')
            ->set('form.code', 'WHT-01')->set('form.name', 'Teeth whitening')->set('form.category', 'cosmetic')->set('form.default_price', '12000')
            ->call('save')->assertHasNoErrors();
        $p = Procedure::query()->where('code', 'WHT-01')->sole();

        Volt::test('procedures.index')->call('edit', $p->id)->set('form.default_price', '13000')->call('save')->assertHasErrors('form.price_reason');
        Volt::test('procedures.index')->call('edit', $p->id)->set('form.default_price', '13000')->set('form.price_reason', 'New material cost')->call('save')->assertHasNoErrors();

        expect($p->fresh()->default_price)->toBe('13000.00')
            ->and($p->prices()->count())->toBe(2);
        Volt::test('procedures.index')->call('showHistory', $p->id)->assertSee('New material cost');
    });

    it('3.16 hides a retired procedure from new treatments', function () {
        $p = Procedure::query()->where('is_active', true)->firstOrFail();

        Volt::test('procedures.index')->call('edit', $p->id)->set('form.is_active', false)->call('save')->assertHasNoErrors();

        expect(Procedure::active()->pluck('id')->all())->not->toContain($p->id);
    });
});

describe('3.E medicines', function () {
    it('3.17–3.19 finds, adds, refuses a twin and retires a medicine', function () {
        Volt::test('medicines.index')->set('search', 'amox')->assertSee('Amoxicillin');

        Volt::test('medicines.index')->call('create')->set('medicine.generic_name', 'Nimesulide')->set('medicine.strength', '100 mg')->set('medicine.form', 'tablet')->call('save')->assertHasNoErrors();
        Volt::test('medicines.index')->call('create')->set('medicine.generic_name', 'NIMESULIDE')->set('medicine.strength', '100mg')->set('medicine.form', 'tablet')->call('save')->assertHasErrors();

        $m = Medicine::query()->where('generic_name', 'Nimesulide')->sole();
        Volt::test('medicines.index')->call('edit', $m->id)->set('medicine.is_active', false)->call('save');
        expect($m->fresh()->is_active)->toBeFalse();
    });

    it('3.20 sends Import to the import page', function () {
        $this->get(route('medicines.index'))->assertSee(route('imports.index'));
    });
});

describe('3.F labs, expense categories and payees', function () {
    it('3.21 adds a lab', function () {
        Volt::test('lab.labs')->call('create')->set('form.name', 'Crystal Dental Lab')->set('form.phone', '01711000882')->call('save')->assertHasNoErrors();

        expect(Lab::query()->where('name', 'Crystal Dental Lab')->sole()->payee)->not->toBeNull();
    });

    it('3.22 adds categories and payees, and keeps system categories in use', function () {
        Volt::test('expenses.setup')->call('newCategory')->set('category.name', 'Training')->call('saveCategory')->assertHasNoErrors();
        $parent = ExpenseCategory::query()->where('name', 'Training')->sole();
        Volt::test('expenses.setup')->call('newCategory', $parent->id)->set('category.name', 'Workshops')->call('saveCategory')->assertHasNoErrors();

        $system = ExpenseCategory::forCode(ExpenseCategory::LAB);
        Volt::test('expenses.setup')->call('editCategory', $system->id)->set('category.is_active', false)->call('saveCategory')->assertHasErrors();

        Volt::test('expenses.setup')->set('tab', 'payees')->call('newPayee')->set('payee.name', 'City Water Supply')->set('payee.type', 'utility')->call('savePayee')->assertHasNoErrors();
    });
});
