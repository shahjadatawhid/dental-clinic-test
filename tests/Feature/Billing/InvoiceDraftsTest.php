<?php

use App\Actions\Billing\InvoiceDrafts;
use App\Actions\Visits\CloseVisit;
use App\Actions\Visits\RecordTreatment;
use App\Enums\BillingStatus;
use App\Enums\InvoiceStatus;
use App\Enums\RoleName;
use App\Models\Doctor;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Patient;
use App\Models\Procedure;
use App\Models\Staff;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Carbon::setTestNow('2026-11-30 18:00');
    $this->artisan('app:sync-sequences');
    $this->artisan('app:sync-permissions');
    $this->doctorUser = User::factory()->withRole(RoleName::Doctor)->create();
    $this->doctor = Doctor::factory()->for(Staff::factory()->doctor()->state(['user_id' => $this->doctorUser->id]))->create();
    $this->actingAs($this->doctorUser);

    $this->visit = Visit::factory()->for($this->doctor)->create();
    $record = app(RecordTreatment::class);
    $this->rct = $record->add($this->visit, ['procedure_id' => Procedure::factory()->toothSpecific()->create(['name' => 'Root canal', 'default_price' => '9000'])->id, 'tooth_number' => '36']);
    $this->scaling = $record->add($this->visit, ['procedure_id' => Procedure::factory()->create(['name' => 'Scaling', 'default_price' => '2000'])->id]);
    $voided = $record->add($this->visit, ['procedure_id' => Procedure::factory()->create(['name' => 'X-ray', 'default_price' => '300'])->id]);
    $record->void($voided, 'Not taken');
    app(CloseVisit::class)->handle($this->visit);

    $this->drafts = app(InvoiceDrafts::class);
    $this->actingAs($this->reception = User::factory()->create());
});

afterEach(fn () => Carbon::setTestNow());

describe('from a visit', function () {
    it('fills the draft with the treatments done, at their prices', function () {
        $invoice = $this->drafts->fromVisit($this->visit);

        expect($invoice->status)->toBe(InvoiceStatus::Draft)
            ->and($invoice->invoice_no)->toBeNull()
            ->and($invoice->patient_id)->toBe($this->visit->patient_id)
            ->and($invoice->doctor_id)->toBe($this->doctor->id)
            ->and($invoice->items->map(fn ($i) => [$i->description, $i->tooth_number, $i->unit_price, $i->treatment_id, $i->doctor_id])->all())->toBe([
                ['Root canal', '36', '9000.00', $this->rct->id, $this->doctor->id],
                ['Scaling', null, '2000.00', $this->scaling->id, $this->doctor->id],
            ])
            ->and([$invoice->subtotal, $invoice->total, $invoice->balance])->toBe(['11000.00', '11000.00', '11000.00']);
    });

    it('continues an existing draft instead of starting another', function () {
        $first = $this->drafts->fromVisit($this->visit);

        expect($this->drafts->fromVisit($this->visit)->id)->toBe($first->id)
            ->and(Invoice::count())->toBe(1);
    });

    it('only bills closed visits', function () {
        $open = Visit::factory()->for($this->doctor)->create();

        $this->drafts->fromVisit($open);
    })->throws(ValidationException::class, 'Close the visit');
});

describe('editing a draft', function () {
    it('adds catalog or free-text lines and takes lines out, keeping totals right', function () {
        $invoice = $this->drafts->fromVisit($this->visit);
        $item = $this->drafts->addItem($invoice, ['procedure_id' => Procedure::factory()->create(['name' => 'Mouthwash', 'default_price' => '250'])->id, 'qty' => 2]);
        $this->drafts->addItem($invoice, ['description' => 'Medicine', 'unit_price' => '1,20.5']);

        expect($item->line_total)->toBe('500.00')
            ->and($invoice->fresh()->total)->toBe('11620.50');

        $this->drafts->removeItem($item);
        expect($invoice->fresh()->total)->toBe('11120.50')
            ->and($invoice->fresh()->items)->toHaveCount(3);
    });

    it('rejects a line without a description or price', function (array $input, string $field) {
        try {
            $this->drafts->addItem($this->drafts->standalone($this->visit->patient), $input);
            $this->fail('Expected a validation error');
        } catch (ValidationException $e) {
            expect($e->errors())->toHaveKey($field);
        }
    })->with([
        [['unit_price' => '100'], 'description'],
        [['description' => 'Something'], 'unit_price'],
        [['description' => 'Something', 'unit_price' => 'free'], 'unit_price'],
    ]);

    it('starts an empty bill without a visit', function () {
        $invoice = $this->drafts->standalone(Patient::factory()->create());

        expect($invoice->visit_id)->toBeNull()->and($invoice->items)->toBeEmpty();
    });
});

describe('issuing', function () {
    it('numbers the bill, locks it and marks the visit billed', function () {
        $invoice = $this->drafts->issue($this->drafts->fromVisit($this->visit));

        expect($invoice->invoice_no)->toBe('INV-2026-000001')
            ->and($invoice->status)->toBe(InvoiceStatus::Issued)
            ->and($invoice->issued_by)->toBe($this->reception->id)
            ->and($invoice->balance)->toBe('11000.00')
            ->and($this->visit->fresh()->billing_status)->toBe(BillingStatus::Billed)
            ->and(Visit::readyForBilling()->count())->toBe(0);

        expect(fn () => $this->drafts->addItem($invoice, ['description' => 'Extra', 'unit_price' => '10']))->toThrow(ValidationException::class, 'issued')
            ->and(fn () => $this->drafts->removeItem($invoice->items->first()))->toThrow(ValidationException::class, 'issued')
            ->and(fn () => $this->drafts->issue($invoice))->toThrow(ValidationException::class);
    });

    it('numbers bills one after another', function () {
        $first = $this->drafts->issue($this->drafts->fromVisit($this->visit));
        $other = $this->drafts->standalone(Patient::factory()->create());
        $this->drafts->addItem($other, ['description' => 'Consultation', 'unit_price' => '500']);

        expect($this->drafts->issue($other)->invoice_no)->toBe('INV-2026-000002')
            ->and($first->invoice_no)->toBe('INV-2026-000001');
    });

    it('does not issue an empty bill', function () {
        $this->drafts->issue($this->drafts->standalone(Patient::factory()->create()));
    })->throws(ValidationException::class, 'at least one line');

    it('never bills the same treatment twice', function () {
        $this->drafts->issue($this->drafts->fromVisit($this->visit));

        expect(fn () => $this->drafts->fromVisit($this->visit))->toThrow(ValidationException::class, 'already been billed');

        // A second draft made by hand with the same treatment can't be issued either.
        $sneaky = $this->drafts->standalone($this->visit->patient);
        InvoiceItem::factory()->for($sneaky)->create(['treatment_id' => $this->rct->id, 'description' => 'Root canal']);
        expect(fn () => $this->drafts->issue($sneaky))->toThrow(ValidationException::class, 'Root canal is already on bill INV-2026-000001');
    });

    it('keeps the visit ready for billing while some treatments are still unbilled', function () {
        $invoice = $this->drafts->fromVisit($this->visit);
        $this->drafts->removeItem($invoice->items->last()); // scaling left out for now

        $this->drafts->issue($invoice);

        expect($this->visit->fresh()->billing_status)->toBe(BillingStatus::Ready)
            ->and($this->drafts->unbilledTreatments($this->visit)->pluck('id')->all())->toBe([$this->scaling->id]);
    });
});
