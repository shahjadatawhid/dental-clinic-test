<?php

use App\Actions\Appointments\CheckInAppointment;
use App\Actions\Appointments\StartTreatment;
use App\Actions\Prescriptions\Prescriptions;
use App\Actions\Prescriptions\ShareLinks;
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
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    Carbon::setTestNow('2026-11-30 17:05');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->doctorUser = User::factory()->withRole(RoleName::Doctor)->create(['name' => 'Farhana']);
    $this->doctor = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Farhana Islam', 'user_id' => $this->doctorUser->id]))->create();
    $this->actingAs($this->doctorUser);

    $this->patient = Patient::factory()->create(['full_name' => 'Nusrat Jahan', 'phone' => '01711000111', 'address' => 'House 9, Road 4, Dhanmondi']);
    $a = Appointment::factory()->for($this->doctor)->for($this->patient)->at('2026-11-30 17:00')->create();
    $this->visit = app(StartTreatment::class)->handle(app(CheckInAppointment::class)->handle($a))->fresh()->visit;

    $rx = app(Prescriptions::class);
    $draft = $rx->draftFor($this->visit);
    $rx->addItem($draft, ['medicine_id' => Medicine::create(['generic_name' => 'Amoxicillin', 'strength' => '500 mg', 'form' => 'capsule'])->id, 'frequency' => '1+1+1', 'duration' => '5 days']);
    $rx->updateDetails($draft, ['advice' => 'গরম লবণ পানি দিয়ে কুলি করবেন', 'follow_up_on' => '2026-12-07']);
    $this->rx = $rx->issue($draft);
    $this->links = app(ShareLinks::class);
});

afterEach(fn () => Carbon::setTestNow());

function tokenOf(string $url): string
{
    return basename(parse_url($url, PHP_URL_PATH));
}

describe('making a link', function () {
    it('stores only a hash of the token, valid for the set number of days', function () {
        ['share' => $share, 'url' => $url] = $this->links->create($this->rx);
        $token = tokenOf($url);

        expect(strlen($token))->toBe(48)
            ->and($share->channel)->toBe(ShareChannel::Link)
            ->and($share->token_hash)->toBe(hash('sha256', $token))
            ->and(PrescriptionShare::where('token_hash', $token)->exists())->toBeFalse()
            ->and($share->expires_at->toDateTimeString())->toBe('2026-12-07 17:05:00')
            ->and($share->shared_by)->toBe($this->doctorUser->id)
            ->and(Activity::where('event', 'shared')->exists())->toBeTrue();
    });

    it('follows the clinic setting for how long links last', function () {
        app(UpdateSettings::class)->handle(['prescriptions__share_link_days' => 2]);
        app(Settings::class)->flush();

        expect($this->links->create($this->rx)['share']->expires_at->toDateString())->toBe('2026-12-02');
    });

    it('is only for the current prescription, by staff who may print', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());
        expect(fn () => $this->links->create($this->rx))->toThrow(AuthorizationException::class);

        $this->actingAs($this->doctorUser);
        app(Prescriptions::class)->cancel($this->rx, 'Wrong patient');
        expect(fn () => $this->links->create($this->rx->fresh()))->toThrow(ValidationException::class);
    });
});

describe('the public page', function () {
    it('shows the prescription without signing in, and nothing else about the patient', function () {
        $url = $this->links->create($this->rx)['url'];
        auth()->logout();

        $this->get($url)
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSeeInOrder(['Nusrat Jahan', 'Dr. Farhana Islam', 'RX-2026-000001', 'Cap. Amoxicillin 500 mg', '1+1+1 · 5 days', 'গরম লবণ পানি দিয়ে কুলি করবেন', 'Monday, 07 Dec 2026'])
            ->assertDontSee('01711000111')
            ->assertDontSee('Dhanmondi')
            ->assertDontSee($this->patient->patient_code);

        expect(PrescriptionShare::sole())->open_count->toBe(1)->first_opened_at->not->toBeNull()
            ->and($this->get($url)->headers->getCookies())->toBe([]); // nothing stored on the patient's phone
    });

    it('counts each opening', function () {
        $url = $this->links->create($this->rx)['url'];
        $this->get($url);
        Carbon::setTestNow('2026-12-01 09:00');
        $this->get($url)->assertOk();

        $share = PrescriptionShare::sole();
        expect($share->open_count)->toBe(2)
            ->and($share->first_opened_at->toDateString())->toBe('2026-11-30')
            ->and($share->last_opened_at->toDateString())->toBe('2026-12-01');
    });

    it('🧪 says the link has expired once its days are up', function () {
        $url = $this->links->create($this->rx)['url'];

        Carbon::setTestNow('2026-12-07 17:06');
        $this->get($url)->assertStatus(410)->assertSee('This link has expired')->assertDontSee('Amoxicillin');

        expect(PrescriptionShare::sole()->open_count)->toBe(0);
    });

    it('stops working when revoked, or when the prescription is cancelled or replaced', function () {
        $revoked = $this->links->create($this->rx);
        $this->links->revoke($revoked['share']);
        $this->get($revoked['url'])->assertStatus(410)->assertSee('no longer active');

        $url = $this->links->create($this->rx)['url'];
        $copy = app(Prescriptions::class)->replace($this->rx, 'Dose corrected');
        $this->get($url)->assertOk(); // still valid until the copy is issued
        app(Prescriptions::class)->issue($copy);
        $this->get($url)->assertStatus(410)->assertSee('no longer valid')->assertDontSee('Amoxicillin');
    });

    it('does not find made-up tokens', function () {
        $this->get(route('prescriptions.shared', str_repeat('a', 48)))->assertNotFound()->assertSee('Link not found');
        $this->get(route('prescriptions.shared', 'short'))->assertNotFound();
    });

    it('limits how often it can be tried', function () {
        foreach (range(1, 30) as $i) {
            $this->get(route('prescriptions.shared', str_repeat('b', 48)));
        }
        $this->get(route('prescriptions.shared', str_repeat('b', 48)))->assertStatus(429);
    });
});

describe('the panel', function () {
    it('makes a link, shows it once, lists it with its openings, and revokes it', function () {
        $component = Volt::test('prescriptions.panel', ['visit' => $this->visit])
            ->call('share', $this->rx->id)
            ->assertSee('shown only now')
            ->assertSee('Link by Farhana, until 7 Dec')
            ->assertSee('not opened yet');

        $url = $component->get('newLink')['url'];
        $component->assertSee($url, false);
        $this->get($url)->assertOk();

        $share = PrescriptionShare::sole();
        Volt::test('prescriptions.panel', ['visit' => $this->visit])
            ->assertDontSee($url, false) // the full link is never shown again
            ->assertSee('opened once')
            ->call('revokeLink', $share->id)
            ->assertDontSee('Link by Farhana');

        expect($share->fresh()->revoked_at)->not->toBeNull();
    });

    it('offers sharing only to staff who may print', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

        Volt::test('prescriptions.panel', ['visit' => $this->visit])->assertDontSee('Share link');
    });
});
