<?php

use App\Actions\Appointments\CompleteAppointment;
use App\Actions\Appointments\StartTreatment;
use App\Actions\Visits\CloseVisit;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Doctor;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/*
 * A doctor's own queue for today: who is with them, who is waiting (by queue number),
 * who is still to come. Staff who may see all appointments can pick a doctor (e.g. the
 * dental assistant calling patients in). Refreshes every 20 seconds.
 */
new #[Title('My queue')] class extends Component {
    #[Url]
    public ?int $doctor = null;

    public string $notice = '';

    public function mount(): void
    {
        abort_unless(Gate::any(['appointments.view', 'appointments.view_own']), 403);
    }

    private function seesAll(): bool
    {
        return Gate::allows('appointments.view');
    }

    /** The doctor whose queue this is (null: not linked / not chosen). */
    private function currentDoctor(): ?Doctor
    {
        $own = Doctor::with('staff:id,full_name')->whereHas('staff', fn ($q) => $q->where('user_id', auth()->id()))->first();

        if (! $this->seesAll()) {
            return $own;
        }

        return Doctor::with('staff:id,full_name')->find($this->doctor) ?? $own;
    }

    private function mine(int $id): Appointment
    {
        return Appointment::onDate(today())
            ->where('doctor_id', $this->currentDoctor()?->id ?? 0)
            ->findOrFail($id);
    }

    public function start(int $id, StartTreatment $action): void
    {
        Gate::authorize('appointments.update');
        $this->act(fn () => $action->handle($this->mine($id)), fn ($a) => __('Now with :name.', ['name' => $a->displayName()]));
    }

    /** Done: closes the open visit (which completes the appointment and flags billing), or just completes. */
    public function complete(int $id, CompleteAppointment $action, CloseVisit $closeVisit): void
    {
        Gate::authorize('appointments.update');
        $appointment = $this->mine($id);

        $this->act(function () use ($appointment, $action, $closeVisit) {
            if ($appointment->visit?->isOpen()) {
                Gate::authorize('visits.update');
                $closeVisit->handle($appointment->visit);

                return $appointment->fresh();
            }

            return $action->handle($appointment);
        }, fn ($a) => __(':name is done.', ['name' => $a->displayName()]));
    }

    private function act(callable $action, callable $message): void
    {
        $this->resetErrorBag();
        try {
            $this->notice = $message($action());
        } catch (ValidationException $e) {
            $this->notice = '';
            $this->addError('queue', collect($e->errors())->flatten()->first());
        }
    }

    public function with(): array
    {
        $doctor = $this->currentDoctor();
        $today = $doctor
            ? Appointment::with(['patient.activeAlerts', 'type:id,name', 'visit:id,appointment_id'])->where('doctor_id', $doctor->id)->onDate(today())->get()
            : collect();

        return [
            'doctorModel' => $doctor,
            'seesAll' => $this->seesAll(),
            'doctors' => $this->seesAll() ? Doctor::bookable()->with('staff:id,full_name')->get()->sortBy(fn ($d) => $d->staff->full_name)->values() : collect(),
            'current' => $today->firstWhere('status', AppointmentStatus::InTreatment),
            'waiting' => $today->where('status', AppointmentStatus::Arrived)->sortBy('queue_no')->values(),
            'later' => $today->whereIn('status', [AppointmentStatus::Requested, AppointmentStatus::Confirmed])->sortBy('starts_at')->values(),
            'doneCount' => $today->where('status', AppointmentStatus::Completed)->count(),
            'canAct' => Gate::allows('appointments.update'),
            'canSeePatients' => Gate::allows('patients.view'),
            'canSeeVisits' => Gate::allows('visits.view'),
        ];
    }
}; ?>

<div class="flex max-w-4xl flex-col gap-6 p-6" wire:poll.20s>
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ $doctorModel && $seesAll ? $doctorModel->staff->full_name : (auth()->user()->isDoctor() ? __('My queue') : __('Doctor queues')) }}</flux:heading>
            <flux:subheading>{{ now()->translatedFormat('l, j F') }} · {{ trans_choice(':count patient seen|:count patients seen', $doneCount, ['count' => $doneCount]) }}</flux:subheading>
        </div>
        @if ($seesAll)
            <flux:select wire:model.live="doctor" class="max-w-60">
                <flux:select.option value="">{{ __('Choose a doctor…') }}</flux:select.option>
                @foreach ($doctors as $d)
                    <flux:select.option :value="$d->id">{{ $d->staff->full_name }}</flux:select.option>
                @endforeach
            </flux:select>
        @endif
    </div>

    @if ($notice !== '')
        <flux:callout variant="success" icon="check-circle" :heading="$notice" />
    @endif
    @error('queue')
        <flux:callout variant="danger" icon="x-circle" :heading="$message" />
    @enderror

    @if (! $doctorModel)
        <flux:callout variant="warning" icon="exclamation-triangle"
            :heading="$seesAll ? __('Choose a doctor to see their queue.') : __('Your login is not linked to a doctor profile. Ask a manager to link it under Staff.')" />
    @else
        {{-- With the doctor now --}}
        <flux:card class="flex flex-col gap-3">
            <flux:heading size="lg">{{ __('Now') }}</flux:heading>
            @if ($current)
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <div class="text-lg font-semibold">
                            @if ($current->queue_no)
                                <span class="me-2 text-zinc-500">#{{ $current->queue_no }}</span>
                            @endif
                            {{ $current->patient?->summary() ?? $current->displayName() }} <x-alert-chips :patient="$current->patient" />
                        </div>
                        <div class="text-sm text-zinc-500">
                            <span class="font-mono">{{ $current->patient?->patient_code }}</span> · {{ $current->type->name }}
                            · {{ __('since :time', ['time' => $current->started_at?->format('H:i')]) }}
                            @if ($current->reason) · {{ $current->reason }} @endif
                        </div>
                    </div>
                    <div class="flex gap-2">
                        @if ($current->visit && $canSeeVisits)
                            <flux:button variant="primary" icon="document-text" :href="route('visits.show', $current->visit)" wire:navigate>{{ __('Open visit') }}</flux:button>
                        @endif
                        @if ($canSeePatients && $current->patient)
                            <flux:button icon="user" :href="route('patients.show', $current->patient)" wire:navigate>{{ __('Patient') }}</flux:button>
                        @endif
                        @if ($canAct)
                            <flux:button icon="check" wire:click="complete({{ $current->id }})">{{ __('Done') }}</flux:button>
                        @endif
                    </div>
                </div>
            @else
                <flux:text>{{ __('Nobody is with you.') }} @if ($waiting->isNotEmpty()) {{ __('Call the next patient below.') }} @endif</flux:text>
            @endif
        </flux:card>

        {{-- Waiting, by queue number --}}
        <section class="flex flex-col gap-2">
            <flux:heading size="lg">{{ __('Waiting') }} <flux:badge size="sm">{{ $waiting->count() }}</flux:badge></flux:heading>
            @forelse ($waiting as $i => $a)
                <flux:card class="flex flex-wrap items-center justify-between gap-3 p-4" wire:key="w{{ $a->id }}">
                    <div>
                        <div class="font-medium"><span class="me-2 text-zinc-500">#{{ $a->queue_no }}</span>{{ $a->patient?->summary() ?? $a->displayName() }} <x-alert-chips :patient="$a->patient" /></div>
                        <div class="text-sm text-zinc-500">
                            {{ $a->starts_at->format('H:i') }} · {{ $a->type->name }}
                            · {{ __('waiting :min min', ['min' => (int) $a->checked_in_at->diffInMinutes(now())]) }}
                            @if ($a->reason) · {{ $a->reason }} @endif
                        </div>
                    </div>
                    @if ($canAct)
                        <flux:button :variant="$i === 0 && ! $current ? 'primary' : 'outline'" wire:click="start({{ $a->id }})">{{ __('Call in') }}</flux:button>
                    @endif
                </flux:card>
            @empty
                <flux:text>{{ __('Nobody is waiting.') }}</flux:text>
            @endforelse
        </section>

        {{-- Still to come today --}}
        <section class="flex flex-col gap-2">
            <flux:heading size="lg">{{ __('Later today') }}</flux:heading>
            <flux:card class="flex flex-col divide-y divide-zinc-100 p-0 dark:divide-zinc-800">
                @forelse ($later as $a)
                    <div class="flex justify-between px-4 py-2 text-sm" wire:key="l{{ $a->id }}">
                        <span><span class="font-medium">{{ $a->starts_at->format('H:i') }}</span> · {{ $a->patient?->summary() ?? $a->displayName() }}</span>
                        <span class="text-zinc-500">{{ $a->type->name }}</span>
                    </div>
                @empty
                    <div class="px-4 py-2 text-sm text-zinc-500">{{ __('No more bookings today.') }}</div>
                @endforelse
            </flux:card>
        </section>
    @endif
</div>
