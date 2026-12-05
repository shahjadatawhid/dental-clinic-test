<?php

use App\Actions\Patients\MergePatients;
use App\Actions\Patients\SearchPatients;
use App\Models\Patient;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

/*
 * "This is a duplicate": choose the record to keep, see what will move, give a reason,
 * merge. Managers only (patients.merge).
 */
new class extends Component {
    public Patient $duplicate;

    public string $search = '';

    public ?int $keepId = null;

    public string $reason = '';

    public function mount(Patient $duplicate): void
    {
        $this->duplicate = $duplicate;
    }

    public function merge(MergePatients $action): void
    {
        Gate::authorize('patients.merge');
        $this->resetErrorBag();

        if (! $this->keepId) {
            $this->addError('keep_id', __('Choose the record to keep.'));

            return;
        }

        try {
            $action->handle($this->duplicate, Patient::findOrFail($this->keepId), $this->reason);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError($field, $messages[0]);
            }

            return;
        }

        session()->flash('status', __(':old was merged into this patient.', ['old' => $this->duplicate->patient_code]));
        $this->redirectRoute('patients.show', $this->keepId, navigate: true);
    }

    public function with(): array
    {
        $term = trim($this->search);
        $d = $this->duplicate;

        return [
            'keep' => $this->keepId ? Patient::find($this->keepId) : null,
            'found' => ! $this->keepId && mb_strlen($term) >= 2
                ? SearchPatients::query($term)->whereKeyNot($d->id)->limit(6)->get()
                : collect(),
            'moving' => array_filter([
                __('appointments') => $d->appointments()->count(),
                __('visits') => $d->visits()->count(),
                __('bills') => $d->invoices()->count(),
                __('receipts') => $d->receipts()->count(),
                __('alerts') => $d->alerts()->count(),
                __('history entries') => $d->medicalHistory()->count(),
            ]),
        ];
    }
}; ?>

<div>
    <flux:modal name="merge-patient" class="w-full max-w-lg">
        <form wire:submit="merge" class="flex flex-col gap-4">
            <div>
                <flux:heading size="lg">{{ __('Merge duplicate record') }}</flux:heading>
                <flux:subheading>{{ __(':code (:name) will be closed and everything moved to the record you keep.', ['code' => $duplicate->patient_code, 'name' => $duplicate->full_name]) }}</flux:subheading>
            </div>

            @if ($keep)
                <div class="flex items-center justify-between rounded-lg border border-zinc-200 px-3 py-2 dark:border-zinc-700">
                    <div>
                        <div class="text-xs text-zinc-500">{{ __('Keep') }}</div>
                        <div class="font-medium">{{ $keep->summary() }}</div>
                        <div class="font-mono text-xs text-zinc-500">{{ $keep->patient_code }} · {{ $keep->phone }}</div>
                    </div>
                    <flux:button size="xs" variant="ghost" type="button" wire:click="$set('keepId', null)">{{ __('Change') }}</flux:button>
                </div>
            @else
                <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :label="__('Record to keep')" :placeholder="__('Name, phone or patient code')" />
                @foreach ($found as $p)
                    <button type="button" wire:key="m{{ $p->id }}" wire:click="$set('keepId', {{ $p->id }})" class="rounded-md px-3 py-1.5 text-left text-sm hover:bg-zinc-100 dark:hover:bg-zinc-700">
                        <span class="font-medium">{{ $p->summary() }}</span>
                        <span class="text-xs text-zinc-500"> · <span class="font-mono">{{ $p->patient_code }}</span> · {{ $p->phone }}</span>
                    </button>
                @endforeach
            @endif
            <flux:error name="keep_id" />

            <flux:text class="text-sm">
                @if ($moving)
                    {{ __('Moves') }}: {{ collect($moving)->map(fn ($n, $what) => $n.' '.$what)->implode(', ') }}.
                @else
                    {{ __('This record has nothing attached to move.') }}
                @endif
                {{ __('Empty details on the kept record are filled from this one.') }}
            </flux:text>

            <flux:input wire:model="reason" :label="__('Why are these the same person?')" :placeholder="__('e.g. registered twice, same name and phone')" />
            <flux:error name="reason" />

            <flux:button type="submit" variant="danger" class="self-start">{{ __('Merge') }}</flux:button>
        </form>
    </flux:modal>
</div>
