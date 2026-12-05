<?php

use App\Authorization\AuditLogAccess;
use App\Enums\RoleName;
use App\Enums\TreatmentStatus;
use App\Enums\VisitStatus;
use App\Models\Appointment;
use App\Models\Procedure;
use App\Models\Treatment;
use App\Models\User;
use App\Models\Visit;
use App\Support\Tooth;
use Illuminate\Database\QueryException;

describe('tooth numbers', function () {
    it('accepts FDI numbers for permanent and milk teeth only', function (string $tooth, bool $valid) {
        expect(Tooth::isValid($tooth))->toBe($valid);
    })->with([
        ['11', true], ['18', true], ['48', true], ['36', true],
        ['51', true], ['55', true], ['85', true],
        ['19', false], ['56', false], ['86', false], ['09', false], ['90', false], ['1', false], ['111', false], ['ab', false],
    ]);

    it('tells milk teeth apart', function () {
        expect(Tooth::isMilkTooth('74'))->toBeTrue()->and(Tooth::isMilkTooth('36'))->toBeFalse();
    });

    it('reads surfaces the way they are typed', function (?string $typed, ?string $stored) {
        expect(Tooth::normalizeSurface($typed))->toBe($stored);
    })->with([
        [' mo ', 'MO'], ['m, o, d', 'MOD'], ['B', 'B'], ['MM', null], ['X', null], ['', null], [null, null],
    ]);

    it('lists the 32 permanent teeth', function () {
        expect(Tooth::permanent())->toHaveCount(32)->toContain('11', '28', '48');
    });
});

describe('visits and treatments', function () {
    it('starts open and links patient, doctor and treatments', function () {
        $visit = Visit::factory()->create();
        $t = Treatment::factory()->for($visit)->for(Procedure::factory()->state(['name' => 'Filling (GIC)', 'default_price' => '1500']))
            ->create(['tooth_number' => '36', 'surface' => 'MO']);

        expect($visit->fresh()->status)->toBe(VisitStatus::Open)
            ->and($visit->isOpen())->toBeTrue()
            ->and($t->patient_id)->toBe($visit->patient_id)
            ->and($t->doctor_id)->toBe($visit->doctor_id)
            ->and($t->fresh()->status)->toBe(TreatmentStatus::Done)
            ->and($t->catalog_price)->toBe('1500.00')
            ->and($t->isPriceOverridden())->toBeFalse()
            ->and($t->describe())->toBe('Filling (GIC) · 36 MO')
            ->and($visit->patient->visits)->toHaveCount(1)
            ->and($visit->patient->treatments)->toHaveCount(1);
    });

    it('counts only treatments that were not voided', function () {
        $visit = Visit::factory()->create();
        Treatment::factory()->for($visit)->count(2)->create();
        Treatment::factory()->for($visit)->create()->forceFill(['status' => TreatmentStatus::Voided])->save();

        expect($visit->treatments)->toHaveCount(3)->and($visit->doneTreatments)->toHaveCount(2);
    });

    it('allows one visit per appointment', function () {
        $appointment = Appointment::factory()->create();
        Visit::factory()->create(['appointment_id' => $appointment->id]);

        expect($appointment->visit)->not->toBeNull();
        Visit::factory()->create(['appointment_id' => $appointment->id]);
    })->throws(QueryException::class);

    it('never loses treatments: visits and procedures with treatments cannot be deleted', function (string $what) {
        $t = Treatment::factory()->create();

        ($what === 'visit' ? $t->visit : $t->procedure)->delete();
    })->with(['visit', 'procedure'])->throws(QueryException::class);

    it('hides clinical audit entries from roles that cannot see visits', function () {
        $this->artisan('app:sync-permissions');

        expect(AuditLogAccess::hiddenFor(User::factory()->withRole(RoleName::Manager)->create()))->not->toContain('visits', 'treatments')
            ->and(AuditLogAccess::hiddenFor(User::factory()->withRole(RoleName::Accountant)->create()))->toContain('visits', 'treatments');
    });
});
