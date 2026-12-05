<?php

use App\Enums\PaymentVoucherStatus;
use App\Models\PaymentVoucher;
use App\Support\Money;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/*
 * Payment vouchers (M08-03): the newest first, by status, with "New voucher". Filters
 * by date, category, payee and method come with the expense list (M08-05).
 */
new #[Title('Payment vouchers')] class extends Component {
    use WithPagination;

    #[Url]
    public string $status = 'open'; // open (draft + approved) | paid | void | all

    public function mount(): void
    {
        Gate::authorize('expenses.view');
    }

    public function updatingStatus(): void
    {
        $this->resetPage();
    }

    public function with(): array
    {
        return [
            'vouchers' => PaymentVoucher::query()->with('category.parent')
                ->when($this->status === 'open', fn ($q) => $q->whereIn('status', [PaymentVoucherStatus::Draft->value, PaymentVoucherStatus::Approved->value]))
                ->when(in_array($this->status, ['paid', 'void'], true), fn ($q) => $q->where('status', $this->status))
                ->orderByDesc('voucher_date')->orderByDesc('id')
                ->paginate(50),
            'waiting' => PaymentVoucher::query()->where('status', PaymentVoucherStatus::Draft->value)->count(),
            'canCreate' => Gate::allows('expenses.create'),
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Payment vouchers') }}</flux:heading>
            <flux:subheading>{{ __('Every taka paid out: written as a draft, approved by the manager, then paid.') }}</flux:subheading>
        </div>
        @if ($canCreate)
            <flux:button variant="primary" icon="plus" x-on:click="$wire.dispatch('open-voucher-form')">{{ __('New voucher') }}</flux:button>
        @endif
    </div>

    <flux:radio.group wire:model.live="status" variant="segmented" size="sm">
        <flux:radio value="open" :label="__('To approve / pay')" />
        <flux:radio value="paid" :label="__('Paid')" />
        <flux:radio value="void" :label="__('Void')" />
        <flux:radio value="all" :label="__('All')" />
    </flux:radio.group>

    @if ($waiting > 0 && $status === 'open')
        <flux:text>{{ trans_choice(':count draft waiting for approval.|:count drafts waiting for approval.', $waiting, ['count' => $waiting]) }}</flux:text>
    @endif

    <flux:table :paginate="$vouchers">
        <flux:table.columns>
            <flux:table.column>{{ __('Voucher') }}</flux:table.column>
            <flux:table.column>{{ __('Date') }}</flux:table.column>
            <flux:table.column>{{ __('Paid to') }}</flux:table.column>
            <flux:table.column>{{ __('For') }}</flux:table.column>
            <flux:table.column align="end">{{ __('Amount') }}</flux:table.column>
            <flux:table.column>{{ __('Status') }}</flux:table.column>
        </flux:table.columns>
        <flux:table.rows>
            @forelse ($vouchers as $pv)
                <flux:table.row :key="'pv'.$pv->id">
                    <flux:table.cell><flux:link :href="route('expenses.voucher', $pv)" wire:navigate class="font-mono">{{ $pv->voucher_no }}</flux:link></flux:table.cell>
                    <flux:table.cell>{{ $pv->voucher_date->format('j M Y') }}</flux:table.cell>
                    <flux:table.cell>{{ $pv->payee_name }}</flux:table.cell>
                    <flux:table.cell class="text-sm">{{ $pv->category->fullName() }}</flux:table.cell>
                    <flux:table.cell align="end" class="font-medium">{{ Money::format($pv->amount) }}</flux:table.cell>
                    <flux:table.cell><flux:badge size="sm" :color="$pv->status->color()">{{ $pv->status->label() }}</flux:badge></flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="6" class="text-center text-zinc-500">{{ __('No vouchers here.') }}</flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>

    <livewire:expenses.voucher-form />
</div>
