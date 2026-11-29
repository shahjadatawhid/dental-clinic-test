<?php

use App\Actions\Appointments\CheckInAppointment;
use App\Actions\Appointments\MarkNoShow;
use App\Actions\Appointments\RegisterWalkIn;
use App\Actions\Appointments\UndoCheckIn;
use App\Actions\Patients\RegisterPatient;
use App\Actions\Patients\SearchPatients;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\Doctor;
use App\Models\Patient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/*
 * Today's front desk: who is expected, who is waiting (queue numbers), who is with a
 * doctor, and what is done. Refreshes itself every 30 seconds.
 */
new #[Title('Today\'s queue')] class extends Component {
    /** Message after an action, shown at the top. */
    public string $notice = '';

    /** Walk-in form */
    public array $walkIn = ['patient_id' => null, 'search' => '', 'mode' => 'existing', 'name' => '', 'phone' => '', 'gender' => '', 'doctor_id' => null, 'type_id' => null, 'reason' => ''];

    public string $walkInQuestion = '';

    public function mount(): void
    {
        Gate::authorize('appointments.view');
    }

    public function checkIn(int $id, CheckInAppointment $action): void
    {
        Gate::authorize('appointments.update');
        $this->run(fn () => $action->handle($this->today($id)), fn ($a) => __(':name checked in — queue no. :no', ['name' => $a->displayName(), 'no' => $a->queue_no]));
    }

    /** A phone request: register the caller as a patient, then check them in. */
    public function registerAndCheckIn(int $id, RegisterPatient $register, CheckInAppointment $action): void
    {
        Gate::authorize('appointments.update');
        Gate::authorize('patients.create');
        $appointment = $this->today($id);

        $this->run(fn () => DB::transaction(function () use ($appointment, $register, $action) {
            $patient = $register->handle(['full_name' => $appointment->requested_name, 'phone' => $appointment->requested_phone]);

            return $action->handle($appointment, $patient->id);
        }), fn ($a) => __(':name registered as :code and checked in — queue no. :no', [
            'name' => $a->displayName(), 'code' => $a->patient->patient_code, 'no' => $a->queue_no,
        ]));
    }

    public function undoCheckIn(int $id, UndoCheckIn $action): void
    {
        Gate::authorize('appointments.update');
        $this->run(fn () => $action->handle($this->today($id)), fn ($a) => __('Check-in undone for :name.', ['name' => $a->displayName()]));
    }

    public function noShow(int $id, MarkNoShow $action): void
    {
        Gate::authorize('appointments.cancel');
        $this->run(fn () => $action->handle($this->today($id)), fn ($a) => __(':name marked as no-show.', ['name' => $a->displayName()]));
    }

    public function move(int $id): void
    {
        Gate::authorize('appointments.update');
        $this->dispatch('open-booking', appointmentId: $this->today($id)->id)->to('appointments.book');
    }

    /** Start (or continue) the bill for a closed visit and open it. */
    public function makeBill(int $visitId, \App\Actions\Billing\InvoiceDrafts $drafts): void
    {
        Gate::authorize('invoices.create');

        try {
            $invoice = $drafts->fromVisit(\App\Models\Visit::readyForBilling()->findOrFail($visitId));
        } catch (ValidationException $e) {
            $this->addError('queue', collect($e->errors())->flatten()->first());

            return;
        }

        $this->redirectRoute('billing.invoice', $invoice, navigate: true);
    }

    #[On('appointment-saved')]
    public function refreshAfterBooking(): void
    {
        $this->notice = __('Appointment saved.');
    }

    public function openWalkIn(): void
    {
        Gate::authorize('appointments.create');
        $this->reset('walkIn', 'walkInQuestion');
        $this->walkIn['type_id'] = AppointmentType::active()->value('id');
        $this->resetErrorBag();
        $this->modal('walk-in')->show();
    }

    public function saveWalkIn(RegisterWalkIn $action): void
    {
        $this->submitWalkIn($action, false);
    }

    public function walkInAnyway(RegisterWalkIn $action): void
    {
        $this->submitWalkIn($action, true);
    }

    private function submitWalkIn(RegisterWalkIn $action, bool $anyway): void
    {
        Gate::authorize('appointments.create');
        Gate::authorize('appointments.update');
        $this->resetErrorBag();
        $w = $this->walkIn;

        if ($w['mode'] === 'existing' && ! $w['patient_id']) {
            $this->addError('walkIn.patient_id', __('Find and choose the patient.'));

            return;
        }
        if ($w['mode'] === 'new') {
            Gate::authorize('patients.create');
        }

        try {
            $a = $action->handle([
                'patient_id' => $w['mode'] === 'existing' ? $w['patient_id'] : null,
                'new_patient' => $w['mode'] === 'new' ? ['full_name' => $w['name'], 'phone' => $w['phone'], 'gender' => $w['gender']] : null,
                'doctor_id' => $w['doctor_id'],
                'appointment_type_id' => $w['type_id'],
                'reason' => $w['reason'],
                'outside_hours_ok' => $anyway,
            ]);
        } catch (ValidationException $e) {
            $errors = $e->errors();
            if (isset($errors['outside_hours'])) {
                $this->walkInQuestion = $errors['outside_hours'][0];

                return;
            }
            $map = ['full_name' => 'name', 'patient_id' => 'patient_id', 'requested_name' => 'patient_id', 'requested_phone' => 'patient_id',
                'doctor_id' => 'doctor_id', 'appointment_type_id' => 'type_id', 'starts_at' => 'doctor_id', 'chair_id' => 'doctor_id'];
            foreach ($errors as $field => $messages) {
                $this->addError('walkIn.'.($map[$field] ?? $field), $messages[0]);
            }

            return;
        }

        $this->modal('walk-in')->close();
        $this->notice = __(':name checked in as a walk-in — queue no. :no', ['name' => $a->displayName(), 'no' => $a->queue_no]);
        $this->reset('walkIn', 'walkInQuestion');
    }

    /** Run an action; show its message, or its first error. */
    private function run(callable $action, callable $message): void
    {
        $this->resetErrorBag();
        try {
            $appointment = $action();
            $this->notice = $message($appointment->fresh(['patient']));
        } catch (ValidationException $e) {
            $this->notice = '';
            $this->addError('queue', collect($e->errors())->flatten()->first());
        }
    }

    private function today(int $id): Appointment
    {
        return Appointment::onDate(today())->findOrFail($id);
    }

    public function with(): array
    {
        $today = Appointment::query()
            ->with(['patient:id,full_name,patient_code,gender,date_of_birth,age_years,age_recorded_on,registered_on', 'doctor:id,staff_id,calendar_color', 'doctor.staff:id,full_name', 'type:id,name'])
            ->onDate(today())
            ->get();

        $term = trim($this->walkIn['search']);

        return [
            'expected' => $today->whereIn('status', [AppointmentStatus::Requested, AppointmentStatus::Confirmed])->sortBy('starts_at')->values(),
            'waiting' => $today->where('status', AppointmentStatus::Arrived)->sortBy('queue_no')->values(),
            'inTreatment' => $today->where('status', AppointmentStatus::InTreatment)->sortBy('started_at')->values(),
            'done' => $today->whereIn('status', [AppointmentStatus::Completed, AppointmentStatus::NoShow, AppointmentStatus::Cancelled])
                ->groupBy(fn ($a) => $a->status->value)->map->count(),
            // Closed visits waiting for a bill: who and how much (no clinical detail).
            'readyForBilling' => Gate::allows('invoices.view')
                ? \App\Models\Visit::readyForBilling()
                    ->with(['patient:id,full_name,patient_code', 'doctor.staff:id,full_name'])
                    ->withSum('doneTreatments as total', 'price')
                    ->orderBy('closed_at')
                    ->get()
                : collect(),
            'can' => [
                'update' => Gate::allows('appointments.update'),
                'cancel' => Gate::allows('appointments.cancel'),
                'create' => Gate::allows('appointments.create'),
                'register' => Gate::allows('patients.create'),
            ],
            'doctors' => Doctor::bookable()->with('staff:id,full_name')->get()->sortBy(fn ($d) => $d->staff->full_name)->values(),
            'types' => AppointmentType::active()->get(),
            'walkInPatient' => $this->walkIn['patient_id'] ? Patient::find($this->walkIn['patient_id']) : null,
            'walkInMatches' => $this->walkIn['mode'] === 'existing' && ! $this->walkIn['patient_id'] && mb_strlen($term) >= 2
                ? SearchPatients::query($term)->limit(6)->get() : collect(),
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6" wire:poll.30s>
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Today\'s queue') }}</flux:heading>
            <flux:subheading>{{ now()->translatedFormat('l, j F Y') }} · {{ __('updates every 30 seconds') }}</flux:subheading>
        </div>
        <div class="flex gap-2">
            @if ($can['create'] && $can['update'])
                <flux:button variant="primary" icon="user-plus" wire:click="openWalkIn">{{ __('Walk-in') }}</flux:button>
            @endif
            <flux:button icon="calendar" :href="route('appointments.calendar')" wire:navigate>{{ __('Calendar') }}</flux:button>
        </div>
    </div>

    @if ($notice !== '')
        <flux:callout variant="success" icon="check-circle" :heading="$notice" />
    @endif
    @error('queue')
        <flux:callout variant="danger" icon="x-circle" :heading="$message" />
    @enderror

    {{-- Waiting: checked in, in queue order --}}
    <section class="flex flex-col gap-2">
        <flux:heading size="lg">{{ __('Waiting') }} <flux:badge size="sm">{{ $waiting->count() }}</flux:badge></flux:heading>
        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('No.') }}</flux:table.column>
                <flux:table.column>{{ __('Patient') }}</flux:table.column>
                <flux:table.column>{{ __('Doctor') }}</flux:table.column>
                <flux:table.column>{{ __('Booked for') }}</flux:table.column>
                <flux:table.column>{{ __('Waiting') }}</flux:table.column>
                <flux:table.column />
            </flux:table.columns>
            <flux:table.rows>
                @forelse ($waiting as $a)
                    <flux:table.row :key="'w'.$a->id">
                        <flux:table.cell><span class="text-lg font-semibold">{{ $a->queue_no }}</span></flux:table.cell>
                        <flux:table.cell>
                            <div class="font-medium">{{ $a->patient?->summary() ?? $a->displayName() }}</div>
                            <div class="font-mono text-xs text-zinc-500">{{ $a->patient?->patient_code }}</div>
                        </flux:table.cell>
                        <flux:table.cell>{{ $a->doctor->staff->full_name }}</flux:table.cell>
                        <flux:table.cell>{{ $a->starts_at->format('H:i') }} · {{ $a->type->name }}</flux:table.cell>
                        <flux:table.cell>
                            @php $mins = (int) $a->checked_in_at->diffInMinutes(now()); @endphp
                            <flux:badge size="sm" :color="$mins >= 30 ? 'red' : ($mins >= 15 ? 'amber' : 'zinc')">{{ trans_choice(':count min|:count min', $mins, ['count' => $mins]) }}</flux:badge>
                        </flux:table.cell>
                        <flux:table.cell align="end">
                            @if ($can['update'])
                                <flux:button size="xs" variant="ghost" wire:click="undoCheckIn({{ $a->id }})">{{ __('Undo check-in') }}</flux:button>
                            @endif
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="6" class="text-center text-zinc-500">{{ __('Nobody is waiting.') }}</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </section>

    {{-- Expected: booked for today, not arrived yet --}}
    <section class="flex flex-col gap-2">
        <flux:heading size="lg">{{ __('Expected today') }} <flux:badge size="sm">{{ $expected->count() }}</flux:badge></flux:heading>
        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Time') }}</flux:table.column>
                <flux:table.column>{{ __('Patient') }}</flux:table.column>
                <flux:table.column>{{ __('Doctor') }}</flux:table.column>
                <flux:table.column>{{ __('Status') }}</flux:table.column>
                <flux:table.column />
            </flux:table.columns>
            <flux:table.rows>
                @forelse ($expected as $a)
                    <flux:table.row :key="'e'.$a->id">
                        <flux:table.cell>
                            <span class="font-medium">{{ $a->starts_at->format('H:i') }}</span>
                            @if ($a->starts_at->isPast())
                                <flux:badge size="sm" color="amber">{{ __('late') }}</flux:badge>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($a->patient)
                                <div class="font-medium">{{ $a->patient->summary() }}</div>
                                <div class="font-mono text-xs text-zinc-500">{{ $a->patient->patient_code }}</div>
                            @else
                                <div class="font-medium">{{ $a->requested_name }}</div>
                                <div class="text-xs text-zinc-500">{{ $a->requested_phone }} · {{ __('not registered') }}</div>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>{{ $a->doctor->staff->full_name }} <span class="text-xs text-zinc-500">· {{ $a->type->name }}</span></flux:table.cell>
                        <flux:table.cell><flux:badge size="sm" :color="$a->status->color()">{{ $a->status->label() }}</flux:badge></flux:table.cell>
                        <flux:table.cell align="end">
                            <div class="flex justify-end gap-1">
                                @if ($can['update'])
                                    @if ($a->patient)
                                        <flux:button size="xs" variant="primary" wire:click="checkIn({{ $a->id }})">{{ __('Check in') }}</flux:button>
                                    @elseif ($can['register'])
                                        <flux:button size="xs" variant="primary" wire:click="registerAndCheckIn({{ $a->id }})">{{ __('Register & check in') }}</flux:button>
                                    @endif
                                    <flux:button size="xs" variant="ghost" wire:click="move({{ $a->id }})">{{ __('Move') }}</flux:button>
                                @endif
                                @if ($can['cancel'] && $a->starts_at->isPast() && $a->status === \App\Enums\AppointmentStatus::Confirmed)
                                    <flux:button size="xs" variant="ghost" wire:click="noShow({{ $a->id }})">{{ __('No-show') }}</flux:button>
                                @endif
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="5" class="text-center text-zinc-500">{{ __('No more bookings for today.') }}</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </section>

    <div class="grid gap-6 lg:grid-cols-2">
        <section class="flex flex-col gap-2">
            <flux:heading size="lg">{{ __('With the doctor') }} <flux:badge size="sm">{{ $inTreatment->count() }}</flux:badge></flux:heading>
            <flux:card class="flex flex-col gap-2 p-4">
                @forelse ($inTreatment as $a)
                    <div class="flex justify-between text-sm" wire:key="t{{ $a->id }}">
                        <span><span class="font-semibold">{{ $a->queue_no }}</span> · {{ $a->displayName() }}</span>
                        <span class="text-zinc-500">{{ $a->doctor->staff->full_name }} · {{ __('since :time', ['time' => $a->started_at?->format('H:i') ?? '—']) }}</span>
                    </div>
                @empty
                    <flux:text class="text-sm">{{ __('Nobody is with a doctor right now.') }}</flux:text>
                @endforelse
            </flux:card>
        </section>

        <section class="flex flex-col gap-2">
            <flux:heading size="lg">{{ __('Finished today') }}</flux:heading>
            <flux:card class="flex flex-wrap gap-3 p-4">
                @foreach ([AppointmentStatus::Completed, AppointmentStatus::NoShow, AppointmentStatus::Cancelled] as $s)
                    <flux:badge :color="$s->color()">{{ $s->label() }}: {{ $done[$s->value] ?? 0 }}</flux:badge>
                @endforeach
            </flux:card>
        </section>
    </div>

    @can('invoices.view')
        <section class="flex flex-col gap-2">
            <flux:heading size="lg">{{ __('Ready for billing') }} <flux:badge size="sm">{{ $readyForBilling->count() }}</flux:badge></flux:heading>
            <flux:card class="flex flex-col divide-y divide-zinc-100 p-0 dark:divide-zinc-800">
                @forelse ($readyForBilling as $v)
                    <div class="flex flex-wrap items-center justify-between gap-2 px-4 py-2 text-sm" wire:key="rb{{ $v->id }}">
                        <span>
                            <span class="font-medium">{{ $v->patient->full_name }}</span>
                            <span class="font-mono text-xs text-zinc-500">{{ $v->patient->patient_code }}</span>
                            · {{ $v->doctor->staff->full_name }} · {{ __('closed :time', ['time' => $v->closed_at?->format('j M H:i')]) }}
                        </span>
                        <span class="flex items-center gap-3">
                            <span class="font-medium">{{ \App\Support\Money::format($v->total ?? '0') }}</span>
                            @can('invoices.create')
                                <flux:button size="xs" variant="primary" wire:click="makeBill({{ $v->id }})">{{ __('Make bill') }}</flux:button>
                            @endcan
                        </span>
                    </div>
                @empty
                    <div class="px-4 py-2 text-sm text-zinc-500">{{ __('No visits waiting for a bill.') }}</div>
                @endforelse
            </flux:card>
        </section>
    @endcan

    {{-- Walk-in: book from now and check in, in one step --}}
    <flux:modal name="walk-in" class="w-full max-w-lg">
        <form wire:submit="saveWalkIn" class="flex flex-col gap-4">
            <flux:heading size="lg">{{ __('Walk-in patient') }}</flux:heading>

            <flux:radio.group wire:model.live="walkIn.mode" variant="segmented" size="sm">
                <flux:radio value="existing" :label="__('Registered')" />
                @if ($can['register'])
                    <flux:radio value="new" :label="__('New patient')" />
                @endif
            </flux:radio.group>

            @if ($walkIn['mode'] === 'existing')
                @if ($walkInPatient)
                    <div class="flex items-center justify-between rounded-lg border border-zinc-200 px-3 py-2 dark:border-zinc-700">
                        <div>
                            <div class="font-medium">{{ $walkInPatient->summary() }}</div>
                            <div class="font-mono text-xs text-zinc-500">{{ $walkInPatient->patient_code }}</div>
                        </div>
                        <flux:button size="xs" variant="ghost" type="button" wire:click="$set('walkIn.patient_id', null)">{{ __('Change') }}</flux:button>
                    </div>
                @else
                    <flux:input wire:model.live.debounce.300ms="walkIn.search" icon="magnifying-glass" :placeholder="__('Name, phone or patient code')" />
                    @foreach ($walkInMatches as $m)
                        <button type="button" wire:key="wm-{{ $m->id }}" wire:click="$set('walkIn.patient_id', {{ $m->id }})"
                            class="rounded-md px-3 py-1.5 text-left text-sm hover:bg-zinc-100 dark:hover:bg-zinc-700">
                            <span class="font-medium">{{ $m->summary() }}</span>
                            <span class="text-xs text-zinc-500"> · <span class="font-mono">{{ $m->patient_code }}</span> · {{ $m->phone }}</span>
                        </button>
                    @endforeach
                @endif
                <flux:error name="walkIn.patient_id" />
            @else
                <div class="grid gap-4 sm:grid-cols-2">
                    <flux:input wire:model="walkIn.name" :label="__('Name')" class="sm:col-span-2" />
                    <flux:input wire:model="walkIn.phone" :label="__('Mobile')" placeholder="01XXXXXXXXX" />
                    <flux:select wire:model="walkIn.gender" :label="__('Gender')">
                        <flux:select.option value="">—</flux:select.option>
                        <flux:select.option value="female">{{ __('Female') }}</flux:select.option>
                        <flux:select.option value="male">{{ __('Male') }}</flux:select.option>
                        <flux:select.option value="other">{{ __('Other') }}</flux:select.option>
                    </flux:select>
                </div>
                <flux:error name="walkIn.name" />
            @endif

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:select wire:model="walkIn.doctor_id" :label="__('Doctor')">
                    <flux:select.option value="">{{ __('Choose…') }}</flux:select.option>
                    @foreach ($doctors as $d)
                        <flux:select.option :value="$d->id">{{ $d->staff->full_name }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:select wire:model="walkIn.type_id" :label="__('Type')">
                    @foreach ($types as $t)
                        <flux:select.option :value="$t->id">{{ $t->name }} ({{ $t->default_minutes }}m)</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
            <flux:error name="walkIn.doctor_id" />
            <flux:input wire:model="walkIn.reason" :label="__('Reason for visit')" />

            @if ($walkInQuestion !== '')
                <flux:callout variant="warning" icon="exclamation-triangle">
                    <flux:callout.heading>{{ $walkInQuestion }}</flux:callout.heading>
                    <flux:callout.text>
                        <flux:button size="sm" type="button" wire:click="walkInAnyway">{{ __('Yes, see them anyway') }}</flux:button>
                    </flux:callout.text>
                </flux:callout>
            @endif

            <flux:button type="submit" variant="primary" class="self-start">{{ __('Check in walk-in') }}</flux:button>
        </form>
    </flux:modal>

    @if ($can['update'])
        <livewire:appointments.book />
    @endif
</div>
