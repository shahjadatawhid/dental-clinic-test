<?php

use App\Actions\Billing\RecordPayment;
use App\Actions\Closing\CloseDay;
use App\Enums\ClosingStatus;
use App\Enums\RoleName;
use App\Models\DailyClosing;
use App\Models\Patient;
use App\Models\Receipt;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    Carbon::setTestNow('2026-11-30 20:00');
    $this->artisan('app:sync-sequences');
    $this->artisan('app:sync-permissions');
    $this->actingAs($this->cashier = User::factory()->withRole(RoleName::Receptionist)->create(['name' => 'Desk Dipa']));
    $patient = Patient::factory()->create(['full_name' => 'Nusrat Jahan']);
    $pay = fn (array $m) => app(RecordPayment::class)->handle($patient, ['methods' => $m]);
    $pay([['method' => 'cash', 'amount' => '5000'], ['method' => 'bkash', 'amount' => '1500', 'reference' => 'T1']]);
    $pay([['method' => 'cash', 'amount' => '500']]);
    $this->close = app(CloseDay::class);
});

afterEach(fn () => Carbon::setTestNow());

describe('closing a day', function () {
    it('closes when the count matches, linking the day\'s receipts', function () {
        $closing = $this->close->handle('2026-11-30', ['cash' => '5,500', 'bkash' => '1500']);

        expect($closing->status)->toBe(ClosingStatus::Closed)
            ->and($closing->expected['cash'])->toBe('5500.00')
            ->and($closing->counted)->toBe(['cash' => '5500.00', 'bkash' => '1500.00', 'nagad' => '0.00', 'card' => '0.00', 'bank' => '0.00'])
            ->and($closing->difference)->toBe('0.00')
            ->and($closing->receipt_count)->toBe(2)
            ->and($closing->closed_by)->toBe($this->cashier->id)
            ->and(Receipt::where('closing_id', $closing->id)->count())->toBe(2)
            ->and(DailyClosing::isDayClosed(Carbon::parse('2026-11-30')))->toBeTrue()
            ->and(Activity::where('event', 'day_closed')->count())->toBe(1);
    });

    it('needs a note when the count is off, and records the difference', function () {
        expect(fn () => $this->close->handle('2026-11-30', ['cash' => '5400', 'bkash' => '1500']))
            ->toThrow(ValidationException::class, 'explain the difference');

        $closing = $this->close->handle('2026-11-30', ['cash' => '5400', 'bkash' => '1500'], 'Gave 100 change from the drawer');

        expect($closing->difference)->toBe('-100.00')->and($closing->notes)->toBe('Gave 100 change from the drawer');
    });

    it('also needs a note when the total matches but the methods don\'t', function () {
        expect(fn () => $this->close->handle('2026-11-30', ['cash' => '7000']))->toThrow(ValidationException::class, 'explain');
    });

    it('closes a day once, never a future day, and rejects bad amounts', function () {
        $this->close->handle('2026-11-30', ['cash' => '5500', 'bkash' => '1500']);

        expect(fn () => $this->close->handle('2026-11-30', ['cash' => '5500', 'bkash' => '1500']))->toThrow(ValidationException::class, 'already closed')
            ->and(fn () => $this->close->handle('2026-12-01', []))->toThrow(ValidationException::class, 'once it has started')
            ->and(fn () => $this->close->handle('2026-11-29', ['cash' => 'lots']))->toThrow(ValidationException::class);
    });

    it('closes an empty day without a note', function () {
        expect($this->close->handle('2026-11-29', [])->expected_total)->toBe('0.00');
    });
});

describe('the closing screen', function () {
    it('shows recorded amounts and the live difference, and closes the day', function () {
        Volt::test('closing.index')
            ->assertSee('৳5,500')->assertSee('৳1,500')
            ->assertSee('2 receipts')
            ->assertSee('Nusrat Jahan')
            ->set('counted.cash', '5400')
            ->set('counted.bkash', '1500')
            ->assertSee('-৳100')
            ->call('closeDay')->assertHasErrors('notes')
            ->set('notes', 'Gave 100 change')
            ->call('closeDay')->assertHasNoErrors()
            ->assertSee('30 Nov 2026 closed by Desk Dipa')
            ->assertDontSee(__('Close :date', ['date' => '30 Nov']));
    });

    it('lists recent closings and lets you look at another day', function () {
        $this->close->handle('2026-11-29', []);

        Volt::test('closing.index')->assertSee('Sun 29 Nov 2026')
            ->set('date', '2026-11-29')->assertSee('29 Nov 2026 closed by Desk Dipa');
    });

    it('lets the owner look but not close', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Owner)->create());

        Volt::test('closing.index')->assertSee('৳5,500')->assertDontSee(__('Close :date', ['date' => '30 Nov']))
            ->call('closeDay')->assertForbidden();
    });

    it('is not for doctors', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Doctor)->create());

        $this->get(route('closing.index'))->assertForbidden();
    });
});

describe('day-end print', function () {
    it('prints the closed day: recorded, counted, difference, note, receipts', function () {
        $this->close->handle('2026-11-30', ['cash' => '5400', 'bkash' => '1500'], 'Gave 100 change');

        $this->get(route('closing.print', '2026-11-30'))
            ->assertOk()
            ->assertSee('Day-end summary')
            ->assertSee('Mon, 30 Nov 2026')
            ->assertSee('Closed by Desk Dipa')
            ->assertSee('৳5,500')->assertSee('৳5,400')->assertSee('-৳100')
            ->assertSee('Gave 100 change')
            ->assertSee('RV-2026-000001')->assertSee('Nusrat Jahan');
    });

    it('warns when printing a day that is not closed yet', function () {
        $this->get(route('closing.print', '2026-11-30'))->assertOk()->assertSee('This day is not closed');
    });

    it('rejects a date that is not a date', function () {
        $this->get('/closing/yesterday/print')->assertNotFound();
    });

    it('is linked from the closing screen', function () {
        Volt::test('closing.index')->assertSee(route('closing.print', '2026-11-30'));
    });
});
