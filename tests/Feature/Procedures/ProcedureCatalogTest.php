<?php

use App\Actions\Procedures\SaveProcedure;
use App\Enums\ProcedureCategory;
use App\Enums\RoleName;
use App\Models\Procedure;
use App\Models\User;
use App\Support\Money;
use Database\Seeders\ProcedureSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;

beforeEach(function () {
    Carbon::setTestNow('2026-11-29 10:00');
    $this->artisan('app:sync-permissions');
    $this->actingAs($this->manager = User::factory()->withRole(RoleName::Manager)->create(['name' => 'Manager Mina']));
    $this->save = app(SaveProcedure::class);
});

afterEach(fn () => Carbon::setTestNow());

function rct(array $input = []): Procedure
{
    return test()->save->handle(null, [
        'code' => 'rct ant', 'name' => 'Root canal (front tooth)', 'category' => 'endodontic',
        'default_price' => '6,000', 'is_tooth_specific' => true, ...$input,
    ]);
}

describe('money', function () {
    it('reads amounts the way staff type them', function (?string $typed, ?string $stored) {
        expect(Money::normalize($typed))->toBe($stored);
    })->with([
        ['1500', '1500.00'], ['1,500', '1500.00'], [' 1500.5 ', '1500.50'], ['৳2000', '2000.00'],
        ['Tk 200', '200.00'], ['0', '0.00'], ['007', '7.00'], ['-50', '-50.00'], ['-0', '0.00'],
        ['abc', null], ['1.234', null], ['', null], [null, null],
    ]);

    it('shows taka with separators, hiding zero paisa', function () {
        expect(Money::format('1500.00'))->toBe('৳1,500')
            ->and(Money::format('1234567.50'))->toBe('৳1,234,567.50')
            ->and(Money::format('-200.00'))->toBe('-৳200')
            ->and(Money::format(null))->toBe('—');
    });
});

describe('saving procedures', function () {
    it('adds a procedure with its first price in the history', function () {
        $p = rct();

        expect($p->code)->toBe('RCT-ANT')
            ->and($p->default_price)->toBe('6000.00')
            ->and($p->category)->toBe(ProcedureCategory::Endodontic)
            ->and($p->is_tooth_specific)->toBeTrue()
            ->and($p->prices()->sole()->price)->toBe('6000.00')
            ->and($p->prices()->sole()->created_by)->toBe($this->manager->id);
    });

    it('needs a reason to change the price and keeps the old one', function () {
        $p = rct();

        expect(fn () => $this->save->handle($p, [...$p->toArray(), 'category' => 'endodontic', 'default_price' => '6500']))
            ->toThrow(ValidationException::class, 'Say why the price changes');

        Carbon::setTestNow('2026-12-15 10:00');
        $this->save->handle($p, [...$p->toArray(), 'category' => 'endodontic', 'default_price' => '6500', 'price_reason' => 'New material cost']);

        expect($p->fresh()->default_price)->toBe('6500.00')
            ->and($p->prices()->pluck('price')->all())->toBe(['6500.00', '6000.00'])
            ->and($p->fresh()->priceOn(Carbon::parse('2026-12-01')))->toBe('6000.00')
            ->and($p->fresh()->priceOn(Carbon::parse('2026-12-20')))->toBe('6500.00');
    });

    it('edits other details without touching the price history', function () {
        $p = rct();

        $this->save->handle($p, [...$p->toArray(), 'category' => 'endodontic', 'name' => 'RCT anterior', 'default_price' => '6000']);

        expect($p->fresh()->name)->toBe('RCT anterior')->and($p->prices()->count())->toBe(1);
    });

    it('rejects bad input', function (array $input, string $field) {
        try {
            rct($input);
            $this->fail('Expected a validation error');
        } catch (ValidationException $e) {
            expect($e->errors())->toHaveKey($field);
        }
    })->with([
        'no price' => [['default_price' => ''], 'default_price'],
        'not a price' => [['default_price' => 'free'], 'default_price'],
        'negative' => [['default_price' => '-10'], 'default_price'],
        'odd code' => [['code' => 'RCT/1'], 'code'],
        'unknown category' => [['category' => 'magic'], 'category'],
    ]);

    it('keeps codes unique', function () {
        rct();

        expect(fn () => rct(['name' => 'Another']))->toThrow(ValidationException::class);
    });

    it('cannot delete a procedure that has a price history', function () {
        rct()->delete();
    })->throws(QueryException::class);
});

describe('the catalog page', function () {
    it('lists, searches and filters procedures', function () {
        $this->seed(ProcedureSeeder::class);

        Volt::test('procedures.index')
            ->assertSee('Root canal (back tooth)')->assertSee('৳9,000')
            ->set('search', 'extraction')->assertSee('Extraction (simple)')->assertDontSee('Root canal')
            ->set('search', '')->set('category', 'orthodontic')->assertSee('Braces adjustment')->assertDontSee('Scaling');
    });

    it('lets a manager add, re-price with a reason, and see the history', function () {
        $page = Volt::test('procedures.index')
            ->call('create')
            ->set('form.code', 'IMPLANT')->set('form.name', 'Dental implant')->set('form.category', 'surgery')->set('form.default_price', '45,000')
            ->call('save')->assertHasNoErrors()->assertSee('Dental implant saved.');

        $p = Procedure::where('code', 'IMPLANT')->sole();
        $page->call('edit', $p->id)
            ->set('form.default_price', '50000')
            ->assertSee('Why is the price changing?')
            ->call('save')->assertHasErrors('form.price_reason')
            ->set('form.price_reason', 'Supplier price up')
            ->call('save')->assertHasNoErrors()
            ->call('showHistory', $p->id)
            ->tap(function ($c) {
                $history = substr($c->html(), strpos($c->html(), "fluxModal('price-history'"));
                $at = fn (string $text) => strpos($history, $text);

                expect($at('৳50,000'))->toBeLessThan($at('Supplier price up'))
                    ->and($at('Supplier price up'))->toBeLessThan($at('৳45,000'))
                    ->and($at('৳45,000'))->toBeLessThan($at('Added to catalog'))
                    ->and($history)->toContain('Manager Mina');
            });
    });

    it('shows reception the catalog read-only', function () {
        $this->seed(ProcedureSeeder::class);
        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

        Volt::test('procedures.index')->assertSee('Consultation')->assertDontSee(__('Add procedure'))
            ->call('create')->assertForbidden();
    });

    it('is not for roles without the catalog', function () {
        $this->actingAs(User::factory()->withRole(RoleName::InventoryStaff)->create());

        $this->get(route('procedures.index'))->assertForbidden();
    });
});

it('seeds a demo catalog once, never in production', function () {
    $this->seed(ProcedureSeeder::class);
    $this->seed(ProcedureSeeder::class);

    expect(Procedure::count())->toBe(count(ProcedureSeeder::CATALOG));
});
