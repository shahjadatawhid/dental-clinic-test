<?php

namespace App\Http\Controllers\Expenses;

use App\Http\Controllers\Controller;
use App\Models\PaymentVoucher;
use App\Support\Audit;
use Illuminate\Contracts\View\View;

/**
 * Print-ready payment voucher (route: expenses.view) with signature lines for who
 * prepared, approved and received it. Drafts print marked "not approved"; void ones
 * marked void. Each print is logged.
 */
class VoucherPrintController extends Controller
{
    public function __invoke(PaymentVoucher $voucher): View
    {
        Audit::record('printed', $voucher, "Voucher {$voucher->voucher_no} printed");

        return view('print.payment-voucher', [
            'pv' => $voucher->load(['payee', 'category.parent', 'creator:id,name', 'approver:id,name']),
        ]);
    }
}
