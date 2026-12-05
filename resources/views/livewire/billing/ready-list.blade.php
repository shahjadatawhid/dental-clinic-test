<?php

use App\Actions\Billing\InvoiceDrafts;
use App\Models\Visit;
use App\Support\Money;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

/*
 * Closed visits waiting for reception's bill (any day, oldest first): who, which doctor,
 * how much — no clinical detail. "Make bill" starts (or continues) the bill and opens it.
 * Used on Today's queue and on the Bills page.
 */
new class extends Component {
    public string $error = '';

    public function makeBill(int $visitId, InvoiceDrafts $drafts): void
    {
        Gate::authorize('invoices.create');
        $this->error = '';

        try {
            $invoice = $drafts->fromVisit(Visit::readyForBilling()->findOrFail($visitId));
        } catch (ValidationException $e) {
            $this->error = collect($e->errors())->flatten()->first();

            return;
        }

        $this->redirectRoute('billing.invoice', $invoice, navigate: true);
    }

    public function with(): array
    {
        return [
            'visits' => Gate::allows('invoices.view')
                ? Visit::readyForBilling()
                    ->with(['patient:id,full_name,patient_code', 'doctor.staff:id,full_name'])
                    ->withSum('doneTreatments as total', 'price')
                    ->orderBy('closed_at')
                    ->get()
                : collect(),
        ];
    }
}; ?>

<section class="flex flex-col gap-2">
    @can('invoices.view')
        <flux:heading size="lg">{{ __('Ready for billing') }} <flux:badge size="sm">{{ $visits->count() }}</flux:badge></flux:heading>
        @if ($error !== '')
            <flux:callout variant="danger" icon="x-circle" :heading="$error" />
        @endif
        <flux:card class="flex flex-col divide-y divide-zinc-100 p-0 dark:divide-zinc-800">
            @forelse ($visits as $v)
                <div class="flex flex-wrap items-center justify-between gap-2 px-4 py-2 text-sm" wire:key="rb{{ $v->id }}">
                    <span>
                        <span class="font-medium">{{ $v->patient->full_name }}</span>
                        <span class="font-mono text-xs text-zinc-500">{{ $v->patient->patient_code }}</span>
                        · {{ $v->doctor->staff->full_name }} · {{ __('closed :time', ['time' => $v->closed_at?->format('j M H:i')]) }}
                        @if ($v->closed_at && ! $v->closed_at->isToday())
                            <flux:badge size="sm" color="amber">{{ __('waiting since :date', ['date' => $v->closed_at->format('j M')]) }}</flux:badge>
                        @endif
                    </span>
                    <span class="flex items-center gap-3">
                        <span class="font-medium">{{ Money::format($v->total ?? '0') }}</span>
                        @can('invoices.create')
                            <flux:button size="xs" variant="primary" wire:click="makeBill({{ $v->id }})">{{ __('Make bill') }}</flux:button>
                        @endcan
                    </span>
                </div>
            @empty
                <div class="px-4 py-2 text-sm text-zinc-500">{{ __('No visits waiting for a bill.') }}</div>
            @endforelse
        </flux:card>
    @endcan
</section>
