<?php

use App\Actions\Expenses\PaymentVouchers;
use App\Enums\PaymentMethod;
use App\Models\ExpenseCategory;
use App\Models\Payee;
use App\Models\PaymentVoucher;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

/*
 * Write or change a payment voucher (M08-03). Opened with the `open-voucher-form` event
 * (voucherId to edit a draft). The number is given when it is first saved.
 */
new class extends Component {
    use WithFileUploads;

    public ?int $voucherId = null;

    public array $form = [];

    /** @var \Livewire\Features\SupportFileUploads\TemporaryUploadedFile|null */
    public $bill = null;

    public string $payeeMode = 'list'; // list | typed

    #[On('open-voucher-form')]
    public function open(?int $voucherId = null): void
    {
        Gate::authorize('expenses.create');
        $this->reset();
        $this->resetErrorBag();
        $this->voucherId = $voucherId;
        $pv = $voucherId ? PaymentVoucher::findOrFail($voucherId) : null;
        $this->form = [
            'voucher_date' => $pv?->voucher_date->toDateString() ?? today()->toDateString(),
            'payee_id' => (string) $pv?->payee_id,
            'payee_name' => $pv && $pv->payee_id === null ? $pv->payee_name : '',
            'expense_category_id' => (string) $pv?->expense_category_id,
            'amount' => $pv?->amount ?? '',
            'method' => $pv?->method->value ?? 'cash',
            'reference' => (string) $pv?->reference,
            'description' => (string) $pv?->description,
            'legacy_voucher_no' => (string) $pv?->legacy_voucher_no,
        ];
        $this->payeeMode = $pv && $pv->payee_id === null ? 'typed' : 'list';
        $this->modal('voucher-form')->show();
    }

    public function save(PaymentVouchers $vouchers): void
    {
        $this->resetErrorBag();
        $input = $this->form;
        if ($this->payeeMode === 'typed') {
            $input['payee_id'] = null;
        } else {
            $input['payee_name'] = null;
        }
        try {
            $pv = $this->voucherId
                ? $vouchers->update(PaymentVoucher::findOrFail($this->voucherId), $input, $this->bill)
                : $vouchers->create($input, bill: $this->bill);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $f => $m) {
                $this->addError($f === 'bill' ? 'bill' : "form.{$f}", $m[0]);
            }

            return;
        }
        $this->modal('voucher-form')->close();
        $this->dispatch('voucher-saved', voucherId: $pv->id);
        $this->redirectRoute('expenses.voucher', $pv, navigate: true);
    }

    public function with(): array
    {
        $categories = ExpenseCategory::query()->active()->with('parent')->get()
            ->sortBy(fn ($c) => [$c->parent?->sort_order ?? $c->sort_order, $c->parent_id === null ? 0 : 1, $c->sort_order, $c->name])->values();

        return [
            'payees' => Payee::query()->active()->orderBy('name')->get(['id', 'name', 'type']),
            'categories' => $categories,
            'methods' => PaymentMethod::cases(),
            'needsReference' => PaymentMethod::tryFrom((string) ($this->form['method'] ?? ''))?->needsReference() ?? false,
        ];
    }
}; ?>

<div>
    <flux:modal name="voucher-form" class="w-full max-w-xl">
        @if ($form)
            <form wire:submit="save" class="flex flex-col gap-4">
                <flux:heading size="lg">{{ $voucherId ? __('Change voucher') : __('New payment voucher') }}</flux:heading>

                <div class="grid gap-3 sm:grid-cols-2">
                    <flux:input type="date" wire:model="form.voucher_date" :label="__('Date')" />
                    <flux:input wire:model="form.amount" :label="__('Amount (৳)')" inputmode="decimal" />
                </div>

                <div class="flex flex-col gap-2">
                    <flux:radio.group wire:model.live="payeeMode" variant="segmented" size="sm" :label="__('Paid to')">
                        <flux:radio value="list" :label="__('From the list')" />
                        <flux:radio value="typed" :label="__('Someone else')" />
                    </flux:radio.group>
                    @if ($payeeMode === 'list')
                        <flux:select wire:model="form.payee_id" :placeholder="__('Choose…')">
                            @foreach ($payees as $p)
                                <flux:select.option :value="$p->id">{{ $p->name }} ({{ $p->type->label() }})</flux:select.option>
                            @endforeach
                        </flux:select>
                    @else
                        <flux:input wire:model="form.payee_name" :placeholder="__('e.g. Rickshaw to the lab')" />
                    @endif
                </div>

                <flux:select wire:model="form.expense_category_id" :label="__('For')" :placeholder="__('Choose…')">
                    @foreach ($categories as $c)
                        <flux:select.option :value="$c->id">{{ $c->fullName() }}</flux:select.option>
                    @endforeach
                </flux:select>

                <div class="grid gap-3 sm:grid-cols-2">
                    <flux:select wire:model.live="form.method" :label="__('Paid by')">
                        @foreach ($methods as $m)
                            <flux:select.option :value="$m->value">{{ $m->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    @if ($needsReference)
                        <flux:input wire:model="form.reference" :label="__('Transaction ref.')" />
                    @endif
                </div>

                <flux:input wire:model="form.description" :label="__('What for')" :placeholder="__('e.g. November electricity bill')" />
                <div class="grid gap-3 sm:grid-cols-2">
                    <flux:input wire:model="form.legacy_voucher_no" :label="__('Paper voucher no.')" :placeholder="__('optional')" />
                    <div>
                        <flux:input type="file" wire:model="bill" accept="image/jpeg,image/png,image/webp,application/pdf" :label="__('Bill photo / PDF')" />
                        <flux:error name="bill" />
                    </div>
                </div>

                @foreach (['voucher_date', 'amount', 'payee_id', 'payee_name', 'expense_category_id', 'method', 'reference', 'description', 'legacy_voucher_no', 'status'] as $f)
                    <flux:error :name="'form.'.$f" />
                @endforeach

                <flux:button type="submit" variant="primary" class="self-start" wire:loading.attr="disabled">{{ $voucherId ? __('Save changes') : __('Save as draft') }}</flux:button>
            </form>
        @endif
    </flux:modal>
</div>
