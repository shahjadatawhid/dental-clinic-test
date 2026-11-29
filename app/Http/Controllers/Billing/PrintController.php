<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Receipt;
use App\Services\BalanceService;
use Illuminate\Contracts\View\View;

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

    public function receipt(Receipt $receipt, BalanceService $balances): View
    {
        $receipt->load(['patient', 'methods', 'allocations.invoice', 'receiver']);

        return view('print.receipt', [
            'receipt' => $receipt,
            'balance' => $balances->forPatient($receipt->patient),
        ]);
    }
}
