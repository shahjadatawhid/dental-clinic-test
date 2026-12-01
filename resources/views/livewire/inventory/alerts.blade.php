<?php

use App\Actions\Inventory\StockMovements;
use App\Models\StockBatch;
use App\Services\StockAlerts;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/* Stock alerts (M12-05): expired batches (write off), batches expiring soon (use first),
   items running low (reorder). */
new #[Title('Stock alerts')] class extends Component {
    public string $notice = '';

    public function mount(): void
    {
        Gate::authorize('inventory.view');
    }

    public function writeOff(int $batchId, StockMovements $stock): void
    {
        $this->resetErrorBag();
        try {
            $m = $stock->expire(StockBatch::findOrFail($batchId));
        } catch (ValidationException $e) {
            $this->addError('writeOff', collect($e->errors())->flatten()->first());

            return;
        }
        $this->notice = __(':item: :qty written off.', ['item' => $m->item->name, 'qty' => $m->item->qty(abs((float) $m->qty))]);
    }

    public function with(): array
    {
        $alerts = app(StockAlerts::class);

        return [
            'expired' => $alerts->expired(),
            'expiring' => $alerts->expiringSoon(),
            'low' => $alerts->low(),
            'days' => $alerts->warningDays(),
            'canAdjust' => Gate::allows('inventory.adjust'),
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('Stock alerts') }}</flux:heading>
        <flux:subheading>{{ __('Expired stock, stock expiring within :days days, and items to reorder.', ['days' => $days]) }}</flux:subheading>
    </div>

    @if ($notice !== '')
        <flux:callout variant="success" icon="check-circle" :heading="$notice" />
    @endif
    <flux:error name="writeOff" />

    <section class="flex flex-col gap-2">
        <flux:heading size="lg">{{ __('Expired (:n)', ['n' => $expired->count()]) }}</flux:heading>
        @forelse ($expired as $b)
            <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-red-200 p-3 text-sm dark:border-red-900">
                <span>
                    <span class="font-medium">{{ $b->item->name }}</span>
                    @if ($b->batch_no) <span class="text-zinc-500">· {{ __('batch :no', ['no' => $b->batch_no]) }}</span> @endif
                    · {{ $b->item->qty($b->qty_on_hand) }}
                    · <span class="text-red-600">{{ __('expired :date', ['date' => $b->expiry_on->format('j M Y')]) }}</span>
                </span>
                @if ($canAdjust)
                    <flux:button size="xs" variant="danger" wire:click="writeOff({{ $b->id }})" wire:confirm="{{ __('Write off what is left of this batch?') }}">{{ __('Write off') }}</flux:button>
                @endif
            </div>
        @empty
            <flux:text>{{ __('Nothing expired in stock.') }}</flux:text>
        @endforelse
    </section>

    <section class="flex flex-col gap-2">
        <flux:heading size="lg">{{ __('Expiring soon (:n)', ['n' => $expiring->count()]) }}</flux:heading>
        @forelse ($expiring as $b)
            <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-amber-200 p-3 text-sm dark:border-amber-900">
                <span>
                    <span class="font-medium">{{ $b->item->name }}</span>
                    @if ($b->batch_no) <span class="text-zinc-500">· {{ __('batch :no', ['no' => $b->batch_no]) }}</span> @endif
                    · {{ $b->item->qty($b->qty_on_hand) }}
                </span>
                <span class="text-amber-700 dark:text-amber-400">
                    {{ __('expires :date', ['date' => $b->expiry_on->format('j M Y')]) }}
                    ({{ trans_choice('{0} today|{1} in :count day|[2,*] in :count days', (int) today()->diffInDays($b->expiry_on), ['count' => (int) today()->diffInDays($b->expiry_on)]) }})
                </span>
            </div>
        @empty
            <flux:text>{{ __('Nothing expiring in the next :days days.', ['days' => $days]) }}</flux:text>
        @endforelse
    </section>

    <section class="flex flex-col gap-2">
        <flux:heading size="lg">{{ __('Running low (:n)', ['n' => $low->count()]) }}</flux:heading>
        @forelse ($low as $i)
            <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-zinc-200 p-3 text-sm dark:border-zinc-700">
                <span class="font-medium">{{ $i->name }}</span>
                <span><span class="text-red-600">{{ $i->qty() }}</span> <span class="text-zinc-500">· {{ __('reorder at :qty', ['qty' => $i->qty($i->reorder_level)]) }}</span></span>
            </div>
        @empty
            <flux:text>{{ __('Nothing below its reorder level.') }}</flux:text>
        @endforelse
    </section>
</div>
