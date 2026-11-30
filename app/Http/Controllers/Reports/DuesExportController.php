<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Services\DuesReport;
use App\Support\Audit;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The dues list as a spreadsheet (CSV, UTF-8 with BOM for Excel): one line per patient
 * with the age buckets. Audited, like every export of patient money data.
 */
class DuesExportController extends Controller
{
    public function __invoke(Request $request, DuesReport $report): StreamedResponse
    {
        $minAge = (int) $request->query('minAge', '0');
        $result = $report->asOf(today(), (string) $request->query('search', ''),
            in_array($minAge, [0, 31, 61, 91], true) ? $minAge : 0,
            $request->query('sort') === 'oldest' ? 'oldest' : 'amount');

        Audit::record('exported', $request->user(), 'Dues list exported', ['patients' => $result['patients'], 'total' => $result['total']]);

        return response()->streamDownload(function () use ($result) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Patient ID', 'Patient', 'Phone', ...array_values(DuesReport::BUCKETS), 'Total due', 'Advance held', 'Oldest bill', 'Bills', 'Last paid']);
            foreach ($result['rows'] as $r) {
                fputcsv($out, [
                    $r['patient']->patient_code, $r['patient']->full_name, $r['patient']->phone,
                    ...array_values($r['buckets']), $r['due'], $r['credit'],
                    $r['oldest']->toDateString(), $r['bills'], $r['last_paid']?->toDateString(),
                ]);
            }
            fputcsv($out, ['', 'TOTAL', '', ...array_values($result['totals']), $result['total'], '', '', '', '']);
            fclose($out);
        }, 'dues_'.today()->toDateString().'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
