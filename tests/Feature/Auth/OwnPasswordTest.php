<?php

use App\Actions\Users\CreateUser;
use App\Actions\Users\UpdateUser;
use App\Enums\RoleName;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Livewire\Volt\Volt;

/*
 * P2-a: whoever got their password from an administrator chooses their own at the next
 * sign-in. P2-b: on a clinic's server, passwords need 10+ characters, letters and numbers.
 */
beforeEach(function () {
    $this->artisan('app:sync-permissions');
    $this->admin = User::factory()->withRole(RoleName::SystemAdmin)->create();
    $this->actingAs($this->admin);
});

function newReceptionist(): User
{
    return app(CreateUser::class)->handle(['name' => 'Shirin Akter', 'email' => 'shirin@clinic.test', 'password' => 'Front-desk-2026',
        'password_confirmation' => 'Front-desk-2026', 'roles' => [RoleName::Receptionist->value]]);
}

describe('P2-a own password at first sign-in', function () {
    it('sends a new account to the password page until it chooses its own', function () {
        $shirin = newReceptionist();
        expect($shirin->must_change_password)->toBeTrue();

        $this->actingAs($shirin);
        $this->get(route('dashboard'))->assertRedirect(route('settings.password'));
        $this->get(route('patients.index'))->assertRedirect(route('settings.password'));
        $this->get(route('settings.password'))->assertOk()->assertSee('Choose your own password before you continue.');

        Volt::test('settings.password')->set('current_password', 'Front-desk-2026')->set('password', 'my-own-2026')->set('password_confirmation', 'my-own-2026')
            ->call('updatePassword')->assertHasNoErrors()->assertRedirect(route('dashboard'));

        expect($shirin->fresh()->must_change_password)->toBeFalse();
        $this->get(route('dashboard'))->assertOk();
    });

    it('still lets them sign out', function () {
        $this->actingAs(newReceptionist());

        $this->post(route('logout'))->assertRedirect('/');
        $this->assertGuest();
    });

    it('asks again after an administrator resets someone\'s password, but not their own', function () {
        $doctor = User::factory()->withRole(RoleName::Doctor)->create();

        app(UpdateUser::class)->handle($this->admin, $doctor, ['name' => $doctor->name, 'email' => $doctor->email, 'password' => 'Reset-2026x', 'password_confirmation' => 'Reset-2026x', 'roles' => [RoleName::Doctor->value]]);
        app(UpdateUser::class)->handle($this->admin, $this->admin, ['name' => $this->admin->name, 'email' => $this->admin->email, 'password' => 'Admin-2026x', 'password_confirmation' => 'Admin-2026x', 'roles' => [RoleName::SystemAdmin->value]]);

        expect($doctor->fresh()->must_change_password)->toBeTrue()
            ->and($this->admin->fresh()->must_change_password)->toBeFalse();
    });

    it('needs nothing more from someone who reset their own password by email', function () {
        $shirin = newReceptionist();
        auth()->logout();
        $token = Illuminate\Support\Facades\Password::broker()->createToken($shirin);

        Volt::test('auth.reset-password', ['token' => $token])->set('email', $shirin->email)->set('password', 'chosen-by-me-1')->set('password_confirmation', 'chosen-by-me-1')
            ->call('resetPassword')->assertHasNoErrors();

        expect($shirin->fresh()->must_change_password)->toBeFalse();
    });

    it('never troubles accounts that chose their own password', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

        $this->get(route('dashboard'))->assertOk();
    });
});

describe('P2-b strong passwords on the clinic\'s server', function () {
    it('needs 10+ characters with letters and numbers in production', function () {
        app()->detectEnvironment(fn () => 'production');
        try {
            $passes = fn (string $p) => Validator::make(['p' => $p], ['p' => Password::defaults()])->passes();

            expect($passes('12345678'))->toBeFalse()          // short, no letters
                ->and($passes('abcdefghijk'))->toBeFalse()    // no numbers
                ->and($passes('1234567890'))->toBeFalse()     // no letters
                ->and($passes('clinic2026x'))->toBeTrue();
        } finally {
            app()->detectEnvironment(fn () => 'testing');
        }
    });

    it('keeps the simple rule locally so the demo logins work', function () {
        expect(Validator::make(['p' => 'password'], ['p' => Password::defaults()])->passes())->toBeTrue();
    });
});
