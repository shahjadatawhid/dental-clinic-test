<?php

namespace Database\Seeders;

use App\Actions\Closing\CloseDay;
use App\Enums\PaymentMethod;
use App\Enums\PaymentVoucherStatus;
use App\Enums\RoleName;
use App\Models\DailyClosing;
use App\Models\PaymentVoucher;
use App\Models\Receipt;
use App\Models\User;
use App\Services\DaySummary;
use App\Support\Money;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * The demo's past days are counted and closed by reception, keeping ৳2,000 in the drawer
 * each night, the way a clinic that has used the app for a while looks. Yesterday and
 * today stay open, so closing a day can still be shown. Safe to run twice.
 */
class DemoClosingSeeder extends Seeder
{
    use GuardsAgainstProduction;

    public const FLOAT = '2000.00';

    public function run(DaySummary $summaries, CloseDay $close): void
    {
        $this->refuseInProduction();
        $cashier = User::query()->role(RoleName::Receptionist->value)->first();
        if ($cashier === null) {
            return;
        }

        $before = today()->subDay()->toDateString();   // yesterday stays open
        $days = Receipt::query()->whereDate('receipt_date', '<', $before)->pluck('receipt_date')
            ->concat(PaymentVoucher::query()->where('status', PaymentVoucherStatus::Paid->value)->whereDate('voucher_date', '<', $before)->pluck('voucher_date'))
            ->map(fn ($d) => Carbon::parse($d)->toDateString())->unique()->sort()->values();
        $done = DailyClosing::query()->pluck('closing_date')->map(fn ($d) => $d->toDateString())->all();

        $previous = Auth::user();
        Auth::setUser($cashier);
        try {
            foreach ($days as $day) {
                if (in_array($day, $done, true)) {
                    continue;
                }
                $expected = $summaries->for(Carbon::parse($day))['expected'];
                // Counted as recorded. Cash can't be counted below nothing: if more cash was paid
                // out than came in, the owner topped the drawer up, and the note says so.
                $counted = array_map(fn (string $a) => Money::toPaisa($a) < 0 ? '0.00' : $a, $expected);
                $short = $counted !== $expected;
                $cash = $counted[PaymentMethod::Cash->value];
                $left = Money::toPaisa($cash) >= Money::toPaisa(self::FLOAT) ? self::FLOAT : $cash;

                $close->handle($day, $counted, $short ? 'Owner added cash for the day\'s payments' : null, $left);
            }
        } finally {
            $previous ? Auth::setUser($previous) : Auth::forgetUser();
        }
    }
}
