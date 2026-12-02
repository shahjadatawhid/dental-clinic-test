<?php

use App\Actions\Settlements\SettlementWorkflow;
use App\Actions\Settlements\Statements;
use App\Enums\SettlementStatus;
use App\Models\Settlement;
use App\Models\SettlementLine;
use App\Models\SettlementPlan;
use App\Support\Money;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/* One settlement statement (M10-04): the totals, then every line — income, costs, the
   doctor's share, adjustments — with what a draft can still change. */
new #[Title('Settlement statement')] class extends Component {
    #[Locked]
    public int $settlementId;

    public string $amount = '';

    public string $reason = '';

    public string $notice = '';

    public function mount(Settlement $settlement): void
    {
        Gate::authorize('settlements.view');
        $this->settlementId = $settlement->id;
    }

    private function settlement(): Settlement
    {
        return Settlement::query()->findOrFail($this->settlementId);
    }

    private function attempt(callable $action, string $errorKey, string $done): void
    {
        $this->resetErrorBag();
        try {
            $action(app(Statements::class));
        } catch (ValidationException $e) {
            $this->addError($errorKey, collect($e->errors())->flatten()->first());

            return;
        }
        $this->notice = $done;
    }

    public function recalculate(): void
    {
        $this->attempt(fn ($s) => $s->recalculate($this->settlement()), 'statement', __('Worked out again from today\'s records.'));
    }

    public function addAdjustment(): void
    {
        $this->attempt(fn ($s) => $s->addAdjustment($this->settlement(), $this->amount, $this->reason), 'adjustment', __('Adjustment added.'));
        if (! $this->getErrorBag()->has('adjustment')) {
            $this->amount = '';
            $this->reason = '';
        }
    }

    public string $method = 'cash';

    public string $reference = '';

    public string $voidReason = '';

    private function step(callable $action, string $done): void
    {
        $this->resetErrorBag();
        try {
            $action(app(SettlementWorkflow::class), $this->settlement());
        } catch (ValidationException $e) {
            $this->addError('workflow', collect($e->errors())->flatten()->first());

            return;
        }
        $this->notice = $done;
    }

    public function approve(): void
    {
        $this->step(fn ($w, $s) => $w->approve($s), __('Approved. The figures can no longer change.'));
    }

    public function writeVoucher(): void
    {
        $this->step(fn ($w, $s) => $w->writeVoucher($s, ['method' => $this->method, 'reference' => $this->reference ?: null]),
            __('Payment voucher written. Approve and pay it under Payment vouchers; this statement is paid when it is.'));
    }

    public function voidStatement(): void
    {
        $this->step(fn ($w, $s) => $w->void($s, $this->voidReason), __('Statement voided.'));
    }

    public function removeAdjustment(int $lineId): void
    {
        $line = SettlementLine::query()->where('settlement_id', $this->settlementId)->findOrFail($lineId);
        $this->attempt(fn ($s) => $s->removeAdjustment($line), 'statement', __('Adjustment removed.'));
    }

    public function with(): array
    {
        $settlement = Settlement::query()->with(['doctor.staff', 'lines'])->findOrFail($this->settlementId);
        $lines = $settlement->lines->groupBy('section');

        return [
            's' => $settlement,
            'income' => $lines['income'] ?? collect(),
            'shared' => ($lines['deduction'] ?? collect())->where('bearer', 'shared'),
            'doctorCosts' => ($lines['deduction'] ?? collect())->where('bearer', 'doctor'),
            'share' => $lines['share'] ?? collect(),
            'adjustments' => $lines['adjustment'] ?? collect(),
            'canEdit' => Gate::allows('settlements.create') && $settlement->isDraft(),
            'canApprove' => Gate::allows('settlements.approve'),
            'canPay' => Gate::allows('settlements.create'),
            'methods' => SettlementWorkflow::methods(),
            'voucher' => $settlement->voucher,
            'plans' => SettlementPlan::query()->whereIn('id', $settlement->lines->pluck('settlement_plan_id')->filter()->unique())->with('rules')->orderBy('effective_from')->get(),
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <flux:heading size="xl" level="1">{{ $s->settlement_no }} · {{ $s->doctor->name }}</flux:heading>
            <flux:subheading>
                {{ $s->periodLabel() }} · <flux:badge size="sm" :color="$s->status->color()">{{ $s->status->label() }}</flux:badge>
                @if ($s->calculated_at)
                    · {{ __('worked out :when', ['when' => $s->calculated_at->format('j M Y, g:i a')]) }}
                @endif
            </flux:subheading>
        </div>
        <div class="flex gap-2">
            @if ($canEdit)
                <flux:button size="sm" icon="arrow-path" wire:click="recalculate">{{ __('Work out again') }}</flux:button>
            @endif
            <flux:button size="sm" icon="printer" :href="route('settlements.print', $s)" target="_blank">{{ __('Print') }}</flux:button>
            <flux:button size="sm" variant="ghost" icon="arrow-left" :href="route('settlements.statements')" wire:navigate>{{ __('All statements') }}</flux:button>
        </div>
    </div>

    @if ($notice !== '')
        <flux:callout variant="success" icon="check-circle" :heading="$notice" />
    @endif
    @error('statement') <flux:callout variant="danger" icon="exclamation-triangle" :heading="$message" /> @enderror
    @error('workflow') <flux:callout variant="danger" icon="exclamation-triangle" :heading="$message" /> @enderror

    {{-- M10-05: approve, pay, void --}}
    @if ($s->status === SettlementStatus::Void)
        <flux:callout variant="danger" icon="x-circle" :heading="__('Voided on :date', ['date' => $s->voided_at?->format('j M Y')])">
            <flux:callout.text>{{ $s->void_reason }}</flux:callout.text>
        </flux:callout>
    @else
        <flux:card class="flex flex-col gap-3">
            @if ($s->status === SettlementStatus::Draft)
                <flux:text>{{ __('Check the lines below. Once approved, the figures are frozen.') }}</flux:text>
                @if ($canApprove)
                    <div><flux:button variant="primary" icon="check" wire:click="approve" wire:confirm="{{ __('Approve this statement? It can no longer be worked out again or adjusted.') }}">{{ __('Approve') }}</flux:button></div>
                @else
                    <flux:text class="text-sm text-zinc-500">{{ __('Waiting for approval by the owner.') }}</flux:text>
                @endif
            @elseif ($s->status === SettlementStatus::Approved)
                <flux:text>{{ __('Approved :when.', ['when' => $s->approved_at?->format('j M Y')]) }}</flux:text>
                @if ($voucher && $voucher->status->value !== 'void')
                    <flux:text>
                        {{ __('Payment voucher') }}
                        <flux:link :href="route('expenses.voucher', $voucher)" wire:navigate>{{ $voucher->voucher_no }}</flux:link>
                        · {{ $voucher->status->label() }}. {{ __('The statement is paid when the voucher is.') }}
                    </flux:text>
                @elseif ($canPay && (float) $s->payable > 0)
                    <form wire:submit="writeVoucher" class="flex flex-wrap items-end gap-2">
                        <flux:select wire:model="method" :label="__('Pay by')" class="max-w-40">
                            @foreach ($methods as $value => $label)
                                <flux:select.option :value="$value">{{ $label }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:input wire:model="reference" :label="__('Reference')" :placeholder="__('bKash TrxID, cheque no… (optional now)')" class="max-w-64" />
                        <flux:button type="submit" variant="primary" icon="banknotes">{{ __('Write payment voucher for :amount', ['amount' => Money::format($s->payable)]) }}</flux:button>
                    </form>
                @elseif ((float) $s->payable <= 0)
                    <flux:text class="text-sm text-zinc-500">{{ __('Nothing is payable on this statement.') }}</flux:text>
                @endif
            @elseif ($s->status === SettlementStatus::Paid && $voucher)
                <flux:text>
                    {{ __('Paid by') }} <flux:link :href="route('expenses.voucher', $voucher)" wire:navigate>{{ $voucher->voucher_no }}</flux:link>
                    {{ __('on :date', ['date' => $voucher->voucher_date->format('j M Y')]) }}.
                </flux:text>
            @endif

            @if ($s->status !== SettlementStatus::Paid && ($s->isDraft() ? $canPay : $canApprove))
                <details class="text-sm">
                    <summary class="cursor-pointer text-zinc-500">{{ __('Void this statement') }}</summary>
                    <form wire:submit="voidStatement" class="mt-2 flex flex-wrap items-end gap-2">
                        <flux:input wire:model="voidReason" :label="__('Why')" class="max-w-md" />
                        <flux:button type="submit" variant="danger" size="sm" wire:confirm="{{ __('Void this statement?') }}">{{ __('Void') }}</flux:button>
                    </form>
                </details>
            @endif
        </flux:card>
    @endif
    @foreach ($s->notes ?? [] as $note)
        <flux:callout variant="warning" icon="exclamation-triangle" :heading="$note" />
    @endforeach

    <div class="grid gap-3 sm:grid-cols-3 lg:grid-cols-6">
        @foreach (['income' => 'Income', 'deductions_shared' => 'Costs before sharing', 'share' => 'Doctor\'s share', 'deductions_doctor' => 'Doctor\'s own costs', 'adjustments' => 'Adjustments', 'payable' => 'Payable'] as $k => $label)
            <flux:card>
                <div class="text-sm text-zinc-500">{{ __($label) }}</div>
                <div @class(['text-xl font-semibold', 'text-green-700 dark:text-green-500' => $k === 'payable'])>{{ Money::format($s->$k) }}</div>
            </flux:card>
        @endforeach
    </div>
    <flux:text class="text-sm text-zinc-500">
        {{ __('The clinic keeps :amount of this doctor\'s income, before paying the costs.', ['amount' => Money::format($s->clinic_part)]) }}
        @foreach ($plans as $p)
            <br>{{ __('Plan from :date:', ['date' => $p->effective_from->format('j M Y')]) }} {{ $p->summary() }}
        @endforeach
    </flux:text>

    @foreach ([[__('Income'), $income], [__('Costs taken off before sharing'), $shared], [__('Doctor\'s share'), $share], [__('Costs the doctor bears'), $doctorCosts]] as [$title, $rows])
        @if ($rows->isNotEmpty())
            <div class="flex flex-col gap-2">
                <div class="flex items-baseline justify-between">
                    <flux:heading size="lg">{{ $title }}</flux:heading>
                    <flux:text class="font-medium">{{ Money::format(Money::fromPaisa($rows->sum(fn ($l) => Money::toPaisa((string) $l->amount)))) }}</flux:text>
                </div>
                <flux:table>
                    <flux:table.columns>
                        <flux:table.column>{{ __('Date') }}</flux:table.column>
                        <flux:table.column>{{ __('What') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Amount') }}</flux:table.column>
                    </flux:table.columns>
                    <flux:table.rows>
                        @foreach ($rows as $l)
                            <flux:table.row :key="'l'.$l->id">
                                <flux:table.cell class="whitespace-nowrap">{{ $l->occurred_on->format('j M') }}</flux:table.cell>
                                <flux:table.cell class="text-sm">{{ $l->description }}</flux:table.cell>
                                <flux:table.cell align="end" @class(['text-red-600' => str_starts_with((string) $l->amount, '-')])>{{ Money::format($l->amount) }}</flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            </div>
        @endif
    @endforeach

    <div class="flex flex-col gap-2">
        <flux:heading size="lg">{{ __('Adjustments') }}</flux:heading>
        @if ($adjustments->isNotEmpty())
            <flux:table>
                <flux:table.rows>
                    @foreach ($adjustments as $l)
                        <flux:table.row :key="'a'.$l->id">
                            <flux:table.cell class="text-sm">{{ $l->description }}</flux:table.cell>
                            <flux:table.cell align="end" @class(['text-red-600' => str_starts_with((string) $l->amount, '-')])>{{ Money::format($l->amount) }}</flux:table.cell>
                            <flux:table.cell align="end">
                                @if ($canEdit)
                                    <flux:button size="xs" variant="ghost" icon="x-mark" wire:click="removeAdjustment({{ $l->id }})" wire:confirm="{{ __('Remove this adjustment?') }}" :aria-label="__('Remove')" />
                                @endif
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        @else
            <flux:text class="text-sm text-zinc-500">{{ __('None.') }}</flux:text>
        @endif
        @if ($canEdit)
            <form wire:submit="addAdjustment" class="flex flex-wrap items-end gap-2">
                <flux:input wire:model="amount" :label="__('Amount (৳, minus to take off)')" placeholder="-2000" class="max-w-40" />
                <flux:input wire:model="reason" :label="__('For')" :placeholder="__('e.g. advance taken on 3 Jan')" class="max-w-md" />
                <flux:button type="submit">{{ __('Add') }}</flux:button>
            </form>
            @error('adjustment') <flux:text class="text-sm text-red-600">{{ $message }}</flux:text> @enderror
        @endif
    </div>
</div>
