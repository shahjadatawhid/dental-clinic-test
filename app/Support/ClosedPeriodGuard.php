<?php

namespace App\Support;

use App\Models\AccountingPeriod;
use App\Models\DailyClosing;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

/**
 * Money dated on a closed day or in a closed accounting period can't be added or changed.
 *
 *  - assertOpen($date): for money that moves through the cash count — receipts, payment
 *    vouchers. Refused if that day is closed (a manager reopens it) or its period is
 *    closed (the accountant reopens it).
 *  - assertPeriodOpen($date): for records that change what is owed but not the cash
 *    count — bills issued or voided, opening balances, advances used on bills,
 *    write-offs, and closing or reopening a day. Refused only by a closed period.
 */
final class ClosedPeriodGuard
{
    public static function assertOpen(CarbonInterface $date, string $field = 'date'): void
    {
        self::assertPeriodOpen($date, $field);
        if (DailyClosing::isDayClosed($date)) {
            throw ValidationException::withMessages([$field => __(':date is closed. Ask a manager to reopen the day to change its money.', [
                'date' => $date->format('j M Y'),
            ])]);
        }
    }

    public static function assertPeriodOpen(CarbonInterface $date, string $field = 'date'): void
    {
        $period = AccountingPeriod::closedOn($date);
        if ($period !== null) {
            throw ValidationException::withMessages([$field => __(':date is in :period, which is closed. Ask the accountant to reopen the period to change it.', [
                'date' => $date->format('j M Y'), 'period' => $period->name,
            ])]);
        }
    }
}
