<?php

use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Support\Money;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/* All bills: search by bill number or patient, filter by state. */
new #[Title('Bills')] class extends Component {
    use WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public string $status = '';

    public function mount(): void
    {
        Gate::authorize('invoices.view');
    }

    public function updated(): void
    {
        $this->resetPage();
    }

    public function with(): array
    {
        $term = trim($this->search);

        return [
            'invoices' => Invoice::query()
                ->with('patient:id,full_name,patient_code')
                ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w
                    ->where('invoice_no', 'like', '%'.$term.'%')
                    ->orWhereHas('patient', fn ($p) => $p->where('full_name', 'like', '%'.$term.'%')->orWhere('patient_code', 'like', '%'.$term.'%'))))
                ->when(InvoiceStatus::tryFrom($this->status), fn ($q, $s) => $q->where('status', $s))
                ->orderByDesc('invoice_date')->orderByDesc('id')
                ->paginate(25),
            'statuses' => InvoiceStatus::cases(),
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('Bills') }}</flux:heading>
        <flux:subheading>{{ __('Bills are made from closed visits (Today\'s queue → Ready for billing) or from the patient\'s Billing tab.') }}</flux:subheading>
    </div>

    <livewire:billing.ready-list />

    <div class="grid gap-3 sm:grid-cols-3">
        <div class="sm:col-span-2">
            <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Bill number, patient name or code')" />
        </div>
        <flux:select wire:model.live="status">
            <flux:select.option value="">{{ __('All') }}</flux:select.option>
            @foreach ($statuses as $s)
                <flux:select.option :value="$s->value">{{ $s->label() }}</flux:select.option>
            @endforeach
        </flux:select>
    </div>

    <flux:table :paginate="$invoices">
        <flux:table.columns>
            <flux:table.column>{{ __('Bill') }}</flux:table.column>
            <flux:table.column>{{ __('Patient') }}</flux:table.column>
            <flux:table.column>{{ __('Date') }}</flux:table.column>
            <flux:table.column align="end">{{ __('Total') }}</flux:table.column>
            <flux:table.column align="end">{{ __('Due') }}</flux:table.column>
            <flux:table.column>{{ __('Status') }}</flux:table.column>
        </flux:table.columns>
        <flux:table.rows>
            @forelse ($invoices as $inv)
                <flux:table.row :key="$inv->id">
                    <flux:table.cell>
                        <flux:link :href="route('billing.invoice', $inv)" wire:navigate class="font-mono">{{ $inv->invoice_no ?? __('Draft') }}</flux:link>
                        @if ($inv->isOpeningBalance())
                            <flux:badge size="sm" color="zinc">{{ __('Opening balance') }}</flux:badge>
                        @endif
                    </flux:table.cell>
                    <flux:table.cell>
                        {{ $inv->patient->full_name }} <span class="font-mono text-xs text-zinc-500">{{ $inv->patient->patient_code }}</span>
                    </flux:table.cell>
                    <flux:table.cell>{{ $inv->invoice_date->format('j M Y') }}</flux:table.cell>
                    <flux:table.cell align="end">{{ Money::format($inv->total) }}</flux:table.cell>
                    <flux:table.cell align="end" class="font-medium">{{ $inv->isDraft() ? '—' : Money::format($inv->balance) }}</flux:table.cell>
                    <flux:table.cell><flux:badge size="sm" :color="$inv->status->color()">{{ $inv->status->label() }}</flux:badge></flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="6" class="text-center text-zinc-500">{{ __('No bills found.') }}</flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</div>
