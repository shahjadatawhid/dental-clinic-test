<?php

use App\Actions\Expenses\PaymentVouchers;
use App\Actions\Inventory\Purchases;
use App\Actions\Inventory\SaveItem;
use App\Enums\PayeeType;
use App\Enums\PaymentVoucherStatus;
use App\Enums\RoleName;
use App\Enums\StockMovementType;
use App\Models\ExpenseCategory;
use App\Models\Payee;
use App\Models\Purchase;
use App\Models\StockMovement;
use App\Models\User;
use Database\Seeders\ExpenseCategorySeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;

beforeEach(function () {
    $this->artisan('app:sync-permissions');
    $this->seed(ExpenseCategorySeeder::class);
    $this->actingAs(User::factory()->withRole(RoleName::InventoryStaff)->create());
    $this->purchases = app(Purchases::class);
    $this->supplier = Payee::create(['name' => 'Dhaka Dental Supply', 'type' => PayeeType::Supplier->value, 'is_active' => true]);
    $this->gloves = app(SaveItem::class)->handle(null, ['name' => 'Nitrile gloves (M)', 'category' => 'ppe', 'unit' => 'box']);
    $this->lido = app(SaveItem::class)->handle(null, ['name' => 'Lidocaine 2% cartridge', 'category' => 'anaesthetic', 'unit' => 'cartridge', 'track_expiry' => true]);
});

function purchaseInput(array $extra = []): array
{
    return [
        'payee_id' => test()->supplier->id,
        'supplier_bill_no' => 'DDS-4410',
        'method' => 'cash',
        'lines' => [
            ['item_id' => test()->gloves->id, 'qty' => '10', 'unit_cost' => '450'],
            ['item_id' => test()->lido->id, 'qty' => '50', 'unit_cost' => '35.50', 'batch_no' => 'L-221', 'expiry_on' => today()->addMonths(9)->toDateString()],
            ['item_id' => '', 'qty' => ''],
        ],
        ...$extra,
    ];
}

it('receives every line into stock and writes a draft voucher for the total', function () {
    $p = $this->purchases->record(purchaseInput());

    expect($p->purchase_no)->toStartWith('PO-')
        ->and($p->total)->toBe('6275.00')
        ->and($p->items)->toHaveCount(2)
        ->and($p->items[1]->batch->batch_no)->toBe('L-221')
        ->and($p->items[1]->batch->unit_cost)->toBe('35.50')
        ->and($this->gloves->fresh()->qty_on_hand)->toBe('10.00')
        ->and($this->lido->fresh()->qty_on_hand)->toBe('50.00')
        ->and(StockMovement::where('purchase_id', $p->id)->where('type', StockMovementType::Receive->value)->count())->toBe(2)
        ->and($p->voucher->status)->toBe(PaymentVoucherStatus::Draft)
        ->and($p->voucher->amount)->toBe('6275.00')
        ->and($p->voucher->payee_id)->toBe($this->supplier->id)
        ->and($p->voucher->expense_category_id)->toBe(ExpenseCategory::forCode(ExpenseCategory::PURCHASE)->id)
        ->and($p->voucher->description)->toContain('DDS-4410');
});

it('saves nothing when one line is wrong', function () {
    $input = purchaseInput();
    $input['lines'][1]['expiry_on'] = '';

    expect(fn () => $this->purchases->record($input))->toThrow(ValidationException::class, 'enter the expiry date')
        ->and(Purchase::count())->toBe(0)
        ->and($this->gloves->fresh()->qty_on_hand)->toBe('0.00');

    try {
        $this->purchases->record($input);
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('lines.1.expiry_on');
    }
});

it('checks the supplier, the lines and the bill number', function () {
    expect(fn () => $this->purchases->record(purchaseInput(['payee_id' => ''])))->toThrow(ValidationException::class, 'Choose the supplier')
        ->and(fn () => $this->purchases->record(purchaseInput(['lines' => []])))->toThrow(ValidationException::class, 'at least one item')
        ->and(fn () => $this->purchases->record(purchaseInput(['lines' => [['item_id' => $this->gloves->id, 'qty' => '0', 'unit_cost' => '5']]])))->toThrow(ValidationException::class, 'above zero')
        ->and(fn () => $this->purchases->record(purchaseInput(['lines' => [['item_id' => $this->gloves->id, 'qty' => '2', 'unit_cost' => '']]])))->toThrow(ValidationException::class, 'price per box')
        ->and(fn () => $this->purchases->record(purchaseInput(['method' => 'barter'])))->toThrow(ValidationException::class, 'how the supplier')
        ->and(fn () => $this->purchases->record(purchaseInput(['purchased_on' => today()->addDay()->toDateString()])))->toThrow(ValidationException::class, 'future');

    $this->purchases->record(purchaseInput());
    expect(fn () => $this->purchases->record(purchaseInput()))->toThrow(ValidationException::class, 'Bill DDS-4410 from Dhaka Dental Supply is already entered');
});

it('writes a new voucher once the old one is voided, not before', function () {
    $p = $this->purchases->record(purchaseInput());

    expect(fn () => $this->purchases->writeVoucher($p, 'bkash'))->toThrow(ValidationException::class, 'already has voucher');

    $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());
    app(PaymentVouchers::class)->void($p->voucher, 'Supplier wants bKash');
    $this->actingAs(User::factory()->withRole(RoleName::InventoryStaff)->create());

    $pv = $this->purchases->writeVoucher($p->fresh(), 'bkash');
    expect($pv->method->value)->toBe('bkash')
        ->and($p->fresh()->payment_voucher_id)->toBe($pv->id)
        ->and($this->gloves->fresh()->qty_on_hand)->toBe('10.00');
});

it('is recorded by inventory staff only', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

    expect(fn () => $this->purchases->record(purchaseInput()))->toThrow(AuthorizationException::class);
});

describe('the purchases page', function () {
    it('enters a purchase with a new supplier', function () {
        Volt::test('inventory.purchases')
            ->call('create')
            ->set('newSupplier', 'Chittagong Medicals')
            ->call('addSupplier')
            ->set('lines.0.item_id', (string) $this->gloves->id)
            ->set('lines.0.qty', '4')
            ->set('lines.0.unit_cost', '450')
            ->assertSee('1,800')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('stock received')
            ->assertSee('Chittagong Medicals')
            ->assertSee('Nitrile gloves (M)');

        expect(Payee::where('name', 'Chittagong Medicals')->first()->type)->toBe(PayeeType::Supplier)
            ->and($this->gloves->fresh()->qty_on_hand)->toBe('4.00');
    });

    it('shows line errors next to the line', function () {
        Volt::test('inventory.purchases')
            ->call('create')
            ->set('form.payee_id', (string) $this->supplier->id)
            ->set('lines.0.item_id', (string) $this->lido->id)
            ->set('lines.0.qty', '5')
            ->set('lines.0.unit_cost', '30')
            ->call('save')
            ->assertHasErrors('lines.0.expiry_on');
    });

    it('lets the manager look but not buy', function () {
        $this->purchases->record(purchaseInput());
        $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

        $this->get(route('inventory.purchases'))->assertOk()->assertSee('Dhaka Dental Supply')->assertDontSee('New purchase');

        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());
        $this->get(route('inventory.purchases'))->assertForbidden();
    });
});
