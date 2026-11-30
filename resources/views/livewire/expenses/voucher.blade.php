<?php

use App\Actions\Expenses\PaymentVouchers;
use App\Enums\PaymentVoucherStatus;
use App\Models\PaymentVoucher;
use App\Support\Money;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/*
 * One payment voucher (M08-03): its details and the next step — approve (manager), mark
 * paid (manager / accountant), void with a reason (accountant).
 */
new class extends Component {
    public PaymentVoucher $voucher;

    public string $paidOn = '';

    public string $voidReason = '';

    public ?string $flash = null;

    public function mount(PaymentVoucher $voucher): void
    {
        Gate::authorize('expenses.view');
        $this->voucher = $voucher;
        $this->paidOn = today()->toDateString();
    }

    #[On('voucher-saved')]
    public function refreshVoucher(): void
    {
        $this->voucher->refresh();
    }

    private function run(callable $step, string $message, string $errorKey = 'status'): void
    {
        $this->resetErrorBag();
        $this->flash = null;
        try {
            $this->voucher = $step();
        } catch (ValidationException $e) {
            $this->addError($errorKey, collect($e->errors())->flatten()->first());

            return;
        }
        $this->flash = $message;
    }

    public function approve(PaymentVouchers $v): void
    {
        $this->run(fn () => $v->approve($this->voucher), __('Approved.'));
    }

    public function pay(PaymentVouchers $v): void
    {
        $this->run(fn () => $v->pay($this->voucher, $this->paidOn), __('Marked as paid.'));
        if ($this->flash) {
            $this->modal('pay')->close();
        }
    }

    public function void(PaymentVouchers $v): void
    {
        $this->run(fn () => $v->void($this->voucher, $this->voidReason), __('Voucher voided.'), 'voidReason');
        if ($this->flash) {
            $this->modal('void')->close();
        }
    }

    public function with(): array
    {
        $pv = $this->voucher->load(['payee', 'category.parent', 'creator:id,name', 'approver:id,name', 'payer:id,name', 'media']);
        $user = auth()->user();
        $draft = $pv->status === PaymentVoucherStatus::Draft;

        return [
            'pv' => $pv,
            'bill' => $pv->getFirstMedia('bill'),
            'canEdit' => $draft && ($user->can('expenses.update') || ($user->can('expenses.create') && $pv->created_by === $user->id)),
            'canApprove' => $draft && $user->can('expenses.approve'),
            'canPay' => $pv->status === PaymentVoucherStatus::Approved && $user->canAny(['expenses.approve', 'expenses.update']),
            'canVoid' => $pv->status !== PaymentVoucherStatus::Void && $user->can('expenses.void'),
        ];
    }

    public function rendering($view): void
    {
        $view->title($this->voucher->voucher_no);
    }
}; ?>

<div class="flex max-w-3xl flex-col gap-6 p-6">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:button variant="ghost" size="sm" icon="arrow-left" :href="route('expenses.vouchers')" wire:navigate>{{ __('Payment vouchers') }}</flux:button>
            <div class="mt-2 flex flex-wrap items-center gap-3">
                <flux:heading size="xl" level="1" class="font-mono">{{ $pv->voucher_no }}</flux:heading>
                <flux:badge :color="$pv->status->color()">{{ $pv->status->label() }}</flux:badge>
            </div>
            <flux:subheading>{{ $pv->voucher_date->format('D j M Y') }}{{ $pv->legacy_voucher_no ? ' · '.__('paper no. :no', ['no' => $pv->legacy_voucher_no]) : '' }}</flux:subheading>
        </div>
        <div class="flex flex-wrap gap-2">
            <flux:button icon="printer" :href="route('expenses.voucher.print', $pv)" target="_blank">{{ __('Print') }}</flux:button>
            @if ($canEdit)
                <flux:button icon="pencil-square" x-on:click="$wire.dispatch('open-voucher-form', { voucherId: {{ $pv->id }} })">{{ __('Change') }}</flux:button>
            @endif
            @if ($canApprove)
                <flux:button variant="primary" icon="check" wire:click="approve" wire:confirm="{{ __('Approve paying :amount to :name?', ['amount' => Money::format($pv->amount), 'name' => $pv->payee_name]) }}">{{ __('Approve') }}</flux:button>
            @endif
            @if ($canPay)
                <flux:modal.trigger name="pay"><flux:button variant="primary" icon="banknotes">{{ __('Mark paid') }}</flux:button></flux:modal.trigger>
            @endif
            @if ($canVoid)
                <flux:modal.trigger name="void"><flux:button variant="ghost" icon="no-symbol">{{ __('Void') }}</flux:button></flux:modal.trigger>
            @endif
        </div>
    </div>

    @if ($flash)
        <flux:callout variant="success" icon="check-circle" :heading="$flash" />
    @endif
    @error('status')
        <flux:callout variant="danger" icon="x-circle" :heading="$message" />
    @enderror
    @if ($pv->status === \App\Enums\PaymentVoucherStatus::Void)
        <flux:callout variant="danger" icon="no-symbol" :heading="__('Void: :reason', ['reason' => $pv->void_reason])" />
    @endif

    <flux:card>
        <dl class="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
            <div><dt class="text-zinc-500">{{ __('Paid to') }}</dt><dd class="font-medium">{{ $pv->payee_name }}{{ $pv->payee ? ' · '.$pv->payee->type->label() : '' }}</dd></div>
            <div><dt class="text-zinc-500">{{ __('Amount') }}</dt><dd class="text-lg font-semibold">{{ Money::format($pv->amount) }}</dd></div>
            <div><dt class="text-zinc-500">{{ __('For') }}</dt><dd>{{ $pv->category->fullName() }}</dd></div>
            <div><dt class="text-zinc-500">{{ __('Paid by') }}</dt><dd>{{ $pv->method->label() }}{{ $pv->reference ? ' · '.$pv->reference : '' }}</dd></div>
            <div class="sm:col-span-2"><dt class="text-zinc-500">{{ __('What for') }}</dt><dd>{{ $pv->description }}</dd></div>
            <div class="sm:col-span-2"><dt class="text-zinc-500">{{ __('In words') }}</dt><dd>{{ Money::inWords($pv->amount) }}</dd></div>
        </dl>
    </flux:card>

    <div class="grid gap-3 text-sm sm:grid-cols-3">
        <div><div class="text-zinc-500">{{ __('Written by') }}</div>{{ $pv->creator?->name ?? '—' }} <div class="text-xs text-zinc-500">{{ $pv->created_at->format('j M, H:i') }}</div></div>
        <div><div class="text-zinc-500">{{ __('Approved by') }}</div>{{ $pv->approver?->name ?? '—' }} <div class="text-xs text-zinc-500">{{ $pv->approved_at?->format('j M, H:i') }}</div></div>
        <div><div class="text-zinc-500">{{ __('Paid out by') }}</div>{{ $pv->payer?->name ?? '—' }} <div class="text-xs text-zinc-500">{{ $pv->paid_at?->format('j M, H:i') }}</div></div>
    </div>

    @if ($bill)
        <div class="flex items-center gap-3">
            @if (str_starts_with((string) $bill->mime_type, 'image/'))
                <a href="{{ route('expenses.voucher.bill', $pv) }}" target="_blank"><img src="{{ route('expenses.voucher.bill', [$pv, 'thumb']) }}" alt="{{ __('Bill') }}" class="h-32 rounded border border-zinc-200 object-contain dark:border-zinc-700"></a>
            @else
                <flux:button icon="document" :href="route('expenses.voucher.bill', $pv)" target="_blank">{{ __('Bill (PDF)') }}</flux:button>
            @endif
        </div>
    @endif

    @if ($canPay)
        <flux:modal name="pay" class="w-full max-w-sm">
            <form wire:submit="pay" class="flex flex-col gap-4">
                <flux:heading size="lg">{{ __('Mark :amount as paid', ['amount' => Money::format($pv->amount)]) }}</flux:heading>
                <flux:input type="date" wire:model="paidOn" :label="__('Paid on')" :description="__('The voucher takes this date: the day the money left.')" />
                <flux:error name="status" />
                <flux:button type="submit" variant="primary" class="self-start">{{ __('Mark paid') }}</flux:button>
            </form>
        </flux:modal>
    @endif
    @if ($canVoid)
        <flux:modal name="void" class="w-full max-w-sm">
            <form wire:submit="void" class="flex flex-col gap-4">
                <flux:heading size="lg">{{ __('Void :no?', ['no' => $pv->voucher_no]) }}</flux:heading>
                <flux:input wire:model="voidReason" :label="__('Why?')" :placeholder="__('e.g. entered twice')" />
                <flux:error name="voidReason" />
                <flux:button type="submit" variant="danger" class="self-start">{{ __('Void voucher') }}</flux:button>
            </form>
        </flux:modal>
    @endif

    <livewire:expenses.voucher-form />
</div>
