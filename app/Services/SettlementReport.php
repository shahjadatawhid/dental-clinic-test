<?php

namespace App\Services;

use App\Enums\SettlementStatus;
use App\Models\Doctor;
use App\Models\Settlement;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Settlement summary (M13-08): per doctor, the statements whose period ends in the dates
 * chosen — income, the doctor's share, their own costs, adjustments, payable — and how much
 * of it is paid, approved but unpaid, or still in draft. Void statements are left out.
 *
 * @phpstan-type Row array{doctor: Doctor, statements: int, income: string, share: string, doctor_costs: string,
 *   adjustments: string, payable: string, paid: string, unpaid: string, draft: string, clinic_part: string}
 */
class SettlementReport
{
    public const MAX_DAYS = 366;

    private const MONEY = ['income', 'share', 'doctor_costs', 'adjustments', 'payable', 'paid', 'unpaid', 'draft', 'clinic_part'];

    /**
     * @return array{doctors: list<Row>, totals: array<string, string|int>}
     */
    public function between(CarbonInterface $from, CarbonInterface $to, ?int $doctorId = null): array
    {
        $statements = Settlement::query()->where('status', '!=', SettlementStatus::Void->value)
            ->whereBetween('period_end', [$from->toDateString(), $to->toDateString()])
            ->when($doctorId, fn ($q) => $q->where('doctor_id', $doctorId))
            ->with('doctor.staff:id,full_name')->get();

        $rows = [];
        $sums = array_fill_keys(self::MONEY, 0);
        foreach ($statements->groupBy('doctor_id') as $list) {
            $paisa = $this->paisa($list);
            foreach (self::MONEY as $k) {
                $sums[$k] += $paisa[$k];
            }
            $rows[] = [
                'doctor' => $list->first()->doctor,
                'statements' => $list->count(),
                ...array_map(fn (int $v) => Money::fromPaisa($v), $paisa),
            ];
        }
        usort($rows, fn ($a, $b) => strcmp($a['doctor']->name, $b['doctor']->name));

        return [
            'doctors' => $rows,
            'totals' => ['statements' => $statements->count(), ...array_map(fn (int $v) => Money::fromPaisa($v), $sums)],
        ];
    }

    /**
     * @param  Collection<int, Settlement>  $list
     * @return array{income: int, share: int, doctor_costs: int, adjustments: int, payable: int, paid: int, unpaid: int, draft: int, clinic_part: int}
     */
    private function paisa(Collection $list): array
    {
        $sum = fn (callable $value, ?SettlementStatus $only = null) => (int) $list
            ->filter(fn (Settlement $s) => $only === null || $s->status === $only)
            ->sum(fn (Settlement $s) => Money::toPaisa((string) $value($s)));

        return [
            'income' => $sum(fn (Settlement $s) => $s->income),
            'share' => $sum(fn (Settlement $s) => $s->share),
            'doctor_costs' => $sum(fn (Settlement $s) => $s->deductions_doctor),
            'adjustments' => $sum(fn (Settlement $s) => $s->adjustments),
            'payable' => $sum(fn (Settlement $s) => $s->payable),
            'paid' => $sum(fn (Settlement $s) => $s->payable, SettlementStatus::Paid),
            'unpaid' => $sum(fn (Settlement $s) => $s->payable, SettlementStatus::Approved),
            'draft' => $sum(fn (Settlement $s) => $s->payable, SettlementStatus::Draft),
            'clinic_part' => $sum(fn (Settlement $s) => $s->clinic_part),
        ];
    }
}
