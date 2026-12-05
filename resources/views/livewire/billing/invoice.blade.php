<?php

use App\Actions\Billing\Discounts;
use App\Actions\Billing\InvoiceDrafts;
use App\Models\Invoice;
use App\Models\Procedure;
use App\Support\Money;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/*
 * One bill: while a draft, add or take out lines and issue it; once issued, the number,
 * lines and totals are fixed (payments come in M07-05).
 */
new class extends Component {
    public Invoice $invoice;

    public array $line = ['procedure_id' => '', 'description' => '', 'qty' => '1', 'unit_price' => ''];

    public function mount(Invoice $invoice): void
    {
        Gate::authorize('invoices.view');
        $this->invoice = $invoice;
    }

    /** Picking a catalog procedure fills in its name and price. */
    public function updatedLineProcedureId(): void
    {
        $p = Procedure::find($this->line['procedure_id']);
        $this->line['description'] = $p?->name ?? '';
        $this->line['unit_price'] = $p?->default_price ?? '';
    }

    public function addLine(InvoiceDrafts $drafts): void
    {
        Gate::authorize('invoices.update');
        $this->resetErrorBag();

        try {
            $drafts->addItem($this->invoice, $this->line);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError($field === 'invoice' ? 'invoice' : "line.{$field}", $messages[0]);
            }

            return;
        }

        $this->reset('line');
        $this->invoice->refresh();
    }

    public function removeLine(int $itemId, InvoiceDrafts $drafts): void
    {
        Gate::authorize('invoices.update');
        $this->resetErrorBag();

        try {
            $this->invoice = $drafts->removeItem($this->invoice->items()->findOrFail($itemId));
        } catch (ValidationException $e) {
            $this->addError('invoice', collect($e->errors())->flatten()->first());
        }
    }

    /** Discount form (M07-11): on one line (item id) or on the whole bill (null). */
    public ?int $discountItemId = null;

    public array $discount = ['mode' => 'amount', 'value' => '', 'reason' => ''];

    public function openDiscount(?int $itemId = null): void
    {
        Gate::authorize('invoices.update');
        $this->discountItemId = $itemId;
        $item = $itemId ? $this->invoice->activeItems()->findOrFail($itemId) : null;
        $this->discount = [
            'mode' => 'amount',
            'value' => $item && $item->discount_amount !== '0.00' ? $item->discount_amount : '',
            'reason' => (string) $item?->discount_reason,
        ];
        $this->resetErrorBag();
        $this->modal('discount')->show();
    }

    public function saveDiscount(Discounts $discounts): void
    {
        Gate::authorize('invoices.update');
        $this->resetErrorBag();
        $input = [$this->discount['mode'] === 'percent' ? 'percent' : 'amount' => $this->discount['value'], 'reason' => $this->discount['reason']];
        try {
            $this->invoice = $this->discountItemId
                ? $discounts->onLine($this->invoice->activeItems()->findOrFail($this->discountItemId), $input)
                : $discounts->onBill($this->invoice, $input);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError(in_array($field, ['amount', 'percent'], true) ? 'discount.value' : 'discount.'.$field, $messages[0]);
            }

            return;
        }
        $this->modal('discount')->close();
    }

    /** Pay this bill from the patient's advance (M07-12). */
    public function useAdvance(\App\Actions\Billing\ApplyCredit $action): void
    {
        Gate::authorize('payments.create');
        $this->resetErrorBag();
        try {
            $action->handle($this->invoice->patient, $this->invoice);
        } catch (ValidationException $e) {
            $this->addError('invoice', collect($e->errors())->flatten()->first());

            return;
        }
        $this->invoice->refresh();
    }

    /** Write-offs (M07-14) */
    public string $writeOffAmount = '';

    public string $writeOffReason = '';

    public ?int $rejectingWriteOffId = null;

    public string $writeOffRejectReason = '';

    public function openWriteOff(): void
    {
        abort_unless(Gate::any(['refunds.request', 'refunds.approve']), 403);
        $this->writeOffAmount = Money::fromPaisa(max(0, app(\App\Actions\Billing\WriteOffs::class)->room($this->invoice->fresh())));
        $this->writeOffReason = '';
        $this->resetErrorBag();
        $this->modal('write-off')->show();
    }

    public function requestWriteOff(\App\Actions\Billing\WriteOffs $writeOffs): void
    {
        $this->resetErrorBag();
        try {
            $writeOffs->request($this->invoice, $this->writeOffAmount, $this->writeOffReason);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $f => $m) {
                $this->addError($f === 'reason' ? 'writeOffReason' : 'writeOffAmount', $m[0]);
            }

            return;
        }
        $this->modal('write-off')->close();
    }

    public function approveWriteOff(int $id, \App\Actions\Billing\WriteOffs $writeOffs): void
    {
        $this->resetErrorBag();
        try {
            $writeOffs->approve($this->invoice->writeOffs()->findOrFail($id));
        } catch (ValidationException $e) {
            $this->addError('invoice', collect($e->errors())->flatten()->first());

            return;
        }
        $this->invoice->refresh();
    }

    public function rejectWriteOff(\App\Actions\Billing\WriteOffs $writeOffs): void
    {
        $this->resetErrorBag();
        try {
            $writeOffs->reject($this->invoice->writeOffs()->findOrFail($this->rejectingWriteOffId), $this->writeOffRejectReason);
        } catch (ValidationException $e) {
            $this->addError('writeOffRejectReason', collect($e->errors())->flatten()->first());

            return;
        }
        $this->rejectingWriteOffId = null;
    }

    public function approveDiscount(Discounts $discounts): void
    {
        Gate::authorize('invoices.approve_discount');
        $this->resetErrorBag();
        try {
            $this->invoice = $discounts->approve($this->invoice);
        } catch (ValidationException $e) {
            $this->addError('invoice', collect($e->errors())->flatten()->first());
        }
    }

    public function issue(InvoiceDrafts $drafts): void
    {
        Gate::authorize('invoices.create');
        $this->resetErrorBag();

        try {
            $this->invoice = $drafts->issue($this->invoice);
        } catch (ValidationException $e) {
            $this->addError('invoice', collect($e->errors())->flatten()->first());

            return;
        }

        $this->modal('issue-invoice')->close();
    }

    public string $voidReason = '';

    public ?int $voidingReceiptId = null;

    public function voidInvoice(\App\Actions\Billing\VoidBilling $action): void
    {
        Gate::authorize('invoices.void');
        $this->resetErrorBag();

        try {
            $this->invoice = $action->invoice($this->invoice, $this->voidReason);
        } catch (ValidationException $e) {
            $this->addError('voidReason', collect($e->errors())->flatten()->first());

            return;
        }

        $this->modal('void-invoice')->close();
    }

    public function askVoidReceipt(int $receiptId): void
    {
        Gate::authorize('payments.void');
        $this->voidingReceiptId = $receiptId;
        $this->voidReason = '';
        $this->resetErrorBag();
        $this->modal('void-receipt')->show();
    }

    public function voidReceipt(\App\Actions\Billing\VoidBilling $action): void
    {
        Gate::authorize('payments.void');
        $this->resetErrorBag();
        $receipt = \App\Models\Receipt::whereHas('allocations', fn ($q) => $q->where('invoice_id', $this->invoice->id))->findOrFail($this->voidingReceiptId);

        try {
            $action->receipt($receipt, $this->voidReason);
        } catch (ValidationException $e) {
            $this->addError('voidReason', collect($e->errors())->flatten()->first());

            return;
        }

        $this->modal('void-receipt')->close();
        $this->invoice->refresh();
    }

    #[On('payment-recorded')]
    public function paymentRecorded(): void
    {
        $this->invoice->refresh();
    }

    public function with(): array
    {
        $invoice = $this->invoice->loadMissing(['patient', 'doctor.staff:id,full_name', 'visit:id,visit_date', 'discountApprover:id,name']);
        $discounts = app(Discounts::class);

        return [
            'items' => $invoice->items()->with('doctor.staff:id,full_name')->get(),
            'patient' => $invoice->patient,
            'isDraft' => $invoice->isDraft(),
            'canEdit' => $invoice->isDraft() && Gate::allows('invoices.update'),
            'canIssue' => $invoice->isDraft() && Gate::allows('invoices.create'),
            'canVoid' => $invoice->status !== \App\Enums\InvoiceStatus::Void && Gate::allows('invoices.void'),
            'canVoidReceipts' => Gate::allows('payments.void'),
            'canTakePayment' => $invoice->status->isOwed() && \App\Support\Money::toPaisa($invoice->balance) > 0 && Gate::allows('payments.create'),
            'payments' => Gate::allows('payments.view')
                ? $invoice->allocations()->with('receipt.methods')->get()
                : collect(),
            'procedures' => $invoice->isDraft() ? Procedure::active()->orderBy('name')->get(['id', 'name', 'code']) : collect(),
            'needsApproval' => $invoice->isDraft() && $discounts->needsApproval($invoice),
            'largestDiscount' => $invoice->isDraft() ? $discounts->largestPercent($invoice) : 0,
            'discountLimit' => $discounts->limit(),
            'canApprove' => Gate::allows('invoices.approve_discount'),
            'writeOffs' => $invoice->writeOffs()->with(['creator:id,name', 'decider:id,name'])->latest('id')->get(),
            'canAskWriteOff' => Gate::any(['refunds.request', 'refunds.approve']) && app(\App\Actions\Billing\WriteOffs::class)->room($invoice) > 0,
            'canDecideWriteOff' => Gate::allows('refunds.approve'),
            'patientCredit' => $invoice->status->isOwed() && Gate::allows('payments.create')
                ? app(\App\Services\BalanceService::class)->forPatient($invoice->patient)['credit']
                : '0.00',
        ];
    }

    public function rendering($view): void
    {
        $view->title(($this->invoice->invoice_no ?? __('Draft bill')).' · '.$this->invoice->patient->full_name);
    }
}; ?>

<div class="flex max-w-4xl flex-col gap-6 p-6">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:button variant="ghost" size="sm" icon="arrow-left" :href="route('billing.invoices')" wire:navigate>{{ __('Bills') }}</flux:button>
            <div class="mt-2 flex flex-wrap items-center gap-3">
                <flux:heading size="xl" level="1">{{ $invoice->invoice_no ?? __('Draft bill') }}</flux:heading>
                <flux:badge :color="$invoice->status->color()">{{ $invoice->status->label() }}</flux:badge>
                @if ($invoice->isOpeningBalance())
                    <flux:badge color="zinc">{{ __('Opening balance — from old records') }}</flux:badge>
                @endif
            </div>
            <flux:subheading class="mt-1 flex flex-wrap gap-x-3">
                <span class="font-medium text-zinc-800 dark:text-zinc-100">{{ $patient->summary() }}</span>
                <span class="font-mono">{{ $patient->patient_code }}</span>
                <span>{{ $invoice->invoice_date->format('j M Y') }}</span>
                @if ($invoice->doctor)
                    <span>{{ $invoice->doctor->staff->full_name }}</span>
                @endif
                @if ($invoice->visit)
                    <span>{{ __('visit of :date', ['date' => $invoice->visit->visit_date->format('j M')]) }}</span>
                @endif
            </flux:subheading>
        </div>
        <div class="flex gap-2">
            @can('patients.view')
                <flux:button icon="user" :href="route('patients.show', $patient)" wire:navigate>{{ __('Patient') }}</flux:button>
            @endcan
            @if ($canTakePayment && Money::toPaisa($patientCredit) > 0)
                <flux:button icon="arrows-right-left" wire:click="useAdvance" wire:confirm="{{ __('Use the patient\'s advance of :amount on this bill?', ['amount' => Money::format($patientCredit)]) }}">
                    {{ __('Use advance (:amount)', ['amount' => Money::format($patientCredit)]) }}
                </flux:button>
            @endif
            @if ($canTakePayment)
                <flux:button variant="primary" icon="banknotes" x-on:click="$wire.dispatch('take-payment', { patientId: {{ $patient->id }}, invoiceId: {{ $invoice->id }} })">{{ __('Take payment') }}</flux:button>
            @endif
            @unless ($isDraft)
                <flux:button icon="printer" :href="route('billing.invoice.print', $invoice)" target="_blank">{{ __('Print') }}</flux:button>
            @endunless
            @if ($canAskWriteOff)
                <flux:button variant="ghost" icon="scissors" wire:click="openWriteOff">{{ __('Write off') }}</flux:button>
            @endif
            @if ($canVoid)
                <flux:modal.trigger name="void-invoice">
                    <flux:button variant="ghost" icon="no-symbol">{{ __('Void bill') }}</flux:button>
                </flux:modal.trigger>
            @endif
            @if ($canIssue)
                <flux:modal.trigger name="issue-invoice">
                    <flux:button variant="primary" icon="check-badge">{{ __('Issue bill') }}</flux:button>
                </flux:modal.trigger>
            @endif
        </div>
    </div>

    @if ($invoice->status === \App\Enums\InvoiceStatus::Void)
        <flux:callout variant="danger" icon="no-symbol" :heading="__('Void: :reason', ['reason' => $invoice->void_reason])">
            <flux:callout.text>{{ __('Voided :when', ['when' => $invoice->voided_at?->format('j M Y H:i')]) }}</flux:callout.text>
        </flux:callout>
    @endif

    @if ($needsApproval)
        <flux:callout variant="warning" icon="shield-exclamation"
            :heading="__('Discount of :pct% is above the :limit% limit — a manager must approve it before the bill is issued.', ['pct' => round($largestDiscount, 1), 'limit' => rtrim(rtrim(number_format($discountLimit, 2), '0'), '.')])">
            @if ($canApprove)
                <x-slot name="actions">
                    <flux:button size="sm" variant="primary" wire:click="approveDiscount">{{ __('Approve discount') }}</flux:button>
                </x-slot>
            @endif
        </flux:callout>
    @elseif ($isDraft && $invoice->discount_approved_by)
        <flux:callout icon="shield-check" :heading="__('Discount approved by :name', ['name' => $invoice->discountApprover?->name ?? '?'])" />
    @endif

    @error('invoice')
        <flux:callout variant="danger" icon="x-circle" :heading="$message" />
    @enderror

    @if ($writeOffs->isNotEmpty())
        <flux:card class="flex flex-col gap-2">
            <flux:heading>{{ __('Write-offs') }}</flux:heading>
            @foreach ($writeOffs as $w)
                <div class="flex flex-wrap items-center justify-between gap-2 text-sm" wire:key="wo{{ $w->id }}">
                    <span>
                        <span class="font-medium">{{ Money::format($w->amount) }}</span>
                        <flux:badge size="sm" :color="match ($w->status) { 'approved' => 'zinc', 'rejected' => 'red', default => 'amber' }">{{ __(ucfirst($w->status)) }}</flux:badge>
                        · {{ $w->reason }}
                        <span class="text-xs text-zinc-500">· {{ __('asked by :name', ['name' => $w->creator?->name ?? '?']) }}{{ $w->decider ? ' · '.__('decided by :name', ['name' => $w->decider->name]) : '' }}{{ $w->decision_note ? ' · '.$w->decision_note : '' }}</span>
                    </span>
                    @if ($canDecideWriteOff && $w->status === 'requested')
                        <span class="flex gap-1">
                            <flux:button size="xs" variant="primary" wire:click="approveWriteOff({{ $w->id }})" wire:confirm="{{ __('Write off :amount? It will no longer be collected.', ['amount' => Money::format($w->amount)]) }}">{{ __('Approve') }}</flux:button>
                            <flux:button size="xs" variant="ghost" wire:click="$set('rejectingWriteOffId', {{ $w->id }})">{{ __('Reject') }}</flux:button>
                        </span>
                    @endif
                </div>
                @if ($rejectingWriteOffId === $w->id)
                    <form wire:submit="rejectWriteOff" class="flex flex-wrap items-end gap-2">
                        <flux:input wire:model="writeOffRejectReason" size="sm" :label="__('Why not?')" class="min-w-64" />
                        <flux:button type="submit" size="sm" variant="danger">{{ __('Reject') }}</flux:button>
                        <div class="w-full"><flux:error name="writeOffRejectReason" /></div>
                    </form>
                @endif
            @endforeach
        </flux:card>
    @endif
    @error('voidReason')
        <flux:callout variant="danger" icon="x-circle" :heading="$message" />
    @enderror

    <flux:card class="flex flex-col gap-4">
        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Item') }}</flux:table.column>
                <flux:table.column>{{ __('Tooth') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Qty') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Price') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Amount') }}</flux:table.column>
                @if ($canEdit)
                    <flux:table.column />
                @endif
            </flux:table.columns>
            <flux:table.rows>
                @forelse ($items as $item)
                    <flux:table.row :key="$item->id">
                        <flux:table.cell>
                            <div class="font-medium">{{ $item->description }}</div>
                            @if ($item->doctor)
                                <div class="text-xs text-zinc-500">{{ $item->doctor->staff->full_name }}</div>
                            @endif
                            @if ($item->discount_amount !== '0.00')
                                <div class="text-xs text-emerald-700 dark:text-emerald-400">{{ __('Discount −:amount · :reason', ['amount' => Money::format($item->discount_amount), 'reason' => $item->discount_reason]) }}</div>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>{{ $item->tooth_number ?? '—' }}</flux:table.cell>
                        <flux:table.cell align="end">{{ $item->qty }}</flux:table.cell>
                        <flux:table.cell align="end">{{ Money::format($item->unit_price) }}</flux:table.cell>
                        <flux:table.cell align="end" class="font-medium">{{ Money::format($item->line_total) }}</flux:table.cell>
                        @if ($canEdit)
                            <flux:table.cell align="end">
                                @if ($item->status === \App\Enums\InvoiceItemStatus::Active)
                                    <flux:button size="xs" variant="ghost" wire:click="openDiscount({{ $item->id }})">{{ __('Discount') }}</flux:button>
                                @endif
                                <flux:button size="xs" variant="ghost" icon="x-mark" wire:click="removeLine({{ $item->id }})" :aria-label="__('Remove')" />
                            </flux:table.cell>
                        @endif
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="6" class="text-center text-zinc-500">{{ __('No lines yet.') }}</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>

        @if ($canEdit && $items->where('status', \App\Enums\InvoiceItemStatus::Active)->isNotEmpty())
            <flux:button size="sm" variant="ghost" icon="receipt-percent" class="self-start" wire:click="openDiscount">{{ __('Discount on the whole bill') }}</flux:button>
        @endif

        <dl class="ms-auto grid w-full max-w-xs grid-cols-2 gap-y-1 text-sm">
            <dt class="text-zinc-500">{{ __('Subtotal') }}</dt><dd class="text-right">{{ Money::format($invoice->subtotal) }}</dd>
            @if ($invoice->discount_total !== '0.00')
                <dt class="text-zinc-500">{{ __('Discount') }}</dt><dd class="text-right">−{{ Money::format($invoice->discount_total) }}</dd>
            @endif
            <dt class="font-medium">{{ __('Total') }}</dt><dd class="text-right font-semibold">{{ Money::format($invoice->total) }}</dd>
            @unless ($isDraft)
                <dt class="text-zinc-500">{{ __('Paid') }}</dt><dd class="text-right">{{ Money::format($invoice->paid_total) }}</dd>
                <dt class="font-medium">{{ __('Due') }}</dt><dd class="text-right text-lg font-semibold">{{ Money::format($invoice->balance) }}</dd>
            @endunless
        </dl>

        @if ($canEdit)
            <form wire:submit="addLine" class="grid gap-3 border-t border-zinc-200 pt-4 sm:grid-cols-6 dark:border-zinc-700">
                <div class="sm:col-span-2">
                    <flux:select wire:model.live="line.procedure_id" :label="__('From catalog')">
                        <flux:select.option value="">{{ __('— or type below —') }}</flux:select.option>
                        @foreach ($procedures as $p)
                            <flux:select.option :value="$p->id">{{ $p->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
                <div class="sm:col-span-2">
                    <flux:input wire:model="line.description" :label="__('Description')" />
                </div>
                <flux:input wire:model="line.qty" type="number" min="1" max="99" :label="__('Qty')" />
                <flux:input wire:model="line.unit_price" :label="__('Price (৳)')" inputmode="decimal" />
                <div class="flex flex-col gap-1 sm:col-span-6">
                    @foreach (['description', 'unit_price', 'qty', 'procedure_id'] as $f)
                        <flux:error :name="'line.'.$f" />
                    @endforeach
                    <flux:button type="submit" icon="plus" class="self-start">{{ __('Add line') }}</flux:button>
                </div>
            </form>
        @endif
    </flux:card>

    @if ($payments->isNotEmpty())
        <flux:card class="flex flex-col gap-2">
            <flux:heading size="lg">{{ __('Payments') }}</flux:heading>
            @foreach ($payments as $alloc)
                <div @class(['flex justify-between text-sm', 'text-zinc-400 line-through' => $alloc->receipt->status === \App\Enums\ReceiptStatus::Void]) wire:key="pay{{ $alloc->id }}">
                    <span>
                        <span class="font-mono">{{ $alloc->receipt->voucher_no }}</span> · {{ $alloc->receipt->receipt_date->format('j M Y') }}
                        · {{ $alloc->receipt->methods->map(fn ($m) => $m->method->label())->implode(' + ') }}
                    </span>
                    <span class="flex items-center gap-2">
                        <span class="font-medium">{{ Money::format($alloc->amount) }}</span>
                        <flux:button size="xs" variant="ghost" icon="printer" :href="route('billing.receipt.print', $alloc->receipt_id)" target="_blank" :aria-label="__('Print receipt')" />
                        @if ($canVoidReceipts && $alloc->receipt->status !== \App\Enums\ReceiptStatus::Void)
                            <flux:button size="xs" variant="ghost" wire:click="askVoidReceipt({{ $alloc->receipt_id }})">{{ __('Void') }}</flux:button>
                        @endif
                    </span>
                </div>
            @endforeach
        </flux:card>
    @endif

    @if ($invoice->issued_at)
        <flux:text class="text-sm">{{ __('Issued :when', ['when' => $invoice->issued_at->format('j M Y H:i')]) }}</flux:text>
    @endif

    @can('payments.create')
        <livewire:billing.take-payment />
    @endcan

    @if ($canVoid)
        <flux:modal name="void-invoice" class="w-full max-w-md">
            <form wire:submit="voidInvoice" class="flex flex-col gap-4">
                <flux:heading size="lg">{{ __('Void this bill?') }}</flux:heading>
                <flux:text>{{ __('The bill number stays used and the bill stays on record, marked void. Its treatments can be billed again.') }}</flux:text>
                <flux:input wire:model="voidReason" :label="__('Reason')" :placeholder="__('e.g. wrong patient')" />
                <flux:button type="submit" variant="danger" class="self-start">{{ __('Void bill') }}</flux:button>
            </form>
        </flux:modal>
    @endif

    @if ($canVoidReceipts)
        <flux:modal name="void-receipt" class="w-full max-w-md">
            <form wire:submit="voidReceipt" class="flex flex-col gap-4">
                <flux:heading size="lg">{{ __('Void this receipt?') }}</flux:heading>
                <flux:text>{{ __('Its money no longer counts: the bills it paid become due again. The RV number stays used.') }}</flux:text>
                <flux:input wire:model="voidReason" :label="__('Reason')" :placeholder="__('e.g. entered twice')" />
                <flux:button type="submit" variant="danger" class="self-start">{{ __('Void receipt') }}</flux:button>
            </form>
        </flux:modal>
    @endif

    @if ($canIssue)
        <flux:modal name="issue-invoice" class="w-full max-w-md">
            <div class="flex flex-col gap-4">
                <flux:heading size="lg">{{ __('Issue this bill?') }}</flux:heading>
                <flux:text>{{ __('It gets its bill number and the lines can no longer change. Total: :total', ['total' => Money::format($invoice->total)]) }}</flux:text>
                <div class="flex gap-2">
                    <flux:button variant="primary" wire:click="issue">{{ __('Issue bill') }}</flux:button>
                    <flux:modal.close><flux:button variant="ghost">{{ __('Not yet') }}</flux:button></flux:modal.close>
                </div>
            </div>
        </flux:modal>
    @endif
    @if ($canEdit)
        <flux:modal name="discount" class="w-full max-w-md">
            <form wire:submit="saveDiscount" class="flex flex-col gap-4">
                <flux:heading size="lg">{{ $discountItemId ? __('Discount on this line') : __('Discount on the whole bill') }}</flux:heading>
                @unless ($discountItemId)
                    <flux:text class="text-sm">{{ __('Spread over the lines by their price; replaces discounts already on the lines.') }}</flux:text>
                @endunless
                <div class="grid grid-cols-3 gap-3">
                    <flux:select wire:model.live="discount.mode" :label="__('As')">
                        <flux:select.option value="amount">{{ __('Taka') }}</flux:select.option>
                        <flux:select.option value="percent">%</flux:select.option>
                    </flux:select>
                    <div class="col-span-2">
                        <flux:input wire:model="discount.value" :label="$discount['mode'] === 'percent' ? __('Percent') : __('Amount (৳)')" inputmode="decimal" :placeholder="$discount['mode'] === 'percent' ? '10' : '500'" />
                    </div>
                </div>
                <flux:input wire:model="discount.reason" :label="__('Reason')" :placeholder="__('e.g. staff family, second visit free')" />
                <flux:text class="text-xs">{{ __('Above :limit% a manager approves before the bill is issued. Enter 0 to remove.', ['limit' => rtrim(rtrim(number_format($discountLimit, 2), '0'), '.')]) }}</flux:text>
                <flux:error name="discount.value" />
                <flux:error name="discount.reason" />
                <flux:button type="submit" variant="primary" class="self-start">{{ __('Save discount') }}</flux:button>
            </form>
        </flux:modal>
    @endif
    @if ($canAskWriteOff)
        <flux:modal name="write-off" class="w-full max-w-md">
            <form wire:submit="requestWriteOff" class="flex flex-col gap-4">
                <flux:heading size="lg">{{ __('Write off part of :no', ['no' => $invoice->invoice_no]) }}</flux:heading>
                <flux:text class="text-sm">{{ __('For dues that will not be collected. A manager or accountant approves it; then it comes off the bill.') }}</flux:text>
                <flux:input wire:model="writeOffAmount" :label="__('Amount (৳)')" inputmode="decimal" />
                <flux:error name="writeOffAmount" />
                <flux:input wire:model="writeOffReason" :label="__('Why')" :placeholder="__('e.g. patient passed away, hardship, small balance')" />
                <flux:error name="writeOffReason" />
                <flux:button type="submit" variant="primary" class="self-start">{{ __('Ask to write off') }}</flux:button>
            </form>
        </flux:modal>
    @endif
</div>
