<?php

use App\Actions\Clinical\PatientFiles;
use App\Actions\Patients\MergePatients;
use App\Enums\FileKind;
use App\Enums\RoleName;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\PatientFile;
use App\Models\Staff;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    Carbon::setTestNow('2026-11-30 17:00');
    Storage::fake('local');
    config(['media-library.disk_name' => 'local']);
    $this->artisan('app:sync-permissions');
    $this->doctorUser = User::factory()->withRole(RoleName::Doctor)->create(['name' => 'Dr. Farhana']);
    $this->doctor = Doctor::factory()->for(Staff::factory()->doctor()->state(['user_id' => $this->doctorUser->id]))->create();
    $this->actingAs($this->doctorUser);
    $this->patient = Patient::factory()->create(['full_name' => 'Nusrat Jahan']);
    $this->files = app(PatientFiles::class);
});

afterEach(fn () => Carbon::setTestNow());

function pdf(string $name = 'report.pdf'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, '%PDF-1.4
1 0 obj<<>>endobj
trailer<<>>
%%EOF
');
}

function xray(string $name = 'IMG 2031.JPG'): UploadedFile
{
    return UploadedFile::fake()->image($name, 1200, 900);
}

describe('uploading', function () {
    it('stores an X-ray privately with a thumbnail and a safe file name', function () {
        $f = $this->files->upload($this->patient, xray(), ['kind' => 'xray', 'caption' => 'OPG', 'tooth_number' => '36']);

        $media = $f->stored();
        expect($f->kind)->toBe(FileKind::Xray)
            ->and($f->taken_on->toDateString())->toBe('2026-11-30')
            ->and($f->created_by)->toBe($this->doctorUser->id)
            ->and($media->disk)->toBe('local')
            ->and($media->file_name)->toBe('img-2031.jpg')
            ->and($f->isImage())->toBeTrue()
            ->and($media->hasGeneratedConversion('thumb'))->toBeTrue();
        Storage::disk('local')->assertExists($media->getPathRelativeToRoot());
    });

    it('takes PDFs and links to the visit, with its date', function () {
        $visit = Visit::factory()->for($this->patient)->create(['visit_date' => '2026-11-20']);

        $f = $this->files->upload($this->patient, pdf(), ['kind' => 'report'], $visit);

        expect($f->visit_id)->toBe($visit->id)->and($f->taken_on->toDateString())->toBe('2026-11-20')->and($f->isImage())->toBeFalse();
    });

    it('refuses other file types, large files and bad details', function () {
        expect(fn () => $this->files->upload($this->patient, UploadedFile::fake()->create('virus.exe', 10, 'application/x-msdownload'), ['kind' => 'document']))
            ->toThrow(ValidationException::class, 'JPG, PNG or WebP')
            ->and(fn () => $this->files->upload($this->patient, UploadedFile::fake()->create('big.pdf', 11000, 'application/pdf'), ['kind' => 'document']))
            ->toThrow(ValidationException::class, '10 MB')
            ->and(fn () => $this->files->upload($this->patient, xray(), ['kind' => 'selfie']))->toThrow(ValidationException::class)
            ->and(fn () => $this->files->upload($this->patient, xray(), ['kind' => 'xray', 'tooth_number' => '99']))->toThrow(ValidationException::class)
            ->and(fn () => $this->files->upload($this->patient, xray(), ['kind' => 'xray', 'taken_on' => '2026-12-05']))->toThrow(ValidationException::class);

        // A file that only pretends to be an image is caught by its content.
        $fake = UploadedFile::fake()->createWithContent('photo.jpg', 'MZ this is not a picture');
        expect(fn () => $this->files->upload($this->patient, $fake, ['kind' => 'photo']))->toThrow(ValidationException::class, 'JPG, PNG or WebP');

        expect(PatientFile::count())->toBe(0);
    });

    it('is for doctors, on the right patient', function () {
        $visit = Visit::factory()->create();
        expect(fn () => $this->files->upload($this->patient, xray(), ['kind' => 'xray'], $visit))->toThrow(ValidationException::class, 'another patient');

        $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());
        expect(fn () => $this->files->upload($this->patient, xray(), ['kind' => 'xray']))->toThrow(AuthorizationException::class);
    });
});

describe('removing', function () {
    it('hides the file with a reason but keeps it', function () {
        $f = $this->files->upload($this->patient, xray(), ['kind' => 'xray']);

        expect(fn () => $this->files->remove($f, ''))->toThrow(ValidationException::class);
        $this->files->remove($f, 'Wrong patient');

        expect($f->fresh()->remove_reason)->toBe('Wrong patient')
            ->and(PatientFile::listed()->count())->toBe(0)
            ->and(Activity::where('event', 'removed')->where('log_name', 'patient_files')->exists())->toBeTrue()
            ->and(fn () => $this->files->remove($f->fresh(), 'Again'))->toThrow(ValidationException::class, 'already removed');
        Storage::disk('local')->assertExists($f->stored()->getPathRelativeToRoot());
    });
});

describe('serving files', function () {
    it('shows the file, its thumbnail and a download to clinical staff', function () {
        $f = $this->files->upload($this->patient, xray(), ['kind' => 'xray']);

        $this->get(route('files.show', $f))->assertOk()->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get(route('files.show', [$f, 'thumb']))->assertOk();
        $download = $this->get(route('files.show', [$f, 'download']))->assertOk();
        expect($download->headers->get('Content-Disposition'))->toContain('attachment')->toContain($this->patient->patient_code);
    });

    it('keeps files from the front desk and guests', function () {
        $f = $this->files->upload($this->patient, xray(), ['kind' => 'xray']);

        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());
        $this->get(route('files.show', $f))->assertForbidden();

        auth()->logout();
        $this->get(route('files.show', $f))->assertRedirect(route('login'));
    });
});

it('moves with the patient when records are merged', function () {
    $f = $this->files->upload($this->patient, xray(), ['kind' => 'xray']);
    $keep = Patient::factory()->create();
    $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

    app(MergePatients::class)->handle($this->patient, $keep, 'Same person registered twice');

    expect($f->fresh()->patient_id)->toBe($keep->id);
});

describe('the files screen', function () {
    it('uploads several files at once and shows them', function () {
        Volt::test('clinical.files', ['patient' => $this->patient])
            ->assertSee('No files yet.')
            ->set('uploads', [xray('a.jpg'), xray('b.png')])
            ->set('meta.kind', 'photo')
            ->set('meta.caption', 'Pre-op smile')
            ->call('upload')
            ->assertHasNoErrors()
            ->assertSee('2 files added.')
            ->assertSee('Pre-op smile')
            ->assertSee('Dr. Farhana');

        expect(PatientFile::where('kind', 'photo')->count())->toBe(2);
    });

    it('reports a bad file by name and keeps the good ones', function () {
        Volt::test('clinical.files', ['patient' => $this->patient])
            ->set('uploads', [xray('good.jpg'), UploadedFile::fake()->create('notes.txt', 5, 'text/plain')])
            ->call('upload')
            ->assertHasErrors('uploads')
            ->assertSee('notes.txt: Upload a JPG')
            ->assertSee('1 file added.');
    });

    it('previews images, filters, and removes with a reason', function () {
        $x = $this->files->upload($this->patient, xray(), ['kind' => 'xray', 'caption' => 'Bitewing']);
        $this->files->upload($this->patient, pdf('referral.pdf'), ['kind' => 'document', 'caption' => 'Referral letter']);

        Volt::test('clinical.files', ['patient' => $this->patient])
            ->call('preview', $x->id)
            ->assertDispatched('modal-show', name: 'file-view')
            ->assertSee(route('files.show', [$x, 'download']), false)
            ->set('kind', 'document')->assertSee('Referral letter')->assertDontSee('Bitewing')
            ->set('kind', '')
            ->call('askRemove', $x->id)->set('removeReason', 'Blurred, retaken')->call('remove')
            ->assertSee('File removed.')->assertDontSee('Bitewing')
            ->set('showRemoved', true)->assertSee('Removed: Blurred, retaken');
    });

    it('is read-only for managers and hidden from the front desk', function () {
        $this->files->upload($this->patient, xray(), ['kind' => 'xray', 'caption' => 'OPG']);
        $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

        Volt::test('clinical.files', ['patient' => $this->patient])->assertSee('OPG')->assertDontSee('Add files');

        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());
        Volt::test('clinical.files', ['patient' => $this->patient])->assertForbidden();
        expect(array_keys(Volt::test('patients.show', ['patient' => $this->patient])->instance()->tabs()))->not->toContain('files');
    });

    it('puts uploads from a visit on that visit', function () {
        $visit = Visit::factory()->for($this->patient)->for($this->doctor)->create();

        Volt::test('clinical.files', ['patient' => $this->patient, 'visitId' => $visit->id])
            ->set('uploads', [xray()])->call('upload')->assertHasNoErrors();

        expect(PatientFile::sole()->visit_id)->toBe($visit->id);
    });
});
