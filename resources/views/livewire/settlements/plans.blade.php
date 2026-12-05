<?php

use App\Models\Doctor;
use App\Models\SettlementPlan;
use App\Settlements\Presets;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/* Settlement plans (M10-02): every doctor with the plan in force today. */
new #[Title('Settlement plans')] class extends Component {
    public function mount(): void
    {
        Gate::authorize('settlements.view');
    }

    public function with(): array
    {
        $doctors = Doctor::query()->with('staff:id,full_name,is_active')->get()
            ->sortBy(fn (Doctor $d) => [! $d->staff->is_active, $d->name])->values();
        $plans = SettlementPlan::query()->inForceOn(today())->with('rules')->get()->keyBy('doctor_id');
        $next = SettlementPlan::query()->whereDate('effective_from', '>', today())->orderBy('effective_from')->get()->keyBy('doctor_id');

        return ['doctors' => $doctors, 'plans' => $plans, 'next' => $next, 'presets' => Presets::all(), 'canChange' => Gate::allows('settlements.create')];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('Settlement plans') }}</flux:heading>
        <flux:subheading>{{ __('How each doctor is paid. A change starts on a date; earlier periods keep the old rules.') }}</flux:subheading>
    </div>

    <flux:table>
        <flux:table.columns>
            <flux:table.column>{{ __('Doctor') }}</flux:table.column>
            <flux:table.column>{{ __('Plan today') }}</flux:table.column>
            <flux:table.column>{{ __('Since') }}</flux:table.column>
            <flux:table.column />
        </flux:table.columns>
        <flux:table.rows>
            @forelse ($doctors as $d)
                @php($plan = $plans[$d->id] ?? null)
                <flux:table.row :key="'d'.$d->id">
                    <flux:table.cell variant="strong">
                        {{ $d->name }}
                        @unless ($d->staff->is_active)
                            <flux:badge size="sm" color="zinc">{{ __('Inactive') }}</flux:badge>
                        @endunless
                    </flux:table.cell>
                    <flux:table.cell class="text-sm">
                        @if ($plan)
                            @if ($plan->preset)
                                <flux:badge size="sm">{{ $presets[$plan->preset]['label'] ?? $plan->preset }}</flux:badge>
                            @endif
                            {{ $plan->summary() }}
                        @else
                            <span class="text-amber-600">{{ __('No plan — this doctor\'s settlement will be empty.') }}</span>
                        @endif
                        @if (isset($next[$d->id]))
                            <div class="text-xs text-zinc-500">{{ __('Changes on :date', ['date' => $next[$d->id]->effective_from->format('j M Y')]) }}</div>
                        @endif
                    </flux:table.cell>
                    <flux:table.cell>{{ $plan?->effective_from->format('j M Y') ?? '—' }}</flux:table.cell>
                    <flux:table.cell align="end">
                        <flux:button size="xs" variant="ghost" :icon="$canChange ? 'pencil-square' : 'eye'" :href="route('settlements.plan', $d)" wire:navigate>
                            {{ $canChange ? ($plan ? __('Change') : __('Set a plan')) : __('View') }}
                        </flux:button>
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="4" class="text-center text-zinc-500">{{ __('No doctors yet.') }}</flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</div>
