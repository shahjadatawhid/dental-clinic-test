@props(['patient'])
{{-- Small red chips with a patient's active alerts, for lists (queue, my queue).
     Eager-load patient.activeAlerts on the list to avoid one query per row. --}}
@if ($patient && auth()->user()?->can('patients.view_alerts') && $patient->activeAlerts->isNotEmpty())
    @foreach ($patient->activeAlerts->sortBy(fn ($a) => $a->severity->rank()) as $alert)
        <span title="{{ $alert->type->label() }}"
            @class(['ms-1 inline-flex items-center gap-0.5 rounded px-1.5 py-0.5 align-middle text-xs font-medium', 'bg-red-600 text-white' => $alert->severity === \App\Enums\AlertSeverity::High, 'bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200' => $alert->severity !== \App\Enums\AlertSeverity::High])>
            ⚠ {{ $alert->title }}
        </span>
    @endforeach
@endif
