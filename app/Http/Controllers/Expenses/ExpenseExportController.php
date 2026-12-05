<?php

namespace App\Http\Controllers\Expenses;

use App\Http\Controllers\Controller;
use App\Services\ExpenseReport;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Paid vouchers as CSV (UTF-8 with BOM for Excel); same filters as the screen; audited. */
class ExpenseExportController extends Controller
{
    public function __invoke(Request $request, ExpenseReport $report): StreamedResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
            'category_id' => ['nullable', 'integer'],
            'payee_id' => ['nullable', 'integer'],
            'method' => ['nullable', 'string'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $from = Carbon::parse($data['from']);
        $to = Carbon::parse($data['to']);
        abort_if($from->diffInDays($to) > ExpenseReport::MAX_DAYS, 422);
        $result = $report->between($from, $to, $data);

        Audit::record('exported', $request->user(), 'Expenses exported', ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'vouchers' => $result['count']]);

        return response()->streamDownload(function () use ($result) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Date', 'Voucher', 'Old V. No.', 'Paid to', 'Category', 'What for', 'Method', 'Reference', 'Amount']);
            foreach ($result['vouchers'] as $pv) {
                fputcsv($out, [$pv->voucher_date->toDateString(), $pv->voucher_no, $pv->legacy_voucher_no, $pv->payee_name,
                    $pv->category->fullName(), $pv->description, $pv->method->label(), $pv->reference, $pv->amount]);
            }
            fputcsv($out, ['', '', '', '', '', '', '', 'TOTAL', $result['total']]);
            fclose($out);
        }, sprintf('expenses_%s_to_%s.csv', $from->toDateString(), $to->toDateString()), ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
