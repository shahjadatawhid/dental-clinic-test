<?php

use App\Actions\Appointments\CancelAppointment;
use App\Actions\Appointments\MarkNoShow;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Services\AppointmentCalendar;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

new #[Title('Appointments')] class extends Component {
    /** Pixels per minute in the time grid. */
    public const PX = 1.4;

    #[Url]
    public string $date = '';

    #[Url]
    public string $view = 'day'; // day | week

    #[Url]
    public string $by = 'doctor'; // doctor | chair (day view)

    #[Url]
    public ?int $doctor = null; // filter (day) / whose week

    #[Url]
    public bool $cancelled = false;

    public ?int $selectedId = null;

    public string $cancelReason = '';

    public function mount(): void
    {
        abort_unless(Gate::any(['appointments.view', 'appointments.view_own']), 403);

        if ($this->date === '' || strtotime($this->date) === false) {
            $this->date = today()->toDateString();
        }
    }

    /** A doctor with only appointments.view_own sees their own column only. */
    private function ownOnly(): bool
    {
        return ! Gate::allows('appointments.view');
    }

    private function ownDoctorId(): ?int
    {
        return Doctor::whereHas('staff', fn ($q) => $q->where('user_id', auth()->id()))->value('id');
    }

    public function move(int $days): void
    {
        $this->date = Carbon::parse($this->date)->addDays($days * ($this->view === 'week' ? 7 : 1))->toDateString();
        $this->selectedId = null;
    }

    public function today(): void
    {
        $this->date = today()->toDateString();
        $this->selectedId = null;
    }

    public function select(int $id): void
    {
        $this->selectedId = $this->visibleAppointment($id)->id;
        $this->cancelReason = '';
        $this->resetErrorBag();
        $this->modal('appointment')->show();
    }

    public function cancelSelected(CancelAppointment $action): void
    {
        Gate::authorize('appointments.cancel');
        $this->resetErrorBag();

        try {
            $action->handle($this->visibleAppointment($this->selectedId), $this->cancelReason);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError($field === 'cancelled_reason' ? 'cancelReason' : 'status', $messages[0]);
            }

            return;
        }

        $this->modal('appointment')->close();
        $this->selectedId = null;
    }

    /** Open the booking modal to move the selected appointment. */
    public function moveSelected(): void
    {
        Gate::authorize('appointments.update');
        $appointment = $this->visibleAppointment($this->selectedId);

        $this->modal('appointment')->close();
        $this->dispatch('open-booking', appointmentId: $appointment->id)->to('appointments.book');
    }

    #[On('appointment-saved')]
    public function afterSave(string $date): void
    {
        $this->date = $date;
        $this->selectedId = null;
    }

    public function noShowSelected(MarkNoShow $action): void
    {
        Gate::authorize('appointments.cancel');
        $this->resetErrorBag();

        try {
            $action->handle($this->visibleAppointment($this->selectedId));
        } catch (ValidationException $e) {
            $this->addError('status', collect($e->errors())->flatten()->first());

            return;
        }

        $this->modal('appointment')->close();
        $this->selectedId = null;
    }

    /** An appointment this user may see (own doctor only, for view_own). */
    private function visibleAppointment(?int $id): Appointment
    {
        return Appointment::query()
            ->when($this->ownOnly(), fn ($q) => $q->where('doctor_id', $this->ownDoctorId() ?? 0))
            ->findOrFail($id);
    }

    public function with(AppointmentCalendar $calendar): array
    {
        $day = Carbon::parse($this->date);
        $ownOnly = $this->ownOnly();
        $ownId = $ownOnly ? $this->ownDoctorId() : null;

        $doctors = Doctor::with('staff:id,full_name')
            ->when($ownOnly, fn ($q) => $q->whereKey($ownId ?? 0), fn ($q) => $q->bookable())
            ->get()->sortBy(fn (Doctor $d) => $d->staff->full_name)->values();

        if ($this->view === 'week') {
            $weekDoctor = $doctors->firstWhere('id', $this->doctor) ?? $doctors->first();
            $this->doctor = $weekDoctor?->id;
            $grid = $weekDoctor ? $calendar->week($day, $weekDoctor, $this->cancelled) : ['from' => 540, 'to' => 1260, 'columns' => []];
        } else {
            $only = $ownOnly ? [$ownId ?? 0] : ($this->doctor ? [$this->doctor] : null);
            $grid = $calendar->day($day, $ownOnly ? 'doctor' : $this->by, $only, $this->cancelled);
        }

        return [
            'grid' => $grid,
            'px' => self::PX,
            'day' => $day,
            'doctors' => $doctors,
            'ownOnly' => $ownOnly,
            'noOwnDoctor' => $ownOnly && $ownId === null,
            'selected' => $this->selectedId ? Appointment::with(['patient', 'type', 'doctor.staff', 'chair.room', 'creator'])->find($this->selectedId) : null,
            'canCancel' => Gate::allows('appointments.cancel'),
            'canBook' => Gate::allows('appointments.create'),
            'canMove' => Gate::allows('appointments.update'),
            'nowMinute' => $day->isToday() ? AppointmentCalendar::minutes(now()) : null,
        ];
    }
}; ?>

<div class="flex flex-col gap-4 p-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Appointments') }}</flux:heading>
            <flux:subheading>
                {{ $view === 'week'
                    ? __('Week of :date', ['date' => $grid['columns'][0]['date'] ?? $day->toDateString()])
                    : $day->translatedFormat('l, j F Y') }}
            </flux:subheading>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @if ($canBook)
                <flux:button size="sm" variant="primary" icon="plus" x-on:click="$wire.dispatch('open-booking', { date: '{{ $day->toDateString() }}', doctorId: {{ $doctor ?? 'null' }} })">{{ __('New appointment') }}</flux:button>
            @endif
            <flux:button size="sm" icon="chevron-left" wire:click="move(-1)" :aria-label="__('Previous')" />
            <flux:button size="sm" wire:click="today">{{ __('Today') }}</flux:button>
            <flux:button size="sm" icon="chevron-right" wire:click="move(1)" :aria-label="__('Next')" />
            <flux:input size="sm" type="date" wire:model.live="date" class="max-w-40" />

            <flux:radio.group wire:model.live="view" variant="segmented" size="sm">
                <flux:radio value="day" :label="__('Day')" />
                <flux:radio value="week" :label="__('Week')" />
            </flux:radio.group>

            @if ($view === 'day' && ! $ownOnly)
                <flux:radio.group wire:model.live="by" variant="segmented" size="sm">
                    <flux:radio value="doctor" :label="__('Doctors')" />
                    <flux:radio value="chair" :label="__('Chairs')" />
                </flux:radio.group>
            @endif

            @if (! $ownOnly)
                <flux:select size="sm" wire:model.live="doctor" class="max-w-52">
                    @if ($view === 'day')
                        <flux:select.option value="">{{ __('All doctors') }}</flux:select.option>
                    @endif
                    @foreach ($doctors as $d)
                        <flux:select.option :value="$d->id">{{ $d->staff->full_name }}</flux:select.option>
                    @endforeach
                </flux:select>
            @endif

            <flux:checkbox wire:model.live="cancelled" :label="__('Show cancelled')" />
        </div>
    </div>

    @if ($noOwnDoctor)
        <flux:callout variant="warning" icon="exclamation-triangle" :heading="__('Your login is not linked to a doctor profile, so there are no appointments to show. Ask a manager to link it under Staff.')" />
    @elseif ($grid['columns'] === [])
        <flux:callout icon="calendar" :heading="__('No doctors are working and nothing is booked on this day.')" />
    @else
        {{-- Time grid: hours down the left, one column per doctor / chair / day --}}
        <div class="overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
            <div class="flex min-w-max">
                <div class="sticky left-0 z-10 w-14 shrink-0 border-r border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
                    <div class="h-12 border-b border-zinc-200 dark:border-zinc-700"></div>
                    <div class="relative" style="height: {{ ($grid['to'] - $grid['from']) * $px }}px">
                        @for ($m = $grid['from']; $m < $grid['to']; $m += 60)
                            <div class="absolute right-2 -translate-y-2 text-xs text-zinc-500" style="top: {{ ($m - $grid['from']) * $px }}px">{{ sprintf('%02d:00', intdiv($m, 60)) }}</div>
                        @endfor
                    </div>
                </div>

                @foreach ($grid['columns'] as $col)
                    <div wire:key="{{ $col['key'] }}" class="w-48 shrink-0 border-r border-zinc-200 last:border-r-0 dark:border-zinc-700">
                        <div class="flex h-12 flex-col justify-center border-b border-zinc-200 px-2 dark:border-zinc-700">
                            <div class="flex items-center gap-1.5 truncate text-sm font-medium">
                                <span class="size-2.5 shrink-0 rounded-full" style="background: {{ $col['color'] }}"></span>{{ $col['label'] }}
                            </div>
                            @if ($col['sub'])
                                <div class="truncate text-xs text-zinc-500">{{ $col['sub'] }}</div>
                            @endif
                        </div>

                        <div class="relative bg-zinc-100 dark:bg-zinc-800/60" style="height: {{ ($grid['to'] - $grid['from']) * $px }}px"
                            @if ($canBook && $col['doctor_id'])
                                title="{{ __('Click an empty time to book') }}"
                                x-on:click="if (! $event.target.closest('button')) {
                                    const m = {{ $grid['from'] }} + Math.floor(($event.clientY - $el.getBoundingClientRect().top) / {{ $px }} / 15) * 15;
                                    $wire.dispatch('open-booking', { doctorId: {{ $col['doctor_id'] }}, date: '{{ $col['date'] }}', time: String(Math.floor(m / 60)).padStart(2, '0') + ':' + String(m % 60).padStart(2, '0') });
                                }"
                            @endif
                        >
                            {{-- Working periods (bookable time) are white; the rest is shaded --}}
                            @foreach ($col['periods'] as [$from, $to])
                                <div class="absolute inset-x-0 bg-white dark:bg-zinc-900" style="top: {{ ($from - $grid['from']) * $px }}px; height: {{ ($to - $from) * $px }}px"></div>
                            @endforeach
                            @if ($view === 'day' && $by === 'chair')
                                <div class="absolute inset-0 bg-white dark:bg-zinc-900"></div>
                            @endif

                            @for ($m = $grid['from'] + 60; $m < $grid['to']; $m += 60)
                                <div class="absolute inset-x-0 border-t border-zinc-200/70 dark:border-zinc-700/70" style="top: {{ ($m - $grid['from']) * $px }}px"></div>
                            @endfor

                            @if ($nowMinute !== null && $col['date'] === today()->toDateString() && $nowMinute >= $grid['from'] && $nowMinute <= $grid['to'])
                                <div class="absolute inset-x-0 z-10 border-t-2 border-red-500" style="top: {{ ($nowMinute - $grid['from']) * $px }}px"></div>
                            @endif

                            @foreach ($col['appointments'] as $a)
                                @php
                                    $start = \App\Services\AppointmentCalendar::minutes($a->starts_at);
                                    $height = max(18, $a->minutes() * $px - 2);
                                    $faded = ! $a->status->holdsSlot();
                                @endphp
                                <button type="button" wire:key="appt-{{ $a->id }}" wire:click="select({{ $a->id }})"
                                    @class(['absolute inset-x-1 z-20 overflow-hidden rounded-md border-l-4 px-1.5 py-0.5 text-left text-xs shadow-sm hover:ring-2 hover:ring-zinc-400', 'opacity-50 line-through' => $faded])
                                    style="top: {{ ($start - $grid['from']) * $px + 1 }}px; height: {{ $height }}px; border-color: {{ $a->doctor->calendar_color }}; background: color-mix(in srgb, {{ $a->type->color }} 18%, white)"
                                    title="{{ $a->starts_at->format('H:i') }}–{{ $a->ends_at->format('H:i') }} {{ $a->displayName() }}">
                                    <div class="truncate font-medium text-zinc-900">{{ $a->starts_at->format('H:i') }} {{ $a->displayName() }}</div>
                                    @if ($height > 30)
                                        <div class="truncate text-zinc-600">
                                            {{ $a->type->name }}
                                            @if ($view === 'day' && $by === 'chair') · {{ $a->doctor->staff->full_name }} @endif
                                        </div>
                                    @endif
                                    @if ($height > 44)
                                        <flux:badge size="sm" :color="$a->status->color()">{{ $a->status->label() }}</flux:badge>
                                    @endif
                                </button>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    <flux:modal name="appointment" class="w-full max-w-md">
        @if ($selected)
            <div class="flex flex-col gap-4">
                <div>
                    <flux:heading size="lg">{{ $selected->displayName() }}</flux:heading>
                    <flux:subheading>
                        @if ($selected->patient)
                            <span class="font-mono">{{ $selected->patient->patient_code }}</span> ·
                        @else
                            {{ __('Not registered yet') }} · {{ $selected->requested_phone }} ·
                        @endif
                        {{ $selected->status->label() }}
                    </flux:subheading>
                </div>

                <dl class="grid grid-cols-3 gap-y-2 text-sm">
                    <dt class="text-zinc-500">{{ __('When') }}</dt>
                    <dd class="col-span-2">{{ $selected->starts_at->format('D j M Y, H:i') }}–{{ $selected->ends_at->format('H:i') }}</dd>
                    <dt class="text-zinc-500">{{ __('Doctor') }}</dt>
                    <dd class="col-span-2">{{ $selected->doctor->staff->full_name }}</dd>
                    <dt class="text-zinc-500">{{ __('Type') }}</dt>
                    <dd class="col-span-2">{{ $selected->type->name }}</dd>
                    <dt class="text-zinc-500">{{ __('Chair') }}</dt>
                    <dd class="col-span-2">{{ $selected->chair?->label ?? '—' }}</dd>
                    @if ($selected->reason)
                        <dt class="text-zinc-500">{{ __('Reason') }}</dt>
                        <dd class="col-span-2">{{ $selected->reason }}</dd>
                    @endif
                    <dt class="text-zinc-500">{{ __('Booked') }}</dt>
                    <dd class="col-span-2">
                        {{ $selected->source->label() }}
                        @if ($selected->creator)
                            · {{ $selected->creator->name }}
                        @endif
                    </dd>
                    @if ($selected->cancelled_reason)
                        <dt class="text-zinc-500">{{ __('Cancelled') }}</dt>
                        <dd class="col-span-2">{{ $selected->cancelled_reason }}</dd>
                    @endif
                </dl>

                <flux:error name="status" />

                <div class="flex flex-wrap gap-2">
                    @if ($selected->patient && \Illuminate\Support\Facades\Gate::allows('patients.view'))
                        <flux:button size="sm" icon="user" :href="route('patients.show', $selected->patient)" wire:navigate>{{ __('Patient profile') }}</flux:button>
                    @endif
                    @if ($canMove && in_array($selected->status, \App\Actions\Appointments\RescheduleAppointment::MOVABLE, true))
                        <flux:button size="sm" icon="arrows-right-left" wire:click="moveSelected">{{ __('Move') }}</flux:button>
                    @endif
                    @if ($canCancel && $selected->status->canChangeTo(\App\Enums\AppointmentStatus::NoShow) && ! $selected->starts_at->isFuture())
                        <flux:button size="sm" wire:click="noShowSelected">{{ __('Mark no-show') }}</flux:button>
                    @endif
                </div>

                @if ($canCancel && $selected->status->canChangeTo(\App\Enums\AppointmentStatus::Cancelled))
                    <form wire:submit="cancelSelected" class="flex flex-col gap-2 border-t border-zinc-200 pt-4 dark:border-zinc-700">
                        <flux:input wire:model="cancelReason" :label="__('Cancel appointment')" :placeholder="__('Reason, e.g. patient is travelling')" />
                        <flux:button type="submit" size="sm" variant="danger" class="self-start">{{ __('Cancel appointment') }}</flux:button>
                    </form>
                @endif
            </div>
        @endif
    </flux:modal>

    @if ($canBook || $canMove)
        <livewire:appointments.book />
    @endif
</div>
