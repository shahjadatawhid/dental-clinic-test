<?php

use App\Actions\Patients\MergePatients;
use App\Enums\MedicineRoute;
use App\Enums\PrescriptionStatus;
use App\Enums\RoleName;
use App\Enums\SequenceSeries;
use App\Models\Medicine;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Models\User;
use App\Services\NumberSequenceService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;

beforeEach(function () {
    Carbon::setTestNow('2026-11-30 17:00');
    $this->artisan('app:sync-permissions');
    $this->actingAs(User::factory()->withRole(RoleName::Doctor)->create());
    $this->amox = Medicine::create(['generic_name' => 'Amoxicillin', 'strength' => '500 mg', 'form' => 'capsule', 'route' => 'oral']);
});

afterEach(fn () => Carbon::setTestNow());

function line(Prescription $rx, Medicine $m, array $extra = []): PrescriptionItem
{
    return PrescriptionItem::create([
        'prescription_id' => $rx->id, 'medicine_id' => $m->id, 'medicine_snapshot' => PrescriptionItem::snapshotOf($m),
        'sort' => $rx->items()->count() + 1, ...$extra,
    ]);
}

it('starts as a draft belonging to the visit\'s patient and doctor', function () {
    $rx = Prescription::factory()->create();

    expect($rx->status)->toBe(PrescriptionStatus::Draft)
        ->and($rx->isDraft())->toBeTrue()
        ->and($rx->patient_id)->toBe($rx->visit->patient_id)
        ->and($rx->doctor_id)->toBe($rx->visit->doctor_id)
        ->and($rx->prescription_no)->toBeNull()
        ->and($rx->visit->prescriptions->pluck('id')->all())->toBe([$rx->id]);
});

it('keeps what was written even when the catalog changes later', function () {
    $rx = Prescription::factory()->create();
    $item = line($rx, $this->amox, ['dose' => '1 capsule', 'frequency' => '1+1+1', 'duration' => '5 days', 'instructions' => 'খাবারের পরে']);

    $this->amox->update(['generic_name' => 'Amoxycillin', 'strength' => '250 mg']);

    $item = $item->fresh();
    expect($item->medicineLabel())->toBe('Cap. Amoxicillin 500 mg')
        ->and($item->medicine_snapshot['strength'])->toBe('500 mg')
        ->and($item->medicine->strength)->toBe('250 mg')
        ->and($item->directions())->toBe('1 capsule · 1+1+1 · 5 days · খাবারের পরে');
});

it('mentions the route only when it differs from the medicine\'s usual one', function () {
    $rx = Prescription::factory()->create();

    expect(line($rx, $this->amox, ['route' => MedicineRoute::Oral])->directions())->toBe('')
        ->and(line($rx, $this->amox, ['route' => MedicineRoute::Sublingual, 'dose' => '1'])->directions())->toBe('1 · Under the tongue');
});

it('keeps lines in their order', function () {
    $rx = Prescription::factory()->create();
    $para = Medicine::create(['generic_name' => 'Paracetamol', 'strength' => '500 mg', 'form' => 'tablet']);
    line($rx, $para, ['sort' => 2]);
    line($rx, $this->amox, ['sort' => 1]);

    expect($rx->fresh()->items->map->medicineLabel()->all())->toBe(['Cap. Amoxicillin 500 mg', 'Tab. Paracetamol 500 mg']);
});

it('links a replacement to the one it corrects', function () {
    $old = Prescription::factory()->create();
    $old->forceFill(['status' => PrescriptionStatus::Replaced])->save();
    $new = Prescription::factory()->create(['visit_id' => $old->visit_id]);
    $new->forceFill(['replaces_id' => $old->id, 'status' => PrescriptionStatus::Issued])->save();

    expect($old->fresh()->replacement->id)->toBe($new->id)
        ->and($new->fresh()->replaces->id)->toBe($old->id)
        ->and(Prescription::issued()->pluck('id')->all())->toBe([$new->id])
        ->and(Prescription::inHistory()->count())->toBe(2);
});

it('never lets a prescription or a medicine on it be deleted from the database', function () {
    $rx = Prescription::factory()->create();
    line($rx, $this->amox);

    expect(fn () => $rx->delete())->toThrow(QueryException::class)
        ->and(fn () => $this->amox->delete())->toThrow(QueryException::class);
});

it('numbers prescriptions in their own series', function () {
    expect(app(NumberSequenceService::class)->next(SequenceSeries::Prescription))->toBe('RX-2026-000001')
        ->and(app(NumberSequenceService::class)->next(SequenceSeries::Prescription))->toBe('RX-2026-000002');
});

it('moves with the patient when records are merged', function () {
    $rx = Prescription::factory()->create();
    $keep = Patient::factory()->create();
    $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

    app(MergePatients::class)->handle($rx->patient, $keep, 'Same person registered twice');

    expect($rx->fresh()->patient_id)->toBe($keep->id);
});
