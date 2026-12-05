<?php

use App\Actions\Closing\CloseDay;
use App\Enums\PaymentMethod;
use App\Models\DailyClosing;
use App\Services\DaySummary;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/*
 * Daily closing: what was recorded per payment method, what the cashier counted, the
 * difference, and closing the day. Below: recent closings.
 */
new #[Title('Daily closing')] class extends Component {
    #[Url]
    public string $date = '';

    /** @var array<string, string> method => counted amount as typed */
    public array $counted = [];

    public string $notes = '';

    /** Cash kept in the drawer for the next day, as typed. */
    public string $cashLeft = '';

    public function mount(): void
    {
        Gate::authorize('closing.view');
        if ($this->date === '' || strtotime($this->date) === false) {
            $this->date = today()->toDateString();
        }
        $this->resetCounts();
    }

    public function updatedDate(): void
    {
        $this->resetCounts();
        $this->resetErrorBag();
    }

    private function resetCounts(): void
    {
        $this->counted = collect(PaymentMethod::cases())->mapWithKeys(fn ($m) => [$m->value => ''])->all();
        $this->notes = '';
        // Most clinics keep the same float every night: start from what the day began with.
        $opening = app(DaySummary::class)->openingCash(Carbon::parse($this->date));
        $this->cashLeft = Money::toPaisa($opening) > 0 ? $opening : '';
    }

    public function closeDay(CloseDay $action): void
    {
        Gate::authorize('closing.create');
        $this->resetErrorBag();

        try {
            $action->handle($this->date, $this->counted, $this->notes, $this->cashLeft);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError($field, $messages[0]);
            }
        }
    }

    public string $reopenReason = '';

    public function reopen(\App\Actions\Closing\ReopenDay $action): void
    {
        Gate::authorize('closing.reopen');
        $this->resetErrorBag();
        $closing = DailyClosing::whereDate('closing_date', $this->date)->firstOrFail();

        try {
            $action->handle($closing, $this->reopenReason);
        } catch (ValidationException $e) {
            $this->addError('reopenReason', collect($e->errors())->flatten()->first());

            return;
        }

        $this->reopenReason = '';
        $this->modal('reopen-day')->close();
        $this->resetCounts();
    }

    public function with(DaySummary $summaries): array
    {
        $day = Carbon::parse($this->date);
        $summary = $summaries->for($day);
        $closing = DailyClosing::with(['closer:id,name'])->whereDate('closing_date', $day->toDateString())->first();

        // Live difference per method while counting (blank counts as 0).
        $paisa = fn (?string $v) => ($n = Money::normalize((string) $v)) ? Money::toPaisa($n) : 0;
        $rows = collect(PaymentMethod::cases())->map(function (PaymentMethod $m) use ($summary, $closing, $paisa) {
            $expected = $summary['expected'][$m->value];
            $counted = $closing?->isClosed() ? ($closing->counted[$m->value] ?? '0.00') : Money::fromPaisa($paisa($this->counted[$m->value] ?? ''));

            return [
                'method' => $m,
                'expected' => $expected,
                'counted' => $counted,
                'difference' => Money::fromPaisa(Money::toPaisa($counted) - Money::toPaisa($expected)),
            ];
        });

        return [
            'day' => $day,
            'summary' => $summary,
            'closing' => $closing,
            'rows' => $rows,
            'countedTotal' => Money::add(...$rows->pluck('counted')->all()),
            // Cash counted minus what stays in the drawer: what goes to the owner or the bank.
            'handOver' => $closing?->isClosed()
                ? Money::fromPaisa(Money::toPaisa((string) ($closing->counted['cash'] ?? '0')) - Money::toPaisa((string) $closing->cash_left))
                : Money::fromPaisa($paisa($this->counted['cash'] ?? '') - $paisa($this->cashLeft)),
            'differenceTotal' => Money::add(...$rows->pluck('difference')->all()),
            'canReopen' => Gate::allows('closing.reopen') && $closing?->isClosed(),
            'canClose' => Gate::allows('closing.create') && ! $closing?->isClosed() && ! $day->isFuture(),
            'history' => DailyClosing::with('closer:id,name')->orderByDesc('closing_date')->limit(14)->get(),
        ];
    }
}; ?>

<div class="flex max-w-4xl flex-col gap-6 p-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Daily closing') }}</flux:heading>
            <flux:subheading>{{ __('Count the money, compare with what was recorded, and close the day. A closed day’s money can’t be changed without reopening.') }}</flux:subheading>
        </div>
        <div class="flex items-center gap-2">
            <flux:button icon="printer" :href="route('closing.print', $day->toDateString())" target="_blank">{{ __('Print') }}</flux:button>
            <flux:input type="date" wire:model.live="date" :max="today()->toDateString()" class="max-w-44" />
        </div>
    </div>

    @error('date')
        <flux:callout variant="danger" icon="x-circle" :heading="$message" />
    @enderror

    @if ($closing?->isClosed())
        <flux:callout variant="success" icon="lock-closed"
            :heading="__(':date closed by :name at :time', ['date' => $day->format('j M Y'), 'name' => $closing->closer?->name, 'time' => $closing->closed_at?->format('H:i')])">
            @if ($closing->notes)
                <flux:callout.text>{{ __('Note') }}: {{ $closing->notes }}</flux:callout.text>
            @endif
            @if ($canReopen)
                <x-slot name="actions">
                    <flux:modal.trigger name="reopen-day">
                        <flux:button size="sm" icon="lock-open">{{ __('Reopen day') }}</flux:button>
                    </flux:modal.trigger>
                </x-slot>
            @endif
        </flux:callout>
    @elseif ($closing && $closing->reopened_at)
        <flux:callout variant="warning" icon="lock-open" :heading="__('Reopened: :reason', ['reason' => $closing->reopen_reason])" />
    @endif

    <form wire:submit="closeDay" class="flex flex-col gap-4">
        <flux:card>
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Method') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Recorded') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Counted') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Difference') }}</flux:table.column>
                </flux:table.columns>
                <flux:table.rows>
                    @foreach ($rows as $row)
                        @php $diff = Money::toPaisa($row['difference']); @endphp
                        <flux:table.row :key="$row['method']->value">
                            <flux:table.cell variant="strong">{{ $row['method']->label() }}</flux:table.cell>
                            <flux:table.cell align="end">{{ Money::format($row['expected']) }}</flux:table.cell>
                            <flux:table.cell align="end">
                                @if ($canClose)
                                    <flux:input wire:model.live.debounce.400ms="counted.{{ $row['method']->value }}" size="sm" class="ms-auto max-w-32" inputmode="decimal" placeholder="0" />
                                    <flux:error name="counted.{{ $row['method']->value }}" />
                                @else
                                    {{ Money::format($row['counted']) }}
                                @endif
                            </flux:table.cell>
                            <flux:table.cell align="end" @class(['font-medium', 'text-red-600' => $diff < 0, 'text-amber-600' => $diff > 0])>
                                {{ $diff === 0 ? '—' : ($diff > 0 ? '+' : '').Money::format($row['difference']) }}
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                    <flux:table.row>
                        <flux:table.cell variant="strong">{{ __('Total') }}</flux:table.cell>
                        <flux:table.cell align="end" class="font-semibold">{{ Money::format($summary['expected_total']) }}</flux:table.cell>
                        <flux:table.cell align="end" class="font-semibold">{{ Money::format($countedTotal) }}</flux:table.cell>
                        <flux:table.cell align="end" class="font-semibold">{{ Money::toPaisa($differenceTotal) === 0 ? '—' : Money::format($differenceTotal) }}</flux:table.cell>
                    </flux:table.row>
                </flux:table.rows>
            </flux:table>
            <flux:text class="mt-3 text-sm">
                {{ trans_choice(':count receipt|:count receipts', $summary['receipt_count'], ['count' => $summary['receipt_count']]) }}
                @if ($summary['void_count'] > 0) · {{ trans_choice(':count void receipt not counted|:count void receipts not counted', $summary['void_count'], ['count' => $summary['void_count']]) }} @endif
            </flux:text>
            @if (Money::toPaisa($summary['cash_out']) > 0 || Money::toPaisa($summary['opening_cash']) > 0)
                <flux:text class="text-sm">
                    {{ __(Money::toPaisa($summary['opening_cash']) > 0 ? 'Cash: :opening in the drawer at the start + :in received − :out paid out on vouchers = :left expected in the drawer.' : 'Cash: :in received − :out paid out on vouchers = :left expected in the drawer.', [
                        'opening' => Money::format($summary['opening_cash']),
                        'in' => Money::format($summary['received']['cash']),
                        'out' => Money::format($summary['cash_out']),
                        'left' => Money::format($summary['expected']['cash']),
                    ]) }}
                </flux:text>
            @endif
            @if ($closing?->isClosed())
                <flux:text class="text-sm">
                    {{ __(':left left in the drawer for the next day · :away taken away.', ['left' => Money::format($closing->cash_left), 'away' => Money::format($handOver)]) }}
                </flux:text>
            @endif
        </flux:card>

        @if ($canClose)
            <div class="flex flex-wrap items-end gap-4">
                <flux:input wire:model.live.debounce.400ms="cashLeft" :label="__('Cash left in the drawer for tomorrow')" :description="__('Change for the next day. It becomes that day’s opening cash.')" inputmode="decimal" placeholder="0" class="max-w-64" />
                <flux:text class="pb-2 text-sm">{{ __('Cash to take away: :amount', ['amount' => Money::format($handOver)]) }}</flux:text>
            </div>
            <flux:error name="cash_left" />
            <flux:textarea wire:model="notes" rows="2" :label="__('Note')" :description="__('Required when the count does not match.')" />
            <flux:button type="submit" variant="primary" icon="lock-closed" class="self-start">{{ __('Close :date', ['date' => $day->format('j M')]) }}</flux:button>
        @endif
    </form>

    @if ($canReopen)
        <flux:modal name="reopen-day" class="w-full max-w-md">
            <form wire:submit="reopen" class="flex flex-col gap-4">
                <flux:heading size="lg">{{ __('Reopen :date?', ['date' => $day->format('j M Y')]) }}</flux:heading>
                <flux:text>{{ __('Its money can then be corrected. Count and close the day again afterwards.') }}</flux:text>
                <flux:input wire:model="reopenReason" :label="__('Reason')" :placeholder="__('e.g. receipt entered on the wrong day')" />
                <flux:error name="reopenReason" />
                <flux:button type="submit" variant="primary" class="self-start">{{ __('Reopen day') }}</flux:button>
            </form>
        </flux:modal>
    @endif

    <section class="flex flex-col gap-2">
        <flux:heading size="lg">{{ __('The day’s receipts') }}</flux:heading>
        <flux:card class="flex flex-col divide-y divide-zinc-100 p-0 dark:divide-zinc-800">
            @forelse ($summary['receipts'] as $r)
                <div @class(['flex justify-between gap-2 px-4 py-2 text-sm', 'text-zinc-400 line-through' => $r->status === \App\Enums\ReceiptStatus::Void]) wire:key="r{{ $r->id }}">
                    <span><span class="font-mono">{{ $r->voucher_no }}</span> · {{ $r->patient->full_name }} · {{ $r->methods->map(fn ($m) => $m->method->label())->implode(' + ') }} · {{ $r->receiver?->name }}</span>
                    <span class="font-medium">{{ Money::format($r->amount) }}</span>
                </div>
            @empty
                <div class="px-4 py-2 text-sm text-zinc-500">{{ __('No money was recorded on this day.') }}</div>
            @endforelse
        </flux:card>
    </section>

    @if ($summary['vouchers']->isNotEmpty())
        <section class="flex flex-col gap-2">
            <flux:heading size="lg">{{ __('The day’s payments out') }}</flux:heading>
            <flux:card class="flex flex-col divide-y divide-zinc-100 p-0 dark:divide-zinc-800">
                @foreach ($summary['vouchers'] as $pv)
                    <div class="flex justify-between gap-2 px-4 py-2 text-sm" wire:key="pv{{ $pv->id }}">
                        <span>
                            <span class="font-mono">{{ $pv->voucher_no }}</span> · {{ $pv->payee_name }} · {{ $pv->category->fullName() }} · {{ $pv->method->label() }}
                            @if ($pv->method !== \App\Enums\PaymentMethod::Cash)
                                <span class="text-zinc-500">({{ __('not from the drawer') }})</span>
                            @endif
                        </span>
                        <span class="font-medium">−{{ Money::format($pv->amount) }}</span>
                    </div>
                @endforeach
            </flux:card>
        </section>
    @endif

    <section class="flex flex-col gap-2">
        <flux:heading size="lg">{{ __('Recent closings') }}</flux:heading>
        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Day') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Recorded') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Counted') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Difference') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Left in drawer') }}</flux:table.column>
                <flux:table.column>{{ __('Closed by') }}</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @forelse ($history as $h)
                    <flux:table.row :key="'h'.$h->id">
                        <flux:table.cell>
                            <flux:link wire:click.prevent="$set('date', '{{ $h->closing_date->toDateString() }}')" href="#">{{ $h->closing_date->format('D j M Y') }}</flux:link>
                            @unless ($h->isClosed()) <flux:badge size="sm" color="amber">{{ $h->status->label() }}</flux:badge> @endunless
                        </flux:table.cell>
                        <flux:table.cell align="end">{{ Money::format($h->expected_total) }}</flux:table.cell>
                        <flux:table.cell align="end">{{ Money::format($h->counted_total) }}</flux:table.cell>
                        <flux:table.cell align="end" @class(['text-red-600' => Money::toPaisa($h->difference) < 0])>{{ Money::toPaisa($h->difference) === 0 ? '—' : Money::format($h->difference) }}</flux:table.cell>
                        <flux:table.cell align="end">{{ Money::toPaisa($h->cash_left) === 0 ? '—' : Money::format($h->cash_left) }}</flux:table.cell>
                        <flux:table.cell>{{ $h->closer?->name }}</flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="6" class="text-center text-zinc-500">{{ __('No days closed yet.') }}</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </section>
</div>
