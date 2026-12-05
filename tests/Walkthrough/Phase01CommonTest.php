<?php

use App\Enums\RoleName;
use App\Models\Patient;
use App\Models\User;
use App\Navigation\Menu;
use Database\Seeders\DevUsersSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Livewire\Volt\Volt;
use Tests\TestCase;

/*
 * Test plan, phase 1 (docs/testing/test-plan.md): every account — sign in, the menu,
 * every page it links to, profile, password, appearance, search, forbidden pages, sign out.
 *
 * Runs on the seeded QA database, never the developer's own data, and rolls back:
 *   DB_DATABASE=dental_clinic_qa php artisan migrate:fresh --seed     (once)
 *   DB_DATABASE=dental_clinic_qa vendor/bin/pest tests/Walkthrough
 */
uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    expect(config('database.connections.mysql.database'))->toBe('dental_clinic_qa', 'Run the walkthrough on the QA database (see the top of this file).');
});

function account(RoleName $role): User
{
    return User::query()->where('email', DevUsersSeeder::emailFor($role))->firstOrFail();
}

dataset('roles', fn () => array_map(fn (RoleName $r) => [$r], RoleName::cases()));

it('1.1 refuses a wrong password', function (RoleName $role) {
    Volt::test('auth.login')->set('email', DevUsersSeeder::emailFor($role))->set('password', 'wrong-password')->call('login')
        ->assertHasErrors('email');
    $this->assertGuest();
})->with('roles');

it('1.2 signs in and lands on the dashboard', function (RoleName $role) {
    Volt::test('auth.login')->set('email', DevUsersSeeder::emailFor($role))->set('password', 'password')->call('login')
        ->assertHasNoErrors()->assertRedirect(route('dashboard', absolute: false));
    $this->assertAuthenticatedAs(account($role));

    $this->get(route('dashboard'))->assertOk()->assertSee(account($role)->name);
})->with('roles');

it('1.3 opens every page in its menu without an error', function (RoleName $role) {
    $user = account($role);
    $this->actingAs($user);

    foreach (Menu::for($user) as $section) {
        foreach ($section['items'] as $item) {
            $response = $this->get($item->url());
            expect($response->status())->toBe(200, "{$role->value}: \"{$item->label}\" ({$item->url()}) answered {$response->status()}");
        }
    }
})->with('roles');

it('1.5–1.7 changes its name, password and appearance', function () {
    $user = account(RoleName::Receptionist);
    $this->actingAs($user);

    Volt::test('settings.profile')->set('name', 'Rumana (front desk)')->call('updateProfileInformation')->assertHasNoErrors();
    expect($user->fresh()->name)->toBe('Rumana (front desk)');

    Volt::test('settings.password')->set('current_password', 'wrong')->set('password', 'new-secret-123')->set('password_confirmation', 'new-secret-123')
        ->call('updatePassword')->assertHasErrors('current_password');
    Volt::test('settings.password')->set('current_password', 'password')->set('password', 'new-secret-123')->set('password_confirmation', 'new-secret-123')
        ->call('updatePassword')->assertHasNoErrors();

    $this->get(route('settings.appearance'))->assertOk();
});

it('1.8 finds patients from the top search by name, phone or code', function () {
    $this->actingAs(account(RoleName::Receptionist));
    $patient = Patient::query()->whereNotNull('phone')->first();

    // The box shows the first 8 matches, so search narrowly enough to reach this patient.
    Volt::test('patients.quick-search')->set('search', $patient->full_name.' ')->assertSee($patient->full_name);
    Volt::test('patients.quick-search')->set('search', $patient->phone)->assertSee($patient->full_name);
    Volt::test('patients.quick-search')->set('search', $patient->patient_code)->assertSee($patient->full_name);
});

it('1.9 shows a friendly 403 for pages outside its role', function () {
    $this->actingAs(account(RoleName::Receptionist));

    $this->get('/admin/users')->assertForbidden()->assertSee('You don’t have access to this page')->assertSee('ask the clinic administrator');
    $this->get(route('expenses.vouchers'))->assertForbidden();
    $this->get(route('settlements.statements'))->assertForbidden();
});

it('1.10 signs out', function () {
    $this->actingAs(account(RoleName::Manager));

    $this->post(route('logout'))->assertRedirect('/');
    $this->assertGuest();
    $this->get(route('dashboard'))->assertRedirect(route('login'));
});

it('2.7 / 1.x blocks a deactivated account', function () {
    $user = account(RoleName::Doctor);
    $user->forceFill(['is_active' => false])->save();

    Volt::test('auth.login')->set('email', $user->email)->set('password', 'password')->call('login')->assertHasErrors('email');
    $this->assertGuest();
});

it('1.12 sends a password reset link', function () {
    Notification::fake();

    Volt::test('auth.forgot-password')->set('email', 'owner@clinic.test')->call('sendPasswordResetLink');

    Notification::assertSentTo(account(RoleName::Owner), ResetPassword::class);
});

it('locks the sign-in after five wrong passwords', function () {
    $component = Volt::test('auth.login')->set('email', 'manager@clinic.test')->set('password', 'wrong');
    foreach (range(1, 5) as $i) {
        $component->call('login');
    }

    $component->set('password', 'password')->call('login')->assertHasErrors('email');
    $this->assertGuest();
});
