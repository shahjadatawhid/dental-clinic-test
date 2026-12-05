<?php

use App\Authorization\AuditLogAccess;
use App\Enums\RoleName;
use App\Models\Invoice;
use App\Models\User;
use Database\Seeders\DevUsersSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/*
 * Test plan, phase 2 (docs/testing/test-plan.md): the system administrator — users, roles
 * and permissions, clinic settings, audit history, and what the admin must not reach.
 * On the QA database, rolled back after each test.
 */
uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    expect(config('database.connections.mysql.database'))->toBe('dental_clinic_qa', 'Run the walkthrough on the QA database (see Phase01CommonTest).');
    $this->admin = User::query()->where('email', DevUsersSeeder::emailFor(RoleName::SystemAdmin))->firstOrFail();
    $this->actingAs($this->admin);
});

describe('2.A users', function () {
    it('2.1 lists the eight accounts and finds them by name or email', function () {
        $this->get(route('admin.users.index'))->assertOk()->assertSee('receptionist@clinic.test')->assertSee('accountant@clinic.test');

        Volt::test('admin.users.index')->set('search', 'accountant')->assertSee('accountant@clinic.test')->assertDontSee('receptionist@clinic.test');
        Volt::test('admin.users.index')->set('role', RoleName::Doctor->value)->assertSee('doctor@clinic.test')->assertDontSee('owner@clinic.test');
    });

    it('2.2–2.4 creates a user who can sign in with that role', function () {
        Volt::test('admin.users.form')
            ->set('name', 'Shirin Akter')->set('email', 'shirin@clinic.test')->set('phone', '01711000777')
            ->set('password', 'Front-desk-2026')->set('password_confirmation', 'Front-desk-2026')
            ->set('roles', [RoleName::Receptionist->value])->call('save')->assertHasNoErrors();

        $shirin = User::query()->where('email', 'shirin@clinic.test')->sole();
        expect($shirin->hasRole(RoleName::Receptionist->value))->toBeTrue();

        auth()->logout();
        Volt::test('auth.login')->set('email', 'shirin@clinic.test')->set('password', 'Front-desk-2026')->call('login')->assertHasNoErrors();
        // P2-a: first her own password, then the app.
        $this->get(route('appointments.queue'))->assertRedirect(route('settings.password'));
        Volt::test('settings.password')->set('current_password', 'Front-desk-2026')->set('password', 'shirin-own-2026')->set('password_confirmation', 'shirin-own-2026')
            ->call('updatePassword')->assertHasNoErrors();
        $this->get(route('appointments.queue'))->assertOk();
    });

    it('2.3 refuses an email that is already used', function () {
        Volt::test('admin.users.form')
            ->set('name', 'Copy')->set('email', 'manager@clinic.test')->set('password', 'Some-pass-2026')->set('password_confirmation', 'Some-pass-2026')
            ->set('roles', [RoleName::Receptionist->value])->call('save')->assertHasErrors('email');
    });

    it('2.5–2.6 changes and combines roles', function () {
        $user = User::query()->where('email', 'receptionist@clinic.test')->sole();

        Volt::test('admin.users.form', ['user' => $user])->set('roles', [RoleName::Receptionist->value, RoleName::Accountant->value])->call('save')->assertHasNoErrors();

        $user->refresh();
        expect($user->hasRole(RoleName::Accountant->value))->toBeTrue();
        $this->actingAs($user)->get(route('closing.periods'))->assertOk();   // an accountant page
        $this->get(route('appointments.queue'))->assertOk();                 // still a receptionist
    });

    it('2.7 deactivates and reactivates an account', function () {
        $doctor = User::query()->where('email', 'doctor@clinic.test')->sole();

        Volt::test('admin.users.index')->call('setActive', $doctor->id, false);
        expect($doctor->fresh()->is_active)->toBeFalse();

        Volt::test('admin.users.index')->set('status', 'inactive')->assertSee('doctor@clinic.test');
        Volt::test('admin.users.index')->call('setActive', $doctor->id, true);
        expect($doctor->fresh()->is_active)->toBeTrue();
    });

    it('2.8 can\'t deactivate itself or drop its own admin role', function () {
        Volt::test('admin.users.index')->call('setActive', $this->admin->id, false);
        expect($this->admin->fresh()->is_active)->toBeTrue();

        Volt::test('admin.users.form', ['user' => $this->admin])->set('roles', [RoleName::Owner->value])->call('save');
        expect($this->admin->fresh()->hasRole(RoleName::SystemAdmin->value))->toBeTrue();
    });
});

describe('2.B roles and permissions', function () {
    it('2.9 lists the eight roles with their people', function () {
        $page = $this->get(route('admin.roles.index'))->assertOk();
        foreach (RoleName::cases() as $role) {
            $page->assertSee($role->label());
        }
    });

    it('2.10–2.11 takes a permission away and gives it back, and the receptionist feels it', function () {
        $role = Role::findByName(RoleName::Receptionist->value);
        $without = array_values(array_diff($role->permissions->pluck('name')->all(), ['appointments.create']));

        Volt::test('admin.roles.edit', ['role' => $role])->set('selected', $without)->set('reason', 'Testing: no booking for reception')->call('save')->assertHasNoErrors();
        expect(User::query()->where('email', 'receptionist@clinic.test')->sole()->fresh()->can('appointments.create'))->toBeFalse();

        Volt::test('admin.roles.edit', ['role' => $role->fresh()])->call('resetToTemplate')->set('reason', 'Back to the standard set')->call('save');
        expect(User::query()->where('email', 'receptionist@clinic.test')->sole()->fresh()->can('appointments.create'))->toBeTrue();
    });

    it('2.12 keeps user and role management on the administrator role', function () {
        $role = Role::findByName(RoleName::SystemAdmin->value);

        Volt::test('admin.roles.edit', ['role' => $role])->set('selected', ['settings.view'])->set('reason', 'Trying to lock myself out')->call('save');

        expect($this->admin->fresh()->can('users.manage'))->toBeTrue()->and($this->admin->fresh()->can('roles.manage'))->toBeTrue();
    });

    it('2.13 records every permission change in the audit history', function () {
        $role = Role::findByName(RoleName::LabCoordinator->value);
        $before = Activity::query()->count();

        Volt::test('admin.roles.edit', ['role' => $role])->set('selected', [...$role->permissions->pluck('name')->all(), 'reports.stock'])->set('reason', 'Lab needs stock report')->call('save');

        expect(Activity::query()->count())->toBeGreaterThan($before);
        $this->get(route('admin.audit.index'))->assertOk()->assertSee('Lab needs stock report');
    });
});

describe('2.C clinic settings', function () {
    it('2.14 changes the clinic profile, which prints on bills', function () {
        Volt::test('admin.settings.index')->set('form.clinic__name', 'Smile Care Dental')->set('form.clinic__phone', '01711000999')->call('save')->assertHasNoErrors();

        expect(setting('clinic.name'))->toBe('Smile Care Dental');
        $this->actingAs(User::query()->where('email', 'manager@clinic.test')->sole());
        $this->get(route('billing.invoice.print', Invoice::query()->whereNotNull('invoice_no')->first()))->assertOk()->assertSee('Smile Care Dental');
    });

    it('2.15 refuses values outside their limits', function () {
        Volt::test('admin.settings.index')->set('form.security__idle_timeout_minutes', '2')->call('save')->assertHasErrors('form.security__idle_timeout_minutes');
    });

    it('2.15 keeps doctor-settlement settings off this screen', function () {
        $this->get(route('admin.settings.index'))->assertOk()->assertDontSee('Settlement period')->assertDontSee('bKash charge');
    });
});

describe('2.D audit history', function () {
    it('2.16 shows who changed what, with filters', function () {
        $this->get(route('admin.audit.index'))->assertOk();
        Volt::test('admin.audit.index')->set('user', (string) $this->admin->id)->assertOk();
        Volt::test('admin.audit.index')->set('from', today()->subDays(7)->toDateString())->set('to', today()->toDateString())->assertOk();
    });

    it('2.17 hides clinical and money history from the administrator', function () {
        $visible = AuditLogAccess::scope(Activity::query(), $this->admin)->distinct()->pluck('log_name')->all();

        expect($visible)->not->toBeEmpty()
            ->and(array_intersect($visible, ['patients', 'visits', 'treatments', 'prescriptions', 'invoices', 'receipts', 'payment_vouchers', 'payees', 'settlements', 'opening_balances']))->toBe([]);

        // The page itself shows only what the scope allows.
        Volt::test('admin.audit.index')->set('log', 'payment_vouchers')->assertSee('No audit entries match these filters.');
    });
});

it('2.18 keeps the administrator out of patients, bills and expenses', function () {
    $this->get(route('patients.index'))->assertForbidden();
    $this->get(route('billing.invoices'))->assertForbidden();
    $this->get(route('expenses.vouchers'))->assertForbidden();
    $this->get(route('settlements.statements'))->assertForbidden();
});
