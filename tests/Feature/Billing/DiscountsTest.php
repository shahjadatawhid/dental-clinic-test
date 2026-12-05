<?php

use App\Actions\Billing\Discounts;
use App\Actions\Billing\InvoiceDrafts;
use App\Actions\Settings\UpdateSettings;
use App\Enums\RoleName;
use App\Models\Patient;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

// A draft bill: Scaling ৳2,000 and Filling ৳1,500 × 2 = ৳5,000. The limit is 10%.
beforeEach(function () {
    Carbon::setTestNow('2026-12-03 11:00');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->reception = User::factory()->withRole(RoleName::Receptionist)->create();
    $this->manager = User::factory()->withRole(RoleName::Manager)->create(['name' => 'Manager Mitu']);
    $this->actingAs($this->reception);

    $this->drafts = app(InvoiceDrafts::class);
    $this->discounts = app(Discounts::class);
    $this->invoice = $this->drafts->standalone(Patient::factory()->create(['full_name' => 'Nusrat Jahan']));
    $this->scaling = $this->drafts->addItem($this->invoice, ['description' => 'Scaling', 'unit_price' => '2000']);
    $this->filling = $this->drafts->addItem($this->invoice, ['description' => 'Filling', 'unit_price' => '1500', 'qty' => 2]);
});

afterEach(fn () => Carbon::setTestNow());

describe('line discounts', function () {
    it('takes an amount or a percentage, with a reason, and updates the totals', function () {
        $this->discounts->onLine($this->scaling, ['amount' => '200', 'reason' => 'Second visit']);
        $invoice = $this->discounts->onLine($this->filling, ['percent' => '5', 'reason' => 'Loyal patient']);

        expect($this->scaling->fresh())->discount_amount->toBe('200.00')->line_total->toBe('1800.00')->discount_reason->toBe('Second visit')
            ->and($this->filling->fresh())->discount_amount->toBe('150.00')->line_total->toBe('2850.00')
            ->and($invoice)->subtotal->toBe('5000.00')->discount_total->toBe('350.00')->total->toBe('4650.00')
            ->and(Activity::where('event', 'discount')->count())->toBe(2)
            ->and(Activity::where('event', 'discount')->first()->properties['reason'])->toBe('Second visit');
    });

    it('needs a reason, and is never more than the line', function () {
        expect(fn () => $this->discounts->onLine($this->scaling, ['amount' => '100']))->toThrow(ValidationException::class, 'Say why')
            ->and(fn () => $this->discounts->onLine($this->scaling, ['amount' => '2500', 'reason' => 'Too much']))->toThrow(ValidationException::class, 'cannot be more than ৳2,000')
            ->and(fn () => $this->discounts->onLine($this->scaling, ['percent' => '120', 'reason' => 'x x x']))->toThrow(ValidationException::class)
            ->and(fn () => $this->discounts->onLine($this->scaling, ['amount' => 'abc', 'reason' => 'x x x']))->toThrow(ValidationException::class);
    });

    it('removes a discount with 0', function () {
        $this->discounts->onLine($this->scaling, ['amount' => '100', 'reason' => 'Second visit']);
        $invoice = $this->discounts->onLine($this->scaling, ['amount' => '0']);

        expect($this->scaling->fresh())->discount_amount->toBe('0.00')->discount_reason->toBeNull()
            ->and($invoice->total)->toBe('5000.00');
    });
});

describe('a discount on the whole bill', function () {
    it('is spread over the lines by their price, to the paisa', function () {
        $invoice = $this->discounts->onBill($this->invoice, ['amount' => '333.33', 'reason' => 'Staff family']);

        expect($this->scaling->fresh()->discount_amount)->toBe('133.33')  // 2,000 / 5,000 of it
            ->and($this->filling->fresh()->discount_amount)->toBe('200.00') // the rest
            ->and($invoice->discount_total)->toBe('333.33')
            ->and($this->filling->fresh()->discount_reason)->toBe('Staff family');
    });

    it('replaces line discounts already given', function () {
        $this->discounts->onLine($this->scaling, ['amount' => '500', 'reason' => 'Second visit']);

        expect($this->discounts->onBill($this->invoice, ['percent' => '5', 'reason' => 'Festival offer'])->discount_total)->toBe('250.00');
    });
});

describe('🧪 approval above the limit', function () {
    it('blocks issuing until a manager approves', function () {
        $this->discounts->onLine($this->scaling, ['percent' => '25', 'reason' => 'Hardship']);

        expect($this->discounts->needsApproval($this->invoice->fresh()))->toBeTrue()
            ->and(fn () => $this->drafts->issue($this->invoice))->toThrow(ValidationException::class, 'above 10% needs a manager')
            ->and(fn () => $this->discounts->approve($this->invoice))->toThrow(AuthorizationException::class);

        $this->actingAs($this->manager);
        $this->discounts->approve($this->invoice);
        expect($this->invoice->fresh()->discount_approved_by)->toBe($this->manager->id)
            ->and($this->scaling->fresh()->discount_approved_by)->toBe($this->manager->id)
            ->and(Activity::where('event', 'discount_approved')->exists())->toBeTrue();

        $this->actingAs($this->reception);
        expect($this->drafts->issue($this->invoice)->invoice_no)->not->toBeNull();
    });

    it('lets discounts within the limit through', function () {
        $this->discounts->onLine($this->scaling, ['percent' => '10', 'reason' => 'Second visit']);

        expect($this->discounts->needsApproval($this->invoice->fresh()))->toBeFalse()
            ->and($this->drafts->issue($this->invoice)->status->value)->toBe('issued');
    });

    it('needs approving again after any change', function () {
        $this->discounts->onLine($this->scaling, ['percent' => '25', 'reason' => 'Hardship']);
        $this->actingAs($this->manager);
        $this->discounts->approve($this->invoice);

        $this->actingAs($this->reception);
        $this->discounts->onLine($this->scaling, ['percent' => '30', 'reason' => 'Hardship']);

        expect($this->discounts->needsApproval($this->invoice->fresh()))->toBeTrue();
    });

    it('counts a manager\'s own discount as approved', function () {
        $this->actingAs($this->manager);
        $this->discounts->onLine($this->scaling, ['percent' => '50', 'reason' => 'Owner\'s guest']);

        expect($this->invoice->fresh()->discount_approved_by)->toBe($this->manager->id)
            ->and($this->discounts->needsApproval($this->invoice->fresh()))->toBeFalse();
    });

    it('follows the clinic\'s limit setting', function () {
        app(UpdateSettings::class)->handle(['billing__discount_approval_percent' => '30']);
        app(Settings::class)->flush();
        $this->discounts->onLine($this->scaling, ['percent' => '25', 'reason' => 'Hardship']);

        expect($this->discounts->needsApproval($this->invoice->fresh()))->toBeFalse();
    });
});

it('does not change discounts once the bill is issued', function () {
    $this->drafts->issue($this->invoice);

    expect(fn () => $this->discounts->onLine($this->scaling->fresh(), ['amount' => '100', 'reason' => 'Late request']))->toThrow(ValidationException::class, 'issued');
});

describe('on the bill screen', function () {
    it('gives a line discount and shows it', function () {
        Volt::test('billing.invoice', ['invoice' => $this->invoice])
            ->call('openDiscount', $this->scaling->id)
            ->set('discount.value', '200')
            ->set('discount.reason', 'Second visit')
            ->call('saveDiscount')
            ->assertHasNoErrors()
            ->assertSee('Discount −৳200 · Second visit')
            ->assertSee('৳4,800');
    });

    it('shows the approval warning, and the manager approves from it', function () {
        Volt::test('billing.invoice', ['invoice' => $this->invoice])
            ->call('openDiscount')
            ->set('discount.mode', 'percent')->set('discount.value', '20')->set('discount.reason', 'Hardship')
            ->call('saveDiscount')
            ->assertSee('Discount of 20% is above the 10% limit')
            ->assertDontSee('Approve discount')
            ->call('issue')
            ->assertHasErrors('invoice');

        $this->actingAs($this->manager);
        Volt::test('billing.invoice', ['invoice' => $this->invoice->fresh()])
            ->assertSee('Approve discount')
            ->call('approveDiscount')
            ->assertSee('Discount approved by Manager Mitu');
    });

    it('shows field errors', function () {
        Volt::test('billing.invoice', ['invoice' => $this->invoice])
            ->call('openDiscount', $this->scaling->id)->set('discount.value', '100')->call('saveDiscount')
            ->assertHasErrors('discount.reason');
    });
});
