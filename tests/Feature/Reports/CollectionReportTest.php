<?php

use App\Actions\Billing\RecordPayment;
use App\Actions\Billing\VoidBilling;
use App\Enums\RoleName;
use App\Models\Patient;
use App\Models\User;
use App\Services\CollectionReport;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    Carbon::setTestNow('2026-11-30 20:00');
    $this->artisan('app:sync-sequences');
    $this->artisan('app:sync-permissions');
    $this->dipa = User::factory()->withRole(RoleName::Receptionist)->create(['name' => 'Desk Dipa']);
    $this->rumi = User::factory()->withRole(RoleName::Receptionist)->create(['name' => 'Desk Rumi']);
    $patient = Patient::factory()->create(['full_name' => 'নুসরাত জাহান', 'patient_code' => 'FD-11-26-000001']);

    $pay = function (User $by, string $date, array $methods) use ($patient) {
        $this->actingAs($by);

        return app(RecordPayment::class)->handle($patient, ['methods' => $methods, 'receipt_date' => $date]);
    };
    $pay($this->dipa, '2026-11-29', [['method' => 'cash', 'amount' => '1000'], ['method' => 'bkash', 'amount' => '500', 'reference' => 'T1']]);
    $pay($this->rumi, '2026-11-30', [['method' => 'cash', 'amount' => '2000']]);
    $void = $pay($this->rumi, '2026-11-30', [['method' => 'cash', 'amount' => '700']]);
    app(VoidBilling::class)->receipt($void, 'Entered twice');
    $pay($this->dipa, '2026-11-01', [['method' => 'card', 'amount' => '300', 'reference' => 'S1']]);
});

afterEach(fn () => Carbon::setTestNow());

it('totals each day and the range per method, leaving out voided receipts', function () {
    $r = app(CollectionReport::class)->between(Carbon::parse('2026-11-29'), Carbon::parse('2026-11-30'));

    expect($r['days'])->toBe([
        ['date' => '2026-11-29', 'by_method' => ['cash' => '1000.00', 'bkash' => '500.00', 'nagad' => '0.00', 'card' => '0.00', 'bank' => '0.00'], 'total' => '1500.00', 'receipts' => 1],
        ['date' => '2026-11-30', 'by_method' => ['cash' => '2000.00', 'bkash' => '0.00', 'nagad' => '0.00', 'card' => '0.00', 'bank' => '0.00'], 'total' => '2000.00', 'receipts' => 1],
    ])
        ->and($r['totals']['cash'])->toBe('3000.00')
        ->and($r['grand_total'])->toBe('3500.00')
        ->and($r['receipt_count'])->toBe(2);
});

it('can show one person\'s collection', function () {
    $r = app(CollectionReport::class)->between(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'), $this->dipa->id);

    expect($r['grand_total'])->toBe('1800.00')->and($r['receipt_count'])->toBe(2);
});

it('shows the report for this month by default', function () {
    $this->actingAs($this->dipa);

    Volt::test('reports.collection')
        ->assertSet('from', '2026-11-01')->assertSet('to', '2026-11-30')
        ->assertSee('৳3,800')->assertSee('3 receipts')
        ->assertSee('Sun 29 Nov 2026')
        ->set('by', $this->rumi->id)->assertSee('৳2,000')
        ->set('from', '2026-12-05')->assertSee('The end date is before the start date.');
});

it('exports the receipts as a spreadsheet Excel can open, and logs the export', function () {
    $manager = User::factory()->withRole(RoleName::Manager)->create();
    $this->actingAs($manager);

    $response = $this->get(route('reports.collection.export', ['from' => '2026-11-29', 'to' => '2026-11-30']));

    $response->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
    $csv = $response->streamedContent();
    expect($csv)->toStartWith("\xEF\xBB\xBF")
        ->and($csv)->toContain('RV-2026-000001')
        ->and($csv)->toContain('নুসরাত জাহান')
        ->and($csv)->not->toContain('RV-2026-000003') // voided
        ->and($csv)->toContain('TOTAL,3000.00,500.00,0.00,0.00,0.00,3500.00')
        ->and(Activity::where('event', 'exported')->sole()->properties['receipts'])->toBe(2);
});

it('lets reception see the report but not export it', function () {
    $this->actingAs($this->dipa);

    Volt::test('reports.collection')->assertDontSee(__('Export to Excel'));
    $this->get(route('reports.collection.export', ['from' => '2026-11-01', 'to' => '2026-11-30']))->assertForbidden();
});

it('is not for doctors', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Doctor)->create());

    $this->get(route('reports.collection'))->assertForbidden();
});
