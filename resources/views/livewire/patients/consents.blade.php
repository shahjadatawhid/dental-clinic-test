<?php

use App\Actions\Patients\Consents;
use App\Enums\ConsentMethod;
use App\Enums\ConsentType;
use App\Models\Patient;
use App\Models\PatientConsent;
use App\Models\TreatmentPlan;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

/*
 * The patient's Consents tab (M03-10): what they (or a guardian) agreed to, how, and the
 * scanned form. Seen by staff who see alerts or clinical details; recorded by the front
 * desk or a doctor.
 */
new class extends Component {
    use WithFileUploads;

    public Patient $patient;

    public bool $adding = false;

    public array $form = [];

    /** @var \Livewire\Features\SupportFileUploads\TemporaryUploadedFile|null */
    public $scan = null;

    /** Scan in a form for an existing consent. */
    public ?int $scanningId = null;

    /** @var \Livewire\Features\SupportFileUploads\TemporaryUploadedFile|null */
    public $laterScan = null;

    public ?int $withdrawingId = null;

    public string $withdrawReason = '';

    public string $withdrawOn = '';

    public bool $showWithdrawn = false;

    public ?string $flash = null;

    public function mount(Patient $patient): void
    {
        abort_unless(Gate::any(['patients.view_alerts', 'patients.view_clinical']), 403);
        $this->patient = $patient;
        $this->resetForm();
    }

    private function minor(): bool
    {
        $age = $this->patient->age();

        return $age !== null && $age < Patient::ADULT_AGE;
    }

    private function resetForm(): void
    {
        $minor = $this->minor();
        $this->form = [
            'type' => 'treatment', 'details' => '', 'method' => 'signed', 'given_on' => today()->toDateString(), 'treatment_plan_id' => '',
            // A child: the guardian on file; an adult: themselves.
            'given_by_relation' => $minor ? (string) $this->patient->guardian_relation : '',
            'given_by_name' => $minor ? (string) $this->patient->guardian_name : '',
        ];
        $this->scan = null;
    }

    public function startAdd(): void
    {
        abort_unless(Consents::mayRecord(), 403);
        $this->resetForm();
        $this->resetErrorBag();
        $this->adding = true;
    }

    public function save(Consents $consents): void
    {
        $this->resetErrorBag();
        $this->flash = null;
        try {
            $consents->record($this->patient, $this->form, $this->scan);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError($field === 'scan' ? 'scan' : "form.{$field}", $messages[0]);
            }

            return;
        }
        $this->adding = false;
        $this->resetForm();
        $this->flash = __('Consent recorded.');
    }

    public function askScan(int $id): void
    {
        abort_unless(Consents::mayRecord(), 403);
        $this->scanningId = $id;
        $this->laterScan = null;
        $this->resetErrorBag();
    }

    public function saveScan(Consents $consents): void
    {
        $this->resetErrorBag();
        if ($this->laterScan === null) {
            $this->addError('laterScan', __('Choose the scanned form.'));

            return;
        }
        try {
            $consents->attachScan($this->patient->consents()->findOrFail($this->scanningId), $this->laterScan);
        } catch (ValidationException $e) {
            $this->addError('laterScan', collect($e->errors())->flatten()->first());

            return;
        }
        $this->scanningId = null;
        $this->flash = __('Scanned form added.');
    }

    public function askWithdraw(int $id): void
    {
        abort_unless(Consents::mayRecord(), 403);
        $this->withdrawingId = $id;
        $this->withdrawReason = '';
        $this->withdrawOn = today()->toDateString();
        $this->resetErrorBag();
    }

    public function withdraw(Consents $consents): void
    {
        $this->resetErrorBag();
        try {
            $consents->withdraw($this->patient->consents()->findOrFail($this->withdrawingId), $this->withdrawReason, $this->withdrawOn);
        } catch (ValidationException $e) {
            $this->addError('withdrawReason', collect($e->errors())->flatten()->first());

            return;
        }
        $this->withdrawingId = null;
        $this->flash = __('Consent withdrawn.');
    }

    public function with(): array
    {
        $all = $this->patient->consents()->with(['creator:id,name', 'document', 'plan:id,title'])
            ->orderByDesc('given_on')->orderByDesc('id')->get();

        return [
            'consents' => $this->showWithdrawn ? $all : $all->whereNull('withdrawn_on'),
            'withdrawnCount' => $all->whereNotNull('withdrawn_on')->count(),
            // Which kinds of consent are in force — a quick "what's missing" line.
            'inForce' => $all->whereNull('withdrawn_on')->pluck('type')->unique(fn ($t) => $t->value),
            'types' => ConsentType::cases(),
            'methods' => ConsentMethod::cases(),
            'relations' => Patient::GUARDIAN_RELATIONS,
            'plans' => $this->adding ? $this->patient->treatmentPlans()->latest('id')->get(['id', 'title']) : collect(),
            'canRecord' => Consents::mayRecord() && $this->patient->merged_into_id === null,
            'minor' => $this->minor(),
        ];
    }
}; ?>

<div class="flex flex-col gap-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <flux:heading size="lg">{{ __('Consents') }}</flux:heading>
        <div class="flex items-center gap-3">
            @if ($withdrawnCount > 0)
                <flux:checkbox wire:model.live="showWithdrawn" :label="__('Show withdrawn (:n)', ['n' => $withdrawnCount])" />
            @endif
            @if ($canRecord && ! $adding)
                <flux:button size="sm" icon="plus" wire:click="startAdd">{{ __('Record consent') }}</flux:button>
            @endif
        </div>
    </div>

    <div class="flex flex-wrap gap-2 text-xs">
        @foreach ($types as $t)
            @if ($t !== \App\Enums\ConsentType::Procedure)
                @php $has = $inForce->contains($t); @endphp
                <flux:badge size="sm" :color="$has ? 'green' : 'zinc'" :icon="$has ? 'check' : 'minus'">{{ $t->label() }}</flux:badge>
            @endif
        @endforeach
    </div>

    @if ($flash)
        <flux:callout variant="success" icon="check-circle" :heading="$flash" />
    @endif

    @if ($adding)
        <flux:card>
            <form wire:submit="save" class="grid gap-3 sm:grid-cols-2">
                <flux:select wire:model.live="form.type" :label="__('Consent for')">
                    @foreach ($types as $t)
                        <flux:select.option :value="$t->value">{{ $t->label() }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:input wire:model="form.details" :label="__('Details')"
                    :placeholder="$form['type'] === 'procedure' ? __('e.g. Extraction of 48 under local anaesthesia') : __('optional')" />
                @if ($plans->isNotEmpty())
                    <flux:select wire:model="form.treatment_plan_id" :label="__('For treatment plan')">
                        <flux:select.option value="">{{ __('None') }}</flux:select.option>
                        @foreach ($plans as $p)
                            <flux:select.option :value="$p->id">{{ $p->title }}</flux:select.option>
                        @endforeach
                    </flux:select>
                @endif
                <flux:select wire:model.live="form.given_by_relation" :label="__('Given by')">
                    @unless ($minor)
                        <flux:select.option value="">{{ __('The patient') }}</flux:select.option>
                    @endunless
                    @foreach ($relations as $r)
                        <flux:select.option :value="$r">{{ __(ucfirst($r)) }}</flux:select.option>
                    @endforeach
                </flux:select>
                @if ($form['given_by_relation'] !== '' || $minor)
                    <flux:input wire:model="form.given_by_name" :label="__('Their name')" />
                @endif
                <flux:select wire:model="form.method" :label="__('How')">
                    @foreach ($methods as $m)
                        <flux:select.option :value="$m->value">{{ $m->label() }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:input type="date" wire:model="form.given_on" :label="__('Date')" />
                <div>
                    <flux:input type="file" wire:model="scan" accept="image/jpeg,image/png,image/webp,application/pdf" :label="__('Scanned form (optional)')" />
                    <flux:error name="scan" />
                </div>
                <div class="flex flex-col gap-1 sm:col-span-2">
                    @foreach (['type', 'details', 'given_by_relation', 'given_by_name', 'method', 'given_on', 'treatment_plan_id'] as $f)
                        <flux:error :name="'form.'.$f" />
                    @endforeach
                    <div class="flex gap-2">
                        <flux:button type="submit" variant="primary" size="sm" wire:loading.attr="disabled">{{ __('Save consent') }}</flux:button>
                        <flux:button size="sm" variant="ghost" wire:click="$set('adding', false)">{{ __('Cancel') }}</flux:button>
                    </div>
                </div>
            </form>
        </flux:card>
    @endif

    <div class="flex flex-col divide-y divide-zinc-100 dark:divide-zinc-800">
        @forelse ($consents as $c)
            <div wire:key="consent-{{ $c->id }}" @class(['flex flex-col gap-1 py-3', 'opacity-60' => $c->withdrawn_on])>
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div>
                        <span class="font-medium">{{ $c->type->label() }}</span>
                        @if ($c->withdrawn_on)
                            <flux:badge size="sm" color="red">{{ __('Withdrawn :date', ['date' => $c->withdrawn_on->format('j M Y')]) }}</flux:badge>
                        @endif
                        <div class="text-sm text-zinc-600 dark:text-zinc-300">
                            {{ $c->details }}
                            {{ $c->plan ? '· '.__('plan: :title', ['title' => $c->plan->title]) : '' }}
                        </div>
                        <div class="text-xs text-zinc-500">
                            {{ $c->given_on->format('j M Y') }} · {{ $c->givenBy() }} · {{ $c->method->label() }}
                            {{ $c->creator ? '· '.__('recorded by :name', ['name' => $c->creator->name]) : '' }}
                            {{ $c->withdrawn_on ? '· '.__('reason: :r', ['r' => $c->withdraw_reason]) : '' }}
                        </div>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        @if ($c->document)
                            <flux:button size="xs" icon="document-text" :href="route('files.show', $c->document)" target="_blank">{{ __('Scanned form') }}</flux:button>
                        @elseif ($canRecord && $c->method !== \App\Enums\ConsentMethod::Verbal)
                            <flux:badge size="sm" color="amber">{{ __('Form not scanned') }}</flux:badge>
                            <flux:button size="xs" variant="ghost" wire:click="askScan({{ $c->id }})">{{ __('Add scan') }}</flux:button>
                        @endif
                        @if ($canRecord && ! $c->withdrawn_on)
                            <flux:button size="xs" variant="ghost" wire:click="askWithdraw({{ $c->id }})">{{ __('Withdraw') }}</flux:button>
                        @endif
                    </div>
                </div>
                @if ($scanningId === $c->id)
                    <form wire:submit="saveScan" class="flex flex-wrap items-end gap-2">
                        <flux:input type="file" wire:model="laterScan" size="sm" accept="image/jpeg,image/png,image/webp,application/pdf" />
                        <flux:button type="submit" size="sm" variant="primary">{{ __('Upload') }}</flux:button>
                        <flux:button size="sm" variant="ghost" wire:click="$set('scanningId', null)">{{ __('Cancel') }}</flux:button>
                        <div class="w-full"><flux:error name="laterScan" /></div>
                    </form>
                @endif
                @if ($withdrawingId === $c->id)
                    <form wire:submit="withdraw" class="flex flex-wrap items-end gap-2">
                        <flux:input wire:model="withdrawReason" size="sm" :label="__('Why withdrawn?')" class="min-w-64" />
                        <flux:input type="date" wire:model="withdrawOn" size="sm" :label="__('On')" />
                        <flux:button type="submit" size="sm" variant="danger">{{ __('Withdraw') }}</flux:button>
                        <flux:button size="sm" variant="ghost" wire:click="$set('withdrawingId', null)">{{ __('Keep') }}</flux:button>
                        <div class="w-full"><flux:error name="withdrawReason" /></div>
                    </form>
                @endif
            </div>
        @empty
            <flux:text class="py-2">{{ __('No consents recorded.') }}</flux:text>
        @endforelse
    </div>
</div>
