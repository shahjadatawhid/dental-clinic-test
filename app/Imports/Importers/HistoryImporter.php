<?php

namespace App\Imports\Importers;

use App\Imports\Importer;
use App\Models\LegacyTransaction;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;

/**
 * Shared by the income and expense history importers (M14-07): rows go to the history
 * ledger, never to receipts or vouchers. Rows with no amount are left out quietly (a sheet
 * often has income and expense columns side by side, and is imported once for each).
 *
 * Two identical rows in one file are both real (two patients may pay 500 on the same day
 * without a voucher number), so rows are not merged. Instead each row gets a fingerprint —
 * its values plus how many identical rows came before it in the file — and a row whose
 * fingerprint is already in the ledger was imported before. The same file imported twice
 * adds nothing; a later file with one more identical row adds just that one.
 */
abstract class HistoryImporter extends Importer
{
    /** @var array<string, int> how often each row's values have been seen in this run */
    private array $seen = [];

    private ?string $current = null;

    abstract protected function direction(): string;

    /**
     * The ledger columns for this row, besides direction, date, amount and fingerprint.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    abstract protected function columns(array $values): array;

    public function permission(): string
    {
        return 'invoices.opening_balance';
    }

    public function skips(array $values, array $failed = []): bool
    {
        return ! isset($failed['amount']) && ($values['amount'] === null || Money::toPaisa((string) $values['amount']) === 0);
    }

    public function check(array $values): array
    {
        if (Money::toPaisa((string) $values['amount']) < 0) {
            return [__('Enter amounts as positive numbers; this import is only for :what.', ['what' => $this->direction() === LegacyTransaction::INCOME ? __('income') : __('expenses')])];
        }
        if ($values['occurred_on'] !== null && $values['occurred_on'] > today()->toDateString()) {
            return [__('The date is in the future.')];
        }

        return [];
    }

    public function existing(array $values): ?Model
    {
        $base = $this->baseFingerprint($values);
        $this->seen[$base] = ($this->seen[$base] ?? 0) + 1;
        $this->current = hash('sha256', $base.'#'.$this->seen[$base]);

        return LegacyTransaction::query()->where('fingerprint', $this->current)->live()->first();
    }

    public function create(array $values): Model
    {
        $fingerprint = $this->current ?? hash('sha256', $this->baseFingerprint($values).'#1');
        $this->current = null;

        return LegacyTransaction::query()->create([
            ...$this->columns($values),
            'direction' => $this->direction(),
            'occurred_on' => $values['occurred_on'],
            'amount' => $values['amount'],
            'fingerprint' => $fingerprint,
        ]);
    }

    public function moneyFields(): ?array
    {
        return ['date' => 'occurred_on', 'amount' => 'amount'];
    }

    public function moneyOf(Model $record): ?array
    {
        assert($record instanceof LegacyTransaction);

        return [$record->occurred_on->toDateString(), (string) $record->amount];
    }

    public function revert(Model $record, string $reason): ?string
    {
        assert($record instanceof LegacyTransaction);
        $record->forceFill(['voided_at' => now(), 'voided_by' => auth()->id(), 'void_reason' => mb_substr($reason, 0, 255)])->save();

        return null;
    }

    /** @param array<string, mixed> $values */
    private function baseFingerprint(array $values): string
    {
        $parts = [$this->direction(), $values['occurred_on'], $values['amount']];
        foreach ($this->columns($values) as $key => $value) {
            $parts[] = $key.'='.(is_string($value) ? CommonFields::nameKey($value) : (string) $value);
        }

        return implode('|', $parts);
    }
}
