<?php

use App\Actions\Appointments\CheckInAppointment;
use App\Actions\Appointments\StartTreatment;
use App\Actions\Inventory\StockMovements;
use App\Enums\AppointmentStatus;
use App\Enums\RoleName;
use App\Models\Appointment;
use App\Models\InventoryItem;
use App\Models\Payee;
use App\Models\Purchase;
use App\Models\StockBatch;
use App\Models\User;
use App\Models\Visit;
use Database\Seeders\DevUsersSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Tests\TestCase;

/*
 * Test plan, phase 11 (docs/testing/test-plan.md): inventory staff keep the stock — items,
 * receiving, using (oldest expiry first), adjusting, writing off expired batches,
 * purchases with their draft voucher, a stock count, alerts and the stock report.
 * On the QA database, rolled back.
 */
uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    expect(config('database.connections.mysql.database'))->toBe('dental_clinic_qa', 'Run the walkthrough on the QA database (see Phase01CommonTest).');
    $this->travelTo(Carbon::parse('saturday')->setTime(17, 40));
    $this->staff = User::query()->where('email', DevUsersSeeder::emailFor(RoleName::InventoryStaff))->firstOrFail();
    $this->actingAs($this->staff);
});

function p11Item(bool $tracksExpiry = true): InventoryItem
{
    Volt::test('inventory.items')->call('create')
        ->set('form.sku', $tracksExpiry ? 'LA-ART' : 'GL-LXF')->set('form.name', $tracksExpiry ? 'Articaine 4% cartridge' : 'Latex-free gloves (L)')
        ->set('form.category', $tracksExpiry ? 'anaesthetic' : 'ppe')->set('form.unit', $tracksExpiry ? 'cartridge' : 'box')
        ->set('form.reorder_level', '10')->set('form.track_expiry', $tracksExpiry)->call('save')->assertHasNoErrors();

    return InventoryItem::query()->where('sku', $tracksExpiry ? 'LA-ART' : 'GL-LXF')->sole();
}

function p11Receive(InventoryItem $item, string $qty, ?string $expiry, string $batch): void
{
    Volt::test('inventory.items')->call('openStock', $item->id, 'receive')
        ->set('move.qty', $qty)->set('move.unit_cost', '45')->set('move.batch_no', $batch)->set('move.expiry_on', (string) $expiry)
        ->call('record')->assertHasNoErrors();
}

it('11.1 lists items with quantity, unit and reorder level, marking low stock', function () {
    $low = InventoryItem::query()->active()->low()->first();

    $c = Volt::test('inventory.items')->assertOk();
    $all = InventoryItem::query()->active()->orderBy('name')->first();
    $c->assertSee($all->name)->assertSee($all->unit);
    if ($low) {
        Volt::test('inventory.items')->set('lowOnly', true)->assertSee($low->name);
    }
});

it('11.2–11.3 adds an item and receives stock; an expiry is needed when the item tracks it', function () {
    $item = p11Item();

    Volt::test('inventory.items')->call('openStock', $item->id, 'receive')->set('move.qty', '50')->set('move.expiry_on', '')->call('record')->assertHasErrors('move.expiry_on');
    p11Receive($item, '50', today()->addMonths(10)->toDateString(), 'B-2027-A');

    expect((float) $item->fresh()->qty_on_hand)->toBe(50.0)
        ->and(StockBatch::query()->where('inventory_item_id', $item->id)->sole()->batch_no)->toBe('B-2027-A');
});

it('11.4 uses the batch that expires first, and never more than is in stock', function () {
    $item = p11Item();
    p11Receive($item, '20', today()->addMonths(12)->toDateString(), 'LATE');
    p11Receive($item, '20', today()->addMonths(3)->toDateString(), 'EARLY');

    Volt::test('inventory.items')->call('openStock', $item->id, 'use')->set('move.qty', '5')->set('move.reason', 'Surgery room')->call('record')->assertHasNoErrors();
    expect((float) StockBatch::query()->where('batch_no', 'EARLY')->sole()->qty_on_hand)->toBe(15.0)
        ->and((float) StockBatch::query()->where('batch_no', 'LATE')->sole()->qty_on_hand)->toBe(20.0);

    Volt::test('inventory.items')->call('openStock', $item->id, 'use')->set('move.qty', '500')->call('record')->assertHasErrors();
    expect((float) $item->fresh()->qty_on_hand)->toBe(35.0);
});

it('11.5 adjusts with a reason and writes off an expired batch', function () {
    $item = p11Item(false);
    p11Receive($item, '10', null, 'G1');

    Volt::test('inventory.items')->call('openStock', $item->id, 'adjust')->set('move.qty', '-2')->set('move.reason', '')->call('record')->assertHasErrors()
        ->set('move.qty', '-2')->set('move.reason', 'Torn boxes')->call('record')->assertHasNoErrors();
    expect((float) $item->fresh()->qty_on_hand)->toBe(8.0);

    $art = p11Item();
    p11Receive($art, '6', today()->addDays(20)->toDateString(), 'OLD');
    $this->travel(30)->days();
    $batch = StockBatch::query()->where('batch_no', 'OLD')->sole();
    Volt::test('inventory.alerts')->assertSee($art->name)->call('writeOff', $batch->id)->assertHasNoErrors();
    expect((float) $batch->fresh()->qty_on_hand)->toBe(0.0)->and((float) $art->fresh()->qty_on_hand)->toBe(0.0);
});

it('11.6 records a purchase: stock in, a PO number and a draft voucher; the same bill twice is refused', function () {
    $item = p11Item(false);

    $c = Volt::test('inventory.purchases')->call('create')->set('newSupplier', 'Medi Supply House')->call('addSupplier')
        ->set('form.supplier_bill_no', 'MSH-4471')
        ->set('lines', [
            ['item_id' => (string) $item->id, 'qty' => '12', 'unit_cost' => '650', 'batch_no' => '', 'expiry_on' => ''],
            ['item_id' => (string) InventoryItem::query()->where('track_expiry', false)->whereKeyNot($item->id)->value('id'), 'qty' => '3', 'unit_cost' => '200', 'batch_no' => '', 'expiry_on' => ''],
        ])->call('save')->assertHasNoErrors()->assertSee('waiting for approval');

    $p = Purchase::query()->where('supplier_bill_no', 'MSH-4471')->sole();
    expect($p->purchase_no)->toStartWith('PO')->and($p->voucher->status->value)->toBe('draft')
        ->and($p->voucher->amount)->toBe('8400.00')
        ->and((float) $item->fresh()->qty_on_hand)->toBe(12.0);

    Volt::test('inventory.purchases')->call('create')->set('form.payee_id', (string) Payee::query()->where('name', 'Medi Supply House')->value('id'))
        ->set('form.supplier_bill_no', 'MSH-4471')->set('lines', [['item_id' => (string) $item->id, 'qty' => '1', 'unit_cost' => '650', 'batch_no' => '', 'expiry_on' => '']])
        ->call('save')->assertHasErrors();
});

it('11.7 adjusts every difference from a stock count at once', function () {
    $items = InventoryItem::query()->active()->where('qty_on_hand', '>=', 5)->limit(2)->get();
    $counted = [$items[0]->id => (string) ((float) $items[0]->qty_on_hand - 1), $items[1]->id => (string) ((float) $items[1]->qty_on_hand + 2)];

    Volt::test('inventory.count')->set('counted', $counted)->call('save')->assertHasNoErrors()->assertSet('result', fn ($r) => count($r) === 2);

    expect((float) $items[0]->fresh()->qty_on_hand)->toBe((float) $items[0]->qty_on_hand - 1)
        ->and((float) $items[1]->fresh()->qty_on_hand)->toBe((float) $items[1]->qty_on_hand + 2);
});

it('11.8 alerts on low stock, soon-to-expire and expired batches', function () {
    $item = p11Item();
    p11Receive($item, '4', today()->addDays(10)->toDateString(), 'SOON');

    Volt::test('inventory.alerts')->assertSee($item->name)->assertOk();
    $this->get(route('inventory.alerts'))->assertOk();
});

it('11.9–11.10 shows the stock report, with what doctors used on visits', function () {
    $item = InventoryItem::query()->active()->where('qty_on_hand', '>=', 2)->firstOrFail();
    $doctor = User::query()->where('email', DevUsersSeeder::emailFor(RoleName::Doctor))->firstOrFail();
    $a = Appointment::onDate(today())->where('status', AppointmentStatus::Confirmed)->whereNotNull('patient_id')
        ->whereHas('doctor.staff', fn ($q) => $q->where('user_id', $doctor->id))->orderBy('starts_at')->firstOrFail();
    app(CheckInAppointment::class)->handle($a);
    $this->actingAs($doctor);
    app(StartTreatment::class)->handle($a);
    app(StockMovements::class)->useOnVisit(Visit::query()->where('appointment_id', $a->id)->sole(), $item, '2');
    $this->actingAs($this->staff);

    $this->get(route('reports.stock'))->assertOk()->assertSee($item->name)->assertSee('on visits');
});

it('11.11 cannot open patients, bills or other expenses', function () {
    foreach (['patients.index', 'billing.invoices', 'expenses.index', 'expenses.vouchers', 'appointments.calendar'] as $route) {
        $this->get(route($route))->assertForbidden();
    }
});
