<?php

use App\Actions\Visits\AmendVisitNotes;
use App\Actions\Visits\CloseVisit;
use App\Authorization\VisitAccess;
use App\Actions\Clinical\TreatmentPlans;
use App\Actions\Visits\RecordTreatment;
use App\Actions\Visits\UpdateVisitNotes;
use App\Enums\TreatmentStatus;
use App\Models\Procedure;
use App\Models\Visit;
use App\Support\Money;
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

    /** Correcting a closed visit (M05-07) */
    public bool $amending = false;

    public string $amendReason = '';

    public function startAmend(): void
    {
        VisitAccess::authorize(auth()->user(), $this->visit, 'visits.update');
        foreach (UpdateVisitNotes::FIELDS as $field) {
            $this->form[$field] = (string) ($this->visit->fresh()->{$field} ?? '');
        }
        $this->amendReason = '';
        $this->amending = true;
        $this->resetErrorBag();
    }

    public function amend(AmendVisitNotes $action): void
    {
        $this->resetErrorBag();

        try {
            $this->visit = $action->handle($this->visit, [...$this->form, 'reason' => $this->amendReason]);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError(match ($field) { 'reason' => 'amendReason', 'visit' => 'visit', default => "form.{$field}" }, $messages[0]);
            }

            return;
        }

        $this->amending = false;
        $this->savedAt = now()->format('H:i');
    }

    /** New treatment form */
    public array $treatment = ['treatment_plan_item_id' => '', 'procedure_id' => '', 'tooth_number' => '', 'surface' => '', 'price' => '', 'price_reason' => '', 'notes' => ''];

    public ?int $voidingId = null;

    public string $voidReason = '';

    /** Picking a procedure fills in its catalog price for the visit date. */
    public function updatedTreatmentProcedureId(): void
    {
        $procedure = Procedure::find($this->treatment['procedure_id']);
        $this->treatment['price'] = $procedure ? $procedure->priceOn($this->visit->visit_date) : '';
        $this->treatment['price_reason'] = '';
    }

    /** Picking a plan item fills in what was planned and the agreed estimate. */
    public function updatedTreatmentTreatmentPlanItemId(): void
    {
        $item = app(TreatmentPlans::class)->openItems($this->visit->patient)->firstWhere('id', (int) $this->treatment['treatment_plan_item_id']);
        if ($item === null) {
            $this->treatment['treatment_plan_item_id'] = '';

            return;
        }
        $this->treatment = [
            ...$this->treatment,
            'procedure_id' => (string) $item->procedure_id,
            'tooth_number' => (string) $item->tooth_number,
            'surface' => (string) $item->surface,
            'price' => (string) $item->estimated_price,
            'price_reason' => '',
        ];
    }

    /** "Do now" on a planned item: the treatment form takes it over. */
    public function usePlanItem(int $id): void
    {
        $this->treatment['treatment_plan_item_id'] = (string) $id;
        $this->updatedTreatmentTreatmentPlanItemId();
    }

    /** A tooth clicked on the chart becomes the treatment's tooth, unless a plan item set it. */
    #[\Livewire\Attributes\On('tooth-selected')]
    public function toothSelected(string $tooth): void
    {
        if ($this->treatment['treatment_plan_item_id'] === '') {
            $this->treatment['tooth_number'] = $tooth;
        }
    }

    public function addTreatment(RecordTreatment $action): void
    {
        Gate::authorize('visits.create');
        $this->resetErrorBag();

        try {
            $action->add($this->visit, $this->treatment);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError($field === 'visit' ? 'visit' : "treatment.{$field}", $messages[0]);
            }

            return;
        }

        $this->reset('treatment');
    }

    /** Close the visit (and complete its appointment); back to the doctor's queue. */
    public function closeVisit(CloseVisit $action): void
    {
        Gate::authorize('visits.update');
        $this->resetErrorBag();

        try {
            $this->visit = $action->handle($this->visit);
        } catch (ValidationException $e) {
            $this->addError('visit', collect($e->errors())->flatten()->first());

            return;
        }

        $this->modal('close-visit')->close();
        if (Gate::any(['appointments.view', 'appointments.view_own'])) {
            $this->redirectRoute('appointments.my-queue', navigate: true);
        }
    }

    public function askVoid(int $id): void
    {
        Gate::authorize('visits.create');
        $this->voidingId = $id;
        $this->voidReason = '';
        $this->resetErrorBag();
    }

    public function voidTreatment(RecordTreatment $action): void
    {
        Gate::authorize('visits.create');
        $this->resetErrorBag();

        try {
            $action->void($this->visit->treatments()->findOrFail($this->voidingId), $this->voidReason);
        } catch (ValidationException $e) {
            $this->addError('voidReason', collect($e->errors())->flatten()->first());

            return;
        }

        $this->voidingId = null;
    }

    public function with(): array
    {
        $visit = $this->visit->loadMissing(['patient', 'doctor.staff:id,full_name', 'appointment.type:id,name']);
        $treatments = $visit->treatments()->with(['procedure:id,name,code,is_tooth_specific', 'creator:id,name', 'planItem.plan:id,title'])->orderBy('id')->get();
        $planItems = $visit->isOpen() ? app(TreatmentPlans::class)->openItems($visit->patient) : collect();
        $chosenItem = $planItems->firstWhere('id', (int) $this->treatment['treatment_plan_item_id']);
        $chosen = $this->treatment['procedure_id'] ? Procedure::find($this->treatment['procedure_id']) : null;
        $catalogPrice = $chosen?->priceOn($visit->visit_date);
        $mayWriteNotes = VisitAccess::mayWrite(auth()->user(), $visit, 'visits.update');

        return [
            'patient' => $visit->patient,
            'treatments' => $treatments,
            'total' => $treatments->where('status', TreatmentStatus::Done)->reduce(fn (string $sum, $t) => Money::add($sum, $t->price), '0.00'),
            'procedures' => Procedure::active()->orderBy('category')->orderBy('name')->get(['id', 'code', 'name', 'category', 'is_tooth_specific']),
            'chosen' => $chosen,
            'priceDiffers' => $chosen && Money::normalize((string) $this->treatment['price']) !== null && Money::normalize((string) $this->treatment['price']) !== $catalogPrice
                && ! ($chosenItem && Money::normalize((string) $this->treatment['price']) === Money::normalize((string) $chosenItem->estimated_price)),
            'planItems' => $planItems,
            'chosenItem' => $chosenItem,
            'catalogPrice' => $catalogPrice,
            'canTreat' => VisitAccess::mayWrite(auth()->user(), $visit, 'visits.create') && $visit->isOpen(),
            'canEdit' => $mayWriteNotes && $visit->isOpen(),
            'canAmend' => $mayWriteNotes && ! $visit->isOpen(),
            'othersVisit' => $visit->isOpen() && Gate::allows('visits.update') && ! $mayWriteNotes,
            'amendments' => \Spatie\Activitylog\Models\Activity::query()
                ->with('causer')
                ->where('subject_type', $visit->getMorphClass())->where('subject_id', $visit->id)
                ->where('event', 'amended')
                ->latest('id')->get(),
            'canSeePatient' => Gate::allows('patients.view'),
            'history' => Gate::allows('patients.view_clinical')
                ? $visit->patient->medicalHistory()->listed()->where('is_current', true)->get()
                : null,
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
            @can('lab.create')
                <flux:button icon="truck" x-on:click="$wire.dispatch('open-lab-order', { visitId: {{ $visit->id }} })">{{ __('Send to lab') }}</flux:button>
            @endcan
            @if ($canEdit)
                <flux:modal.trigger name="close-visit">
                    <flux:button variant="primary" icon="check-circle">{{ __('Close visit') }}</flux:button>
                </flux:modal.trigger>
            @endif
        </div>
    </div>

    @if ($visit->billing_status)
        <flux:callout icon="banknotes" :heading="$visit->billing_status->label()" />
    @endif

    @if ($canEdit)
    <flux:modal name="close-visit" class="w-full max-w-md">
        <div class="flex flex-col gap-4">
            <flux:heading size="lg">{{ __('Close this visit?') }}</flux:heading>
            <flux:text>
                @if ($treatments->where('status', \App\Enums\TreatmentStatus::Done)->isNotEmpty())
                    {{ trans_choice(':count treatment (:total) will go to reception for billing.|:count treatments (:total) will go to reception for billing.',
                        $treatments->where('status', \App\Enums\TreatmentStatus::Done)->count(),
                        ['count' => $treatments->where('status', \App\Enums\TreatmentStatus::Done)->count(), 'total' => Money::format($total)]) }}
                @else
                    {{ __('No treatments were recorded, so there is nothing to bill.') }}
                @endif
                {{ __('Notes can still be corrected later, with a reason.') }}
            </flux:text>
            <div class="flex gap-2">
                <flux:button variant="primary" wire:click="closeVisit">{{ __('Close visit') }}</flux:button>
                <flux:modal.close><flux:button variant="ghost">{{ __('Not yet') }}</flux:button></flux:modal.close>
            </div>
        </div>
    </flux:modal>
    @endif

    <livewire:patients.alert-banner :patient-id="$patient->id" :key="'banner-'.$patient->id" />

    @error('visit')
        <flux:callout variant="danger" icon="x-circle" :heading="$message" />
    @enderror

    {{-- Workspace: left = the patient's background, centre = this visit, right (wide
         screens) or below = the dental chart. --}}
    <div class="grid gap-6 lg:grid-cols-[16rem_minmax(0,1fr)] 2xl:grid-cols-[16rem_minmax(0,1fr)_auto]">
        <div class="flex min-w-0 flex-col gap-6 lg:col-start-2 lg:row-start-1">
        <form wire:submit="{{ $amending ? 'amend' : 'save' }}" class="flex flex-col gap-5">
            <flux:card class="flex flex-col gap-5">
                @if ($othersVisit)
                    <flux:callout icon="lock-closed" :heading="__('Only :doctor can change this visit.', ['doctor' => $visit->doctor->staff->full_name])" />
                @endif

                @if ($canEdit || $amending)
                    @if ($amending)
                        <flux:callout variant="warning" icon="pencil-square" :heading="__('Correcting a closed visit. The old text stays in the history.')" />
                    @endif
                    <flux:textarea wire:model="form.chief_complaint" rows="2" :label="__('Chief complaint')" :description="__('In the patient’s words.')" />
                    <flux:textarea wire:model="form.examination" rows="4" :label="__('Examination')" />
                    <flux:textarea wire:model="form.diagnosis" rows="2" :label="__('Diagnosis')" />
                    <flux:textarea wire:model="form.notes" rows="3" :label="__('Notes')" />
                    @if ($amending)
                        <flux:input wire:model="amendReason" :label="__('Why is it being corrected?')" :placeholder="__('e.g. wrong tooth noted in diagnosis')" />
                        <div class="flex gap-2">
                            <flux:button type="submit" variant="primary">{{ __('Save correction') }}</flux:button>
                            <flux:button variant="ghost" wire:click="$set('amending', false)">{{ __('Cancel') }}</flux:button>
                        </div>
                    @endif
                @else
                    {{-- Read-only: plain text, so it prints and reads well --}}
                    @foreach (['chief_complaint' => __('Chief complaint'), 'examination' => __('Examination'), 'diagnosis' => __('Diagnosis'), 'notes' => __('Notes')] as $field => $label)
                        <div>
                            <flux:text class="text-xs uppercase tracking-wide">{{ $label }}</flux:text>
                            <p class="mt-1 whitespace-pre-line text-sm">{{ $visit->{$field} ?: '—' }}</p>
                        </div>
                    @endforeach
                    @if ($canAmend)
                        <flux:button size="sm" icon="pencil-square" class="self-start" wire:click="startAmend">{{ __('Correct notes') }}</flux:button>
                    @endif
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

            @if ($amendments->isNotEmpty())
                <flux:card class="flex flex-col gap-3">
                    <flux:heading size="lg">{{ __('Corrections after closing') }}</flux:heading>
                    @foreach ($amendments as $a)
                        <div class="border-b border-zinc-100 pb-3 text-sm last:border-0 dark:border-zinc-800" wire:key="am{{ $a->id }}">
                            <div class="font-medium">{{ $a->created_at->format('j M Y H:i') }} · {{ $a->causer?->name }}</div>
                            <div class="text-zinc-500">{{ __('Reason') }}: {{ $a->properties['reason'] ?? '' }}</div>
                            @foreach ($a->properties['old'] ?? [] as $field => $before)
                                <div class="mt-1">
                                    <span class="text-xs uppercase tracking-wide text-zinc-500">{{ __(\Illuminate\Support\Str::headline($field)) }}</span>
                                    <div class="text-zinc-500 line-through">{{ $before ?: '—' }}</div>
                                    <div>{{ $a->properties['new'][$field] ?? '—' }}</div>
                                </div>
                            @endforeach
                        </div>
                    @endforeach
                </flux:card>
            @endif
        </form>

        {{-- Treatments done in this visit (outside the notes form: their own submit) --}}
        <flux:card class="flex flex-col gap-4">
            <div class="flex items-center justify-between">
                <flux:heading size="lg">{{ __('Treatments') }}</flux:heading>
                <span class="text-sm font-medium">{{ __('Total') }}: {{ Money::format($total) }}</span>
            </div>

            <div class="flex flex-col divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($treatments as $t)
                    @php $voided = $t->status === TreatmentStatus::Voided; @endphp
                    <div class="flex flex-wrap items-start justify-between gap-2 py-2" wire:key="t{{ $t->id }}">
                        <div @class(['opacity-50' => $voided])>
                            <div @class(['font-medium', 'line-through' => $voided])>{{ $t->describe() }}</div>
                            <div class="text-xs text-zinc-500">
                                {{ $t->creator?->name }}
                                @if ($t->notes) · {{ $t->notes }} @endif
                                @if ($t->isPriceOverridden()) · {{ __('catalog :price', ['price' => Money::format($t->catalog_price)]) }} @endif
                                @if ($t->planItem) · {{ __('plan: :title', ['title' => $t->planItem->plan->title]) }} @endif
                                @if ($voided) · {{ __('Removed: :reason', ['reason' => $t->void_reason]) }} @endif
                            </div>
                        </div>
                        <div class="flex items-center gap-2">
                            <span @class(['font-medium', 'line-through' => $voided])>{{ Money::format($t->price) }}</span>
                            @if ($canTreat && ! $voided)
                                <flux:button size="xs" variant="ghost" icon="x-mark" wire:click="askVoid({{ $t->id }})" :aria-label="__('Remove')" />
                            @endif
                        </div>
                    </div>
                    @if ($voidingId === $t->id)
                        <form wire:submit="voidTreatment" class="flex flex-wrap items-end gap-2 pb-3" wire:key="void{{ $t->id }}">
                            <flux:input wire:model="voidReason" size="sm" :label="__('Why remove it?')" :placeholder="__('e.g. entered by mistake')" class="min-w-64" />
                            <flux:button type="submit" size="sm" variant="danger">{{ __('Remove') }}</flux:button>
                            <flux:button size="sm" variant="ghost" wire:click="$set('voidingId', null)">{{ __('Keep') }}</flux:button>
                            <flux:error name="voidReason" />
                        </form>
                    @endif
                @empty
                    <flux:text class="py-2 text-sm">{{ __('No treatments recorded yet.') }}</flux:text>
                @endforelse
            </div>

            @if ($canTreat)
                <form wire:submit="addTreatment" class="flex flex-col gap-3 border-t border-zinc-200 pt-4 dark:border-zinc-700">
                    @if ($planItems->isNotEmpty())
                        <flux:select wire:model.live="treatment.treatment_plan_item_id" :label="__('From treatment plan')">
                            <flux:select.option value="">{{ __('Not from a plan') }}</flux:select.option>
                            @foreach ($planItems as $pi)
                                <flux:select.option :value="$pi->id">{{ $pi->plan->title }}: {{ $pi->sequence }}. {{ $pi->describe() }} ({{ Money::format($pi->estimated_price) }})</flux:select.option>
                            @endforeach
                        </flux:select>
                    @endif
                    <div class="grid gap-3 sm:grid-cols-6">
                        <div class="sm:col-span-3">
                            <flux:select wire:model.live="treatment.procedure_id" :label="__('Procedure')">
                                <flux:select.option value="">{{ __('Choose…') }}</flux:select.option>
                                @foreach ($procedures as $p)
                                    <flux:select.option :value="$p->id">{{ $p->name }} ({{ $p->code }})</flux:select.option>
                                @endforeach
                            </flux:select>
                        </div>
                        <flux:input wire:model="treatment.tooth_number" :label="__('Tooth')" placeholder="36" maxlength="2"
                            :description="$chosen?->is_tooth_specific ? __('Required') : null" />
                        <flux:input wire:model="treatment.surface" :label="__('Surface')" placeholder="MO" maxlength="9" />
                        <flux:input wire:model.live.blur="treatment.price" :label="__('Price (৳)')" inputmode="decimal" />
                    </div>
                    @if ($priceDiffers)
                        <flux:input wire:model="treatment.price_reason" :label="__('Why a different price? (catalog :price)', ['price' => Money::format($catalogPrice)])" />
                    @endif
                    <flux:input wire:model="treatment.notes" :label="__('Note')" :placeholder="__('optional')" />
                    @foreach (['treatment_plan_item_id', 'procedure_id', 'tooth_number', 'surface', 'price', 'price_reason'] as $f)
                        <flux:error :name="'treatment.'.$f" />
                    @endforeach
                    <flux:button type="submit" variant="primary" icon="plus" class="self-start">{{ __('Add treatment') }}</flux:button>
                </form>
            @endif
        </flux:card>


        @can('lab.create')
            <livewire:lab.order-form />
        @endcan

        @can('prescriptions.view')
            <flux:card>
                <livewire:prescriptions.panel :visit="$visit" :key="'rx-'.$visit->id" />
            </flux:card>
        @endcan

        <flux:card>
            <livewire:clinical.files :patient="$patient" :visit-id="$visit->id" :key="'vfiles-'.$visit->id" />
        </flux:card>

        @if (auth()->user()->can('visits.create') && \App\Models\InventoryItem::query()->exists())
            <flux:card>
                <livewire:inventory.visit-supplies :visit="$visit" :key="'vsup-'.$visit->id" />
            </flux:card>
        @endif
        </div>

        <aside class="flex flex-col gap-5 lg:col-start-1 lg:row-start-1 lg:row-span-2">
            @if ($history !== null)
                <section class="flex flex-col gap-2">
                    <flux:heading>{{ __('Medical history') }}</flux:heading>
                    @forelse ($history as $h)
                        <div class="text-sm" wire:key="mh{{ $h->id }}">
                            <span class="font-medium">{{ $h->condition }}</span>
                            <span class="text-zinc-500">{{ $h->since ? '· '.$h->since : '' }} {{ $h->details ? '· '.$h->details : '' }}</span>
                        </div>
                    @empty
                        <flux:text class="text-sm">{{ __('Nothing current recorded.') }}</flux:text>
                    @endforelse
                </section>
            @endif

            @if ($planItems->isNotEmpty())
                <section class="flex flex-col gap-2">
                    <flux:heading>{{ __('Planned treatment') }}</flux:heading>
                    @foreach ($planItems as $pi)
                        <div class="flex items-start justify-between gap-2 text-sm" wire:key="wp{{ $pi->id }}">
                            <span>
                                <span class="font-medium">{{ $pi->describe() }}</span>
                                <span class="block text-xs text-zinc-500">{{ $pi->plan->title }} · {{ Money::format($pi->estimated_price) }}</span>
                            </span>
                            @if ($canTreat)
                                <flux:button size="xs" wire:click="usePlanItem({{ $pi->id }})">{{ __('Do now') }}</flux:button>
                            @endif
                        </div>
                    @endforeach
                </section>
            @endif

            <section class="flex flex-col gap-2">
                <flux:heading>{{ __('Earlier visits') }}</flux:heading>
                @forelse ($earlier as $e)
                    <a href="{{ route('visits.show', $e) }}" wire:navigate wire:key="e{{ $e->id }}"
                        class="rounded-lg border border-zinc-200 p-2.5 text-sm hover:bg-zinc-50 dark:border-zinc-700 dark:hover:bg-zinc-800">
                        <div class="font-medium">{{ $e->visit_date->format('j M Y') }} · {{ $e->doctor->staff->full_name }}</div>
                        <div class="text-zinc-500">{{ $e->diagnosis ?: ($e->chief_complaint ?: __('No notes')) }}</div>
                    </a>
                @empty
                    <flux:text class="text-sm">{{ __('First visit.') }}</flux:text>
                @endforelse
            </section>
        </aside>

        <section class="min-w-0 lg:col-start-2 lg:row-start-2 2xl:col-start-3 2xl:row-start-1">
            <livewire:clinical.dental-chart :patient="$patient" :visit-id="$visit->isOpen() ? $visit->id : null" :compact="true" :key="'vchart-'.$visit->id" />
        </section>
    </div>
</div>
