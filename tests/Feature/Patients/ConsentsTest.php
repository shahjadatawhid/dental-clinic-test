<?php

use App\Actions\Clinical\TreatmentPlans;
use App\Actions\Patients\Consents;
use App\Actions\Patients\MergePatients;
use App\Enums\ConsentType;
use App\Enums\FileKind;
use App\Enums\RoleName;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\PatientConsent;
use App\Models\PatientFile;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    Carbon::setTestNow('2026-11-30 10:00');
    Storage::fake('local');
    $this->artisan('app:sync-permissions');
    $this->reception = User::factory()->withRole(RoleName::Receptionist)->create(['name' => 'Shirin Akter']);
    $this->actingAs($this->reception);
    $this->adult = Patient::factory()->create(['full_name' => 'Nusrat Jahan', 'date_of_birth' => '1990-05-01', 'age_years' => null]);
    $this->child = Patient::factory()->create([
        'full_name' => 'Rafi Hasan', 'date_of_birth' => '2018-03-10', 'age_years' => null,
        'guardian_name' => 'Rehana Akter', 'guardian_relation' => 'mother',
    ]);
    $this->consents = app(Consents::class);
});

afterEach(fn () => Carbon::setTestNow());

function scannedForm(): UploadedFile
{
    return UploadedFile::fake()->image('consent.jpg', 800, 1100);
}

describe('recording', function () {
    it('records an adult\'s own consent with the scanned form as a document', function () {
        $c = $this->consents->record($this->adult, ['type' => 'treatment', 'method' => 'signed'], scannedForm());

        expect($c->given_by_name)->toBe('Nusrat Jahan')
            ->and($c->given_by_relation)->toBeNull()
            ->and($c->givenBy())->toBe('Nusrat Jahan')
            ->and($c->given_on->toDateString())->toBe('2026-11-30')
            ->and($c->created_by)->toBe($this->reception->id)
            ->and($c->document->kind)->toBe(FileKind::Document)
            ->and($c->document->caption)->toBe('Consent: General treatment')
            ->and($c->document->patient_id)->toBe($this->adult->id);
    });

    it('needs a guardian for a child', function () {
        expect(fn () => $this->consents->record($this->child, ['type' => 'treatment', 'method' => 'signed', 'given_by_name' => 'Rafi Hasan']))
            ->toThrow(ValidationException::class, 'under 18');

        $c = $this->consents->record($this->child, ['type' => 'treatment', 'method' => 'thumbprint', 'given_by_name' => 'Rehana Akter', 'given_by_relation' => 'mother']);
        expect($c->givenBy())->toBe('Mother (Rehana Akter)');
    });

    it('asks which procedure, and links a plan of this patient only', function () {
        $doctorUser = User::factory()->withRole(RoleName::Doctor)->create();
        Doctor::factory()->for(Staff::factory()->doctor()->state(['user_id' => $doctorUser->id]))->create();
        $this->actingAs($doctorUser);
        $plan = app(TreatmentPlans::class)->create($this->adult, ['title' => 'Wisdom tooth removal']);
        $otherPlan = app(TreatmentPlans::class)->create($this->child, ['title' => 'Sealants']);

        expect(fn () => $this->consents->record($this->adult, ['type' => 'procedure', 'method' => 'signed']))->toThrow(ValidationException::class, 'which procedure')
            ->and(fn () => $this->consents->record($this->adult, ['type' => 'procedure', 'details' => 'Extraction of 48', 'method' => 'signed', 'treatment_plan_id' => $otherPlan->id]))
            ->toThrow(ValidationException::class, 'this patient');

        $c = $this->consents->record($this->adult, ['type' => 'procedure', 'details' => 'Extraction of 48', 'method' => 'signed', 'treatment_plan_id' => $plan->id]);
        expect($c->plan->title)->toBe('Wisdom tooth removal');
    });

    it('refuses future dates, unknown types and bad scans', function () {
        expect(fn () => $this->consents->record($this->adult, ['type' => 'treatment', 'method' => 'signed', 'given_on' => '2026-12-01']))->toThrow(ValidationException::class)
            ->and(fn () => $this->consents->record($this->adult, ['type' => 'everything', 'method' => 'signed']))->toThrow(ValidationException::class)
            ->and(fn () => $this->consents->record($this->adult, ['type' => 'treatment', 'method' => 'signed'], UploadedFile::fake()->create('form.exe', 5, 'application/x-msdownload')))
            ->toThrow(ValidationException::class, 'JPG, PNG or WebP');

        expect(PatientConsent::count())->toBe(0)->and(PatientFile::count())->toBe(0);
    });

    it('is not for roles that do not edit patients', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());

        expect(fn () => $this->consents->record($this->adult, ['type' => 'treatment', 'method' => 'verbal']))->toThrow(AuthorizationException::class);
    });
});

describe('withdrawing', function () {
    it('keeps the record with a date and reason, audited', function () {
        $c = $this->consents->record($this->adult, ['type' => 'communication', 'method' => 'verbal', 'given_on' => '2026-11-01']);

        expect(fn () => $this->consents->withdraw($c, ''))->toThrow(ValidationException::class)
            ->and(fn () => $this->consents->withdraw($c, 'Too many SMS', '2026-10-01'))->toThrow(ValidationException::class);

        $this->consents->withdraw($c, 'Too many SMS', '2026-11-20');
        expect($c->fresh())->withdrawn_on->toDateString()->toBe('2026-11-20')->withdraw_reason->toBe('Too many SMS')
            ->and(PatientConsent::inForce()->count())->toBe(0)
            ->and(Activity::where('event', 'withdrawn')->where('log_name', 'patient_consents')->exists())->toBeTrue()
            ->and(fn () => $this->consents->withdraw($c->fresh(), 'Again'))->toThrow(ValidationException::class, 'already withdrawn');
    });
});

describe('the scanned form', function () {
    it('is shown to the front desk, while other files stay clinical-only', function () {
        $c = $this->consents->record($this->adult, ['type' => 'treatment', 'method' => 'signed'], scannedForm());
        $xray = PatientFile::create(['patient_id' => $this->adult->id, 'kind' => 'xray', 'taken_on' => '2026-11-30']);

        $this->get(route('files.show', $c->document))->assertOk();
        $this->get(route('files.show', $xray))->assertForbidden();
    });

    it('can be added later', function () {
        $c = $this->consents->record($this->adult, ['type' => 'photos', 'method' => 'signed']);

        Volt::test('patients.consents', ['patient' => $this->adult])
            ->assertSee('Form not scanned')
            ->call('askScan', $c->id)
            ->set('laterScan', scannedForm())
            ->call('saveScan')
            ->assertHasNoErrors()
            ->assertSee('Scanned form added.')
            ->assertSee('Scanned form');

        expect($c->fresh()->patient_file_id)->not->toBeNull();
    });
});

it('moves with the patient when records are merged', function () {
    $c = $this->consents->record($this->adult, ['type' => 'treatment', 'method' => 'signed'], scannedForm());
    $keep = Patient::factory()->create();
    $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

    app(MergePatients::class)->handle($this->adult, $keep, 'Same person registered twice');

    expect($c->fresh()->patient_id)->toBe($keep->id)->and($c->fresh()->document->patient_id)->toBe($keep->id);
});

describe('the consents tab', function () {
    it('records a child\'s consent with the guardian on file filled in', function () {
        Volt::test('patients.consents', ['patient' => $this->child])
            ->assertSee('No consents recorded.')
            ->call('startAdd')
            ->assertSet('form.given_by_relation', 'mother')
            ->assertSet('form.given_by_name', 'Rehana Akter')
            ->set('form.method', 'thumbprint')
            ->set('scan', scannedForm())
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Consent recorded.')
            ->assertSee('Mother (Rehana Akter)')
            ->assertSee('Thumbprint')
            ->assertSee('recorded by Shirin Akter');

        expect(PatientConsent::sole()->type)->toBe(ConsentType::Treatment);
    });

    it('shows which consents are in force and hides withdrawn ones', function () {
        $this->consents->record($this->adult, ['type' => 'treatment', 'method' => 'verbal']);
        $sms = $this->consents->record($this->adult, ['type' => 'communication', 'method' => 'verbal']);

        Volt::test('patients.consents', ['patient' => $this->adult])
            ->assertSee('SMS / phone reminders')
            ->call('askWithdraw', $sms->id)->set('withdrawReason', 'Changed number')->call('withdraw')
            ->assertSee('Consent withdrawn.')
            ->assertSee('Show withdrawn (1)')
            ->assertDontSee('Changed number')
            ->set('showWithdrawn', true)
            ->assertSee('reason: Changed number');
    });

    it('is hidden from roles that see neither alerts nor clinical details', function () {
        $this->consents->record($this->adult, ['type' => 'treatment', 'method' => 'verbal']);
        $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());

        $this->get(route('patients.show', $this->adult))->assertDontSee('Consents');
    });

    it('is a tab on the profile', function () {
        Volt::test('patients.show', ['patient' => $this->adult])->set('tab', 'consents')->assertSee('Record consent');
    });
});
