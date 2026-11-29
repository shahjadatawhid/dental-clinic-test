<?php

use App\Actions\Visits\UpdateVisitNotes;
use App\Models\Visit;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

/*
 * The visit screen: who the patient is (always on top), the doctor's notes, and the
 * patient's earlier visits for context. Treatments are added here in M05-05.
 */
new class extends Component {
    public Visit $visit;

    /** @var array<string, string> */
    public array $form = [];

    public ?string $savedAt = null;

    public function mount(Visit $visit): void
    {
        Gate::authorize('visits.view');
        $this->visit = $visit;
        foreach (UpdateVisitNotes::FIELDS as $field) {
            $this->form[$field] = (string) ($visit->{$field} ?? '');
        }
    }

    public function save(UpdateVisitNotes $action): void
    {
        Gate::authorize('visits.update');
        $this->resetErrorBag();

        try {
            $this->visit = $action->handle($this->visit->fresh(), $this->form);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError($field === 'visit' ? 'visit' : "form.{$field}", $messages[0]);
            }

            return;
        }

        $this->savedAt = now()->format('H:i');
    }

    public function with(): array
    {
        $visit = $this->visit->loadMissing(['patient', 'doctor.staff:id,full_name', 'appointment.type:id,name']);

        return [
            'patient' => $visit->patient,
            'canEdit' => Gate::allows('visits.update') && $visit->isOpen(),
            'canSeePatient' => Gate::allows('patients.view'),
            'earlier' => Visit::query()
                ->with('doctor.staff:id,full_name')
                ->where('patient_id', $visit->patient_id)
                ->whereKeyNot($visit->id)
                ->where('visit_date', '<=', $visit->visit_date)
                ->orderByDesc('visit_date')->orderByDesc('id')
                ->limit(10)
                ->get(),
        ];
    }

    public function rendering($view): void
    {
        $view->title(__('Visit').' · '.$this->visit->patient->full_name);
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    {{-- Who this is: always visible so notes go on the right patient --}}
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <div class="flex flex-wrap items-center gap-3">
                <flux:heading size="xl" level="1">{{ $patient->summary() }}</flux:heading>
                <flux:badge :color="$visit->isOpen() ? 'green' : 'zinc'">{{ $visit->status->label() }}</flux:badge>
            </div>
            <flux:subheading class="mt-1 flex flex-wrap gap-x-3">
                <span class="font-mono font-medium text-zinc-800 dark:text-zinc-100">{{ $patient->patient_code }}</span>
                <span>{{ $visit->visit_date->format('D j M Y') }}</span>
                <span>{{ $visit->doctor->staff->full_name }}</span>
                @if ($visit->appointment)
                    <span>{{ $visit->appointment->type->name }}</span>
                @endif
                @if ($patient->guardianLabel())
                    <span>{{ __('Guardian') }}: {{ $patient->guardianLabel() }}</span>
                @endif
            </flux:subheading>
        </div>
        <div class="flex gap-2">
            @if ($canSeePatient)
                <flux:button icon="user" :href="route('patients.show', $patient)" wire:navigate>{{ __('Patient profile') }}</flux:button>
            @endif
            @can('appointments.view_own')
                <flux:button icon="queue-list" :href="route('appointments.my-queue')" wire:navigate>{{ __('My queue') }}</flux:button>
            @endcan
        </div>
    </div>

    @error('visit')
        <flux:callout variant="danger" icon="x-circle" :heading="$message" />
    @enderror

    <div class="grid gap-6 lg:grid-cols-3">
        <form wire:submit="save" class="flex flex-col gap-5 lg:col-span-2">
            <flux:card class="flex flex-col gap-5">
                @if ($canEdit)
                    <flux:textarea wire:model="form.chief_complaint" rows="2" :label="__('Chief complaint')" :description="__('In the patient’s words.')" />
                    <flux:textarea wire:model="form.examination" rows="4" :label="__('Examination')" />
                    <flux:textarea wire:model="form.diagnosis" rows="2" :label="__('Diagnosis')" />
                    <flux:textarea wire:model="form.notes" rows="3" :label="__('Notes')" />
                @else
                    {{-- Read-only: plain text, so it prints and reads well --}}
                    @foreach (['chief_complaint' => __('Chief complaint'), 'examination' => __('Examination'), 'diagnosis' => __('Diagnosis'), 'notes' => __('Notes')] as $field => $label)
                        <div>
                            <flux:text class="text-xs uppercase tracking-wide">{{ $label }}</flux:text>
                            <p class="mt-1 whitespace-pre-line text-sm">{{ $visit->{$field} ?: '—' }}</p>
                        </div>
                    @endforeach
                @endif

                @if ($canEdit)
                    <div class="flex items-center gap-3">
                        <flux:button type="submit" variant="primary">{{ __('Save notes') }}</flux:button>
                        @if ($savedAt)
                            <flux:text class="text-sm">{{ __('Saved at :time', ['time' => $savedAt]) }}</flux:text>
                        @endif
                    </div>
                @endif
            </flux:card>

            <flux:card class="flex flex-col gap-2">
                <flux:heading size="lg">{{ __('Treatments') }}</flux:heading>
                <flux:text class="text-sm">{{ __('Treatments done in this visit will be recorded here (next step).') }}</flux:text>
            </flux:card>
        </form>

        <aside class="flex flex-col gap-3">
            <flux:heading size="lg">{{ __('Earlier visits') }}</flux:heading>
            @forelse ($earlier as $e)
                <a href="{{ route('visits.show', $e) }}" wire:navigate wire:key="e{{ $e->id }}"
                    class="rounded-lg border border-zinc-200 p-3 text-sm hover:bg-zinc-50 dark:border-zinc-700 dark:hover:bg-zinc-800">
                    <div class="font-medium">{{ $e->visit_date->format('j M Y') }} · {{ $e->doctor->staff->full_name }}</div>
                    <div class="text-zinc-500">{{ $e->diagnosis ?: ($e->chief_complaint ?: __('No notes')) }}</div>
                </a>
            @empty
                <flux:text class="text-sm">{{ __('First visit.') }}</flux:text>
            @endforelse
        </aside>
    </div>
</div>
