<?php

use App\Actions\Appointments\CheckInAppointment;
use App\Actions\Appointments\StartTreatment;
use App\Actions\Prescriptions\Prescriptions;
use App\Actions\Prescriptions\PrintPrescription;
use App\Actions\Settings\UpdateSettings;
use App\Enums\RoleName;
use App\Enums\ShareChannel;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Medicine;
use App\Models\Patient;
use App\Models\PrescriptionShare;
use App\Models\Staff;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    Carbon::setTestNow('2026-11-30 17:05');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->doctorUser = User::factory()->withRole(RoleName::Doctor)->create(['name' => 'Farhana']);
    $this->doctor = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Farhana Islam', 'user_id' => $this->doctorUser->id]))
        ->create(['registration_no' => 'A-12345', 'qualifications' => 'BDS, FCPS']);
    $this->actingAs($this->doctorUser);

    $this->patient = Patient::factory()->create(['full_name' => 'Nusrat Jahan', 'gender' => 'female', 'date_of_birth' => '1990-05-01', 'age_years' => null]);
    $a = Appointment::factory()->for($this->doctor)->for($this->patient)->at('2026-11-30 17:00')->create();
    $visit = app(StartTreatment::class)->handle(app(CheckInAppointment::class)->handle($a))->fresh()->visit;
    $this->visit = $visit;

    $rx = app(Prescriptions::class);
    $draft = $rx->draftFor($visit);
    $rx->addItem($draft, ['medicine_id' => Medicine::create(['generic_name' => 'Amoxicillin', 'strength' => '500 mg', 'form' => 'capsule', 'route' => 'oral'])->id,
        'dose' => '1 capsule', 'frequency' => '1+1+1', 'duration' => '5 days', 'quantity' => '15 capsules', 'instructions' => 'খাবারের পরে']);
    $rx->updateDetails($draft, ['advice' => 'Warm salt-water rinses', 'follow_up_on' => '2026-12-07', 'wants_print' => true]);
    $this->rx = $rx->issue($draft);
    $this->printing = app(PrintPrescription::class);
});

afterEach(fn () => Carbon::setTestNow());

function turnPrinting(bool $on): void
{
    app(UpdateSettings::class)->handle(['prescriptions__printing_enabled' => $on]);
    app(Settings::class)->flush();
}

it('prints the clinic, doctor, patient, medicines, advice and follow-up, and logs it', function () {
    $this->get(route('prescriptions.print', $this->rx))
        ->assertOk()
        ->assertSeeInOrder(['RX-2026-000001', 'Dr. Farhana Islam', 'BDS, FCPS', 'Reg. no. A-12345',
            'Nusrat Jahan', $this->patient->patient_code, '36 years', 'Female',
            'Cap. Amoxicillin 500 mg', '15 capsules', '1 capsule · 1+1+1 · 5 days · খাবারের পরে',
            'Warm salt-water rinses', 'Monday, 07 Dec 2026']);

    $log = PrescriptionShare::sole();
    expect($log->channel)->toBe(ShareChannel::Print)
        ->and($log->shared_by)->toBe($this->doctorUser->id)
        ->and($this->rx->fresh()->printed_at)->not->toBeNull();

    $this->get(route('prescriptions.print', $this->rx))->assertOk();
    expect(PrescriptionShare::count())->toBe(2);
});

it('puts the doctor\'s signature on the page', function () {
    Storage::fake('local');
    $this->doctor->update(['signature_path' => UploadedFile::fake()->image('sign.png', 200, 60)->store('signatures', 'local')]);

    $this->get(route('prescriptions.print', $this->rx))->assertSee('data:image/png;base64,', false);
});

describe('🧪 when printing is turned off', function () {
    it('hides the print button and refuses the print page', function () {
        turnPrinting(false);

        Volt::test('prescriptions.panel', ['visit' => $this->visit])->assertDontSee('Print')->assertDontSee('printed copy');
        $this->get(route('prescriptions.print', $this->rx))->assertForbidden()->assertSee('turned off');

        expect(PrescriptionShare::count())->toBe(0);
    });

    it('works again when turned back on', function () {
        turnPrinting(false);
        turnPrinting(true);

        Volt::test('prescriptions.panel', ['visit' => $this->visit])->assertSee(route('prescriptions.print', $this->rx), false);
        $this->get(route('prescriptions.print', $this->rx))->assertOk();
    });
});

describe('the printed-copy request', function () {
    it('prints only when the patient asked, and can be asked for later', function () {
        $this->rx->forceFill(['wants_print' => false])->save();

        $this->get(route('prescriptions.print', $this->rx))->assertForbidden();
        Volt::test('prescriptions.panel', ['visit' => $this->visit])
            ->assertDontSee(route('prescriptions.print', $this->rx), false)
            ->call('wantPrint', $this->rx->id)
            ->assertSee(route('prescriptions.print', $this->rx), false);

        expect(Activity::where('event', 'print_requested')->exists())->toBeTrue();
        $this->get(route('prescriptions.print', $this->rx))->assertOk();
    });

    it('lets the front desk tick it and print', function () {
        $this->rx->forceFill(['wants_print' => false])->save();
        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

        $this->printing->setWantsPrint($this->rx, true);
        $this->get(route('prescriptions.print', $this->rx))->assertOk();
    });
});

it('prints only the current prescription', function () {
    app(Prescriptions::class)->cancel($this->rx, 'Wrong patient');

    $this->get(route('prescriptions.print', $this->rx->fresh()))->assertForbidden()->assertSee('cancelled');
    expect(fn () => $this->printing->setWantsPrint($this->rx->fresh(), true))->toThrow(ValidationException::class);
});

it('is not for roles without the print permission', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());

    $this->get(route('prescriptions.print', $this->rx))->assertForbidden();
});

it('shows how often it was printed', function () {
    $this->printing->record($this->rx);
    $this->printing->record($this->rx);

    Volt::test('prescriptions.panel', ['visit' => $this->visit])->assertSee('Printed 2 times')->assertSee('last 30 Nov, 17:05 by Farhana');
});
