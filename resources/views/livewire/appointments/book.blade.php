<?php

use App\Actions\Appointments\BookAppointment;
use App\Actions\Appointments\RescheduleAppointment;
use App\Actions\Patients\RegisterPatient;
use App\Actions\Patients\SearchPatients;
use App\Enums\AppointmentSource;
use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\Doctor;
use App\Models\Patient;
use App\Services\AvailabilityService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/*
 * Booking / rescheduling modal: doctor → date → type → free slot (or another time) →
 * patient (find, register now, or just a caller's name + phone) → confirm.
 * Opened from the calendar with the `open-booking` event.
 */
new class extends Component {
    /** Set when moving an existing appointment instead of booking a new one. */
    public ?int $appointmentId = null;

    public ?int $doctorId = null;

    public string $date = '';

    public ?int $typeId = null;

    public string $time = '';

    public string $patientMode = 'existing'; // existing | new | request

    public ?int $patientId = null;

    public string $patientSearch = '';

    public string $name = '';

    public string $phone = '';

    public string $gender = '';

    public string $source = 'phone';

    public string $reason = '';

    /** The "outside working hours — book anyway?" question, when it was asked. */
    public string $outsideQuestion = '';

    #[On('open-booking')]
    public function open(?int $doctorId = null, ?string $date = null, ?string $time = null, ?int $appointmentId = null, ?int $patientId = null): void
    {
        $this->reset();
        $this->resetErrorBag();

        if ($appointmentId) {
            Gate::authorize('appointments.update');
            $appointment = $this->movable($appointmentId);
            $this->appointmentId = $appointment->id;
            $this->doctorId = $appointment->doctor_id;
            $this->typeId = $appointment->appointment_type_id;
            $this->date = $date ?? $appointment->starts_at->toDateString();
            $this->time = $time ?? '';
        } else {
            Gate::authorize('appointments.create');
            $this->doctorId = $doctorId;
            $this->date = $date ?? today()->toDateString();
            $this->time = $time ?? '';
            $this->typeId = AppointmentType::active()->value('id');
            $this->patientId = $patientId;
        }

        $this->modal('booking')->show();
    }

    /**
     * An appointment this user may move: any, with appointments.view; otherwise only
     * their own (a doctor with appointments.view_own).
     */
    private function movable(int $id): Appointment
    {
        return Appointment::query()
            ->when(! Gate::allows('appointments.view'), fn ($q) => $q->whereHas(
                'doctor.staff', fn ($s) => $s->where('user_id', auth()->id()),
            ))
            ->findOrFail($id);
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['doctorId', 'date', 'typeId'], true)) {
            $this->time = '';
        }
        $this->outsideQuestion = '';
    }

    public function pickSlot(string $time, ?int $doctorId = null): void
    {
        $this->time = $time;
        if ($doctorId) {
            $this->doctorId = $doctorId;
        }
        $this->outsideQuestion = '';
    }

    public function choosePatient(int $id): void
    {
        $this->patientId = $id;
        $this->patientSearch = '';
    }

    public function save(): void
    {
        $this->submit(false);
    }

    /** Answer "yes" to the outside-working-hours question. */
    public function bookAnyway(): void
    {
        $this->submit(true);
    }

    private function submit(bool $bookAnyway): void
    {
        $book = app(BookAppointment::class);
        $reschedule = app(RescheduleAppointment::class);
        $register = app(RegisterPatient::class);

        Gate::authorize($this->appointmentId ? 'appointments.update' : 'appointments.create');
        $this->resetErrorBag();

        if ($this->time === '') {
            $this->addError('time', __('Choose a time.'));

            return;
        }
        $startsAt = $this->date.' '.$this->time;

        try {
            if ($this->appointmentId) {
                $reschedule->handle($this->movable($this->appointmentId), [
                    'starts_at' => $startsAt, 'doctor_id' => $this->doctorId, 'outside_hours_ok' => $bookAnyway, 'reason' => $this->reason,
                ]);
            } else {
                // Registering a new patient and booking succeed or fail together.
                DB::transaction(function () use ($book, $register, $startsAt, $bookAnyway) {
                    $patientId = $this->patientMode === 'existing' ? $this->patientId : null;
                    if ($this->patientMode === 'existing' && ! $patientId) {
                        throw ValidationException::withMessages(['patientId' => __('Find and choose the patient.')]);
                    }
                    if ($this->patientMode === 'new') {
                        Gate::authorize('patients.create');
                        $patientId = $register->handle(['full_name' => $this->name, 'phone' => $this->phone, 'gender' => $this->gender])->id;
                    }

                    $book->handle([
                        'patient_id' => $patientId,
                        'requested_name' => $this->patientMode === 'request' ? $this->name : null,
                        'requested_phone' => $this->patientMode === 'request' ? $this->phone : null,
                        'status' => $this->patientMode === 'request' ? 'requested' : 'confirmed',
                        'doctor_id' => $this->doctorId,
                        'appointment_type_id' => $this->typeId,
                        'starts_at' => $startsAt,
                        'source' => $this->source,
                        'reason' => $this->reason,
                        'outside_hours_ok' => $bookAnyway,
                    ]);
                });
            }
        } catch (ValidationException $e) {
            $errors = $e->errors();
            if (isset($errors['outside_hours'])) {
                $this->outsideQuestion = $errors['outside_hours'][0];

                return;
            }
            $map = ['full_name' => 'name', 'phone' => 'phone', 'requested_name' => 'name', 'requested_phone' => 'phone',
                'patient_id' => 'patientId', 'doctor_id' => 'doctorId', 'appointment_type_id' => 'typeId', 'starts_at' => 'time', 'chair_id' => 'time'];
            foreach ($errors as $field => $messages) {
                $this->addError($map[$field] ?? $field, $messages[0]);
            }

            return;
        }

        $this->modal('booking')->close();
        $this->dispatch('appointment-saved', date: $this->date);
        $this->reset();
    }

    public function with(AvailabilityService $availability): array
    {
        $doctor = $this->doctorId ? Doctor::with('staff:id,full_name')->find($this->doctorId) : null;
        $type = $this->typeId ? AppointmentType::find($this->typeId) : null;
        $day = $this->date !== '' && strtotime($this->date) ? Carbon::parse($this->date) : null;
        $moving = $this->appointmentId ? Appointment::with(['patient', 'type'])->find($this->appointmentId) : null;
        $minutes = $moving?->minutes() ?? $type?->default_minutes;

        // When moving, the appointment's own current time counts as free for itself.
        $freeTimes = $doctor && $day && $minutes ? $availability->freeSlots($doctor, $day, $minutes, ignoreAppointmentId: $moving?->id) : [];
        $others = $doctor && $day && $minutes && $freeTimes === []
            ? $availability->otherDoctors($day, $minutes, $doctor->id)
            : collect();

        $term = trim($this->patientSearch);

        return [
            'doctors' => Doctor::bookable()->with('staff:id,full_name')->get()->sortBy(fn ($d) => $d->staff->full_name)->values(),
            'types' => AppointmentType::active()->get(),
            'freeTimes' => $freeTimes,  // not "slots": reserved by Livewire views
            'others' => $others,
            'moving' => $moving,
            'patient' => $this->patientId ? Patient::find($this->patientId) : null,
            'matches' => $this->patientMode === 'existing' && mb_strlen($term) >= 2
                ? SearchPatients::query($term)->limit(8)->get()
                : collect(),
            'sources' => AppointmentSource::cases(),
            'canRegister' => Gate::allows('patients.create'),
        ];
    }
}; ?>

<div>
    <flux:modal name="booking" class="w-full max-w-2xl">
        <form wire:submit="save" class="flex flex-col gap-5">
            <div>
                <flux:heading size="lg">{{ $moving ? __('Move appointment') : __('New appointment') }}</flux:heading>
                @if ($moving)
                    <flux:subheading>
                        {{ $moving->displayName() }} · {{ $moving->type->name }} ·
                        {{ __('now :when', ['when' => $moving->starts_at->format('D j M, H:i')]) }}
                    </flux:subheading>
                @endif
            </div>

            {{-- 1. Doctor, date, type --}}
            <div class="grid gap-4 sm:grid-cols-3">
                <flux:select wire:model.live="doctorId" :label="__('Doctor')">
                    <flux:select.option value="">{{ __('Choose…') }}</flux:select.option>
                    @foreach ($doctors as $d)
                        <flux:select.option :value="$d->id">{{ $d->staff->full_name }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:input type="date" wire:model.live="date" :label="__('Date')" />
                <flux:select wire:model.live="typeId" :label="__('Type')" :disabled="(bool) $moving">
                    @foreach ($types as $t)
                        <flux:select.option :value="$t->id">{{ $t->name }} ({{ $t->default_minutes }}m)</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
            <flux:error name="doctorId" />

            {{-- 2. Time: free slots, other doctors, or any time --}}
            @if ($doctorId && $date)
                <div class="flex flex-col gap-2">
                    <flux:label>{{ __('Free times') }}</flux:label>
                    @if ($freeTimes !== [])
                        <div class="flex flex-wrap gap-1.5">
                            @foreach ($freeTimes as $slot)
                                @php($t = $slot['start']->format('H:i'))
                                <flux:button size="xs" type="button" wire:key="slot-{{ $t }}" wire:click="pickSlot('{{ $t }}')"
                                    :variant="$time === $t ? 'primary' : 'outline'">{{ $t }}</flux:button>
                            @endforeach
                        </div>
                    @else
                        <flux:text class="text-sm">{{ __('No free time with this doctor on this day.') }}</flux:text>
                        @if ($others->isNotEmpty())
                            <div class="flex flex-col gap-2 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
                                <flux:text class="text-sm font-medium">{{ __('Other doctors with free time (ask the patient first):') }}</flux:text>
                                @foreach ($others as $row)
                                    <div class="flex flex-wrap items-center gap-1.5" wire:key="other-{{ $row['doctor']->id }}">
                                        <span class="me-1 text-sm">{{ $row['doctor']->staff->full_name }}</span>
                                        @foreach (array_slice($row['slots'], 0, 8) as $slot)
                                            @php($t = $slot['start']->format('H:i'))
                                            <flux:button size="xs" type="button" variant="outline" wire:click="pickSlot('{{ $t }}', {{ $row['doctor']->id }})">{{ $t }}</flux:button>
                                        @endforeach
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    @endif
                    <div class="flex items-center gap-2">
                        <flux:text class="text-sm">{{ __('or another time:') }}</flux:text>
                        <flux:input type="time" size="sm" wire:model.live="time" class="max-w-32" />
                    </div>
                    <flux:error name="time" />
                </div>
            @endif

            {{-- 3. Patient (new bookings only) --}}
            @unless ($moving)
                <div class="flex flex-col gap-3">
                    <flux:radio.group wire:model.live="patientMode" :label="__('Patient')" variant="segmented" size="sm">
                        <flux:radio value="existing" :label="__('Registered')" />
                        @if ($canRegister)
                            <flux:radio value="new" :label="__('Register now')" />
                        @endif
                        <flux:radio value="request" :label="__('Phone request')" />
                    </flux:radio.group>

                    @if ($patientMode === 'existing')
                        @if ($patient)
                            <div class="flex items-center justify-between rounded-lg border border-zinc-200 px-3 py-2 dark:border-zinc-700">
                                <div>
                                    <div class="font-medium">{{ $patient->summary() }}</div>
                                    <div class="text-xs text-zinc-500"><span class="font-mono">{{ $patient->patient_code }}</span> · {{ $patient->phone }}</div>
                                </div>
                                <flux:button size="xs" variant="ghost" type="button" wire:click="$set('patientId', null)">{{ __('Change') }}</flux:button>
                            </div>
                        @else
                            <flux:input wire:model.live.debounce.300ms="patientSearch" icon="magnifying-glass" :placeholder="__('Name, phone or patient code')" />
                            @foreach ($matches as $m)
                                <button type="button" wire:key="m-{{ $m->id }}" wire:click="choosePatient({{ $m->id }})"
                                    class="rounded-md px-3 py-1.5 text-left text-sm hover:bg-zinc-100 dark:hover:bg-zinc-700">
                                    <span class="font-medium">{{ $m->summary() }}</span>
                                    <span class="text-xs text-zinc-500"> · <span class="font-mono">{{ $m->patient_code }}</span> · {{ $m->phone }}</span>
                                </button>
                            @endforeach
                        @endif
                        <flux:error name="patientId" />
                    @else
                        <div class="grid gap-4 sm:grid-cols-3">
                            <flux:input wire:model="name" :label="__('Name')" class="sm:col-span-2" />
                            <flux:input wire:model="phone" :label="__('Mobile')" placeholder="01XXXXXXXXX" />
                            @if ($patientMode === 'new')
                                <flux:select wire:model="gender" :label="__('Gender')">
                                    <flux:select.option value="">—</flux:select.option>
                                    <flux:select.option value="female">{{ __('Female') }}</flux:select.option>
                                    <flux:select.option value="male">{{ __('Male') }}</flux:select.option>
                                    <flux:select.option value="other">{{ __('Other') }}</flux:select.option>
                                </flux:select>
                            @endif
                        </div>
                        <flux:text class="text-xs">
                            {{ $patientMode === 'new'
                                ? __('Gets a patient code now; fill in the rest of the details later.')
                                : __('Booked as “requested”. Register them when they arrive.') }}
                        </flux:text>
                    @endif
                </div>

                <div class="grid gap-4 sm:grid-cols-3">
                    <flux:select wire:model="source" :label="__('Booked by')">
                        @foreach ($sources as $s)
                            <flux:select.option :value="$s->value">{{ $s->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:input wire:model="reason" :label="__('Reason for visit')" class="sm:col-span-2" :placeholder="__('e.g. toothache')" />
                </div>
            @else
                <flux:input wire:model="reason" :label="__('Why is it moving?')" :placeholder="__('e.g. patient asked for evening')" />
            @endunless

            @if ($outsideQuestion !== '')
                <flux:callout variant="warning" icon="exclamation-triangle">
                    <flux:callout.heading>{{ $outsideQuestion }}</flux:callout.heading>
                    <flux:callout.text>
                        <flux:button size="sm" type="button" wire:click="bookAnyway">{{ __('Yes, book anyway') }}</flux:button>
                    </flux:callout.text>
                </flux:callout>
            @endif

            <div class="flex gap-2">
                <flux:button type="submit" variant="primary">{{ $moving ? __('Move') : __('Book') }}</flux:button>
                <flux:modal.close>
                    <flux:button variant="ghost" type="button">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
            </div>
        </form>
    </flux:modal>
</div>
