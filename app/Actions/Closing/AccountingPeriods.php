<?php

namespace App\Actions\Closing;

use App\Enums\ClosingStatus;
use App\Enums\PaymentVoucherStatus;
use App\Enums\ReceiptStatus;
use App\Models\AccountingPeriod;
use App\Models\DailyClosing;
use App\Models\PaymentVoucher;
use App\Models\Receipt;
use App\Models\User;
use App\Support\Audit;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Accounting periods (M09-06).
 *  - Defined by the accountant (periods.manage): a calendar month by default, or any
 *    start/end the clinic chooses (cutoff open, Q7). Periods never overlap.
 *  - Closed (periods.manage) only after the period has ended and every day in it that
 *    has money (receipts, paid vouchers) has had its daily closing.
 *  - Reopened with a reason by the accountant (periods.manage) or the manager
 *    (closing.reopen). Every close and reopen is audited.
 */
class AccountingPeriods
{
    /** Add the calendar month that holds $date (no-op if a period already covers it). */
    public function defineMonth(CarbonInterface $date): AccountingPeriod
    {
        $start = Carbon::parse($date)->startOfMonth();

        return $this->define($start->format('F Y'), $start->toDateString(), $start->copy()->endOfMonth()->toDateString());
    }

    public function define(?string $name, ?string $startsOn, ?string $endsOn): AccountingPeriod
    {
        $this->authorize('periods.manage');
        $name = trim((string) $name);
        if ($name === '' || $startsOn === null || $endsOn === null || strtotime($startsOn) === false || strtotime($endsOn) === false) {
            throw ValidationException::withMessages(['period' => __('Give the period a name, a start date and an end date.')]);
        }
        $start = Carbon::parse($startsOn)->startOfDay();
        $end = Carbon::parse($endsOn)->startOfDay();
        if ($end->lt($start)) {
            throw ValidationException::withMessages(['period' => __('The period ends before it starts.')]);
        }
        if ($start->diffInDays($end) > 370) {
            throw ValidationException::withMessages(['period' => __('A period can be at most a year.')]);
        }

        return DB::transaction(function () use ($name, $start, $end) {
            $overlap = AccountingPeriod::query()->lockForUpdate()
                ->whereDate('starts_on', '<=', $end->toDateString())->whereDate('ends_on', '>=', $start->toDateString())->first();
            if ($overlap !== null) {
                if ($overlap->starts_on->equalTo($start) && $overlap->ends_on->equalTo($end)) {
                    return $overlap;
                }
                throw ValidationException::withMessages(['period' => __('That overlaps :name (:from – :to).', [
                    'name' => $overlap->name, 'from' => $overlap->starts_on->format('j M Y'), 'to' => $overlap->ends_on->format('j M Y'),
                ])]);
            }

            return AccountingPeriod::create(['name' => mb_substr($name, 0, 60), 'starts_on' => $start->toDateString(), 'ends_on' => $end->toDateString()]);
        });
    }

    /**
     * Days in the period with money on them that have not been closed yet.
     *
     * @return list<string> Y-m-d
     */
    public function openDaysWithMoney(AccountingPeriod $period): array
    {
        $from = $period->starts_on->toDateString();
        $to = $period->ends_on->toDateString();
        $days = Receipt::query()->where('status', ReceiptStatus::Issued->value)->whereBetween('receipt_date', [$from, $to])
            ->distinct()->pluck('receipt_date')->map(fn ($d) => Carbon::parse($d)->toDateString())
            ->merge(PaymentVoucher::query()->where('status', PaymentVoucherStatus::Paid->value)->whereBetween('voucher_date', [$from, $to])
                ->distinct()->pluck('voucher_date')->map(fn ($d) => Carbon::parse($d)->toDateString()))
            ->unique();
        $closed = DailyClosing::query()->where('status', ClosingStatus::Closed->value)->whereBetween('closing_date', [$from, $to])
            ->pluck('closing_date')->map(fn ($d) => Carbon::parse($d)->toDateString())->all();

        return $days->reject(fn ($d) => in_array($d, $closed, true))->sort()->values()->all();
    }

    public function close(AccountingPeriod $period, ?string $note = null): AccountingPeriod
    {
        $this->authorize('periods.manage');

        return DB::transaction(function () use ($period, $note) {
            $period = AccountingPeriod::query()->lockForUpdate()->findOrFail($period->id);
            if ($period->isClosed()) {
                throw ValidationException::withMessages(['period' => __(':name is already closed.', ['name' => $period->name])]);
            }
            if (! $period->ends_on->lt(today())) {
                throw ValidationException::withMessages(['period' => __(':name has not ended yet (ends :date).', ['name' => $period->name, 'date' => $period->ends_on->format('j M Y')])]);
            }
            $open = $this->openDaysWithMoney($period);
            if ($open !== []) {
                throw ValidationException::withMessages(['period' => __('Close these days first: :days.', [
                    'days' => collect($open)->map(fn ($d) => Carbon::parse($d)->format('j M'))->implode(', '),
                ])]);
            }

            $period->forceFill(['status' => AccountingPeriod::CLOSED, 'closed_at' => now(), 'closed_by' => auth()->id(), 'close_note' => $note ? mb_substr(trim($note), 0, 500) : null])->save();
            Audit::record('period_closed', $period, "Accounting period {$period->name} closed", ['from' => $period->starts_on->toDateString(), 'to' => $period->ends_on->toDateString()]);

            return $period;
        });
    }

    public function reopen(AccountingPeriod $period, ?string $reason): AccountingPeriod
    {
        $user = $this->user();
        if (! $user->canAny(['periods.manage', 'closing.reopen'])) {
            throw new AuthorizationException;
        }
        $reason = trim((string) $reason);
        if (mb_strlen($reason) < 5) {
            throw ValidationException::withMessages(['reopen_reason' => __('Say why the period is reopened.')]);
        }

        return DB::transaction(function () use ($period, $reason) {
            $period = AccountingPeriod::query()->lockForUpdate()->findOrFail($period->id);
            if (! $period->isClosed()) {
                throw ValidationException::withMessages(['reopen_reason' => __(':name is not closed.', ['name' => $period->name])]);
            }
            $period->forceFill(['status' => AccountingPeriod::OPEN, 'reopened_at' => now(), 'reopened_by' => auth()->id(), 'reopen_reason' => mb_substr($reason, 0, 255)])->save();
            Audit::record('period_reopened', $period, "Accounting period {$period->name} reopened", reason: $reason);

            return $period;
        });
    }

    private function authorize(string $permission): void
    {
        if (! $this->user()->can($permission)) {
            throw new AuthorizationException;
        }
    }

    private function user(): User
    {
        $u = auth()->user();

        return $u instanceof User ? $u : throw new AuthorizationException;
    }
}
