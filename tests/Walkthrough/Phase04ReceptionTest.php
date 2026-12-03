<?php

use App\Actions\Patients\MedicalRecords;
use App\Enums\AppointmentStatus;
use App\Enums\RoleName;
use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\Doctor;
use App\Models\DoctorTimeOff;
use App\Models\Patient;
use App\Models\User;
use App\Models\WaitlistEntry;
use App\Services\AvailabilityService;
use Database\Seeders\DevUsersSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/*
 * Test plan, phase 4 (docs/testing/test-plan.md): reception finds and registers patients,
 * books, moves and cancels appointments, keeps the waitlist and runs today's queue.
 * On the QA database, rolled back. Fridays the clinic is closed, so the queue is tested
 * on a Saturday evening.
 */
uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    expect(config('database.connections.mysql.database'))->toBe('dental_clinic_qa', 'Run the walkthrough on the QA database (see Phase01CommonTest).');
    $this->actingAs(User::query()->where('email', DevUsersSeeder::emailFor(RoleName::Receptionist))->firstOrFail());
});

function newPatientForm(array $more = []): array
{
    return array_replace([
        'full_name' => 'Tahmina Rahman', 'gender' => 'female', 'date_of_birth' => '1990-03-14', 'age_years' => '', 'phone' => '01799000441',
        'alt_phone' => '', 'email' => '', 'address' => 'House 12, Road 5, Dhanmondi', 'occupation' => 'Teacher', 'preferred_language' => 'bn',
        'guardian_name' => '', 'guardian_relation' => '', 'emergency_contact_name' => '', 'emergency_contact_phone' => '',
        'referred_by' => 'Friend', 'legacy_code' => '', 'notes' => '', 'is_active' => true,
    ], $more);
}

/** A doctor with working hours and the first time free for them on $day. */
function freeSlot(Carbon $day, int $minutes = 15): array
{
    foreach (Doctor::bookable()->get() as $doctor) {
        $slots = app(AvailabilityService::class)->freeSlots($doctor, $day, $minutes);
        if ($slots !== []) {
            return [$doctor, $slots[0]['start']->format('H:i')];
        }
    }
    throw new RuntimeException('No free slot on '.$day->toDateString());
}

function bookVia(int $doctorId, Carbon $day, string $time, int $patientId)
{
    return Volt::test('appointments.book')
        ->call('open', $doctorId, $day->toDateString(), null, null, $patientId)
        ->set('typeId', AppointmentType::query()->where('default_minutes', 15)->value('id'))
        ->call('pickSlot', $time)
        ->call('save');
}

describe('4.A finding and registering patients', function () {
    it('4.1 finds a patient by name, part of the phone, code or old ID', function () {
        $p = Patient::query()->whereNotNull('phone')->firstOrFail();
        $p->forceFill(['legacy_code' => 'OLD-7781'])->save();

        foreach ([$p->full_name, substr($p->phone, 0, 7), $p->patient_code, 'OLD-7781'] as $term) {
            Volt::test('patients.index')->set('search', $term)->assertSee($p->patient_code);
        }

        $start = microtime(true);
        Volt::test('patients.index')->set('search', '0171');
        expect(microtime(true) - $start)->toBeLessThan(1.0);
    });

    it('4.2 registers a patient and gives them a code', function () {
        Volt::test('patients.form')->set('form', newPatientForm())->call('save')->assertHasNoErrors();

        $p = Patient::query()->where('phone', '01799000441')->sole();
        expect($p->patient_code)->toMatch('/^FD-\d{2}-\d{2}-\d{6}$/')
            ->and($p->occupation)->toBe('Teacher')->and($p->referred_by)->toBe('Friend');
    });

    it('4.3 warns about the same person, and lets reception confirm a different one', function () {
        $p = Patient::query()->whereNotNull('phone')->whereNotNull('date_of_birth')->firstOrFail();
        $twin = newPatientForm(['full_name' => $p->full_name, 'phone' => $p->phone, 'date_of_birth' => $p->date_of_birth->toDateString()]);

        Volt::test('patients.form')->set('form', $twin)->assertSee($p->patient_code)
            ->call('save')->assertHasErrors('confirmedDifferent')
            ->set('confirmedDifferent', true)->call('save')->assertHasNoErrors();
    });

    it('4.4 shows the family on the same phone', function () {
        $p = Patient::query()->whereNotNull('phone')->firstOrFail();

        Volt::test('patients.form')->set('form', newPatientForm(['full_name' => 'Rafiq Chowdhury', 'phone' => $p->phone, 'gender' => 'male']))
            ->assertSee($p->full_name)->call('save')->assertHasNoErrors();
    });

    it('4.5 asks a child\'s guardian', function () {
        Volt::test('patients.form')->set('form', newPatientForm(['full_name' => 'Arian Rahman', 'date_of_birth' => today()->subYears(7)->toDateString(), 'phone' => '01799000442']))
            ->assertSee('This patient is a child')
            ->set('form.guardian_name', 'Tahmina Rahman')->set('form.guardian_relation', 'mother')
            ->call('save')->assertHasNoErrors();

        expect(Patient::query()->where('phone', '01799000442')->sole()->guardian_relation)->toBe('mother');
    });

    it('4.6 refuses a wrong mobile and a birth date in the future', function () {
        Volt::test('patients.form')->set('form', newPatientForm(['phone' => '0179900']))->call('save')->assertHasErrors('form.phone');
        Volt::test('patients.form')->set('form', newPatientForm(['date_of_birth' => today()->addDay()->toDateString()]))->call('save')->assertHasErrors('form.date_of_birth');
    });

    it('4.7 edits a patient and the audit keeps old and new', function () {
        $p = Patient::query()->firstOrFail();
        $old = $p->address;

        Volt::test('patients.form', ['patient' => $p])->set('form.address', 'Flat 3B, Mirpur 10')->call('save')->assertHasNoErrors();

        $log = Activity::query()->where('subject_type', $p->getMorphClass())->where('subject_id', $p->id)->latest('id')->firstOrFail();
        expect($log->attribute_changes['attributes']['address'] ?? null)->toBe('Flat 3B, Mirpur 10')
            ->and($log->attribute_changes['old']['address'] ?? 'missing')->toBe($old);
    });
});

describe('4.B the profile, as reception sees it', function () {
    it('4.8 opens the reception tabs but not the clinical ones', function () {
        $p = Patient::query()->firstOrFail();
        $tabs = array_keys(Volt::test('patients.show', ['patient' => $p])->instance()->tabs());

        expect($tabs)->toContain('overview', 'appointments', 'billing', 'lab', 'prescriptions')
            ->not->toContain('visits', 'chart', 'plans', 'files');
        foreach ($tabs as $tab) {
            $this->get(route('patients.show', ['patient' => $p, 'tab' => $tab]))->assertOk();
        }
    });

    it('4.9 shows an alert at the top of the profile', function () {
        $p = Patient::query()->firstOrFail();
        app(MedicalRecords::class)->addAlert($p, ['type' => 'allergy', 'title' => 'Penicillin', 'severity' => 'high', 'source' => 'patient']);

        $this->get(route('patients.show', $p))->assertOk()->assertSee('Penicillin');
    });
});

describe('4.C appointments', function () {
    it('4.10 shows the calendar by day and week, by doctor and by chair', function () {
        $day = Carbon::parse('next saturday');
        $doctor = Doctor::bookable()->firstOrFail();

        Volt::test('appointments.calendar')->set('date', $day->toDateString())->assertOk()
            ->set('by', 'chair')->assertOk()
            ->set('by', 'doctor')->set('doctor', $doctor->id)->assertOk()
            ->set('view', 'week')->assertOk()
            ->call('move', 1)->assertSet('date', $day->copy()->addWeek()->toDateString())
            ->call('today')->assertSet('date', today()->toDateString());
        $this->get(route('appointments.calendar'))->assertOk();
    });

    it('4.11–4.12 books a free slot, and not the same slot twice', function () {
        $day = Carbon::parse('next saturday');
        [$doctor, $time] = freeSlot($day);
        $p = Patient::query()->firstOrFail();
        $before = Appointment::count();

        bookVia($doctor->id, $day, $time, $p->id)->assertHasNoErrors()->assertDispatched('appointment-saved');
        expect(Appointment::count())->toBe($before + 1);

        $other = Patient::query()->whereKeyNot($p->id)->firstOrFail();
        bookVia($doctor->id, $day, $time, $other->id)->assertHasErrors();
        expect(Appointment::count())->toBe($before + 1);
    });

    it('4.11 books with a quick new patient, or a caller\'s name and phone', function () {
        $day = Carbon::parse('next saturday');
        [$doctor, $time] = freeSlot($day);
        $type = AppointmentType::query()->where('default_minutes', 15)->value('id');

        Volt::test('appointments.book')->call('open', $doctor->id, $day->toDateString())->set('typeId', $type)->call('pickSlot', $time)
            ->set('patientMode', 'new')->set('name', 'Mahfuz Alam')->set('phone', '01799000443')->set('gender', 'male')
            ->call('save')->assertHasNoErrors();
        expect(Patient::query()->where('phone', '01799000443')->exists())->toBeTrue();

        [$doctor, $time] = freeSlot($day);
        Volt::test('appointments.book')->call('open', $doctor->id, $day->toDateString())->set('typeId', $type)->call('pickSlot', $time)
            ->set('patientMode', 'request')->set('name', 'Caller Shirin')->set('phone', '01799000444')
            ->call('save')->assertHasNoErrors();
        expect(Appointment::query()->where('requested_phone', '01799000444')->sole()->status)->toBe(AppointmentStatus::Requested);
    });

    it('4.13 shows no slots on the clinic\'s day off, and offers other doctors when one is full', function () {
        $friday = Carbon::parse('next friday');
        foreach (Doctor::bookable()->get() as $doctor) {
            expect(app(AvailabilityService::class)->freeSlots($doctor, $friday, 15))->toBeEmpty();
        }

        // A day when at least two doctors have free time; one goes on leave.
        $availability = app(AvailabilityService::class);
        $day = collect(range(1, 14))->map(fn ($n) => today()->addDays($n))
            ->first(fn ($d) => $availability->otherDoctors($d, 15)->count() >= 2);
        $doctor = $availability->otherDoctors($day, 15)->first()['doctor'];
        DoctorTimeOff::query()->create(['doctor_id' => $doctor->id, 'type' => 'leave', 'starts_at' => $day->copy()->startOfDay(), 'ends_at' => $day->copy()->endOfDay(), 'reason' => 'Family']);

        Volt::test('appointments.book')->call('open', $doctor->id, $day->toDateString())
            ->assertViewHas('freeTimes', [])
            ->assertViewHas('others', fn ($others) => $others->isNotEmpty());
    });

    it('4.14 moves an appointment and frees the old time', function () {
        $day = Carbon::parse('next saturday');
        [$doctor, $time] = freeSlot($day);
        bookVia($doctor->id, $day, $time, Patient::query()->firstOrFail()->id);
        $a = Appointment::query()->latest('id')->firstOrFail();
        $oldStart = $a->starts_at->format('H:i');

        $slots = app(AvailabilityService::class)->freeSlots($doctor, $day, 15);
        $newTime = end($slots)['start']->format('H:i');

        Volt::test('appointments.book')->call('open', null, null, null, $a->id)->call('pickSlot', $newTime)->set('reason', 'Patient asked')
            ->call('save')->assertHasNoErrors();

        expect($a->fresh()->starts_at->format('H:i'))->toBe($newTime);
        $free = collect(app(AvailabilityService::class)->freeSlots($doctor, $day, 15))
            ->map(fn ($s) => $s['start']->format('H:i'));
        expect($free)->toContain($oldStart);
    });

    it('4.15 cancels with a reason only', function () {
        $a = Appointment::query()->where('status', AppointmentStatus::Confirmed)->where('starts_at', '>', now())->firstOrFail();

        Volt::test('appointments.calendar')->call('select', $a->id)->set('cancelReason', '')->call('cancelSelected')->assertHasErrors();
        Volt::test('appointments.calendar')->call('select', $a->id)->set('cancelReason', 'Patient is travelling')->call('cancelSelected')->assertHasNoErrors();

        expect($a->fresh()->status)->toBe(AppointmentStatus::Cancelled);
    });

    it('4.16 lists the patient\'s appointments on their profile', function () {
        $a = Appointment::query()->whereNotNull('patient_id')->with('patient')->firstOrFail();

        $this->get(route('patients.show', ['patient' => $a->patient, 'tab' => 'appointments']))->assertOk()
            ->assertSee($a->starts_at->format('j M Y'));
    });
});

describe('4.D waitlist', function () {
    it('4.17–4.18 adds a patient to the waitlist and books them when a slot opens', function () {
        $p = Patient::query()->firstOrFail();
        $day = Carbon::parse('next saturday');

        Volt::test('appointments.waitlist')->call('openAdd')
            ->set('form.patient_id', $p->id)->set('form.preferred_from', $day->toDateString())->set('form.preferred_to', $day->copy()->addDays(3)->toDateString())
            ->call('add')->assertHasNoErrors();
        $entry = WaitlistEntry::query()->where('patient_id', $p->id)->latest('id')->firstOrFail();

        [$doctor, $time] = freeSlot($day, $entry->type?->default_minutes ?? 15);
        Volt::test('appointments.waitlist')->call('bookSlot', $entry->id, $doctor->id, $day->toDateString().' '.$time)->assertHasNoErrors();

        expect($entry->fresh()->status)->toBe(WaitlistEntry::BOOKED)
            ->and(Appointment::query()->where('patient_id', $p->id)->where('starts_at', $day->toDateString().' '.$time.':00')->exists())->toBeTrue();
    });
});

describe('4.E today\'s queue (on a Saturday evening)', function () {
    beforeEach(function () {
        $this->travelTo(Carbon::parse('next saturday')->setTime(17, 40));
    });

    it('4.19 lists today\'s appointments by time', function () {
        $today = Appointment::onDate(today())->whereIn('status', [AppointmentStatus::Confirmed, AppointmentStatus::Requested])->orderBy('starts_at')->with('patient')->get();
        expect($today)->not->toBeEmpty();

        $this->get(route('appointments.queue'))->assertOk()->assertSeeInOrder($today->take(3)->map->displayName()->all());
    });

    it('4.20 checks a patient in with a queue number', function () {
        $a = Appointment::onDate(today())->where('status', AppointmentStatus::Confirmed)->whereNotNull('patient_id')->firstOrFail();

        Volt::test('appointments.queue')->call('checkIn', $a->id)->assertHasNoErrors()->assertSee('queue no.');
        expect($a->fresh()->status)->toBe(AppointmentStatus::Arrived)->and($a->fresh()->queue_no)->not->toBeNull();
    });

    it('4.21 adds a walk-in with a queue number', function () {
        $doctor = Doctor::bookable()->firstOrFail();

        $c = Volt::test('appointments.queue')->call('openWalkIn')
            ->set('walkIn.mode', 'new')->set('walkIn.name', 'Walk-in Sohel')->set('walkIn.phone', '01799000445')->set('walkIn.gender', 'male')
            ->set('walkIn.doctor_id', $doctor->id)->call('saveWalkIn');
        if ($c->get('walkInQuestion') !== '') {
            $c->call('walkInAnyway');
        }
        $c->assertHasNoErrors()->assertSee('walk-in')->assertSee('expected about');

        $a = Appointment::query()->whereHas('patient', fn ($q) => $q->where('phone', '01799000445'))->sole();
        expect($a->status)->toBe(AppointmentStatus::Arrived)->and($a->queue_no)->not->toBeNull();
    });

    it('4.22 marks a no-show, but not before the time has come', function () {
        $later = Appointment::onDate(today())->where('status', AppointmentStatus::Confirmed)->where('starts_at', '>', now())->firstOrFail();
        Volt::test('appointments.queue')->call('noShow', $later->id)->assertHasErrors('queue');

        $a = Appointment::onDate(today())->where('status', AppointmentStatus::Confirmed)->where('starts_at', '<=', now())->firstOrFail();

        Volt::test('appointments.queue')->call('noShow', $a->id)->assertHasNoErrors();
        expect($a->fresh()->status)->toBe(AppointmentStatus::NoShow);
    });

    it('4.23 shows a patient\'s alert in the queue', function () {
        $a = Appointment::onDate(today())->where('status', AppointmentStatus::Confirmed)->whereNotNull('patient_id')->with('patient')->firstOrFail();
        app(MedicalRecords::class)->addAlert($a->patient, ['type' => 'condition', 'title' => 'Diabetic', 'severity' => 'medium', 'source' => 'patient']);

        $this->get(route('appointments.queue'))->assertOk()->assertSee('Diabetic');
    });
});
