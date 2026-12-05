<?php

use App\Enums\SettlementStatus;
use App\Models\Doctor;
use App\Models\Settlement;
use App\Support\Money;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/* My settlements (M10-06): a doctor's own approved and paid statements, when the clinic
   shares them (Settlement settings → Doctors see their own statements). */
new #[Title('My settlements')] class extends Component {
    public function mount(): void
    {
        Gate::authorize('settlements.view_own');
    }

    public function with(): array
    {
        $doctor = Doctor::query()->whereHas('staff', fn ($q) => $q->where('user_id', auth()->id()))->first();
        $shared = (bool) setting('settlements.doctors_see_own');

        return [
            'shared' => $shared,
            'doctor' => $doctor,
            'statements' => $shared && $doctor !== null
                ? Settlement::query()->where('doctor_id', $doctor->id)
                    ->whereIn('status', [SettlementStatus::Approved->value, SettlementStatus::Paid->value])
                    ->with('voucher')->orderByDesc('period_end')->get()
                : collect(),
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('My settlements') }}</flux:heading>
        <flux:subheading>{{ __('Your approved statements and when they were paid.') }}</flux:subheading>
    </div>

    @if (! $shared)
        <flux:callout icon="information-circle" :heading="__('The clinic does not share statements here. Ask the accounts office for yours.')" />
    @elseif ($doctor === null)
        <flux:callout icon="information-circle" :heading="__('Your login is not linked to a doctor profile. Ask the administrator to link it.')" />
    @else
        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('No.') }}</flux:table.column>
                <flux:table.column>{{ __('Period') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Income') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Payable') }}</flux:table.column>
                <flux:table.column>{{ __('Status') }}</flux:table.column>
                <flux:table.column />
            </flux:table.columns>
            <flux:table.rows>
                @forelse ($statements as $s)
                    <flux:table.row :key="'m'.$s->id">
                        <flux:table.cell>{{ $s->settlement_no }}</flux:table.cell>
                        <flux:table.cell>{{ $s->periodLabel() }}</flux:table.cell>
                        <flux:table.cell align="end">{{ Money::format($s->income) }}</flux:table.cell>
                        <flux:table.cell align="end" class="font-medium">{{ Money::format($s->payable) }}</flux:table.cell>
                        <flux:table.cell>
                            <flux:badge size="sm" :color="$s->status->color()">{{ $s->status->label() }}</flux:badge>
                            @if ($s->status === SettlementStatus::Paid && $s->voucher)
                                <span class="text-xs text-zinc-500">{{ $s->voucher->voucher_date->format('j M Y') }}</span>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell align="end">
                            <flux:button size="xs" variant="ghost" icon="printer" :href="route('settlements.print', $s)" target="_blank">{{ __('View') }}</flux:button>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="6" class="text-center text-zinc-500">{{ __('No approved statements yet.') }}</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    @endif
</div>
