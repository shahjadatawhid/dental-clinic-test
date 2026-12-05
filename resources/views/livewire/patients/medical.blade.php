<?php

use App\Actions\Patients\MedicalRecords;
use App\Enums\AlertSeverity;
use App\Enums\AlertType;
use App\Enums\InfoSource;
use App\Models\MedicalHistoryEntry;
use App\Models\Patient;
use App\Models\PatientAlert;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

/*
 * The patient's Medical tab: safety alerts (seen by everyone with patients.view_alerts,
 * reception included) and medical history (patients.view_clinical). Recording and
 * changing both needs patients.update_clinical.
 */
new class extends Component {
    public Patient $patient;

    public array $alert = [];

    public array $history = [];

    public ?int $editingHistoryId = null;

    /** "alert:5" or "history:7" — what is being resolved / removed */
    public ?string $closing = null;

    public string $reason = '';

    public bool $showResolved = false;

    public function mount(Patient $patient): void
    {
        abort_unless(Gate::any(['patients.view_alerts', 'patients.view_clinical']), 403);
        $this->patient = $patient;
        $this->resetAlert();
        $this->resetHistory();
    }

    private function resetAlert(): void
    {
        $this->alert = ['type' => 'allergy', 'title' => '', 'severity' => 'high', 'source' => 'patient', 'recorded_on' => today()->toDateString(), 'notes' => ''];
    }

    private function resetHistory(): void
    {
        $this->editingHistoryId = null;
        $this->history = ['condition' => '', 'details' => '', 'since' => '', 'is_current' => true, 'source' => 'patient', 'recorded_on' => today()->toDateString()];
    }

    public function addAlert(MedicalRecords $records): void
    {
        Gate::authorize('patients.update_clinical');
        $this->resetErrorBag();
        try {
            $records->addAlert($this->patient, $this->alert);
        } catch (ValidationException $e) {
            $this->errorsTo('alert', $e);

            return;
        }
        $this->resetAlert();
        $this->dispatch('alerts-changed');
    }

    public function saveHistory(MedicalRecords $records): void
    {
        Gate::authorize('patients.update_clinical');
        $this->resetErrorBag();
        try {
            $this->editingHistoryId
                ? $records->updateHistory($this->patient->medicalHistory()->findOrFail($this->editingHistoryId), $this->history)
                : $records->addHistory($this->patient, $this->history);
        } catch (ValidationException $e) {
            $this->errorsTo('history', $e);

            return;
        }
        $this->resetHistory();
    }

    public function editHistory(int $id): void
    {
        Gate::authorize('patients.update_clinical');
        $e = $this->patient->medicalHistory()->listed()->findOrFail($id);
        $this->editingHistoryId = $e->id;
        $this->history = [
            'condition' => $e->condition, 'details' => $e->details ?? '', 'since' => $e->since ?? '',
            'is_current' => $e->is_current, 'source' => $e->source->value, 'recorded_on' => $e->recorded_on->toDateString(),
        ];
    }

    public function cancelHistoryEdit(): void
    {
        $this->resetHistory();
    }

    public function askClose(string $what): void
    {
        Gate::authorize('patients.update_clinical');
        $this->closing = $what;
        $this->reason = '';
        $this->resetErrorBag();
    }

    public function confirmClose(MedicalRecords $records): void
    {
        Gate::authorize('patients.update_clinical');
        $this->resetErrorBag();
        [$kind, $id] = explode(':', (string) $this->closing) + [null, null];
        try {
            $kind === 'alert'
                ? $records->resolveAlert($this->patient->alerts()->findOrFail((int) $id), $this->reason)
                : $records->removeHistory($this->patient->medicalHistory()->findOrFail((int) $id), $this->reason);
        } catch (ValidationException $e) {
            $this->addError('reason', collect($e->errors())->flatten()->first());

            return;
        }
        $this->closing = null;
        $this->dispatch('alerts-changed');
    }

    private function errorsTo(string $prefix, ValidationException $e): void
    {
        foreach ($e->errors() as $field => $messages) {
            $this->addError("{$prefix}.{$field}", $messages[0]);
        }
    }

    public function with(): array
    {
        $alerts = $this->patient->alerts()->with(['creator:id,name', 'resolver:id,name'])->latest('recorded_on')->get();

        return [
            'activeAlerts' => $alerts->filter->isActive()->sortBy(fn (PatientAlert $a) => $a->severity->rank())->values(),
            'resolvedAlerts' => $alerts->reject->isActive()->values(),
            'entries' => Gate::allows('patients.view_clinical')
                ? $this->patient->medicalHistory()->listed()->with('creator:id,name')->orderByDesc('is_current')->latest('recorded_on')->get()
                : null,
            'canSeeAlerts' => Gate::allows('patients.view_alerts'),
            'canWrite' => Gate::allows('patients.update_clinical') && $this->patient->merged_into_id === null,
            'types' => AlertType::cases(),
            'severities' => AlertSeverity::cases(),
            'sources' => InfoSource::cases(),
        ];
    }
}; ?>

<div class="flex flex-col gap-6">
    @if ($canSeeAlerts)
        <section class="flex flex-col gap-3">
            <flux:heading size="lg">{{ __('Alerts') }}</flux:heading>
            <div class="flex flex-col gap-2">
                @forelse ($activeAlerts as $a)
                    <div class="flex flex-wrap items-start justify-between gap-2 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700" wire:key="a{{ $a->id }}">
                        <div>
                            <div class="flex flex-wrap items-center gap-2">
                                <flux:badge size="sm" :color="$a->severity->color()">{{ $a->severity->label() }}</flux:badge>
                                <span class="text-xs uppercase tracking-wide text-zinc-500">{{ $a->type->label() }}</span>
                                <span class="font-semibold">{{ $a->title }}</span>
                            </div>
                            @if ($a->notes)
                                <div class="mt-1 text-sm">{{ $a->notes }}</div>
                            @endif
                            <div class="mt-1 text-xs text-zinc-500">{{ $a->source->label() }} · {{ $a->recorded_on->format('j M Y') }} · {{ __('recorded by :name', ['name' => $a->creator?->name ?? '—']) }}</div>
                        </div>
                        @if ($canWrite)
                            <flux:button size="xs" variant="ghost" wire:click="askClose('alert:{{ $a->id }}')">{{ __('Resolve') }}</flux:button>
                        @endif
                    </div>
                    @if ($closing === 'alert:'.$a->id)
                        <form wire:submit="confirmClose" class="flex flex-wrap items-end gap-2" wire:key="ca{{ $a->id }}">
                            <flux:input wire:model="reason" size="sm" :label="__('Why?')" :placeholder="__('e.g. no longer applies, entered by mistake')" class="min-w-64" />
                            <flux:button type="submit" size="sm" variant="primary">{{ __('Resolve') }}</flux:button>
                            <flux:button size="sm" variant="ghost" wire:click="$set('closing', null)">{{ __('Cancel') }}</flux:button>
                            <flux:error name="reason" />
                        </form>
                    @endif
                @empty
                    <flux:text class="text-sm">{{ __('No known allergies or alerts.') }}</flux:text>
                @endforelse
            </div>

            @if ($resolvedAlerts->isNotEmpty())
                <flux:button size="xs" variant="ghost" class="self-start" wire:click="$toggle('showResolved')">
                    {{ $showResolved ? __('Hide resolved') : trans_choice(':count resolved alert|:count resolved alerts', $resolvedAlerts->count(), ['count' => $resolvedAlerts->count()]) }}
                </flux:button>
                @if ($showResolved)
                    @foreach ($resolvedAlerts as $a)
                        <div class="text-sm text-zinc-500" wire:key="r{{ $a->id }}">
                            <span class="line-through">{{ $a->type->label() }}: {{ $a->title }}</span>
                            · {{ __('resolved :date by :name — :reason', ['date' => $a->resolved_at->format('j M Y'), 'name' => $a->resolver?->name, 'reason' => $a->resolve_reason]) }}
                        </div>
                    @endforeach
                @endif
            @endif

            @if ($canWrite)
                <form wire:submit="addAlert" class="grid gap-3 rounded-lg bg-zinc-50 p-3 sm:grid-cols-6 dark:bg-zinc-800">
                    <flux:select wire:model="alert.type" size="sm" :label="__('Type')" class="sm:col-span-1">
                        @foreach ($types as $t)
                            <flux:select.option :value="$t->value">{{ $t->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:input wire:model="alert.title" size="sm" :label="__('What')" :placeholder="__('e.g. Penicillin')" class="sm:col-span-2" />
                    <flux:select wire:model="alert.severity" size="sm" :label="__('Severity')">
                        @foreach ($severities as $s)
                            <flux:select.option :value="$s->value">{{ $s->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:select wire:model="alert.source" size="sm" :label="__('Source')">
                        @foreach ($sources as $s)
                            <flux:select.option :value="$s->value">{{ $s->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:input wire:model="alert.recorded_on" type="date" size="sm" :label="__('Date')" />
                    <flux:input wire:model="alert.notes" size="sm" :label="__('Note')" :placeholder="__('e.g. rash in 2019')" class="sm:col-span-5" />
                    <div class="flex items-end"><flux:button type="submit" size="sm" variant="primary" icon="plus">{{ __('Add alert') }}</flux:button></div>
                    <div class="sm:col-span-6">
                        @foreach (['type', 'title', 'severity', 'source', 'recorded_on'] as $f)
                            <flux:error :name="'alert.'.$f" />
                        @endforeach
                    </div>
                </form>
            @endif
        </section>
    @endif

    @if ($entries !== null)
        <section class="flex flex-col gap-3">
            <flux:heading size="lg">{{ __('Medical history') }}</flux:heading>
            <div class="flex flex-col divide-y divide-zinc-100 rounded-lg border border-zinc-200 dark:divide-zinc-800 dark:border-zinc-700">
                @forelse ($entries as $e)
                    <div class="flex flex-wrap items-start justify-between gap-2 p-3" wire:key="h{{ $e->id }}">
                        <div>
                            <div class="font-medium">
                                {{ $e->condition }}
                                @unless ($e->is_current) <flux:badge size="sm" color="zinc">{{ __('past') }}</flux:badge> @endunless
                                @if ($e->since) <span class="text-sm font-normal text-zinc-500">· {{ __('since :when', ['when' => $e->since]) }}</span> @endif
                            </div>
                            @if ($e->details)
                                <div class="text-sm">{{ $e->details }}</div>
                            @endif
                            <div class="text-xs text-zinc-500">{{ $e->source->label() }} · {{ $e->recorded_on->format('j M Y') }} · {{ $e->creator?->name }}</div>
                        </div>
                        @if ($canWrite)
                            <div class="flex gap-1">
                                <flux:button size="xs" variant="ghost" wire:click="editHistory({{ $e->id }})">{{ __('Edit') }}</flux:button>
                                <flux:button size="xs" variant="ghost" wire:click="askClose('history:{{ $e->id }}')">{{ __('Remove') }}</flux:button>
                            </div>
                        @endif
                    </div>
                    @if ($closing === 'history:'.$e->id)
                        <form wire:submit="confirmClose" class="flex flex-wrap items-end gap-2 p-3" wire:key="ch{{ $e->id }}">
                            <flux:input wire:model="reason" size="sm" :label="__('Why remove it?')" :placeholder="__('e.g. entered for the wrong patient')" class="min-w-64" />
                            <flux:button type="submit" size="sm" variant="danger">{{ __('Remove') }}</flux:button>
                            <flux:button size="sm" variant="ghost" wire:click="$set('closing', null)">{{ __('Cancel') }}</flux:button>
                            <flux:error name="reason" />
                        </form>
                    @endif
                @empty
                    <div class="p-3 text-sm text-zinc-500">{{ __('No medical history recorded.') }}</div>
                @endforelse
            </div>

            @if ($canWrite)
                <form wire:submit="saveHistory" class="grid gap-3 rounded-lg bg-zinc-50 p-3 sm:grid-cols-6 dark:bg-zinc-800">
                    <flux:input wire:model="history.condition" size="sm" :label="__('Condition')" :placeholder="__('e.g. Hypertension')" class="sm:col-span-2" />
                    <flux:input wire:model="history.since" size="sm" :label="__('Since')" :placeholder="__('e.g. 2018')" />
                    <flux:select wire:model="history.source" size="sm" :label="__('Source')">
                        @foreach ($sources as $s)
                            <flux:select.option :value="$s->value">{{ $s->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:input wire:model="history.recorded_on" type="date" size="sm" :label="__('Date')" />
                    <div class="flex items-end"><flux:checkbox wire:model="history.is_current" :label="__('Ongoing')" /></div>
                    <flux:input wire:model="history.details" size="sm" :label="__('Details')" :placeholder="__('e.g. on amlodipine 5 mg')" class="sm:col-span-6" />
                    <div class="flex gap-2 sm:col-span-6">
                        <flux:button type="submit" size="sm" variant="primary" :icon="$editingHistoryId ? 'check' : 'plus'">{{ $editingHistoryId ? __('Save changes') : __('Add to history') }}</flux:button>
                        @if ($editingHistoryId)
                            <flux:button size="sm" variant="ghost" wire:click="cancelHistoryEdit">{{ __('Cancel') }}</flux:button>
                        @endif
                    </div>
                    <div class="sm:col-span-6">
                        @foreach (['condition', 'source', 'since', 'recorded_on'] as $f)
                            <flux:error :name="'history.'.$f" />
                        @endforeach
                    </div>
                </form>
            @endif
        </section>
    @endif
</div>
