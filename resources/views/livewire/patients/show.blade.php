<?php

use App\Actions\Patients\PossibleDuplicates;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Patient;
use App\Models\WaitlistEntry;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/*
 * The patient profile: the hub every other module links to. Each tab is shown only
 * to users who may see that kind of record; modules fill their tab as they arrive.
 */
new class extends Component {
    public Patient $patient;

    #[Url]
    public string $tab = 'overview';

    public function mount(Patient $patient): void
    {
        Gate::authorize('patients.view');
        $this->patient = $patient;

        // A merged record lives on in the patient it was merged into.
        if ($patient->merged_into_id !== null) {
            session()->flash('status', __(':old was merged into this patient.', ['old' => $patient->patient_code]));
            $this->redirectRoute('patients.show', $patient->merged_into_id, navigate: true);
        }
    }

    /** @return array<string, array{label: string, module: string|null}> tabs this user may open */
    public function tabs(): array
    {
        $tabs = [
            'overview' => ['label' => __('Overview'), 'module' => null, 'can' => ['patients.view']],
            'timeline' => ['label' => __('Timeline'), 'module' => null, 'can' => ['visits.view', 'patients.view_alerts', 'appointments.view', 'invoices.view', 'prescriptions.view']],
            'medical' => ['label' => __('Medical'), 'module' => null, 'can' => ['patients.view_alerts', 'patients.view_clinical']],
            'appointments' => ['label' => __('Appointments'), 'module' => 'M04', 'can' => ['appointments.view', 'appointments.view_own']],
            'visits' => ['label' => __('Visits'), 'module' => 'M05', 'can' => ['visits.view']],
            'prescriptions' => ['label' => __('Prescriptions'), 'module' => null, 'can' => ['prescriptions.view']],
            'chart' => ['label' => __('Dental chart'), 'module' => null, 'can' => ['visits.view']],
            'plans' => ['label' => __('Plans'), 'module' => null, 'can' => ['visits.view']],
            'files' => ['label' => __('Files'), 'module' => null, 'can' => ['visits.view']],
            'lab' => ['label' => __('Lab'), 'module' => null, 'can' => ['lab.view']],
            'consents' => ['label' => __('Consents'), 'module' => null, 'can' => ['patients.view_alerts', 'patients.view_clinical']],
            'billing' => ['label' => __('Billing'), 'module' => 'M07', 'can' => ['invoices.view', 'invoices.view_own']],
        ];

        return collect($tabs)
            ->filter(fn (array $t) => Gate::any($t['can']))
            ->map(fn (array $t) => ['label' => $t['label'], 'module' => $t['module']])
            ->all();
    }

    public function with(): array
    {
        $tabs = $this->tabs();
        if (! array_key_exists($this->tab, $tabs)) {
            $this->tab = 'overview';
        }

        $phones = array_values(array_filter([$this->patient->phone, $this->patient->alt_phone]));

        return [
            'tabs' => $tabs,
            'family' => PossibleDuplicates::samePhone($phones, $this->patient->id),
            'canEdit' => Gate::allows('patients.update'),
            ...($this->tab === 'appointments' ? $this->appointmentsTab() : []),
            'visits' => $this->tab === 'visits'
                ? $this->patient->visits()->with('doctor.staff:id,full_name')->orderByDesc('visit_date')->orderByDesc('id')->get()
                : collect(),
            ...($this->tab === 'billing' ? $this->billingTab() : []),
            'timeline' => $this->tab === 'timeline'
                ? app(\App\Services\PatientTimeline::class)->for($this->patient, auth()->user())
                : collect(),
        ];
    }

    /** M07-09: bills, receipts and where the patient stands (doctors with view_own: their own bills only). */
    private function billingTab(): array
    {
        $seesAll = Gate::allows('invoices.view');

        return [
            'bills' => $this->patient->invoices()
                ->when(! $seesAll, fn ($q) => $q->whereHas('doctor.staff', fn ($s) => $s->where('user_id', auth()->id()))
                    ->where('status', '!=', \App\Enums\InvoiceStatus::Draft->value))
                ->orderByDesc('invoice_date')->orderByDesc('id')->get(),
            'receipts' => Gate::allows('payments.view')
                ? $this->patient->receipts()->with('methods')->orderByDesc('receipt_date')->orderByDesc('id')->get()
                : collect(),
            'balance' => $seesAll ? app(\App\Services\BalanceService::class)->forPatient($this->patient) : null,
            'canNewBill' => Gate::allows('invoices.create') && $this->patient->merged_into_id === null,
            'canTakePayment' => Gate::allows('payments.create') && $this->patient->merged_into_id === null,
            'canOpeningBalance' => Gate::allows('invoices.opening_balance') && $this->patient->merged_into_id === null,
        ];
    }

    public ?string $creditMessage = null;

    /** Dues carried over from the old records (M07-15). */
    public array $opening = ['amount' => '', 'as_of' => '', 'source_ref' => '', 'notes' => ''];

    public function openOpeningBalance(): void
    {
        Gate::authorize('invoices.opening_balance');
        $this->opening = ['amount' => '', 'as_of' => '', 'source_ref' => '', 'notes' => ''];
        $this->resetErrorBag();
        $this->modal('opening-balance')->show();
    }

    public function saveOpeningBalance(\App\Actions\Billing\OpeningBalances $action): void
    {
        Gate::authorize('invoices.opening_balance');
        $this->resetErrorBag();
        try {
            $ob = $action->record($this->patient, $this->opening);
        } catch (\Illuminate\Validation\ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError('opening.'.$field, $messages[0]);
            }

            return;
        }
        $this->modal('opening-balance')->close();
        $this->creditMessage = __('Opening balance :amount added (:no).', ['amount' => \App\Support\Money::format($ob->amount), 'no' => $ob->invoice->invoice_no]);
    }

    /** Use the advance held on the oldest unpaid bills (M07-12). */
    public function applyCredit(\App\Actions\Billing\ApplyCredit $action): void
    {
        Gate::authorize('payments.create');
        $this->resetErrorBag();
        try {
            $applied = $action->handle($this->patient);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->addError('credit', collect($e->errors())->flatten()->first());

            return;
        }
        $this->creditMessage = __(':amount of the advance used on the oldest bills.', ['amount' => \App\Support\Money::format($applied)]);
    }

    public function newBill(\App\Actions\Billing\InvoiceDrafts $drafts): void
    {
        Gate::authorize('invoices.create');
        $this->redirectRoute('billing.invoice', $drafts->standalone($this->patient), navigate: true);
    }

    #[On('refund-requested')]
    public function refundRequested(): void
    {
        $this->tab = 'billing';
    }

    #[On('payment-recorded')]
    public function paymentRecorded(): void
    {
        $this->tab = 'billing';
    }

    /** M04-10: this patient's appointments (a doctor with view_own sees only their own). */
    private function appointmentsTab(): array
    {
        $all = $this->patient->appointments()
            ->with(['doctor.staff:id,full_name', 'type:id,name', 'creator:id,name'])
            ->when(! Gate::allows('appointments.view'), fn ($q) => $q->whereHas(
                'doctor.staff', fn ($s) => $s->where('user_id', auth()->id()),
            ))
            ->orderByDesc('starts_at')
            ->get();

        $isUpcoming = fn (Appointment $a) => $a->starts_at->isFuture() || $a->starts_at->isToday();
        $open = [AppointmentStatus::Requested, AppointmentStatus::Confirmed, AppointmentStatus::Arrived, AppointmentStatus::InTreatment];

        return [
            'upcoming' => $all->filter(fn ($a) => $isUpcoming($a) && in_array($a->status, $open, true))->sortBy('starts_at')->values(),
            'history' => $all->reject(fn ($a) => $isUpcoming($a) && in_array($a->status, $open, true))->values(),
            'counts' => $all->countBy(fn ($a) => $a->status->value),
            'waitlisted' => WaitlistEntry::waiting()->where('patient_id', $this->patient->id)->with('doctor.staff:id,full_name')->get(),
            'canBook' => Gate::allows('appointments.create') && $this->patient->merged_into_id === null,
        ];
    }

    #[On('appointment-saved')]
    public function appointmentSaved(): void
    {
        $this->tab = 'appointments';
    }

    public function bookForPatient(): void
    {
        Gate::authorize('appointments.create');
        $this->dispatch('open-booking', patientId: $this->patient->id)->to('appointments.book');
    }

    public function rendering($view): void
    {
        $view->title($this->patient->full_name.' · '.$this->patient->patient_code);
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    @if (session('status'))
        <flux:callout variant="success" icon="check-circle" :heading="session('status')" />
    @endif

    {{-- Header: always shows who this is, so staff can confirm the right person --}}
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:button variant="ghost" size="sm" icon="arrow-left" :href="route('patients.index')" wire:navigate>{{ __('Patients') }}</flux:button>
            <div class="mt-2 flex flex-wrap items-center gap-3">
                <flux:heading size="xl" level="1">{{ $patient->summary() }}</flux:heading>
                @unless ($patient->is_active)
                    <flux:badge color="zinc">{{ __('Inactive') }}</flux:badge>
                @endunless
            </div>
            <flux:subheading class="mt-1 flex flex-wrap gap-x-3">
                <span class="font-mono font-medium text-zinc-800 dark:text-zinc-100">{{ $patient->patient_code }}</span>
                @if ($patient->legacy_code)
                    <span class="font-mono">{{ __('old ID') }} {{ $patient->legacy_code }}</span>
                @endif
                @if ($patient->phone)
                    <span>{{ $patient->phone }}</span>
                @endif
                @if ($patient->guardian_name)
                    <span>{{ __('Guardian') }}: {{ $patient->guardianLabel() }}</span>
                @endif
            </flux:subheading>
        </div>

        <div class="flex gap-2">
            @if ($canEdit)
                <flux:button icon="pencil-square" :href="route('patients.edit', $patient)" wire:navigate>{{ __('Edit details') }}</flux:button>
            @endif
            @can('patients.merge')
                <flux:modal.trigger name="merge-patient">
                    <flux:button variant="ghost" icon="arrows-pointing-in">{{ __('Merge duplicate') }}</flux:button>
                </flux:modal.trigger>
            @endcan
        </div>
    </div>

    @can('patients.merge')
        <livewire:patients.merge :duplicate="$patient" :key="'merge-'.$patient->id" />
    @endcan

    <livewire:patients.alert-banner :patient-id="$patient->id" :key="'banner-'.$patient->id" />

    <flux:navbar class="-mb-2 border-b border-zinc-200 dark:border-zinc-700">
        @foreach ($tabs as $key => $t)
            <flux:navbar.item wire:click="$set('tab', '{{ $key }}')" :current="$tab === $key" class="cursor-pointer">{{ $t['label'] }}</flux:navbar.item>
        @endforeach
    </flux:navbar>

    @if ($tab === 'overview')
        <div class="grid gap-6 lg:grid-cols-3">
            <flux:card class="lg:col-span-2">
                <flux:heading size="lg" class="mb-4">{{ __('Details') }}</flux:heading>
                <dl class="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                    @php
                        $rows = [
                            __('Date of birth') => $patient->date_of_birth?->format('d M Y') ?? ($patient->age_years !== null ? __('not known (age given)') : null),
                            __('Mobile') => $patient->phone,
                            __('Second mobile') => $patient->alt_phone,
                            __('Email') => $patient->email,
                            __('Address') => $patient->address,
                            __('Occupation') => $patient->occupation,
                            __('Preferred language') => $patient->preferred_language === 'en' ? __('English') : __('Bangla'),
                            __('Parent or guardian') => $patient->guardianLabel(),
                            __('Emergency contact') => trim(($patient->emergency_contact_name ?? '').' '.($patient->emergency_contact_phone ?? '')) ?: null,
                            __('Referred by') => $patient->referred_by,
                            __('Registered') => $patient->registered_on->format('d M Y').($patient->creator ? ' · '.$patient->creator->name : ''),
                        ];
                    @endphp
                    @foreach ($rows as $label => $value)
                        <div>
                            <dt class="text-zinc-500">{{ $label }}</dt>
                            <dd class="font-medium">{{ $value ?? '—' }}</dd>
                        </div>
                    @endforeach
                </dl>

                @if ($patient->notes)
                    <flux:separator class="my-4" />
                    <flux:text class="text-xs uppercase tracking-wide">{{ __('Front-desk notes') }}</flux:text>
                    <p class="mt-1 whitespace-pre-line text-sm">{{ $patient->notes }}</p>
                @endif
            </flux:card>

            <div class="flex flex-col gap-6">
                <flux:card>
                    <flux:heading size="lg">{{ __('Others on this number') }}</flux:heading>
                    @forelse ($family as $member)
                        <a href="{{ route('patients.show', $member) }}" wire:navigate class="-mx-2 mt-2 block rounded-md px-2 py-1.5 text-sm hover:bg-zinc-100 dark:hover:bg-zinc-700">
                            <div class="font-medium">{{ $member->summary() }}</div>
                            <div class="text-xs text-zinc-500"><span class="font-mono">{{ $member->patient_code }}</span> · {{ $member->phone }}</div>
                        </a>
                    @empty
                        <flux:text class="mt-2 text-sm">{{ __('No other patients share this phone.') }}</flux:text>
                    @endforelse
                </flux:card>
            </div>
        </div>
    @elseif ($tab === 'appointments')
        <div class="flex flex-col gap-6">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex flex-wrap gap-2">
                    @foreach ([AppointmentStatus::Completed, AppointmentStatus::NoShow, AppointmentStatus::Cancelled] as $s)
                        <flux:badge size="sm" :color="$s->color()">{{ $s->label() }}: {{ $counts[$s->value] ?? 0 }}</flux:badge>
                    @endforeach
                </div>
                @if ($canBook)
                    <flux:button variant="primary" icon="plus" wire:click="bookForPatient">{{ __('Book appointment') }}</flux:button>
                @endif
            </div>

            @if ($waitlisted->isNotEmpty())
                <flux:callout icon="clock">
                    <flux:callout.heading>{{ __('On the waitlist') }}</flux:callout.heading>
                    <flux:callout.text>
                        @foreach ($waitlisted as $w)
                            <div>{{ $w->preferred_from->format('j M') }} – {{ $w->preferred_to->format('j M') }} · {{ $w->doctor?->staff->full_name ?? __('Any doctor') }}</div>
                        @endforeach
                    </flux:callout.text>
                </flux:callout>
            @endif

            <section class="flex flex-col gap-2">
                <flux:heading size="lg">{{ __('Upcoming') }}</flux:heading>
                <flux:card class="flex flex-col divide-y divide-zinc-100 p-0 dark:divide-zinc-800">
                    @forelse ($upcoming as $a)
                        <div class="flex flex-wrap items-center justify-between gap-2 px-4 py-3" wire:key="u{{ $a->id }}">
                            <div>
                                <div class="font-medium">{{ $a->starts_at->format('D j M Y, H:i') }}–{{ $a->ends_at->format('H:i') }}</div>
                                <div class="text-sm text-zinc-500">{{ $a->doctor->staff->full_name.' · '.$a->type->name.($a->reason ? ' · '.$a->reason : '') }}</div>
                            </div>
                            <flux:badge size="sm" :color="$a->status->color()">{{ $a->status->label() }}</flux:badge>
                        </div>
                    @empty
                        <div class="px-4 py-3 text-sm text-zinc-500">{{ __('No upcoming appointments.') }}</div>
                    @endforelse
                </flux:card>
            </section>

            <section class="flex flex-col gap-2">
                <flux:heading size="lg">{{ __('History') }}</flux:heading>
                <flux:table>
                    <flux:table.columns>
                        <flux:table.column>{{ __('When') }}</flux:table.column>
                        <flux:table.column>{{ __('Doctor') }}</flux:table.column>
                        <flux:table.column>{{ __('Type') }}</flux:table.column>
                        <flux:table.column>{{ __('Status') }}</flux:table.column>
                    </flux:table.columns>
                    <flux:table.rows>
                        @forelse ($history as $a)
                            <flux:table.row :key="'h'.$a->id">
                                <flux:table.cell>{{ $a->starts_at->format('j M Y, H:i') }}</flux:table.cell>
                                <flux:table.cell>{{ $a->doctor->staff->full_name }}</flux:table.cell>
                                <flux:table.cell>{{ $a->type->name }}</flux:table.cell>
                                <flux:table.cell>
                                    <flux:badge size="sm" :color="$a->status->color()">{{ $a->status->label() }}</flux:badge>
                                    @if ($a->cancelled_reason)
                                        <div class="text-xs text-zinc-500">{{ $a->cancelled_reason }}</div>
                                    @endif
                                </flux:table.cell>
                            </flux:table.row>
                        @empty
                            <flux:table.row>
                                <flux:table.cell colspan="4" class="text-center text-zinc-500">{{ __('No past appointments.') }}</flux:table.cell>
                            </flux:table.row>
                        @endforelse
                    </flux:table.rows>
                </flux:table>
            </section>
        </div>

        @if ($canBook)
            <livewire:appointments.book />
        @endif
    @elseif ($tab === 'timeline')
        <ol class="relative flex flex-col gap-4 border-s border-zinc-200 ps-6 dark:border-zinc-700">
            @forelse ($timeline as $i => $e)
                <li wire:key="tl{{ $i }}" @class(['relative', 'opacity-50' => $e['muted']])>
                    <span class="absolute -start-[2.15rem] flex size-7 items-center justify-center rounded-full bg-zinc-100 ring-4 ring-white dark:bg-zinc-800 dark:ring-zinc-900">
                        <flux:icon :name="$e['icon']" class="size-4 text-zinc-600 dark:text-zinc-300" />
                    </span>
                    <div class="text-xs text-zinc-500">{{ $e['at']->format('D j M Y, H:i').($e['by'] ? ' · '.$e['by'] : '') }}</div>
                    <div class="font-medium">
                        @if ($e['url'])
                            <a href="{{ $e['url'] }}" class="hover:underline" @if ($e['kind'] === 'payment') target="_blank" @else wire:navigate @endif>{{ $e['title'] }}</a>
                        @else
                            {{ $e['title'] }}
                        @endif
                    </div>
                    @if ($e['detail'])
                        <div class="text-sm text-zinc-600 dark:text-zinc-400">{{ $e['detail'] }}</div>
                    @endif
                </li>
            @empty
                <li class="text-sm text-zinc-500">{{ __('Nothing recorded yet.') }}</li>
            @endforelse
        </ol>
    @elseif ($tab === 'medical')
        <livewire:patients.medical :patient="$patient" :key="'medical-'.$patient->id" />
    @elseif ($tab === 'chart')
        <livewire:clinical.dental-chart :patient="$patient" :key="'chart-'.$patient->id" />
    @elseif ($tab === 'plans')
        <livewire:clinical.treatment-plans :patient="$patient" :key="'plans-'.$patient->id" />
    @elseif ($tab === 'prescriptions')
        <livewire:prescriptions.history :patient="$patient" :key="'rxh-'.$patient->id" />
    @elseif ($tab === 'files')
        <livewire:clinical.files :patient="$patient" :key="'files-'.$patient->id" />
    @elseif ($tab === 'lab')
        <livewire:lab.patient-orders :patient="$patient" :key="'plab-'.$patient->id" />
    @elseif ($tab === 'consents')
        <livewire:patients.consents :patient="$patient" :key="'consents-'.$patient->id" />
    @elseif ($tab === 'billing')
        <div class="flex flex-col gap-6">
            @if ($creditMessage)
                <flux:callout variant="success" icon="check-circle" :heading="$creditMessage" />
            @endif
            @error('credit')
                <flux:callout variant="danger" icon="x-circle" :heading="$message" />
            @enderror
            @can('refunds.request')
                <livewire:billing.refund-form />
            @endcan
            @if ($canOpeningBalance)
                <flux:modal name="opening-balance" class="w-full max-w-md">
                    <form wire:submit="saveOpeningBalance" class="flex flex-col gap-4">
                        <flux:heading size="lg">{{ __('Opening balance') }}</flux:heading>
                        <flux:text class="text-sm">{{ __('What :name already owed in the old records. Enter verified figures only.', ['name' => $patient->full_name]) }}</flux:text>
                        <div class="grid grid-cols-2 gap-3">
                            <flux:input wire:model="opening.amount" :label="__('Amount owed (৳)')" inputmode="decimal" />
                            <flux:input type="date" wire:model="opening.as_of" :label="__('Owed as of')" />
                        </div>
                        <flux:input wire:model="opening.source_ref" :label="__('Where it comes from')" :placeholder="__('e.g. Ledger 2025 p. 41, old V. No. 0208')" />
                        <flux:input wire:model="opening.notes" :label="__('Note')" :placeholder="__('optional')" />
                        @foreach (['amount', 'as_of', 'source_ref', 'notes'] as $f)
                            <flux:error :name="'opening.'.$f" />
                        @endforeach
                        <flux:button type="submit" variant="primary" class="self-start">{{ __('Add opening balance') }}</flux:button>
                    </form>
                </flux:modal>
            @endif
            <div class="flex flex-wrap items-center justify-between gap-4">
                @if ($balance)
                    <div class="flex flex-wrap gap-6">
                        <div><div class="text-sm text-zinc-500">{{ __('Due') }}</div><div class="text-2xl font-semibold">{{ \App\Support\Money::format($balance['due']) }}</div></div>
                        @if (\App\Support\Money::toPaisa($balance['credit']) > 0)
                            <div><div class="text-sm text-zinc-500">{{ __('Advance held') }}</div><div class="text-2xl font-semibold text-green-700">{{ \App\Support\Money::format($balance['credit']) }}</div></div>
                            @if ($canTakePayment && \App\Support\Money::toPaisa($balance['due']) > 0)
                                <div class="self-end"><flux:button size="sm" icon="arrows-right-left" wire:click="applyCredit">{{ __('Use advance on bills') }}</flux:button></div>
                            @endif
                            @can('refunds.request')
                                <div class="self-end"><flux:button size="sm" variant="ghost" icon="arrow-uturn-left" x-on:click="$wire.dispatch('open-refund', { patientId: {{ $patient->id }} })">{{ __('Refund') }}</flux:button></div>
                            @endcan
                        @endif
                    </div>
                @endif
                <div class="flex gap-2">
                    @if ($canNewBill)
                        <flux:button icon="plus" wire:click="newBill">{{ __('New bill') }}</flux:button>
                    @endif
                    @if ($canOpeningBalance)
                        <flux:button variant="ghost" icon="archive-box" wire:click="openOpeningBalance">{{ __('Add opening balance') }}</flux:button>
                    @endif
                    @if ($canTakePayment)
                        <flux:button variant="primary" icon="banknotes" x-on:click="$wire.dispatch('take-payment', { patientId: {{ $patient->id }} })">{{ __('Take payment') }}</flux:button>
                    @endif
                </div>
            </div>

            <section class="flex flex-col gap-2">
                <flux:heading size="lg">{{ __('Bills') }}</flux:heading>
                <flux:table>
                    <flux:table.columns>
                        <flux:table.column>{{ __('Bill') }}</flux:table.column>
                        <flux:table.column>{{ __('Date') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Total') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Due') }}</flux:table.column>
                        <flux:table.column>{{ __('Status') }}</flux:table.column>
                    </flux:table.columns>
                    <flux:table.rows>
                        @forelse ($bills as $b)
                            <flux:table.row :key="'b'.$b->id">
                                <flux:table.cell>
                                    @can('invoices.view')
                                        <flux:link :href="route('billing.invoice', $b)" wire:navigate class="font-mono">{{ $b->invoice_no ?? __('Draft') }}</flux:link>
                                    @else
                                        <span class="font-mono">{{ $b->invoice_no }}</span>
                                    @endcan
                                    @if ($b->isOpeningBalance())
                                        <flux:badge size="sm" color="zinc">{{ __('Opening balance') }}</flux:badge>
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell>{{ $b->invoice_date->format('j M Y') }}</flux:table.cell>
                                <flux:table.cell align="end">{{ \App\Support\Money::format($b->total) }}</flux:table.cell>
                                <flux:table.cell align="end">{{ $b->isDraft() ? '—' : \App\Support\Money::format($b->balance) }}</flux:table.cell>
                                <flux:table.cell><flux:badge size="sm" :color="$b->status->color()">{{ $b->status->label() }}</flux:badge></flux:table.cell>
                            </flux:table.row>
                        @empty
                            <flux:table.row>
                                <flux:table.cell colspan="5" class="text-center text-zinc-500">{{ __('No bills yet.') }}</flux:table.cell>
                            </flux:table.row>
                        @endforelse
                    </flux:table.rows>
                </flux:table>
            </section>

            @can('payments.view')
                <section class="flex flex-col gap-2">
                    <flux:heading size="lg">{{ __('Receipts') }}</flux:heading>
                    <flux:card class="flex flex-col divide-y divide-zinc-100 p-0 dark:divide-zinc-800">
                        @forelse ($receipts as $r)
                            <div @class(['flex flex-wrap items-center justify-between gap-2 px-4 py-2 text-sm', 'text-zinc-400 line-through' => $r->status === \App\Enums\ReceiptStatus::Void]) wire:key="r{{ $r->id }}">
                                <span>
                                    <span class="font-mono">{{ $r->voucher_no }}</span> · {{ $r->receipt_date->format('j M Y') }}
                                    · {{ $r->methods->map(fn ($m) => $m->method->label())->implode(' + ') }}
                                </span>
                                <span class="flex items-center gap-2">
                                    <span class="font-medium">{{ \App\Support\Money::format($r->amount) }}</span>
                                    <flux:button size="xs" variant="ghost" icon="printer" :href="route('billing.receipt.print', $r)" target="_blank" :aria-label="__('Print receipt')" />
                                </span>
                            </div>
                        @empty
                            <div class="px-4 py-2 text-sm text-zinc-500">{{ __('No payments yet.') }}</div>
                        @endforelse
                    </flux:card>
                </section>
            @endcan
        </div>

        @if ($canTakePayment)
            <livewire:billing.take-payment />
        @endif
    @elseif ($tab === 'visits')
        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Date') }}</flux:table.column>
                <flux:table.column>{{ __('Doctor') }}</flux:table.column>
                <flux:table.column>{{ __('Complaint / diagnosis') }}</flux:table.column>
                <flux:table.column>{{ __('Status') }}</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @forelse ($visits as $v)
                    <flux:table.row :key="'v'.$v->id">
                        <flux:table.cell>
                            <flux:link :href="route('visits.show', $v)" wire:navigate>{{ $v->visit_date->format('j M Y') }}</flux:link>
                        </flux:table.cell>
                        <flux:table.cell>{{ $v->doctor->staff->full_name }}</flux:table.cell>
                        <flux:table.cell>
                            <div>{{ $v->diagnosis ?: '—' }}</div>
                            @if ($v->chief_complaint)
                                <div class="text-xs text-zinc-500">{{ $v->chief_complaint }}</div>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell><flux:badge size="sm" :color="$v->isOpen() ? 'green' : 'zinc'">{{ $v->status->label() }}</flux:badge></flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="4" class="text-center text-zinc-500">{{ __('No visits yet.') }}</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    @else
        <flux:card class="py-10 text-center">
            <flux:text>{{ __(':tab will appear here once module :module is built.', ['tab' => $tabs[$tab]['label'], 'module' => $tabs[$tab]['module']]) }}</flux:text>
        </flux:card>
    @endif
</div>
