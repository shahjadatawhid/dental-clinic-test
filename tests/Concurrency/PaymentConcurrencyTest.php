<?php

/*
 * Four desks take 1,000 from the same patient at the same moment, against one 3,000 bill:
 * the bill must end up exactly paid (never over-allocated), each receipt has its own RV
 * number, and the money beyond the bill stays as credit. No RefreshDatabase (see
 * DoubleBookingTest): the test removes what it made.
 */

use App\Actions\Billing\InvoiceDrafts;
use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Patient;
use App\Models\PaymentAllocation;
use App\Models\Receipt;
use App\Models\ReceiptMethod;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\Process;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    $this->artisan('migrate')->assertSuccessful();
    $this->artisan('app:sync-sequences')->assertSuccessful();
    $this->activityBefore = (int) Activity::max('id');

    $this->patient = Patient::factory()->create();
    $drafts = app(InvoiceDrafts::class);
    $invoice = $drafts->standalone($this->patient);
    $drafts->addItem($invoice, ['description' => 'Root canal', 'unit_price' => '3000']);
    $this->invoice = $drafts->issue($invoice);
});

afterEach(function () {
    $receipts = Receipt::where('patient_id', $this->patient->id)->pluck('id');
    PaymentAllocation::whereIn('receipt_id', $receipts)->delete();
    ReceiptMethod::whereIn('receipt_id', $receipts)->delete();
    Receipt::whereIn('id', $receipts)->delete();
    InvoiceItem::where('invoice_id', $this->invoice->id)->delete();
    Invoice::whereKey($this->invoice->id)->delete();
    $this->patient->delete();
    Activity::where('id', '>', $this->activityBefore)->delete();
});

it('never pays a bill twice when four desks take money at once', function () {
    $env = [
        'APP_ENV' => 'testing',
        'DB_CONNECTION' => config('database.default'),
        'DB_DATABASE' => config('database.connections.'.config('database.default').'.database'),
    ];
    $goAt = (string) (microtime(true) + 3);

    $results = Process::pool(function (Pool $pool) use ($env, $goAt) {
        foreach (range(1, 4) as $i) {
            $pool->path(base_path())->env($env)->timeout(120)
                ->command([PHP_BINARY, 'tests/Support/payment-worker.php', (string) $this->patient->id, '1000', $goAt]);
        }
    })->start()->wait();

    $numbers = collect($results->collect())->map(function ($r) {
        expect($r->successful())->toBeTrue($r->errorOutput());

        return trim($r->output());
    });

    $invoice = $this->invoice->fresh();
    $allocated = PaymentAllocation::where('invoice_id', $invoice->id)->pluck('amount')->map(fn ($a) => (float) $a)->sum();

    expect($numbers->unique())->toHaveCount(4)
        ->and($allocated)->toEqual(3000.0)
        ->and($invoice->paid_total)->toBe('3000.00')
        ->and($invoice->balance)->toBe('0.00')
        ->and($invoice->status)->toBe(InvoiceStatus::Paid)
        ->and(Receipt::where('patient_id', $this->patient->id)->count())->toBe(4);
})->group('concurrency');
