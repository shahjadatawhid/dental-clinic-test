<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\ReceiptStatus;
use App\Enums\RefundStatus;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\PaymentAllocation;
use App\Models\Receipt;
use App\Models\Refund;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Who owes what, and for how long (M07-16). Each unpaid bill's balance goes into an age
 * bucket by its bill date: 0–30, 31–60, 61–90, over 90 days. Opening balances count too
 * (dated as owed in the old records). An advance the patient holds is shown beside the
 * due, not taken off it — staff decide whether to use it. How much of the due came from
 * the old records (opening balances) is given separately, so the list can mark it.
 *
 * @phpstan-type Buckets array{d30: string, d60: string, d90: string, older: string}
 * @phpstan-type Row array{patient: Patient, due: string, buckets: Buckets, oldest: CarbonInterface, bills: int, credit: string, last_paid: CarbonInterface|null, age_days: int, opening: string}
 */
class DuesReport
{
    public const BUCKETS = ['d30' => '0–30 days', 'd60' => '31–60 days', 'd90' => '61–90 days', 'older' => 'Over 90 days'];

    /**
     * @param  int  $minAge  only patients with something owed at least this many days (0, 31, 61, 91)
     * @param  'amount'|'oldest'  $sort
     * @return array{rows: list<Row>, totals: Buckets, total: string, patients: int}
     */
    public function asOf(CarbonInterface $today, string $search = '', int $minAge = 0, string $sort = 'amount'): array
    {
        $bills = Invoice::query()
            ->with('patient:id,full_name,patient_code,phone')
            ->whereIn('status', [InvoiceStatus::Issued->value, InvoiceStatus::PartiallyPaid->value])
            ->where('balance', '>', 0)
            ->when(trim($search) !== '', function ($q) use ($search) {
                $term = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], trim($search)).'%';
                $digits = preg_replace('/\D+/', '', $search);
                $q->whereHas('patient', fn ($p) => $p->where('full_name', 'like', $term)->orWhere('patient_code', 'like', $term)
                    ->when(strlen((string) $digits) >= 4, fn ($p) => $p->orWhere('phone', 'like', '%'.$digits.'%')));
            })
            ->get(['id', 'patient_id', 'invoice_date', 'balance', 'kind']);

        $rows = [];
        foreach ($bills->groupBy('patient_id') as $patientId => $list) {
            $buckets = ['d30' => 0, 'd60' => 0, 'd90' => 0, 'older' => 0];
            foreach ($list as $bill) {
                $age = (int) $bill->invoice_date->copy()->startOfDay()->diffInDays($today->copy()->startOfDay());
                $buckets[self::bucketFor($age)] += Money::toPaisa((string) $bill->balance);
            }
            $oldest = $list->min('invoice_date');
            $ageDays = (int) Carbon::parse($oldest)->startOfDay()->diffInDays($today->copy()->startOfDay());
            if ($ageDays < $minAge) {
                continue;
            }
            $rows[$patientId] = [
                'patient' => $list->first()->patient,
                'due' => Money::fromPaisa(array_sum($buckets)),
                'buckets' => array_map(fn (int $p) => Money::fromPaisa($p), $buckets),
                'oldest' => Carbon::parse($oldest),
                'bills' => $list->count(),
                'credit' => '0.00',
                'last_paid' => null,
                'age_days' => $ageDays,
                'opening' => Money::fromPaisa($list->where('kind', Invoice::KIND_OPENING_BALANCE)->sum(fn ($b) => Money::toPaisa((string) $b->balance))),
            ];
        }

        $this->addCreditAndLastPayment($rows);

        $rows = array_values($rows);
        usort($rows, fn ($a, $b) => $sort === 'oldest'
            ? [$b['age_days'], Money::toPaisa($b['due'])] <=> [$a['age_days'], Money::toPaisa($a['due'])]
            : [Money::toPaisa($b['due']), $b['age_days']] <=> [Money::toPaisa($a['due']), $a['age_days']]);

        $totals = ['d30' => 0, 'd60' => 0, 'd90' => 0, 'older' => 0];
        foreach ($rows as $r) {
            foreach ($r['buckets'] as $k => $v) {
                $totals[$k] += Money::toPaisa($v);
            }
        }

        return [
            'rows' => $rows,
            'totals' => array_map(fn (int $p) => Money::fromPaisa($p), $totals),
            'total' => Money::fromPaisa(array_sum($totals)),
            'patients' => count($rows),
        ];
    }

    public static function bucketFor(int $ageDays): string
    {
        return match (true) {
            $ageDays <= 30 => 'd30',
            $ageDays <= 60 => 'd60',
            $ageDays <= 90 => 'd90',
            default => 'older',
        };
    }

    /** @param  array<int, Row>  $rows  keyed by patient id; filled in place */
    private function addCreditAndLastPayment(array &$rows): void
    {
        $ids = array_keys($rows);
        if ($ids === []) {
            return;
        }
        $receipts = Receipt::query()->whereIn('patient_id', $ids)->where('status', ReceiptStatus::Issued->value)
            ->selectRaw('patient_id, sum(amount) as received, max(receipt_date) as last_paid')
            ->groupBy('patient_id')->toBase()->get()->keyBy('patient_id');
        $allocated = PaymentAllocation::query()
            ->join('receipts', 'receipts.id', '=', 'payment_allocations.receipt_id')
            ->whereIn('receipts.patient_id', $ids)->where('receipts.status', ReceiptStatus::Issued->value)
            ->selectRaw('receipts.patient_id as patient_id, sum(payment_allocations.amount) as allocated')
            ->groupBy('receipts.patient_id')->toBase()->get()->keyBy('patient_id');

        // Money being or already refunded is no longer the patient's credit (M07-13).
        $refunded = Refund::query()->whereIn('refunds.patient_id', $ids)->whereIn('refunds.status', RefundStatus::holdingValues())
            ->join('receipts', 'receipts.id', '=', 'refunds.receipt_id')->where('receipts.status', ReceiptStatus::Issued->value)
            ->selectRaw('refunds.patient_id as patient_id, sum(refunds.amount) as refunded')
            ->groupBy('refunds.patient_id')->toBase()->get()->keyBy('patient_id');

        foreach ($ids as $id) {
            $r = $receipts->get($id);
            if ($r === null) {
                continue;
            }
            $credit = Money::toPaisa(Money::normalize((string) $r->received) ?? '0.00')
                - Money::toPaisa(Money::normalize((string) ($allocated->get($id)->allocated ?? '0')) ?? '0.00')
                - Money::toPaisa(Money::normalize((string) ($refunded->get($id)->refunded ?? '0')) ?? '0.00');
            $row = $rows[$id];
            $row['credit'] = Money::fromPaisa(max(0, $credit));
            $row['last_paid'] = $r->last_paid ? Carbon::parse($r->last_paid) : null;
            $rows[$id] = $row;
        }
    }
}
