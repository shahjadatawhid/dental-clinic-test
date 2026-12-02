<?php

namespace App\Http\Controllers\Settlements;

use App\Enums\SettlementStatus;
use App\Http\Controllers\Controller;
use App\Models\Settlement;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * A settlement statement to print or save as PDF (M10-06), for the clinic, or for the
 * doctor themself when the clinic lets doctors see their own approved statements.
 */
class StatementPrintController extends Controller
{
    public function __invoke(Request $request, Settlement $settlement): View
    {
        $user = $request->user();
        abort_unless($user instanceof User && self::maySee($user, $settlement), 403);

        Audit::record('printed', $settlement, 'Statement '.$settlement->settlement_no.' printed');
        $settlement->load(['doctor.staff', 'lines', 'voucher']);

        return view('print.settlement', ['s' => $settlement, 'lines' => $settlement->lines->groupBy('section')]);
    }

    public static function maySee(User $user, Settlement $settlement): bool
    {
        if ($user->can('settlements.view')) {
            return true;
        }

        return $user->can('settlements.view_own')
            && setting('settlements.doctors_see_own')
            && in_array($settlement->status, [SettlementStatus::Approved, SettlementStatus::Paid], true)
            && $settlement->doctor->staff->user_id === $user->id;
    }
}
