<?php

namespace App\Actions\Closing;

use App\Enums\ClosingStatus;
use App\Models\DailyClosing;
use App\Support\Audit;
use App\Support\ClosedPeriodGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A manager reopens a closed day to correct its money (closing.reopen). The reason is
 * kept on the closing and in the audit log; the day must then be counted and closed again.
 */
class ReopenDay
{
    public function handle(DailyClosing $closing, ?string $reason): DailyClosing
    {
        $reason = trim((string) $reason);
        if (mb_strlen($reason) < 5) {
            throw ValidationException::withMessages(['reopen_reason' => __('Say why the day is being reopened.')]);
        }

        return DB::transaction(function () use ($closing, $reason) {
            $closing = DailyClosing::query()->lockForUpdate()->findOrFail($closing->id);
            if (! $closing->isClosed()) {
                throw ValidationException::withMessages(['reopen_reason' => __('This day is not closed.')]);
            }
            ClosedPeriodGuard::assertPeriodOpen($closing->closing_date, 'reopen_reason');

            $closing->forceFill([
                'status' => ClosingStatus::Reopened,
                'reopened_at' => now(),
                'reopened_by' => auth()->id(),
                'reopen_reason' => mb_substr($reason, 0, 255),
            ])->save();

            Audit::record('day_reopened', $closing, 'Day reopened: '.$closing->closing_date->format('j M Y'), reason: $reason);

            return $closing;
        });
    }
}
