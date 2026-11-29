<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\DailyClosing;
use App\Models\Invoice;
use App\Models\Receipt;
use App\Services\BalanceService;
use App\Services\DaySummary;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;

/**
 * Print-ready bill and money receipt with the clinic header (from Clinic settings).
 * "Save as PDF" in the browser's print dialog gives the PDF.
 */
class PrintController extends Controller
{
    public function invoice(Invoice $invoice): View
    {
        abort_if($invoice->isDraft(), 404); // only issued (or void) bills are printed

        return view('print.invoice', [
            'invoice' => $invoice->load(['patient', 'doctor.staff', 'activeItems', 'allocations.receipt']),
        ]);
    }

    /** Day-end summary: recorded vs counted per method, the day's receipts, who closed it. */
    public function day(string $date, DaySummary $summaries): View
    {
        abort_unless(strtotime($date) !== false && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date), 404);
        $day = Carbon::parse($date);

        return view('print.day', [
            'day' => $day,
            'summary' => $summaries->for($day),
            'closing' => DailyClosing::with(['closer:id,name'])->whereDate('closing_date', $day->toDateString())->first(),
        ]);
    }

    public function receipt(Receipt $receipt, BalanceService $balances): View
    {
        $receipt->load(['patient', 'methods', 'allocations.invoice', 'receiver']);

        return view('print.receipt', [
            'receipt' => $receipt,
            'balance' => $balances->forPatient($receipt->patient),
        ]);
    }
}
