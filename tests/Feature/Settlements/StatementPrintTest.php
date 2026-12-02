<?php

use App\Actions\Settlements\SavePlan;
use App\Actions\Settlements\SettlementSetup;
use App\Actions\Settlements\SettlementWorkflow;
use App\Actions\Settlements\Statements;
use App\Enums\RoleName;
use App\Models\Doctor;
use App\Models\User;
use App\Settlements\Presets;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

// Two doctors on salary; Dr. Rahman signs in with his own login.
beforeEach(function () {
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->accountant = User::factory()->withRole(RoleName::Accountant)->create();
    $this->actingAs($this->accountant);
    $this->login = User::factory()->withRole(RoleName::Doctor)->create();
    $this->rahman = Doctor::factory()->create();
    $this->rahman->staff->forceFill(['user_id' => $this->login->id])->save();
    $this->other = Doctor::factory()->create();

    $statement = function (Doctor $d, string $month, bool $approve) {
        app(SavePlan::class)->handle($d, [...Presets::all()['salary']['form'], 'effective_from' => '2025-01-01']);
        $s = app(Statements::class)->generate($d, Carbon::parse($month)->startOfMonth(), Carbon::parse($month)->endOfMonth());
        if ($approve) {
            $this->actingAs(User::factory()->withRole(RoleName::Owner)->create());
            app(SettlementWorkflow::class)->approve($s);
            $this->actingAs($this->accountant);
        }

        return $s->fresh();
    };
    $this->january = $statement($this->rahman, '2025-01-01', true);
    $this->february = app(Statements::class)->generate($this->rahman, Carbon::parse('2025-02-01'), Carbon::parse('2025-02-28'));   // still a draft
    $this->theirs = $statement($this->other, '2025-01-01', true);
});

it('prints a statement with its lines, totals and signatures, and logs it', function () {
    $this->get(route('settlements.print', $this->january))->assertOk()
        ->assertSee('Settlement statement')->assertSee($this->january->settlement_no)->assertSee($this->rahman->name)
        ->assertSee('৳40,000')->assertSee('Forty Thousand Taka Only')->assertSee('Received by (doctor)');

    expect(Activity::query()->where('event', 'printed')->where('subject_id', $this->january->id)->exists())->toBeTrue();
});

it('marks a draft as not approved', function () {
    $this->get(route('settlements.print', $this->february))->assertOk()->assertSee('DRAFT — not approved');
});

describe('a doctor\'s own statements', function () {
    beforeEach(fn () => app(SettlementSetup::class)->saveSettings(['settlements.doctors_see_own' => true]));

    it('lists only their approved statements', function () {
        $this->actingAs($this->login);

        Volt::test('settlements.mine')->assertSee($this->january->settlement_no)
            ->assertDontSee($this->february->settlement_no)->assertDontSee($this->theirs->settlement_no);
        $this->get(route('settlements.print', $this->january))->assertOk();
    });

    it('never shows another doctor\'s statement or their own draft', function () {
        $this->actingAs($this->login);

        $this->get(route('settlements.print', $this->theirs))->assertForbidden();
        $this->get(route('settlements.print', $this->february))->assertForbidden();
        $this->get(route('settlements.statement', $this->january))->assertForbidden();   // the clinic's view stays closed
    });
});

it('shows doctors nothing when the clinic does not share statements', function () {
    $this->actingAs($this->login);

    Volt::test('settlements.mine')->assertSee('The clinic does not share statements here.')->assertDontSee($this->january->settlement_no);
    $this->get(route('settlements.print', $this->january))->assertForbidden();
});
