<?php

use App\Authorization\AuditLogAccess;
use App\Enums\AppointmentStatus as S;
use App\Enums\RoleName;
use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\User;
use Database\Seeders\AppointmentTypeSeeder;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;

beforeEach(fn () => Carbon::setTestNow('2026-11-23 09:00'));
afterEach(fn () => Carbon::setTestNow());

describe('status rules', function () {
    it('allows exactly these moves', function (S $from, array $to) {
        expect($from->next())->toBe($to);

        foreach (S::cases() as $target) {
            expect($from->canChangeTo($target))->toBe(in_array($target, $to, true), "{$from->value} → {$target->value}");
        }
    })->with([
        'requested' => [S::Requested, [S::Confirmed, S::Cancelled]],
        'confirmed' => [S::Confirmed, [S::Arrived, S::Cancelled, S::NoShow]],
        'arrived' => [S::Arrived, [S::InTreatment, S::Confirmed, S::Cancelled]],
        'in treatment' => [S::InTreatment, [S::Completed]],
        'no-show' => [S::NoShow, [S::Confirmed]],
        'completed' => [S::Completed, []],
        'cancelled' => [S::Cancelled, []],
    ]);

    it('never goes back from completed to arrived', function () {
        expect(S::Completed->canChangeTo(S::Arrived))->toBeFalse()
            ->and(S::Completed->isFinal())->toBeTrue()
            ->and(S::InTreatment->canChangeTo(S::Cancelled))->toBeFalse();
    });

    it('frees the slot only when cancelled or no-show', function () {
        expect(S::slotHoldingValues())->toBe(['requested', 'confirmed', 'arrived', 'in_treatment', 'completed'])
            ->and(S::Cancelled->holdsSlot())->toBeFalse()
            ->and(S::NoShow->holdsSlot())->toBeFalse();
    });

    it('has a label and colour for every status', function () {
        foreach (S::cases() as $status) {
            expect($status->label())->not->toBe('')->and($status->color())->not->toBe('');
        }
    });
});

describe('appointments', function () {
    it('books with sensible defaults', function () {
        $appointment = Appointment::factory()->at('2026-11-23 10:00', 45)->create();

        expect($appointment->fresh()->status)->toBe(S::Confirmed)
            ->and($appointment->minutes())->toBe(45)
            ->and($appointment->displayName())->toBe($appointment->patient->full_name);
    });

    it('can hold a phone request from someone not registered yet', function () {
        $request = Appointment::factory()->requestFromNewPerson()->create(['requested_name' => 'Rahim Uddin']);

        expect($request->patient_id)->toBeNull()
            ->and($request->fresh()->status)->toBe(S::Requested)
            ->and($request->displayName())->toBe('Rahim Uddin');
    });

    it('finds overlapping bookings, not ones that only touch', function () {
        $doctor = Doctor::factory()->create();
        $booked = Appointment::factory()->for($doctor)->at('2026-11-23 10:00', 30)->create();

        $overlaps = fn (string $from, string $to) => $doctor->appointments()
            ->overlapping(Carbon::parse("2026-11-23 {$from}"), Carbon::parse("2026-11-23 {$to}"))->exists();

        expect($overlaps('10:15', '10:45'))->toBeTrue()
            ->and($overlaps('09:45', '10:15'))->toBeTrue()
            ->and($overlaps('09:00', '12:00'))->toBeTrue()
            ->and($overlaps('10:10', '10:20'))->toBeTrue()
            ->and($overlaps('09:30', '10:00'))->toBeFalse()
            ->and($overlaps('10:30', '11:00'))->toBeFalse();
    });

    it('ignores cancelled and no-show bookings when looking for clashes', function () {
        Appointment::factory()->status(S::Cancelled)->create();
        Appointment::factory()->status(S::NoShow)->create();
        $kept = Appointment::factory()->status(S::Arrived)->create();

        expect(Appointment::holdingSlot()->pluck('id')->all())->toBe([$kept->id]);
    });

    it('lists a day\'s appointments', function () {
        $today = Appointment::factory()->at('2026-11-23 23:30')->create();
        Appointment::factory()->at('2026-11-24 00:00')->create();
        Appointment::factory()->at('2026-11-22 18:00')->create();

        expect(Appointment::onDate(Carbon::parse('2026-11-23'))->pluck('id')->all())->toBe([$today->id]);
    });

    it('keeps doctors, patients and types that have appointments', function (string $relation) {
        $appointment = Appointment::factory()->create();

        $appointment->{$relation}->delete();
    })->with(['doctor', 'patient', 'type'])->throws(QueryException::class);

    it('is reachable from the patient and the doctor', function () {
        $patient = Patient::factory()->create();
        $doctor = Doctor::factory()->create();
        Appointment::factory()->for($patient)->for($doctor)->count(2)->create();

        expect($patient->appointments)->toHaveCount(2)->and($doctor->appointments)->toHaveCount(2);
    });

    it('records who booked it and keeps changes in the audit log for those who may see appointments', function () {
        $this->artisan('app:sync-permissions');
        $receptionist = User::factory()->withRole(RoleName::Receptionist)->create();
        $this->actingAs($receptionist);

        expect(Appointment::factory()->create()->created_by)->toBe($receptionist->id)
            ->and(AuditLogAccess::hiddenFor(User::factory()->withRole(RoleName::SystemAdmin)->create()))->toContain('appointments')
            ->and(AuditLogAccess::hiddenFor(User::factory()->withRole(RoleName::Manager)->create()))->not->toContain('appointments');
    });
});

describe('appointment types', function () {
    it('starts with the default list, in order', function () {
        $this->seed(AppointmentTypeSeeder::class);

        expect(AppointmentType::active()->pluck('name')->all())->toBe(array_keys(AppointmentTypeSeeder::DEFAULTS))
            ->and(AppointmentType::where('name', 'Root canal (RCT)')->value('default_minutes'))->toBe(60);
    });

    it('never overwrites the clinic\'s own changes when seeded again', function () {
        $this->seed(AppointmentTypeSeeder::class);
        AppointmentType::where('name', 'Consultation')->update(['default_minutes' => 20]);
        AppointmentType::where('name', 'Minor surgery')->update(['is_active' => false]);

        $this->seed(AppointmentTypeSeeder::class);

        expect(AppointmentType::count())->toBe(count(AppointmentTypeSeeder::DEFAULTS))
            ->and(AppointmentType::where('name', 'Consultation')->value('default_minutes'))->toBe(20)
            ->and(AppointmentType::active()->pluck('name'))->not->toContain('Minor surgery');
    });

    it('is seeded in production too, as reference data', function () {
        app()->detectEnvironment(fn () => 'production');
        try {
            app(DatabaseSeeder::class)->setContainer(app())->__invoke();
        } finally {
            app()->detectEnvironment(fn () => 'testing');
        }

        expect(AppointmentType::count())->toBe(count(AppointmentTypeSeeder::DEFAULTS));
    });
});
