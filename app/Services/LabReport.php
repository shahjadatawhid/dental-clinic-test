<?php

namespace App\Services;

use App\Enums\LabOrderStatus;
use App\Models\Lab;
use App\Models\LabOrder;
use App\Support\Money;
use Carbon\CarbonInterface;

/**
 * Lab report (M13-10), per lab:
 *  - turnaround for work that came back in the period: how many, average and longest days
 *    from sent to received, how many came back after their due date;
 *  - how many orders were sent in the period, and how many are out and overdue now;
 *  - bills due now (not limited to the period): lab charges on orders not cancelled, less
 *    what paid vouchers covered, and the oldest unpaid order.
 */
class LabReport
{
    public const MAX_DAYS = 366;

    /**
     * @return array{
     *   labs: list<array{lab: Lab, sent: int, back: int, avg_days: float|null, max_days: int|null, late: int, overdue_now: int, charged: string, paid: string, due: string, oldest_unpaid: CarbonInterface|null}>,
     *   totals: array{sent: int, back: int, avg_days: float|null, late: int, overdue_now: int, due: string}
     * }
     */
    public function between(CarbonInterface $from, CarbonInterface $to, ?int $labId = null): array
    {
        $range = [$from->toDateString(), $to->toDateString()];
        $rows = [];
        $allDays = [];
        foreach (Lab::query()->when($labId, fn ($q) => $q->whereKey($labId))->orderBy('name')->get() as $lab) {
            $orders = LabOrder::query()->where('lab_id', $lab->id)->where('status', '!=', LabOrderStatus::Cancelled->value);

            $back = (clone $orders)->whereNotNull('sent_on')->whereBetween('received_on', $range)->get(['sent_on', 'received_on', 'due_on']);
            $days = $back->map(fn (LabOrder $o) => (int) $o->sent_on->diffInDays($o->received_on))->all();
            $allDays = [...$allDays, ...$days];

            $unpaid = (clone $orders)->whereNotNull('cost')->where('payment_status', '!=', 'paid')->get(['id', 'cost', 'paid_total', 'sent_on', 'created_at']);
            $charged = (clone $orders)->whereNotNull('cost')->sum('cost');
            $paid = (clone $orders)->whereNotNull('cost')->sum('paid_total');
            $due = max(0, Money::toPaisa(Money::normalize((string) $charged) ?? '0') - Money::toPaisa(Money::normalize((string) $paid) ?? '0'));

            $row = [
                'lab' => $lab,
                'sent' => (clone $orders)->whereBetween('sent_on', $range)->count(),
                'back' => count($days),
                'avg_days' => $days === [] ? null : round(array_sum($days) / count($days), 1),
                'max_days' => $days === [] ? null : max($days),
                'late' => $back->filter(fn (LabOrder $o) => $o->due_on !== null && $o->received_on->gt($o->due_on))->count(),
                'overdue_now' => LabOrder::query()->where('lab_id', $lab->id)->overdue()->count(),
                'charged' => Money::normalize((string) $charged) ?? '0.00',
                'paid' => Money::normalize((string) $paid) ?? '0.00',
                'due' => Money::fromPaisa($due),
                'oldest_unpaid' => $unpaid->map(fn (LabOrder $o) => $o->sent_on ?? $o->created_at)->filter()->sort()->first(),
            ];
            if ($row['sent'] + $row['back'] + $row['overdue_now'] > 0 || $due > 0 || $labId !== null) {
                $rows[] = $row;
            }
        }

        return [
            'labs' => $rows,
            'totals' => [
                'sent' => array_sum(array_column($rows, 'sent')),
                'back' => count($allDays),
                'avg_days' => $allDays === [] ? null : round(array_sum($allDays) / count($allDays), 1),
                'late' => array_sum(array_column($rows, 'late')),
                'overdue_now' => array_sum(array_column($rows, 'overdue_now')),
                'due' => Money::add('0.00', ...array_column($rows, 'due')),
            ],
        ];
    }
}
