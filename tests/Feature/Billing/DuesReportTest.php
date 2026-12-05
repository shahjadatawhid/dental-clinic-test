<?php

use App\Actions\Billing\InvoiceDrafts;
use App\Actions\Billing\OpeningBalances;
use App\Actions\Billing\RecordPayment;
use App\Enums\RoleName;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\User;
use App\Services\DuesReport;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

// Today is 3 Dec 2026.
beforeEach(function () {
    Carbon::setTestNow('2026-12-03 11:00');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());
    $this->report = app(DuesReport::class);

    $this->nusrat = Patient::factory()->create(['full_name' => 'Nusrat Jahan', 'phone' => '01711000111']);
    $this->kamal = Patient::factory()->create(['full_name' => 'Kamal Uddin', 'phone' => '01811000222']);
    $this->paid = Patient::factory()->create(['full_name' => 'Paid Up']);

    duesBill($this->nusrat, '1000', '2026-11-25');   // 8 days
    duesBill($this->nusrat, '2000', '2026-10-20');   // 44 days
    duesBill($this->kamal, '500', '2026-09-20');     // 74 days
    app(OpeningBalances::class)->record($this->kamal, ['amount' => '3000', 'as_of' => '2025-06-30']); // over 90
    duesBill($this->paid, '800', '2026-11-01');
    duesPay($this->paid, '800');
});

afterEach(fn () => Carbon::setTestNow());

function duesBill(Patient $patient, string $amount, string $date): Invoice
{
    $drafts = app(InvoiceDrafts::class);
    $invoice = $drafts->standalone($patient);
    $invoice->forceFill(['invoice_date' => $date])->save();
    $drafts->addItem($invoice, ['description' => 'Treatment', 'unit_price' => $amount]);

    return $drafts->issue($invoice);
}

function duesPay(Patient $patient, string $amount, bool $advance = false): void
{
    app(RecordPayment::class)->handle($patient, ['methods' => [['method' => 'cash', 'amount' => $amount]], 'as_advance' => $advance]);
}

it('puts each unpaid bill in its age bucket, per patient, largest due first', function () {
    $r = $this->report->asOf(today());

    expect(collect($r['rows'])->map(fn ($row) => [$row['patient']->full_name, $row['due'], $row['buckets']])->all())->toBe([
        ['Kamal Uddin', '3500.00', ['d30' => '0.00', 'd60' => '0.00', 'd90' => '500.00', 'older' => '3000.00']],
        ['Nusrat Jahan', '3000.00', ['d30' => '1000.00', 'd60' => '2000.00', 'd90' => '0.00', 'older' => '0.00']],
    ])
        ->and($r['totals'])->toBe(['d30' => '1000.00', 'd60' => '2000.00', 'd90' => '500.00', 'older' => '3000.00'])
        ->and($r['total'])->toBe('6500.00')
        ->and($r['patients'])->toBe(2);
});

it('counts only what is still due on part-paid bills', function () {
    duesPay($this->nusrat, '2500'); // oldest first: the 2,000 bill, then 500 of the 1,000

    $row = collect($this->report->asOf(today())['rows'])->firstWhere('patient.id', $this->nusrat->id);
    expect($row['due'])->toBe('500.00')
        ->and($row['buckets']['d30'])->toBe('500.00')
        ->and($row['last_paid']->toDateString())->toBe('2026-12-03');
});

it('shows an advance beside the due without taking it off', function () {
    duesPay($this->nusrat, '700', advance: true);

    $row = collect($this->report->asOf(today())['rows'])->firstWhere('patient.id', $this->nusrat->id);
    expect($row['due'])->toBe('3000.00')->and($row['credit'])->toBe('700.00');
});

it('filters by how long they have owed, by name or phone, and sorts by age', function () {
    expect(collect($this->report->asOf(today(), minAge: 61)['rows'])->pluck('patient.full_name')->all())->toBe(['Kamal Uddin'])
        ->and(collect($this->report->asOf(today(), search: 'nusr')['rows'])->pluck('patient.full_name')->all())->toBe(['Nusrat Jahan'])
        ->and(collect($this->report->asOf(today(), search: '1811000')['rows'])->pluck('patient.full_name')->all())->toBe(['Kamal Uddin'])
        ->and(collect($this->report->asOf(today(), sort: 'oldest')['rows'])->pluck('patient.full_name')->all())->toBe(['Kamal Uddin', 'Nusrat Jahan']);
});

it('puts the bucket edges in the right place', function () {
    expect(DuesReport::bucketFor(0))->toBe('d30')
        ->and(DuesReport::bucketFor(30))->toBe('d30')
        ->and(DuesReport::bucketFor(31))->toBe('d60')
        ->and(DuesReport::bucketFor(60))->toBe('d60')
        ->and(DuesReport::bucketFor(61))->toBe('d90')
        ->and(DuesReport::bucketFor(90))->toBe('d90')
        ->and(DuesReport::bucketFor(91))->toBe('older');
});

describe('the dues page', function () {
    it('lists who owes with totals and filters', function () {
        Volt::test('billing.dues')
            ->assertSeeInOrder(['Total due', '৳6,500', '0–30 days', '৳1,000', 'Over 90 days', '৳3,000'])
            ->assertSeeInOrder(['Kamal Uddin', '01811000222', 'Nusrat Jahan'])
            ->assertDontSee('Paid Up')
            ->set('minAge', 61)->assertDontSee('Nusrat Jahan')
            ->set('minAge', 0)->set('search', 'zzz')->assertSee('Nobody owes anything.');
    });

    it('marks how much of a due came from the old records', function () {
        $rows = collect($this->report->asOf(today())['rows'])->keyBy(fn ($r) => $r['patient']->full_name);
        expect($rows['Kamal Uddin']['opening'])->toBe('3000.00')->and($rows['Nusrat Jahan']['opening'])->toBe('0.00');

        Volt::test('billing.dues')->assertSeeInOrder(['Kamal Uddin', '৳3,500', '৳3,000 from old records', 'Nusrat Jahan'])
            ->assertSee('from old records', false);
    });

    it('opens the payment form for a patient', function () {
        Volt::test('billing.dues')->assertSee('Take payment');
    });

    it('exports a CSV and logs the export', function () {
        $response = $this->get(route('billing.dues.export'))->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $csv = $response->streamedContent();

        expect($csv)->toContain('Kamal Uddin')->toContain('3500.00')->toContain('TOTAL')
            ->and(Activity::where('event', 'exported')->where('description', 'Dues list exported')->exists())->toBeTrue();
    });

    it('is for those who see bills; the export needs the export permission', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());
        $this->get(route('billing.dues'))->assertOk();
        $this->get(route('billing.dues.export'))->assertForbidden();

        $this->actingAs(User::factory()->withRole(RoleName::Doctor)->create());
        $this->get(route('billing.dues'))->assertForbidden();
    });
});
