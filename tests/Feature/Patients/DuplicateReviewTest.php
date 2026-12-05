<?php

use App\Enums\RoleName;
use App\Models\ImportBatch;
use App\Models\ImportRecord;
use App\Models\Patient;
use App\Models\User;
use App\Models\Visit;
use App\Services\DuplicatePatients;
use Livewire\Volt\Volt;

beforeEach(function () {
    $this->artisan('app:sync-permissions');
    $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());
    $p = fn (array $a) => Patient::factory()->create([...['phone' => null, 'legacy_code' => null, 'date_of_birth' => null, 'age_years' => null, 'age_recorded_on' => today()], ...$a]);

    // The same old ID twice; one person entered twice; a family on one phone; two people
    // with one name but 40 years apart; a name match on different phones, close in age.
    $this->codeA = $p(['full_name' => 'Rahim Uddin', 'legacy_code' => 'FD-01-25-0001', 'phone' => '01711000001']);
    $this->codeB = $p(['full_name' => 'Rahima Khatun', 'legacy_code' => 'FD-01-25-0001', 'phone' => '01711000009']);
    $this->twiceA = $p(['full_name' => 'Md. Karim Hossain', 'phone' => '01711000002', 'age_years' => 40]);
    $this->twiceB = $p(['full_name' => 'Karim Hossain', 'phone' => '01711000002', 'age_years' => 40]);
    $p(['full_name' => 'Nasir Ahmed', 'phone' => '01711000003']);
    $p(['full_name' => 'Shila Ahmed', 'phone' => '01711000003']);
    $p(['full_name' => 'Jamal Mia', 'phone' => '01711000004', 'age_years' => 8]);
    $p(['full_name' => 'Jamal Mia', 'phone' => '01711000005', 'age_years' => 48]);
    $this->nameA = $p(['full_name' => 'Ayesha Siddika', 'phone' => '01711000006', 'age_years' => 30]);
    $this->nameB = $p(['full_name' => 'AYESHA SIDDIKA', 'phone' => '01811000006', 'age_years' => 31]);
});

it('groups records that may be one person, strongest first, and leaves families alone', function () {
    $groups = app(DuplicatePatients::class)->groups();

    expect(collect($groups)->map(fn ($g) => [$g['kind'], collect($g['patients'])->pluck('id')->all()])->all())->toBe([
        ['same_code', [$this->codeA->id, $this->codeB->id]],
        ['same_person', [$this->twiceA->id, $this->twiceB->id]],
        ['same_name', [$this->nameA->id, $this->nameB->id]],
    ]);
});

it('shows only the groups touching patients an import added', function () {
    $batch = ImportBatch::query()->create(['importer' => 'patients', 'file_name' => 'list.csv']);
    ImportRecord::query()->create(['import_batch_id' => $batch->id, 'record_type' => (new Patient)->getMorphClass(), 'record_id' => $this->nameB->id, 'action' => 'created', 'row_number' => 2]);

    $groups = app(DuplicatePatients::class)->groups($batch->id);

    expect($groups)->toHaveCount(1)->and($groups[0]['kind'])->toBe('same_name');
});

it('stops showing records marked as different people', function () {
    app(DuplicatePatients::class)->dismiss($this->nameB, $this->nameA);

    expect(collect(app(DuplicatePatients::class)->groups())->pluck('kind')->all())->toBe(['same_code', 'same_person']);
});

describe('the screen', function () {
    it('merges a group into the record chosen to keep', function () {
        Visit::factory()->create(['patient_id' => $this->twiceB->id]);
        $key = 'g'.$this->twiceA->id.'-'.$this->twiceB->id;

        Volt::test('patients.duplicates')
            ->assertSee('Same name and mobile')
            ->set("keep.$key", (string) $this->twiceB->id)
            ->set("reason.$key", 'Entered twice in the old list')
            ->call('merge', $key, [$this->twiceA->id, $this->twiceB->id])
            ->assertSee('Merged into '.$this->twiceB->patient_code);

        expect($this->twiceA->fresh()->merged_into_id)->toBe($this->twiceB->id);
    });

    it('needs a reason to merge', function () {
        $key = 'g'.$this->twiceA->id.'-'.$this->twiceB->id;

        Volt::test('patients.duplicates')->call('merge', $key, [$this->twiceA->id, $this->twiceB->id])->assertHasErrors("reason.$key");

        expect($this->twiceA->fresh()->merged_into_id)->toBeNull();
    });

    it('marks a group as different people', function () {
        Volt::test('patients.duplicates')->call('different', [$this->codeA->id, $this->codeB->id])->assertSee('Marked as different people');

        expect(collect(app(DuplicatePatients::class)->groups())->pluck('kind')->all())->not->toContain('same_code');
    });

    it('is for those who may merge patients', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

        $this->get(route('patients.duplicates'))->assertForbidden();
    });
});
