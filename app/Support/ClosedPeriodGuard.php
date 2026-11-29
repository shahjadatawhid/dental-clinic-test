<?php

namespace App\Support;

use App\Models\DailyClosing;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

/**
 * Money dated on a closed day can't be added or changed. Every money action calls this
 * with the date of the money it touches; a manager reopens the day (with a reason) to make
 * a correction, then the day is closed again. Accounting periods join this in M09-07.
 */
final class ClosedPeriodGuard
{
    public static function assertOpen(CarbonInterface $date, string $field = 'date'): void
    {
        if (DailyClosing::isDayClosed($date)) {
            throw ValidationException::withMessages([$field => __(':date is closed. Ask a manager to reopen the day to change its money.', [
                'date' => $date->format('j M Y'),
            ])]);
        }
    }
}
