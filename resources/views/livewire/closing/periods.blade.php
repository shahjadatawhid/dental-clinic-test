<?php

use App\Actions\Closing\AccountingPeriods;
use App\Models\AccountingPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/*
 * Accounting periods (M09-06): months (or custom periods) the accountant closes once
 * every day in them is closed; reopened with a reason.
 */
new #[Title('Accounting periods')] class extends Component {
    public array $custom = ['name' => '', 'starts_on' => '', 'ends_on' => ''];

    public ?int $actingId = null;

    public string $actingKind = ''; // close | reopen

    public string $note = '';

    public ?string $flash = null;

    public function mount(): void
    {
        Gate::authorize('periods.view');
    }

    public function addMonth(string $month, AccountingPeriods $periods): void
    {
        $this->run(fn () => $periods->defineMonth(Carbon::parse($month.'-01')), __('Period added.'));
    }

    public function addCustom(AccountingPeriods $periods): void
    {
        $this->run(fn () => $periods->define($this->custom['name'], $this->custom['starts_on'] ?: null, $this->custom['ends_on'] ?: null), __('Period added.'));
        if ($this->flash) {
            $this->custom = ['name' => '', 'starts_on' => '', 'ends_on' => ''];
            $this->modal('custom-period')->close();
        }
    }

    public function ask(string $kind, int $id): void
    {
        abort_unless(in_array($kind, ['close', 'reopen'], true), 404);
        $this->actingKind = $kind;
        $this->actingId = $id;
        $this->note = '';
        $this->resetErrorBag();
    }

    public function confirm(AccountingPeriods $periods): void
    {
        $period = AccountingPeriod::findOrFail($this->actingId);
        $this->run(fn () => $this->actingKind === 'close' ? $periods->close($period, $this->note) : $periods->reopen($period, $this->note),
            $this->actingKind === 'close' ? __(':name closed.', ['name' => $period->name]) : __(':name reopened.', ['name' => $period->name]));
        if ($this->flash) {
            $this->actingId = null;
        }
    }

    private function run(callable $step, string $message): void
    {
        $this->resetErrorBag();
        $this->flash = null;
        try {
            $step();
        } catch (ValidationException $e) {
            $this->addError('period', collect($e->errors())->flatten()->first());

            return;
        }
        $this->flash = $message;
    }

    public function with(AccountingPeriods $periods): array
    {
        $list = AccountingPeriod::query()->with(['closer:id,name', 'reopener:id,name'])->orderByDesc('starts_on')->get();
        $user = auth()->user();
        $months = collect(range(0, 2))->map(fn ($i) => today()->startOfMonth()->subMonths($i))
            ->reject(fn ($m) => AccountingPeriod::query()->containing($m)->exists())->values();

        return [
            'periods' => $list,
            'openDays' => $list->reject->isClosed()->filter(fn ($p) => $p->ends_on->lt(today()))
                ->mapWithKeys(fn ($p) => [$p->id => $periods->openDaysWithMoney($p)])->all(),
            'missingMonths' => $months,
            'canManage' => $user->can('periods.manage'),
            'canReopen' => $user->canAny(['periods.manage', 'closing.reopen']),
        ];
    }
}; ?>

<div class="flex max-w-4xl flex-col gap-6 p-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Accounting periods') }}</flux:heading>
            <flux:subheading>{{ __('Once a period is closed, no money dated in it can be added, changed or voided until it is reopened.') }}</flux:subheading>
        </div>
        @if ($canManage)
            <div class="flex flex-wrap gap-2">
                @foreach ($missingMonths as $m)
                    <flux:button size="sm" icon="plus" wire:click="addMonth('{{ $m->format('Y-m') }}')">{{ $m->format('F Y') }}</flux:button>
                @endforeach
                <flux:modal.trigger name="custom-period"><flux:button size="sm" variant="ghost">{{ __('Custom period') }}</flux:button></flux:modal.trigger>
            </div>
        @endif
    </div>

    @if ($flash)
        <flux:callout variant="success" icon="check-circle" :heading="$flash" />
    @endif
    @error('period')
        <flux:callout variant="danger" icon="x-circle" :heading="$message" />
    @enderror

    <div class="flex flex-col gap-3">
        @forelse ($periods as $p)
            <flux:card wire:key="ap{{ $p->id }}" class="flex flex-col gap-2">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <span class="font-medium">{{ $p->name }}</span>
                        <flux:badge size="sm" :color="$p->isClosed() ? 'zinc' : 'green'">{{ $p->isClosed() ? __('Closed') : __('Open') }}</flux:badge>
                        <div class="text-sm text-zinc-500">{{ $p->starts_on->format('j M Y') }} – {{ $p->ends_on->format('j M Y') }}</div>
                        @if ($p->isClosed())
                            <div class="text-xs text-zinc-500">{{ __('Closed by :name, :when', ['name' => $p->closer?->name ?? '?', 'when' => $p->closed_at?->format('j M Y H:i')]) }}{{ $p->close_note ? ' · '.$p->close_note : '' }}</div>
                        @elseif ($p->reopened_at)
                            <div class="text-xs text-zinc-500">{{ __('Reopened by :name: :reason', ['name' => $p->reopener?->name ?? '?', 'reason' => $p->reopen_reason]) }}</div>
                        @endif
                        @if (! empty($openDays[$p->id]))
                            <div class="text-xs text-amber-700">{{ __('Days still open: :days', ['days' => collect($openDays[$p->id])->map(fn ($d) => \Illuminate\Support\Carbon::parse($d)->format('j M'))->implode(', ')]) }}</div>
                        @endif
                    </div>
                    <div class="flex gap-2">
                        @if ($canManage && ! $p->isClosed() && $p->ends_on->lt(today()))
                            <flux:button size="sm" variant="primary" icon="lock-closed" wire:click="ask('close', {{ $p->id }})">{{ __('Close period') }}</flux:button>
                        @endif
                        @if ($canReopen && $p->isClosed())
                            <flux:button size="sm" variant="ghost" wire:click="ask('reopen', {{ $p->id }})">{{ __('Reopen') }}</flux:button>
                        @endif
                    </div>
                </div>
                @if ($actingId === $p->id)
                    <form wire:submit="confirm" class="flex flex-wrap items-end gap-2 border-t border-zinc-200 pt-2 dark:border-zinc-700">
                        <flux:input wire:model="note" size="sm" class="min-w-72" :label="$actingKind === 'close' ? __('Note (optional)') : __('Why reopen it?')" />
                        <flux:button type="submit" size="sm" :variant="$actingKind === 'close' ? 'primary' : 'danger'">{{ $actingKind === 'close' ? __('Close period') : __('Reopen') }}</flux:button>
                        <flux:button size="sm" variant="ghost" wire:click="$set('actingId', null)">{{ __('Back') }}</flux:button>
                    </form>
                @endif
            </flux:card>
        @empty
            <flux:text>{{ __('No periods yet. Add the months the clinic keeps its books by.') }}</flux:text>
        @endforelse
    </div>

    @if ($canManage)
        <flux:modal name="custom-period" class="w-full max-w-md">
            <form wire:submit="addCustom" class="flex flex-col gap-4">
                <flux:heading size="lg">{{ __('Custom period') }}</flux:heading>
                <flux:input wire:model="custom.name" :label="__('Name')" :placeholder="__('e.g. FY 2026-27 Q1')" />
                <div class="grid grid-cols-2 gap-3">
                    <flux:input type="date" wire:model="custom.starts_on" :label="__('From')" />
                    <flux:input type="date" wire:model="custom.ends_on" :label="__('To')" />
                </div>
                <flux:error name="period" />
                <flux:button type="submit" variant="primary" class="self-start">{{ __('Add period') }}</flux:button>
            </form>
        </flux:modal>
    @endif
</div>
