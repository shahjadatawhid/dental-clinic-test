<?php

use App\Actions\Visits\AmendVisitNotes;
use App\Actions\Visits\CloseVisit;
use App\Actions\Visits\RecordTreatment;
use App\Actions\Visits\UpdateVisitNotes;
use App\Authorization\Permissions;
use App\Enums\RoleName;
use App\Models\Doctor;
use App\Models\Procedure;
use App\Models\Staff;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    Carbon::setTestNow('2026-11-30 18:00');
    $this->artisan('app:sync-permissions');

    $this->ownUser = User::factory()->withRole(RoleName::Doctor)->create(['name' => 'Farhana Login']);
    $this->otherUser = User::factory()->withRole(RoleName::Doctor)->create();
    $own = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Farhana Islam', 'user_id' => $this->ownUser->id]))->create();
    Doctor::factory()->for(Staff::factory()->doctor()->state(['user_id' => $this->otherUser->id]))->create();

    $this->visit = Visit::factory()->for($own)->create(['diagnosis' => 'Caries 36']);
    $this->procedure = Procedure::factory()->create();
});

afterEach(fn () => Carbon::setTestNow());

describe('another doctor', function () {
    beforeEach(fn () => $this->actingAs($this->otherUser));

    it('cannot write in a colleague\'s visit', function (Closure $write) {
        expect(fn () => $write($this->visit))->toThrow(AuthorizationException::class, 'Only the visit’s doctor');
    })->with([
        'notes' => [fn (Visit $v) => app(UpdateVisitNotes::class)->handle($v, ['diagnosis' => 'X'])],
        'treatment' => [fn (Visit $v) => app(RecordTreatment::class)->add($v, ['procedure_id' => test()->procedure->id])],
        'close' => [fn (Visit $v) => app(CloseVisit::class)->handle($v)],
    ]);

    it('can read it, with a note saying who may change it', function () {
        Volt::test('visits.show', ['visit' => $this->visit])
            ->assertSee('Caries 36')
            ->assertSee('Only Dr. Farhana Islam can change this visit.')
            ->assertDontSee(__('Save notes'))
            ->assertDontSee(__('Add treatment'))
            ->call('save')->assertForbidden();
    });

    it('can, once given the right to correct colleagues\' visits', function () {
        $this->otherUser->givePermissionTo('visits.amend');

        app(UpdateVisitNotes::class)->handle($this->visit, ['diagnosis' => 'Caries 36 and 37']);
        expect($this->visit->fresh()->diagnosis)->toBe('Caries 36 and 37');
    });
});

it('is an extra right that no role has by default', function () {
    expect(Permissions::all())->toContain('visits.amend')
        ->and(Permission::findByName('visits.amend')->roles)->toBeEmpty();
});

describe('correcting a closed visit', function () {
    beforeEach(function () {
        $this->actingAs($this->ownUser);
        app(CloseVisit::class)->handle($this->visit);
    });

    it('needs a reason and keeps the old and new text', function () {
        $amend = app(AmendVisitNotes::class);

        expect(fn () => $amend->handle($this->visit, ['diagnosis' => 'Caries 37', 'reason' => '']))->toThrow(ValidationException::class);
        expect(fn () => $amend->handle($this->visit, ['diagnosis' => 'Caries 36', 'reason' => 'No real change']))->toThrow(ValidationException::class, 'Nothing was changed');

        $amend->handle($this->visit, ['diagnosis' => 'Caries 37', 'reason' => 'Wrong tooth written']);

        $log = Activity::where('event', 'amended')->sole();
        expect($this->visit->fresh()->diagnosis)->toBe('Caries 37')
            ->and($this->visit->fresh()->updated_by)->toBe($this->ownUser->id)
            ->and($log->properties['old'])->toBe(['diagnosis' => 'Caries 36'])
            ->and($log->properties['new'])->toBe(['diagnosis' => 'Caries 37'])
            ->and($log->properties['reason'])->toBe('Wrong tooth written')
            ->and($log->causer_id)->toBe($this->ownUser->id)
            // the correction is logged once, as "amended" — not also as a plain update
            ->and(Activity::where('log_name', 'visits')->where('event', 'updated')->get()
                ->contains(fn ($a) => array_key_exists('diagnosis', $a->attribute_changes['attributes'] ?? [])))->toBeFalse();
    });

    it('is only for closed visits; open ones are edited directly', function () {
        $open = Visit::factory()->for($this->visit->doctor)->create();

        app(AmendVisitNotes::class)->handle($open, ['diagnosis' => 'X', 'reason' => 'Some reason']);
    })->throws(ValidationException::class, 'still open');

    it('is not open to other doctors either', function () {
        $this->actingAs($this->otherUser);

        app(AmendVisitNotes::class)->handle($this->visit, ['diagnosis' => 'X', 'reason' => 'Some reason']);
    })->throws(AuthorizationException::class);

    it('works from the visit screen and shows the correction history', function () {
        Volt::test('visits.show', ['visit' => $this->visit->fresh()])
            ->assertSee(__('Correct notes'))
            ->call('startAmend')
            ->assertSet('form.diagnosis', 'Caries 36')
            ->set('form.diagnosis', 'Caries 37')
            ->call('amend')->assertHasErrors('amendReason')
            ->set('amendReason', 'Wrong tooth written')
            ->call('amend')->assertHasNoErrors()
            ->assertSet('amending', false)
            ->assertSee('Corrections after closing')
            ->assertSee('Wrong tooth written')
            ->assertSee('Farhana Login');
    });
});
