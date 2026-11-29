<?php

use App\Actions\Medicines\ImportMedicines;
use App\Actions\Medicines\SaveMedicine;
use App\Enums\MedicineForm;
use App\Enums\MedicineRoute;
use App\Enums\RoleName;
use App\Models\Medicine;
use App\Models\User;
use Database\Seeders\MedicineSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    $this->artisan('app:sync-permissions');
    $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());
    $this->save = app(SaveMedicine::class);
});

function csvFile(string $content, string $name = 'medicines.csv'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $content);
}

function csvPath(string $content): string
{
    $path = tempnam(sys_get_temp_dir(), 'med');
    file_put_contents($path, $content);

    return $path;
}

describe('the catalog', function () {
    it('saves a medicine and reads it like a prescription', function () {
        $m = $this->save->handle(null, ['generic_name' => '  Amoxicillin ', 'strength' => '500 mg', 'form' => 'capsule', 'route' => 'oral']);

        expect($m->label())->toBe('Cap. Amoxicillin 500 mg')
            ->and($m->is_active)->toBeTrue()
            ->and($this->save->handle(null, ['generic_name' => 'Amoxicillin', 'brand_name' => 'Moxa', 'strength' => '500 mg', 'form' => 'capsule'])->label())
            ->toBe('Cap. Moxa 500 mg (Amoxicillin)');
    });

    it('does not take the same medicine twice, ignoring case and spaces', function () {
        $this->save->handle(null, ['generic_name' => 'Amoxicillin', 'strength' => '500 mg', 'form' => 'capsule']);

        expect(fn () => $this->save->handle(null, ['generic_name' => 'AMOXICILLIN', 'strength' => '500mg', 'form' => 'capsule']))
            ->toThrow(ValidationException::class, 'already in the catalog');
        // A different form or strength is a different medicine.
        expect($this->save->handle(null, ['generic_name' => 'Amoxicillin', 'strength' => '250 mg', 'form' => 'capsule'])->id)->toBeInt();
    });

    it('needs a generic name and a known form', function () {
        expect(fn () => $this->save->handle(null, ['generic_name' => '', 'form' => 'tablet']))->toThrow(ValidationException::class, 'generic name')
            ->and(fn () => $this->save->handle(null, ['generic_name' => 'X', 'form' => 'potion']))->toThrow(ValidationException::class);
    });

    it('finds medicines by any part of the name and strength', function () {
        (new MedicineSeeder)->run();

        expect(Medicine::search('amox 500')->pluck('generic_name')->all())->toBe(['Amoxicillin'])
            ->and(Medicine::search('chlorhex')->count())->toBe(1)
            ->and(Medicine::search('100%_')->count())->toBe(0);
    });

    it('understands how forms and routes are written', function () {
        expect(MedicineForm::fromText('Tab.'))->toBe(MedicineForm::Tablet)
            ->and(MedicineForm::fromText('CAPS'))->toBe(MedicineForm::Capsule)
            ->and(MedicineForm::fromText('Syp'))->toBe(MedicineForm::Syrup)
            ->and(MedicineForm::fromText('mouth wash'))->toBe(MedicineForm::Mouthwash)
            ->and(MedicineForm::fromText('potion'))->toBeNull()
            ->and(MedicineRoute::fromText('PO'))->toBe(MedicineRoute::Oral)
            ->and(MedicineRoute::fromText('gargle'))->toBe(MedicineRoute::Rinse);
    });
});

describe('CSV import', function () {
    it('previews new, existing and broken lines, then adds only the new ones', function () {
        $this->save->handle(null, ['generic_name' => 'Paracetamol', 'strength' => '500 mg', 'form' => 'tablet']);
        $csv = "\xEF\xBB\xBFGeneric Name,Brand,Strength,Form,Route\n"
            ."Amoxicillin,,500 mg,Cap,oral\n"
            ."paracetamol,,500mg,TAB,\n"          // already in the catalog
            ."\n"                                 // blank line
            ."Metronidazole,,400 mg,potion,oral\n" // unknown form
            .",,10 mg,tab,\n"                     // no name
            ."Amoxicillin,,500 mg,capsule,PO\n";  // same as line 2
        $import = app(ImportMedicines::class);

        $report = $import->read(csvPath($csv));
        expect(collect($report['new'])->pluck('label')->all())->toBe(['Cap. Amoxicillin 500 mg'])
            ->and(collect($report['existing'])->pluck('line')->all())->toBe([3])
            ->and(collect($report['errors'])->pluck('line')->all())->toBe([5, 6, 7])
            ->and($report['errors'][2]['message'])->toBe('Same as line 2.');

        expect($import->import(csvPath($csv), 'list.csv'))->toBe(1)
            ->and(Medicine::count())->toBe(2)
            ->and(Activity::where('event', 'imported')->sole()->description)->toBe('Imported 1 medicines from list.csv')
            ->and(Activity::where('event', 'created')->where('log_name', 'medicines')->count())->toBe(1); // only the hand-added one
    });

    it('reads semicolon files and refuses files without the needed columns', function () {
        $import = app(ImportMedicines::class);

        expect($import->read(csvPath("generic_name;form\nIbuprofen;tablet\n"))['new'])->toHaveCount(1)
            ->and(fn () => $import->read(csvPath("name,strength\nIbuprofen,400 mg\n")))->toThrow(ValidationException::class, '"form" is missing')
            ->and(fn () => $import->read(csvPath('')))->toThrow(ValidationException::class, 'empty');
    });

    it('imports from the screen after a preview', function () {
        Volt::test('medicines.index')
            ->call('openImport')
            ->set('csv', csvFile("generic_name,strength,form\nAzithromycin,500 mg,tablet\nClindamycin,300 mg,cap\n"))
            ->assertSee('2 new')
            ->assertSee('Tab. Azithromycin 500 mg')
            ->call('import')
            ->assertSee('2 medicines imported.');

        expect(Medicine::count())->toBe(2);
    });

    it('offers a sample file', function () {
        Volt::test('medicines.index')->call('sample')->assertFileDownloaded('medicines-sample.csv');
    });
});

describe('the medicines screen', function () {
    it('lists, filters and edits', function () {
        (new MedicineSeeder)->run();
        $amox = Medicine::search('amoxicillin 500')->sole();

        Volt::test('medicines.index')
            ->assertSee('Chlorhexidine gluconate')
            ->set('search', 'amox')->assertDontSee('Chlorhexidine')
            ->call('edit', $amox->id)
            ->set('medicine.is_active', false)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Cap. Amoxicillin 500 mg saved.')
            ->assertViewHas('medicines', fn ($p) => ! collect($p->items())->contains('id', $amox->id)) // in-use list only
            ->set('status', 'inactive')->assertSee('Not in use');
    });

    it('shows form errors', function () {
        Volt::test('medicines.index')->call('create')->set('medicine.generic_name', '')->call('save')->assertHasErrors('medicine.generic_name');
    });

    it('lets doctors look but not change, and keeps the front desk out', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Doctor)->create());
        $this->get(route('medicines.index'))->assertOk()->assertDontSee('Import CSV');
        Volt::test('medicines.index')->call('create')->assertForbidden();

        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());
        $this->get(route('medicines.index'))->assertForbidden();
    });
});

it('seeds the demo catalog once', function () {
    (new MedicineSeeder)->run();
    (new MedicineSeeder)->run();

    expect(Medicine::count())->toBe(count(MedicineSeeder::CATALOG));
});
