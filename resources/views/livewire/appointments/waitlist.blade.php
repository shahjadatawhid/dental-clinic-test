<?php

use App\Actions\Appointments\Waitlist;
use App\Actions\Patients\SearchPatients;
use App\Enums\TimeOfDay;
use App\Models\AppointmentType;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\WaitlistEntry;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/*
 * People waiting for a time that isn't free yet. Each row shows the first free slot that
 * suits them (doctor, dates, time of day) with a one-click "Book".
 */
new #[Title('Waitlist')] class extends Component {
    #[Url]
    public string $show = 'waiting'; // waiting | closed

    public string $notice = '';

    public array $form = [];

    public string $patientSearch = '';

    public ?int $removingId = null;

    public string $removeReason = '';

    public function mount(): void
    {
        Gate::authorize('appointments.view');
        $this->resetForm();
    }

    private function resetForm(): void
    {
        $this->form = [
            'mode' => 'existing', 'patient_id' => null, 'requested_name' => '', 'requested_phone' => '',
            'doctor_id' => '', 'appointment_type_id' => AppointmentType::active()->value('id'),
            'preferred_from' => today()->toDateString(), 'preferred_to' => today()->addDays(7)->toDateString(),
            'preferred_time' => 'any', 'notes' => '',
        ];
        $this->patientSearch = '';
    }

    public function openAdd(): void
    {
        Gate::authorize('appointments.create');
        $this->resetForm();
        $this->resetErrorBag();
        $this->modal('add-waitlist')->show();
    }

    public function add(Waitlist $waitlist): void
    {
        Gate::authorize('appointments.create');
        $this->resetErrorBag();
        $f = $this->form;

        try {
            $entry = $waitlist->add([
                'patient_id' => $f['mode'] === 'existing' ? $f['patient_id'] : null,
                'requested_name' => $f['mode'] === 'request' ? $f['requested_name'] : null,
                'requested_phone' => $f['mode'] === 'request' ? $f['requested_phone'] : null,
                'doctor_id' => $f['doctor_id'] ?: null,
                'appointment_type_id' => $f['appointment_type_id'],
                'preferred_from' => $f['preferred_from'],
                'preferred_to' => $f['preferred_to'],
                'preferred_time' => $f['preferred_time'],
                'notes' => $f['notes'],
            ]);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError('form.'.(in_array($field, ['requested_name', 'requested_phone'], true) && $f['mode'] === 'existing' ? 'patient_id' : $field), $messages[0]);
            }

            return;
        }

        $this->modal('add-waitlist')->close();
        $this->notice = __(':name added to the waitlist.', ['name' => $entry->displayName()]);
    }

    public function bookSlot(int $id, int $doctorId, string $startsAt, Waitlist $waitlist): void
    {
        Gate::authorize('appointments.create');
        $this->resetErrorBag();

        try {
            $appointment = $waitlist->book(WaitlistEntry::findOrFail($id), $doctorId, $startsAt);
        } catch (ValidationException $e) {
            $this->addError('waitlist', collect($e->errors())->flatten()->first());

            return;
        }

        $this->notice = __(':name booked for :when.', ['name' => $appointment->displayName(), 'when' => $appointment->starts_at->format('D j M, H:i')]);
    }

    public function askRemove(int $id): void
    {
        Gate::authorize('appointments.create');
        $this->removingId = $id;
        $this->removeReason = '';
        $this->resetErrorBag();
        $this->modal('remove-waitlist')->show();
    }

    public function remove(Waitlist $waitlist): void
    {
        Gate::authorize('appointments.create');
        $this->resetErrorBag();

        try {
            $entry = $waitlist->remove(WaitlistEntry::findOrFail($this->removingId), $this->removeReason);
        } catch (ValidationException $e) {
            $this->addError('removeReason', collect($e->errors())->flatten()->first());

            return;
        }

        $this->modal('remove-waitlist')->close();
        $this->notice = __(':name removed from the waitlist.', ['name' => $entry->displayName()]);
    }

    public function with(Waitlist $waitlist): array
    {
        $entries = WaitlistEntry::with(['patient', 'doctor.staff:id,full_name', 'type', 'appointment'])
            ->when($this->show === 'closed', fn ($q) => $q->where('status', '!=', WaitlistEntry::WAITING)->latest('closed_at')->limit(50),
                fn ($q) => $q->waiting()->orderBy('preferred_from')->orderBy('id'))
            ->get();

        $term = trim($this->patientSearch);

        return [
            'entries' => $entries,
            'matches' => $this->show === 'waiting'
                ? $entries->mapWithKeys(fn (WaitlistEntry $e) => [$e->id => $e->isExpired() ? null : $waitlist->firstFreeSlot($e)])
                : collect(),
            'canEdit' => Gate::allows('appointments.create'),
            'doctors' => Doctor::bookable()->with('staff:id,full_name')->get()->sortBy(fn ($d) => $d->staff->full_name)->values(),
            'types' => AppointmentType::active()->get(),
            'times' => TimeOfDay::cases(),
            'chosen' => $this->form['patient_id'] ? Patient::find($this->form['patient_id']) : null,
            'found' => $this->form['mode'] === 'existing' && ! $this->form['patient_id'] && mb_strlen($term) >= 2
                ? SearchPatients::query($term)->limit(6)->get() : collect(),
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Waitlist') }}</flux:heading>
            <flux:subheading>{{ __('People waiting for a time. The first free slot that suits each person is shown — ask them, then book.') }}</flux:subheading>
        </div>
        <div class="flex items-center gap-2">
            <flux:radio.group wire:model.live="show" variant="segmented" size="sm">
                <flux:radio value="waiting" :label="__('Waiting')" />
                <flux:radio value="closed" :label="__('Booked / removed')" />
            </flux:radio.group>
            @if ($canEdit)
                <flux:button variant="primary" icon="plus" wire:click="openAdd">{{ __('Add to waitlist') }}</flux:button>
            @endif
        </div>
    </div>

    @if ($notice !== '')
        <flux:callout variant="success" icon="check-circle" :heading="$notice" />
    @endif
    @error('waitlist')
        <flux:callout variant="danger" icon="x-circle" :heading="$message" />
    @enderror

    <flux:table>
        <flux:table.columns>
            <flux:table.column>{{ __('Who') }}</flux:table.column>
            <flux:table.column>{{ __('Wants') }}</flux:table.column>
            <flux:table.column>{{ __('When') }}</flux:table.column>
            <flux:table.column>{{ $show === 'waiting' ? __('First free slot') : __('Outcome') }}</flux:table.column>
            <flux:table.column />
        </flux:table.columns>
        <flux:table.rows>
            @forelse ($entries as $e)
                <flux:table.row :key="$e->id">
                    <flux:table.cell>
                        <div class="font-medium">{{ $e->patient?->summary() ?? $e->requested_name }}</div>
                        <div class="text-xs text-zinc-500">
                            {{ $e->patient ? $e->patient->patient_code.' · '.$e->patient->phone : $e->requested_phone.' · '.__('not registered') }}
                        </div>
                    </flux:table.cell>
                    <flux:table.cell>
                        <div>{{ $e->type->name }}</div>
                        <div class="text-xs text-zinc-500">{{ $e->doctor?->staff->full_name ?? __('Any doctor') }}@if ($e->notes) · {{ $e->notes }}@endif</div>
                    </flux:table.cell>
                    <flux:table.cell>
                        <div>{{ $e->preferred_from->format('j M') }} – {{ $e->preferred_to->format('j M') }}</div>
                        <div class="text-xs text-zinc-500">{{ $e->preferred_time->label() }}</div>
                    </flux:table.cell>
                    <flux:table.cell>
                        @if ($show === 'waiting')
                            @if ($e->isExpired())
                                <flux:badge size="sm" color="zinc">{{ __('Dates have passed') }}</flux:badge>
                            @elseif ($slot = $matches[$e->id] ?? null)
                                <div class="font-medium">{{ $slot['start']->format('D j M, H:i') }}</div>
                                <div class="text-xs text-zinc-500">{{ $slot['doctor']->staff->full_name }}</div>
                            @else
                                <span class="text-sm text-zinc-500">{{ __('Nothing free yet') }}</span>
                            @endif
                        @elseif ($e->status === \App\Models\WaitlistEntry::BOOKED)
                            <flux:badge size="sm" color="green">{{ __('Booked :when', ['when' => $e->appointment?->starts_at->format('j M H:i')]) }}</flux:badge>
                        @else
                            <flux:badge size="sm" color="zinc">{{ __('Removed') }}</flux:badge>
                            <div class="text-xs text-zinc-500">{{ $e->removed_reason }}</div>
                        @endif
                    </flux:table.cell>
                    <flux:table.cell align="end">
                        @if ($show === 'waiting' && $canEdit)
                            <div class="flex justify-end gap-1">
                                @if (! $e->isExpired() && ($slot = $matches[$e->id] ?? null))
                                    <flux:button size="xs" variant="primary"
                                        wire:click="bookSlot({{ $e->id }}, {{ $slot['doctor']->id }}, '{{ $slot['start']->format('Y-m-d H:i') }}')">{{ __('Book') }}</flux:button>
                                @endif
                                <flux:button size="xs" variant="ghost" wire:click="askRemove({{ $e->id }})">{{ __('Remove') }}</flux:button>
                            </div>
                        @endif
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="5" class="text-center text-zinc-500">{{ __('Nobody on the waitlist.') }}</flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>

    <flux:modal name="add-waitlist" class="w-full max-w-lg">
        <form wire:submit="add" class="flex flex-col gap-4">
            <flux:heading size="lg">{{ __('Add to waitlist') }}</flux:heading>

            <flux:radio.group wire:model.live="form.mode" variant="segmented" size="sm">
                <flux:radio value="existing" :label="__('Registered')" />
                <flux:radio value="request" :label="__('Caller (not registered)')" />
            </flux:radio.group>

            @if ($form['mode'] === 'existing')
                @if ($chosen)
                    <div class="flex items-center justify-between rounded-lg border border-zinc-200 px-3 py-2 dark:border-zinc-700">
                        <span class="font-medium">{{ $chosen->summary() }} <span class="font-mono text-xs text-zinc-500">{{ $chosen->patient_code }}</span></span>
                        <flux:button size="xs" variant="ghost" type="button" wire:click="$set('form.patient_id', null)">{{ __('Change') }}</flux:button>
                    </div>
                @else
                    <flux:input wire:model.live.debounce.300ms="patientSearch" icon="magnifying-glass" :placeholder="__('Name, phone or patient code')" />
                    @foreach ($found as $m)
                        <button type="button" wire:key="f-{{ $m->id }}" wire:click="$set('form.patient_id', {{ $m->id }})"
                            class="rounded-md px-3 py-1.5 text-left text-sm hover:bg-zinc-100 dark:hover:bg-zinc-700">
                            <span class="font-medium">{{ $m->summary() }}</span>
                            <span class="text-xs text-zinc-500"> · <span class="font-mono">{{ $m->patient_code }}</span> · {{ $m->phone }}</span>
                        </button>
                    @endforeach
                @endif
                <flux:error name="form.patient_id" />
            @else
                <div class="grid gap-4 sm:grid-cols-2">
                    <flux:input wire:model="form.requested_name" :label="__('Name')" />
                    <flux:input wire:model="form.requested_phone" :label="__('Mobile')" placeholder="01XXXXXXXXX" />
                </div>
            @endif

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:select wire:model="form.doctor_id" :label="__('Doctor')">
                    <flux:select.option value="">{{ __('Any doctor') }}</flux:select.option>
                    @foreach ($doctors as $d)
                        <flux:select.option :value="$d->id">{{ $d->staff->full_name }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:select wire:model="form.appointment_type_id" :label="__('Type')">
                    @foreach ($types as $t)
                        <flux:select.option :value="$t->id">{{ $t->name }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:input type="date" wire:model="form.preferred_from" :label="__('From')" />
                <flux:input type="date" wire:model="form.preferred_to" :label="__('Until')" />
                <flux:select wire:model="form.preferred_time" :label="__('Time of day')">
                    @foreach ($times as $t)
                        <flux:select.option :value="$t->value">{{ $t->label() }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:input wire:model="form.notes" :label="__('Notes')" />
            </div>

            <flux:button type="submit" variant="primary" class="self-start">{{ __('Add') }}</flux:button>
        </form>
    </flux:modal>

    <flux:modal name="remove-waitlist" class="w-full max-w-sm">
        <form wire:submit="remove" class="flex flex-col gap-4">
            <flux:heading size="lg">{{ __('Remove from waitlist') }}</flux:heading>
            <flux:input wire:model="removeReason" :label="__('Reason')" :placeholder="__('e.g. booked elsewhere, no longer needed')" />
            <flux:button type="submit" variant="danger" class="self-start">{{ __('Remove') }}</flux:button>
        </form>
    </flux:modal>
</div>
