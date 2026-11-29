<?php

namespace App\Http\Controllers\Reports;

use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Services\CollectionReport;
use App\Support\Audit;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The collection report as a spreadsheet (CSV in UTF-8 with a BOM, which Excel opens
 * directly, Bangla names included): one line per receipt, amounts per method. Exports are
 * written to the audit log, since they take patient money data out of the system.
 */
class CollectionExportController extends Controller
{
    public function __invoke(Request $request, CollectionReport $report): StreamedResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
        ]);
        $from = Carbon::parse($data['from']);
        $to = Carbon::parse($data['to']);
        abort_if($from->diffInDays($to) > CollectionReport::MAX_DAYS, 422);

        $result = $report->between($from, $to);
        $methods = PaymentMethod::cases();

        Audit::record('exported', $request->user(), 'Collection report exported', [
            'from' => $from->toDateString(), 'to' => $to->toDateString(), 'receipts' => $result['receipt_count'],
        ]);

        $name = sprintf('collection_%s_to_%s.csv', $from->toDateString(), $to->toDateString());

        return response()->streamDownload(function () use ($result, $methods) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM: Excel reads UTF-8
            fputcsv($out, ['Date', 'Receipt', 'Old V. No.', 'Patient ID', 'Patient', ...array_map(fn ($m) => $m->label(), $methods), 'Total', 'Received by']);
            foreach ($result['receipts'] as $r) {
                $by = array_map(fn ($m) => Money::add('0.00', ...$r->methods->where('method', $m)->pluck('amount')->map(fn ($a) => (string) $a)->all()), $methods);
                fputcsv($out, [
                    $r->receipt_date->toDateString(), $r->voucher_no, $r->legacy_voucher_no, $r->patient->patient_code, $r->patient->full_name,
                    ...$by, $r->amount, $r->receiver?->name,
                ]);
            }
            fputcsv($out, ['', '', '', '', 'TOTAL', ...array_map(fn ($m) => $result['totals'][$m->value], $methods), $result['grand_total'], '']);
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
