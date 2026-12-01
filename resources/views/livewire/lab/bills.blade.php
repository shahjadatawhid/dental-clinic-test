<?php

use App\Actions\Lab\LabBills;
use App\Enums\PaymentMethod;
use App\Models\Lab;
use App\Support\Money;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/*
 * Lab bills due (M11-04): per lab, orders whose charge is not yet paid. Tick the ones on
 * the lab's bill and write one payment voucher for them; it is approved and paid like
 * any voucher, and the orders follow.
 */
new #[Title('Lab bills due')] class extends Component {
    #[Url]
    public string $lab = '';

    /** @var array<int|string, bool> order id => ticked */
    public array $pick = [];

    /** @var array<int|string, string> order id => amount (blank = all that is open) */
    public array $amounts = [];

    public string $method = 'cash';

    public string $reference = '';

    public ?string $flash = null;

    public function mount(): void
    {
        abort_unless(Gate::allows('lab.view_cost'), 403);
        $this->lab = $this->lab ?: (string) (Lab::query()->whereHas('orders', fn ($q) => $q->whereNotNull('cost')->where('payment_status', '!=', 'paid'))->orderBy('name')->value('id') ?? '');
    }

    public function updatedLab(): void
    {
        $this->pick = [];
        $this->amounts = [];
        $this->resetErrorBag();
    }

    public function write(LabBills $bills): void
    {
        $this->resetErrorBag();
        $this->flash = null;
        $chosen = collect($this->pick)->filter()->keys()->mapWithKeys(fn ($id) => [$id => $this->amounts[$id] ?? ''])->all();
        try {
            $pv = $bills->writeVoucher(Lab::findOrFail((int) $this->lab), $chosen, ['method' => $this->method, 'reference' => $this->reference ?: null]);
        } catch (ValidationException $e) {
            $this->addError('bill', collect($e->errors())->flatten()->first());

            return;
        }
        $this->pick = [];
        $this->amounts = [];
        $this->reference = '';
        $this->flash = __('Voucher :no written for :amount — approve and pay it under Payment vouchers.', ['no' => $pv->voucher_no, 'amount' => Money::format($pv->amount)]);
    }

    public function with(LabBills $bills): array
    {
        $lab = $this->lab ? Lab::find((int) $this->lab) : null;
        $due = $lab ? $bills->due($lab) : collect();
        $picked = $due->filter(fn ($row) => ! empty($this->pick[$row['order']->id]));

        return [
            'labs' => Lab::query()->orderBy('name')->get(['id', 'name']),
            'due' => $due,
            'total' => Money::add('0.00', ...$due->pluck('open')->all()),
            'pickedTotal' => Money::add('0.00', ...$picked->map(fn ($row) => Money::normalize((string) ($this->amounts[$row['order']->id] ?? '')) ?? $row['open'])->all()),
            'methods' => PaymentMethod::cases(),
            'canPay' => Gate::allows('expenses.create'),
            'needsReference' => PaymentMethod::tryFrom($this->method)?->needsReference() ?? false,
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('Lab bills due') }}</flux:heading>
        <flux:subheading>{{ __('Lab work whose charge is not yet paid. Tick what is on the lab\'s bill and write one voucher for it.') }}</flux:subheading>
    </div>

    <flux:select wire:model.live="lab" class="max-w-72">
        <flux:select.option value="">{{ __('Choose a lab…') }}</flux:select.option>
        @foreach ($labs as $l)
            <flux:select.option :value="$l->id">{{ $l->name }}</flux:select.option>
        @endforeach
    </flux:select>

    @if ($flash)
        <flux:callout variant="success" icon="check-circle" :heading="$flash" />
    @endif
    @error('bill')
        <flux:callout variant="danger" icon="x-circle" :heading="$message" />
    @enderror

    @if ($lab !== '')
        <flux:table>
            <flux:table.columns>
                <flux:table.column />
                <flux:table.column>{{ __('Order') }}</flux:table.column>
                <flux:table.column>{{ __('Patient') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Charge') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Paid') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Still to pay') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Pay now') }}</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @forelse ($due as $row)
                    @php $o = $row['order']; @endphp
                    <flux:table.row :key="'lb'.$o->id">
                        <flux:table.cell>@if ($canPay)<flux:checkbox wire:model.live="pick.{{ $o->id }}" />@endif</flux:table.cell>
                        <flux:table.cell>
                            <span class="font-mono">{{ $o->order_no }}</span>
                            <div class="text-xs text-zinc-500">{{ $o->work_type->label() }}{{ $o->sent_on ? ' · '.__('sent :d', ['d' => $o->sent_on->format('j M')]) : '' }}</div>
                        </flux:table.cell>
                        <flux:table.cell>{{ $o->patient->full_name }} <span class="font-mono text-xs text-zinc-500">{{ $o->patient->patient_code }}</span></flux:table.cell>
                        <flux:table.cell align="end">{{ Money::format($o->cost) }}</flux:table.cell>
                        <flux:table.cell align="end">
                            {{ Money::format($o->paid_total) }}
                            @if ($row['waiting'] !== '0.00')
                                <div class="text-xs text-amber-700">{{ __(':amount on a voucher', ['amount' => Money::format($row['waiting'])]) }}</div>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell align="end" class="font-medium">{{ Money::format($row['open']) }}</flux:table.cell>
                        <flux:table.cell align="end">
                            @if ($canPay && ! empty($pick[$o->id]))
                                <flux:input wire:model.live.debounce.400ms="amounts.{{ $o->id }}" size="sm" class="ms-auto max-w-28" inputmode="decimal" :placeholder="$row['open']" />
                            @endif
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="7" class="text-center text-zinc-500">{{ __('Nothing to pay this lab.') }}</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
        <div class="flex flex-wrap items-end gap-3">
            <div class="text-sm">{{ __('Still to pay this lab: :total', ['total' => Money::format($total)]) }}</div>
            @if ($canPay && $due->isNotEmpty())
                <div class="ms-auto flex flex-wrap items-end gap-2">
                    <flux:select wire:model.live="method" size="sm" :label="__('Pay by')">
                        @foreach ($methods as $m)
                            <flux:select.option :value="$m->value">{{ $m->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    @if ($needsReference)
                        <flux:input wire:model="reference" size="sm" :label="__('Transaction ref.')" :placeholder="__('or add it before paying')" />
                    @endif
                    <flux:button variant="primary" icon="document-minus" wire:click="write">{{ __('Write payment voucher (:amount)', ['amount' => Money::format($pickedTotal)]) }}</flux:button>
                </div>
            @endif
        </div>
    @endif
</div>
