<?php

use App\Actions\Procedures\SaveProcedure;
use App\Actions\Visits\RecordTreatment;
use App\Enums\RoleName;
use App\Enums\TreatmentStatus;
use App\Enums\VisitStatus;
use App\Models\Doctor;
use App\Models\Procedure;
use App\Models\Staff;
use App\Models\Treatment;
use App\Models\User;
use App\Models\Visit;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    Carbon::setTestNow('2026-11-30 17:20');
    $this->artisan('app:sync-permissions');
    $this->doctorUser = User::factory()->withRole(RoleName::Doctor)->create(['name' => 'Dr. Farhana Login']);
    $doctor = Doctor::factory()->for(Staff::factory()->doctor()->state(['user_id' => $this->doctorUser->id]))->create();
    $this->actingAs($this->doctorUser);

    $this->visit = Visit::factory()->for($doctor)->create();
    $this->rct = Procedure::factory()->toothSpecific()->create(['code' => 'RCT-POST', 'name' => 'Root canal (back tooth)', 'default_price' => '9000']);
    $this->scaling = Procedure::factory()->create(['code' => 'SCALE', 'name' => 'Scaling & polishing', 'default_price' => '2000']);
    $this->record = app(RecordTreatment::class);
});

afterEach(fn () => Carbon::setTestNow());

function treatmentErrors(array $input): array
{
    try {
        test()->record->add(test()->visit, $input);
    } catch (ValidationException $e) {
        return array_map(fn ($m) => $m[0], $e->errors());
    }

    return [];
}

describe('money sums', function () {
    it('adds amounts exactly', function () {
        expect(Money::add('1500.00', '250.50', '0.25'))->toBe('1750.75')
            ->and(Money::add())->toBe('0.00')
            ->and(Money::add('0.10', '0.20'))->toBe('0.30') // 0.1 + 0.2 in floats is 0.30000000000000004
            ->and(Money::toPaisa('-12.05'))->toBe(-1205)
            ->and(Money::fromPaisa(-1205))->toBe('-12.05');
    });
});

describe('recording treatments', function () {
    it('records a treatment at the catalog price', function () {
        $t = $this->record->add($this->visit, ['procedure_id' => $this->rct->id, 'tooth_number' => '36', 'surface' => ' mo ']);

        expect($t->patient_id)->toBe($this->visit->patient_id)
            ->and($t->doctor_id)->toBe($this->visit->doctor_id)
            ->and($t->tooth_number)->toBe('36')
            ->and($t->surface)->toBe('MO')
            ->and($t->catalog_price)->toBe('9000.00')
            ->and($t->price)->toBe('9000.00')
            ->and($t->created_by)->toBe($this->doctorUser->id);
    });

    it('uses the catalog price of the visit day, not today\'s', function () {
        $this->visit->update(['visit_date' => '2026-11-20']);
        Carbon::setTestNow('2026-11-25 10:00');
        $scaling = app(SaveProcedure::class)->handle(null, ['code' => 'SC2', 'name' => 'Scaling 2', 'category' => 'preventive', 'default_price' => '2000']);
        // There's no history before 25 Nov: the current price applies.
        expect($this->record->add($this->visit->fresh(), ['procedure_id' => $scaling->id])->price)->toBe('2000.00');

        Carbon::setTestNow('2026-12-01 10:00');
        app(SaveProcedure::class)->handle($scaling, [...$scaling->toArray(), 'category' => 'preventive', 'default_price' => '2500', 'price_reason' => 'New year']);
        $visit = Visit::factory()->for($this->visit->doctor)->create(['visit_date' => '2026-11-28']);
        expect($this->record->add($visit, ['procedure_id' => $scaling->id])->price)->toBe('2000.00');
    });

    it('needs a tooth for per-tooth procedures, and a real one', function () {
        expect(treatmentErrors(['procedure_id' => $this->rct->id]))->toBe(['tooth_number' => 'Root canal (back tooth) is done per tooth — enter the tooth number.'])
            ->and(treatmentErrors(['procedure_id' => $this->rct->id, 'tooth_number' => '19']))->toHaveKey('tooth_number')
            ->and(treatmentErrors(['procedure_id' => $this->scaling->id]))->toBe([]);
    });

    it('rejects bad surfaces, prices and inactive procedures', function () {
        $old = Procedure::factory()->create(['is_active' => false]);

        expect(treatmentErrors(['procedure_id' => $this->scaling->id, 'surface' => 'XY']))->toHaveKey('surface')
            ->and(treatmentErrors(['procedure_id' => $this->scaling->id, 'price' => 'free']))->toHaveKey('price')
            ->and(treatmentErrors(['procedure_id' => $old->id]))->toHaveKey('procedure_id')
            ->and(treatmentErrors([]))->toHaveKey('procedure_id');
    });

    it('needs a reason to charge a different price, and logs it', function () {
        expect(treatmentErrors(['procedure_id' => $this->scaling->id, 'price' => '1500']))
            ->toBe(['price_reason' => 'Say why the price differs from the catalog price (৳2,000).']);

        $t = $this->record->add($this->visit, ['procedure_id' => $this->scaling->id, 'price' => '1,500', 'price_reason' => 'Staff family discount']);

        expect($t->price)->toBe('1500.00')
            ->and($t->isPriceOverridden())->toBeTrue()
            ->and(Activity::where('event', 'price_overridden')->sole()->properties->all())
            ->toMatchArray(['catalog_price' => '2000.00', 'price' => '1500.00', 'reason' => 'Staff family discount']);
    });

    it('voids a mistake with a reason, keeping it', function () {
        $t = $this->record->add($this->visit, ['procedure_id' => $this->scaling->id]);

        expect(fn () => $this->record->void($t, ''))->toThrow(ValidationException::class);
        $this->record->void($t, 'Wrong patient');

        expect($t->fresh())->status->toBe(TreatmentStatus::Voided)->void_reason->toBe('Wrong patient')
            ->and(Treatment::count())->toBe(1)
            ->and(fn () => $this->record->void($t->fresh(), 'Again'))->toThrow(ValidationException::class, 'already removed');
    });

    it('changes nothing on a closed visit', function () {
        $t = $this->record->add($this->visit, ['procedure_id' => $this->scaling->id]);
        $this->visit->forceFill(['status' => VisitStatus::Closed])->save();

        expect(fn () => $this->record->add($this->visit, ['procedure_id' => $this->scaling->id]))->toThrow(ValidationException::class, 'closed')
            ->and(fn () => $this->record->void($t, 'Too late'))->toThrow(ValidationException::class, 'closed');
    });
});

describe('on the visit screen', function () {
    it('fills the price from the catalog and adds the treatment', function () {
        Volt::test('visits.show', ['visit' => $this->visit])
            ->set('treatment.procedure_id', $this->rct->id)
            ->assertSet('treatment.price', '9000.00')
            ->set('treatment.tooth_number', '46')
            ->set('treatment.surface', 'mod')
            ->call('addTreatment')
            ->assertHasNoErrors()
            ->assertSee('Root canal (back tooth) · 46 MOD')
            ->assertSee('Total: ৳9,000')
            ->assertSet('treatment.procedure_id', '');
    });

    it('asks for a reason when the price is changed', function () {
        Volt::test('visits.show', ['visit' => $this->visit])
            ->set('treatment.procedure_id', $this->scaling->id)
            ->set('treatment.price', '1500')
            ->assertSee('Why a different price? (catalog ৳2,000)')
            ->call('addTreatment')->assertHasErrors('treatment.price_reason');
    });

    it('removes a treatment with a reason and leaves it crossed out', function () {
        $t = $this->record->add($this->visit, ['procedure_id' => $this->scaling->id]);
        $this->record->add($this->visit, ['procedure_id' => $this->rct->id, 'tooth_number' => '36']);

        Volt::test('visits.show', ['visit' => $this->visit])
            ->assertSee('Total: ৳11,000')
            ->call('askVoid', $t->id)
            ->call('voidTreatment')->assertHasErrors('voidReason')
            ->set('voidReason', 'Entered twice')
            ->call('voidTreatment')->assertHasNoErrors()
            ->assertSee('Removed: Entered twice')
            ->assertSee('Total: ৳9,000');
    });

    it('lets a manager see treatments but not add them', function () {
        $this->record->add($this->visit, ['procedure_id' => $this->scaling->id]);
        $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

        Volt::test('visits.show', ['visit' => $this->visit])
            ->assertSee('Scaling &amp; polishing', false)
            ->assertDontSee(__('Add treatment'))
            ->call('addTreatment')->assertForbidden();
    });
});
