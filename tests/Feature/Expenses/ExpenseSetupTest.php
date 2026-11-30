<?php

use App\Actions\Expenses\ExpenseSetup;
use App\Enums\PayeeType;
use App\Enums\RoleName;
use App\Models\ExpenseCategory;
use App\Models\User;
use Database\Seeders\ExpenseCategorySeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;

beforeEach(function () {
    $this->artisan('app:sync-permissions');
    $this->seed(ExpenseCategorySeeder::class);
    $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());
    $this->setup = app(ExpenseSetup::class);
});

describe('the starting categories', function () {
    it('includes the system categories other modules file vouchers under', function () {
        foreach ([ExpenseCategory::REFUND, ExpenseCategory::SETTLEMENT, ExpenseCategory::LAB, ExpenseCategory::PURCHASE] as $code) {
            expect(ExpenseCategory::forCode($code))->not->toBeNull();
        }
        expect(ExpenseCategory::query()->where('name', 'Electricity')->sole()->fullName())->toBe('Utilities › Electricity');
    });

    it('can run again without duplicating or undoing changes', function () {
        $this->setup->saveCategory(ExpenseCategory::forCode(ExpenseCategory::REFUND), ['name' => 'Patient refunds']);
        $count = ExpenseCategory::count();

        $this->seed(ExpenseCategorySeeder::class);

        expect(ExpenseCategory::count())->toBe($count)
            ->and(ExpenseCategory::forCode(ExpenseCategory::REFUND)->name)->toBe('Patient refunds');
    });
});

describe('categories', function () {
    it('adds main and sub-categories, unique where they sit', function () {
        $main = $this->setup->saveCategory(null, ['name' => 'Marketing']);
        $sub = $this->setup->saveCategory(null, ['name' => 'Facebook ads', 'parent_id' => $main->id]);

        expect($sub->fullName())->toBe('Marketing › Facebook ads')
            ->and(fn () => $this->setup->saveCategory(null, ['name' => 'Marketing']))->toThrow(ValidationException::class, 'already a category')
            ->and($this->setup->saveCategory(null, ['name' => 'Electricity'])->parent_id)->toBeNull(); // same name, different place
    });

    it('goes only two levels deep', function () {
        $water = ExpenseCategory::where('name', 'Water')->sole();
        $utilities = ExpenseCategory::where('name', 'Utilities')->sole();

        expect(fn () => $this->setup->saveCategory(null, ['name' => 'Bottled', 'parent_id' => $water->id]))->toThrow(ValidationException::class, 'one level deep')
            ->and(fn () => $this->setup->saveCategory($utilities, ['name' => 'Utilities', 'parent_id' => ExpenseCategory::where('name', 'Rent')->sole()->id]))->toThrow(ValidationException::class, 'sub-categories');
    });

    it('keeps system categories in use and at the top level', function () {
        $refund = ExpenseCategory::forCode(ExpenseCategory::REFUND);

        expect(fn () => $this->setup->saveCategory($refund, ['name' => $refund->name, 'is_active' => false]))->toThrow(ValidationException::class, 'stays in use');
    });

    it('switches a category off instead of deleting it', function () {
        $gas = ExpenseCategory::where('name', 'Gas')->sole();

        $this->setup->saveCategory($gas, ['name' => 'Gas', 'parent_id' => $gas->parent_id, 'is_active' => false]);

        expect($gas->fresh()->is_active)->toBeFalse()->and(ExpenseCategory::active()->where('name', 'Gas')->exists())->toBeFalse();
    });

    it('is managed by the manager or accountant only', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

        expect(fn () => $this->setup->saveCategory(null, ['name' => 'X']))->toThrow(AuthorizationException::class);
    });
});

describe('payees', function () {
    it('adds payees with a tidied phone, one per name and type', function () {
        $p = $this->setup->savePayee(null, ['name' => 'Smile Dental Lab', 'type' => 'lab', 'phone' => '+880 1711-222333']);

        expect($p->type)->toBe(PayeeType::Lab)
            ->and($p->phone)->toBe('01711222333')
            ->and(fn () => $this->setup->savePayee(null, ['name' => 'Smile Dental Lab', 'type' => 'lab']))->toThrow(ValidationException::class, 'already on the list')
            ->and($this->setup->savePayee(null, ['name' => 'Smile Dental Lab', 'type' => 'supplier'])->id)->not->toBe($p->id);
    });

    it('takes hotline numbers too', function () {
        expect($this->setup->savePayee(null, ['name' => 'DESCO', 'type' => 'utility', 'phone' => '16120'])->phone)->toBe('16120');
    });

    it('needs a name and a known type', function () {
        expect(fn () => $this->setup->savePayee(null, ['name' => '', 'type' => 'lab']))->toThrow(ValidationException::class)
            ->and(fn () => $this->setup->savePayee(null, ['name' => 'X', 'type' => 'friend']))->toThrow(ValidationException::class);
    });
});

describe('the setup screen', function () {
    it('shows categories with their sub-categories and adds one', function () {
        Volt::test('expenses.setup')
            ->assertSeeInOrder(['Rent', 'Utilities', 'Electricity', 'Water'])
            ->assertSee('used by the system')
            ->call('newCategory', ExpenseCategory::where('name', 'Utilities')->sole()->id)
            ->set('category.name', 'Generator fuel')
            ->call('saveCategory')
            ->assertHasNoErrors()
            ->assertSee('Generator fuel saved.');

        expect(ExpenseCategory::where('name', 'Generator fuel')->sole()->parent->name)->toBe('Utilities');
    });

    it('adds and filters payees', function () {
        Volt::test('expenses.setup')
            ->set('tab', 'payees')
            ->assertSee('No payees yet.')
            ->call('newPayee')
            ->set('payee.name', 'Smile Dental Lab')
            ->set('payee.type', 'lab')
            ->call('savePayee')
            ->assertHasNoErrors()
            ->assertSee('Smile Dental Lab')
            ->set('payeeType', 'utility')
            ->assertViewHas('payees', fn ($list) => $list->isEmpty());
    });

    it('shows errors in the forms', function () {
        Volt::test('expenses.setup')->call('newCategory')->call('saveCategory')->assertHasErrors('category.name');
    });

    it('is read-only for those who only see expenses, and closed to others', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Owner)->create());
        $this->get(route('expenses.setup'))->assertOk()->assertDontSee('Add category');

        $this->actingAs(User::factory()->withRole(RoleName::Doctor)->create());
        $this->get(route('expenses.setup'))->assertForbidden();
    });
});
