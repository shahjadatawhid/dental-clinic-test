<?php

namespace App\Actions\Closing;

use App\Enums\ClosingStatus;
use App\Enums\PaymentMethod;
use App\Enums\ReceiptStatus;
use App\Models\DailyClosing;
use App\Models\Receipt;
use App\Services\DaySummary;
use App\Support\Audit;
use App\Support\ClosedPeriodGuard;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * End of day: the cashier enters what they actually have per payment method; the system
 * compares it with what was recorded (DaySummary). Any difference needs a note. Closing
 * locks money dated that day (ClosedPeriodGuard, M09-04) and links the day's receipts.
 * A reopened day is closed again the same way, on the same row.
 *
 * The cashier also says how much cash stays in the drawer for change: that is the next
 * day's opening cash, and the rest is taken away. A day closed after a later one must
 * leave what that later day started with.
 */
class CloseDay
{
    public function __construct(private DaySummary $summary) {}

    /**
     * @param  array<string, mixed>  $counted  method => amount as typed (blank = 0)
     * @param  string|null  $cashLeft  cash kept in the drawer for the next day (blank = none)
     */
    public function handle(Carbon|string $day, array $counted, ?string $notes = null, ?string $cashLeft = null): DailyClosing
    {
        $day = Carbon::parse($day)->startOfDay();
        if ($day->isFuture()) {
            throw ValidationException::withMessages(['date' => __('A day can only be closed once it has started.')]);
        }

        $amounts = [];
        $errors = [];
        foreach (PaymentMethod::cases() as $method) {
            $raw = trim((string) ($counted[$method->value] ?? ''));
            $amount = $raw === '' ? '0.00' : Money::normalize($raw);
            if ($amount === null || Money::toPaisa($amount) < 0) {
                $errors["counted.{$method->value}"] = __('Enter an amount in taka, e.g. 1500.');

                continue;
            }
            $amounts[$method->value] = $amount;
        }
        $raw = trim((string) $cashLeft);
        $left = $raw === '' ? '0.00' : Money::normalize($raw);
        if ($left === null || Money::toPaisa($left) < 0) {
            $errors['cash_left'] = __('Enter an amount in taka, e.g. 2000.');
        } elseif (isset($amounts[PaymentMethod::Cash->value]) && Money::toPaisa($left) > Money::toPaisa($amounts[PaymentMethod::Cash->value])) {
            $errors['cash_left'] = __('You can\'t leave more cash than you counted (:amount).', ['amount' => Money::format($amounts[PaymentMethod::Cash->value])]);
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        ClosedPeriodGuard::assertPeriodOpen($day, 'date');

        return DB::transaction(function () use ($day, $amounts, $notes, $left) {
            $closing = DailyClosing::query()->whereDate('closing_date', $day->toDateString())->lockForUpdate()->first();
            if ($closing?->isClosed()) {
                throw ValidationException::withMessages(['date' => __(':date is already closed.', ['date' => $day->format('j M Y')])]);
            }

            $next = DailyClosing::query()->whereDate('closing_date', '>', $day->toDateString())->where('status', ClosingStatus::Closed->value)
                ->orderBy('closing_date')->first();
            if ($next !== null && Money::toPaisa($left) !== Money::toPaisa((string) $next->opening_cash)) {
                throw ValidationException::withMessages(['cash_left' => __(':date is already closed and began with :amount in the drawer. Leave the same, or reopen that day too.', [
                    'date' => $next->closing_date->format('j M Y'), 'amount' => Money::format($next->opening_cash),
                ])]);
            }

            $summary = $this->summary->for($day);
            $countedTotal = Money::add(...array_values($amounts));
            $difference = Money::fromPaisa(Money::toPaisa($countedTotal) - Money::toPaisa($summary['expected_total']));
            $mismatch = collect($amounts)->contains(fn ($a, $m) => $a !== $summary['expected'][$m]);

            $notes = trim((string) $notes);
            if ($mismatch && mb_strlen($notes) < 5) {
                throw ValidationException::withMessages(['notes' => __('The count does not match what was recorded — explain the difference.')]);
            }

            $closing ??= new DailyClosing(['closing_date' => $day->toDateString()]);
            $closing->fill([
                'expected' => $summary['expected'],
                'counted' => $amounts,
                'expected_total' => $summary['expected_total'],
                'counted_total' => $countedTotal,
                'difference' => $difference,
                'receipt_count' => $summary['receipt_count'],
                'opening_cash' => $summary['opening_cash'],
                'cash_left' => $left,
                'notes' => $notes === '' ? null : mb_substr($notes, 0, 1000),
            ]);
            $closing->forceFill(['status' => ClosingStatus::Closed, 'closed_at' => now(), 'closed_by' => auth()->id()])->save();

            Receipt::query()->whereDate('receipt_date', $day->toDateString())
                ->where('status', ReceiptStatus::Issued->value)
                ->update(['closing_id' => $closing->id]);

            Audit::record('day_closed', $closing, 'Day closed: '.$day->format('j M Y'), [
                'expected_total' => $summary['expected_total'], 'counted_total' => $countedTotal, 'difference' => $difference,
                'opening_cash' => $summary['opening_cash'], 'cash_left' => $left,
            ], reason: $notes === '' ? null : $notes);

            return $closing;
        });
    }
}
