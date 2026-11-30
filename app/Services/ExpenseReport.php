<?php

namespace App\Services;

use App\Enums\PaymentMethod;
use App\Enums\PaymentVoucherStatus;
use App\Models\ExpenseCategory;
use App\Models\PaymentVoucher;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Money paid out in a date range (M08-05): paid vouchers only (drafts and void ones are
 * not spending), by the day the money left. A main category includes its sub-categories.
 *
 * @phpstan-type Filters array{category_id?: int|null, payee_id?: int|null, method?: string|null, search?: string|null}
 */
class ExpenseReport
{
    public const MAX_DAYS = 366;

    /**
     * @param  Filters  $filters
     * @return array{vouchers: Collection<int, PaymentVoucher>, total: string, count: int, by_category: list<array{name: string, total: string}>, by_payee: list<array{name: string, total: string, count: int}>, by_method: array<string, string>}
     */
    public function between(CarbonInterface $from, CarbonInterface $to, array $filters = []): array
    {
        $categoryIds = null;
        if (! empty($filters['category_id'])) {
            $categoryIds = ExpenseCategory::query()->where('id', $filters['category_id'])->orWhere('parent_id', $filters['category_id'])->pluck('id')->all();
        }
        $search = trim((string) ($filters['search'] ?? ''));

        $vouchers = PaymentVoucher::query()
            ->with(['category.parent', 'payee:id,name,type'])
            ->where('status', PaymentVoucherStatus::Paid->value)
            ->whereBetween('voucher_date', [$from->toDateString(), $to->toDateString()])
            ->when($categoryIds !== null, fn ($q) => $q->whereIn('expense_category_id', $categoryIds))
            ->when(! empty($filters['payee_id']), fn ($q) => $q->where('payee_id', $filters['payee_id']))
            ->when(PaymentMethod::tryFrom((string) ($filters['method'] ?? '')), fn ($q, $m) => $q->where('method', $m->value))
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $search).'%';
                $q->where(fn ($w) => $w->where('description', 'like', $like)->orWhere('payee_name', 'like', $like)->orWhere('voucher_no', 'like', $like)->orWhere('reference', 'like', $like));
            })
            ->orderBy('voucher_date')->orderBy('id')
            ->get();

        $byCategory = $vouchers->groupBy(fn (PaymentVoucher $v) => $v->category->fullName())
            ->map(fn (Collection $list, string $name) => ['name' => $name, 'total' => Money::add('0.00', ...$list->pluck('amount')->map(fn ($a) => (string) $a)->all())])
            ->sortByDesc(fn ($row) => Money::toPaisa($row['total']))
            ->values()->all();

        $byPayee = $vouchers->groupBy('payee_name')
            ->map(fn (Collection $list, string $name) => ['name' => $name, 'total' => Money::add('0.00', ...$list->pluck('amount')->map(fn ($a) => (string) $a)->all()), 'count' => $list->count()])
            ->sortByDesc(fn ($row) => Money::toPaisa($row['total']))
            ->values()->all();

        $byMethod = [];
        foreach (PaymentMethod::cases() as $m) {
            $sum = Money::add('0.00', ...$vouchers->where('method', $m)->pluck('amount')->map(fn ($a) => (string) $a)->all());
            if ($sum !== '0.00') {
                $byMethod[$m->value] = $sum;
            }
        }

        return [
            'vouchers' => $vouchers,
            'total' => Money::add('0.00', ...$vouchers->pluck('amount')->map(fn ($a) => (string) $a)->all()),
            'count' => $vouchers->count(),
            'by_category' => $byCategory,
            'by_payee' => $byPayee,
            'by_method' => $byMethod,
        ];
    }
}
