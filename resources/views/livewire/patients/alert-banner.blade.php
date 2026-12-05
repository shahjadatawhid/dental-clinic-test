<?php

use App\Models\Patient;
use App\Models\PatientAlert;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/*
 * A red strip with the patient's active alerts (allergies first by severity), shown on
 * the profile and the visit screen so nobody treats the patient without seeing them.
 * Each alert shows who recorded it and when, as a tooltip. Needs patients.view_alerts.
 */
new class extends Component {
    public int $patientId;

    #[On('alerts-changed')]
    public function refresh(): void
    {
        // re-render with the latest alerts
    }

    public function with(): array
    {
        return [
            'alerts' => Gate::allows('patients.view_alerts')
                ? PatientAlert::active()->with('creator:id,name')->where('patient_id', $this->patientId)->get()
                    ->sortBy(fn (PatientAlert $a) => $a->severity->rank())->values()
                : collect(),
        ];
    }
}; ?>

<div>
    @if ($alerts->isNotEmpty())
        <div role="alert" class="flex flex-wrap items-center gap-2 rounded-lg border-2 border-red-300 bg-red-50 px-3 py-2 text-sm text-red-900 dark:border-red-800 dark:bg-red-950/40 dark:text-red-200">
            <flux:icon.exclamation-triangle class="size-5 shrink-0" />
            <span class="font-semibold">{{ __('Alerts') }}:</span>
            @foreach ($alerts as $a)
                <span wire:key="ab{{ $a->id }}" title="{{ $a->source->label() }} · {{ $a->recorded_on->format('j M Y') }} · {{ $a->creator?->name }}{{ $a->notes ? ' — '.$a->notes : '' }}"
                    @class(['rounded px-2 py-0.5', 'bg-red-600 font-semibold text-white' => $a->severity === \App\Enums\AlertSeverity::High, 'bg-red-100 dark:bg-red-900' => $a->severity !== \App\Enums\AlertSeverity::High])>
                    {{ $a->type->label() }}: {{ $a->title }}
                </span>
            @endforeach
        </div>
    @endif
</div>
