<?php

namespace App\Settlements;

use Carbon\CarbonInterface;

/**
 * A weekly or monthly amount for any span of days (M10): a whole calendar month gets the
 * monthly amount, a whole number of weeks gets that many weekly amounts, anything else is
 * pro-rated by day (a month counted as 30 days, a week as 7). In paisa.
 */
final class Prorate
{
    public static function paisa(int $amount, string $per, CarbonInterface $from, CarbonInterface $to): int
    {
        $days = (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1;
        if ($days <= 0) {
            return 0;
        }
        if ($per === 'month') {
            if ($from->isSameDay($from->copy()->startOfMonth()) && $to->isSameDay($from->copy()->endOfMonth())) {
                return $amount;
            }

            return (int) round($amount * $days / 30);
        }

        return (int) round($amount * $days / 7);
    }
}
