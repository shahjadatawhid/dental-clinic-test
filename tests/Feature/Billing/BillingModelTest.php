<?php

use App\Authorization\AuditLogAccess;
use App\Enums\InvoiceItemStatus;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\ReceiptStatus;
use App\Enums\RoleName;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\PaymentAllocation;
use App\Models\Receipt;
use App\Models\ReceiptMethod;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Database\QueryException;

describe('enums', function () {
    it('knows which invoice states the patient owes', function () {
        expect(InvoiceStatus::owedValues())->toBe(['issued', 'partially_paid', 'paid', 'written_off'])
            ->and(InvoiceStatus::Draft->isOwed())->toBeFalse()
            ->and(InvoiceStatus::Void->isOwed())->toBeFalse()
            ->and(InvoiceStatus::Issued->label())->toBe('Unpaid');
    });

    it('asks for a reference for every method except cash', function () {
        expect(collect(PaymentMethod::cases())->reject->needsReference()->all())->toBe([PaymentMethod::Cash])
            ->and(PaymentMethod::Bkash->label())->toBe('bKash');
    });
});

describe('records', function () {
    it('starts an invoice as an unnumbered draft with zero totals', function () {
        $invoice = Invoice::factory()->create()->fresh();

        expect($invoice->status)->toBe(InvoiceStatus::Draft)
            ->and($invoice->isDraft())->toBeTrue()
            ->and($invoice->invoice_no)->toBeNull()
            ->and([$invoice->subtotal, $invoice->total, $invoice->paid_total, $invoice->balance])->toBe(['0.00', '0.00', '0.00', '0.00']);
    });

    it('links invoices, lines, receipts, methods and allocations', function () {
        $visit = Visit::factory()->create();
        $invoice = Invoice::factory()->for($visit->patient)->for($visit)->create();
        InvoiceItem::factory()->for($invoice)->count(2)->create();
        InvoiceItem::factory()->for($invoice)->create()->forceFill(['status' => InvoiceItemStatus::Void])->save();
        $receipt = Receipt::factory()->for($visit->patient)->create(['amount' => '1500']);
        ReceiptMethod::create(['receipt_id' => $receipt->id, 'method' => 'cash', 'amount' => '1000']);
        ReceiptMethod::create(['receipt_id' => $receipt->id, 'method' => 'bkash', 'amount' => '500', 'reference' => 'TRX123']);
        PaymentAllocation::create(['receipt_id' => $receipt->id, 'invoice_id' => $invoice->id, 'amount' => '1500']);

        expect($invoice->items)->toHaveCount(3)
            ->and($invoice->activeItems)->toHaveCount(2)
            ->and($receipt->methods->pluck('method')->all())->toBe([PaymentMethod::Cash, PaymentMethod::Bkash])
            ->and($receipt->fresh()->status)->toBe(ReceiptStatus::Issued)
            ->and($invoice->allocations->sole()->receipt->is($receipt))->toBeTrue()
            ->and($visit->patient->invoices)->toHaveCount(1)
            ->and($visit->patient->receipts)->toHaveCount(1)
            ->and($visit->invoices)->toHaveCount(1);
    });

    it('keeps invoice and receipt numbers unique', function (string $model) {
        $model === 'invoice'
            ? Invoice::factory()->count(2)->create()->each(fn ($i) => $i->forceFill(['invoice_no' => 'INV-2026-000001'])->save())
            : Receipt::factory()->count(2)->create(['voucher_no' => 'RV-2026-000001']);
    })->with(['invoice', 'receipt'])->throws(QueryException::class);

    it('allocates a receipt to an invoice only once', function () {
        $invoice = Invoice::factory()->create();
        $receipt = Receipt::factory()->for($invoice->patient)->create();
        PaymentAllocation::create(['receipt_id' => $receipt->id, 'invoice_id' => $invoice->id, 'amount' => '100']);

        PaymentAllocation::create(['receipt_id' => $receipt->id, 'invoice_id' => $invoice->id, 'amount' => '100']);
    })->throws(QueryException::class);

    it('never deletes money records that others point to', function () {
        $invoice = Invoice::factory()->create();
        InvoiceItem::factory()->for($invoice)->create();

        $invoice->delete();
    })->throws(QueryException::class);

    it('hides billing audit entries from roles without billing access', function () {
        $this->artisan('app:sync-permissions');

        expect(AuditLogAccess::hiddenFor(User::factory()->withRole(RoleName::SystemAdmin)->create()))->toContain('invoices', 'receipts')
            ->and(AuditLogAccess::hiddenFor(User::factory()->withRole(RoleName::Accountant)->create()))->not->toContain('invoices', 'receipts');
    });
});
