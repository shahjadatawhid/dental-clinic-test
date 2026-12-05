<?php

use App\Actions\Lab\LabOrders;
use App\Actions\Patients\SearchPatients;
use App\Enums\LabWorkType;
use App\Models\Doctor;
use App\Models\Lab;
use App\Models\LabOrder;
use App\Models\Patient;
use App\Models\Visit;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/*
 * Write or change a lab order (M11-02). Opened with `open-lab-order`: from a visit
 * (patient, doctor and visit fixed; a treatment of the visit can be picked), or from the
 * Lab orders page (find the patient). Patients are found by name or code only — the lab
 * coordinator sees no more than that.
 */
new class extends Component {
    public ?int $orderId = null;

    public ?int $patientId = null;

    public ?int $visitId = null;

    public string $patientSearch = '';

    public array $form = [];

    #[On('open-lab-order')]
    public function open(?int $patientId = null, ?int $visitId = null, ?int $orderId = null, ?int $treatmentId = null): void
    {
        Gate::authorize('lab.create');
        $this->reset();
        $this->resetErrorBag();
        $order = $orderId ? LabOrder::findOrFail($orderId) : null;
        $visit = $visitId ? Visit::findOrFail($visitId) : $order?->visit;
        $this->orderId = $order?->id;
        $this->visitId = $visit?->id;
        $this->patientId = $order?->patient_id ?? $visit?->patient_id ?? $patientId;
        $this->form = [
            'lab_id' => (string) $order?->lab_id,
            'work_type' => $order?->work_type->value ?? 'crown',
            'doctor_id' => (string) ($order?->doctor_id ?? $visit?->doctor_id ?? ''),
            'treatment_id' => (string) ($treatmentId ?? $order?->treatment_id ?? ''),
            'tooth_numbers' => (string) ($order?->tooth_numbers ?? ($treatmentId ? \App\Models\Treatment::find($treatmentId)?->tooth_number : '')),
            'shade' => (string) $order?->shade,
            'due_on' => (string) $order?->due_on?->toDateString(),
            'instructions' => (string) $order?->instructions,
            'cost' => (string) $order?->cost,
        ];
        $this->modal('lab-order')->show();
    }

    public function pickPatient(int $id): void
    {
        $this->patientId = Patient::query()->active()->findOrFail($id)->id;
        $this->patientSearch = '';
    }

    public function save(LabOrders $orders): void
    {
        $this->resetErrorBag();
        if ($this->patientId === null) {
            $this->addError('patient', __('Find the patient first.'));

            return;
        }
        try {
            $order = $this->orderId
                ? $orders->update(LabOrder::findOrFail($this->orderId), $this->form)
                : $orders->create(Patient::findOrFail($this->patientId), $this->form, $this->visitId ? Visit::find($this->visitId) : null);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $f => $m) {
                $this->addError($f === 'status' ? 'patient' : "form.{$f}", $m[0]);
            }

            return;
        }
        $this->modal('lab-order')->close();
        $this->dispatch('lab-order-saved', orderNo: $order->order_no);
    }

    public function with(): array
    {
        $visit = $this->visitId ? Visit::with('treatments.procedure:id,name')->find($this->visitId) : null;

        return [
            'patient' => $this->patientId ? Patient::find($this->patientId, ['id', 'full_name', 'patient_code']) : null,
            'results' => mb_strlen(trim($this->patientSearch)) >= 2
                ? SearchPatients::query($this->patientSearch, byPhone: false)->limit(8)->get(['id', 'full_name', 'patient_code'])
                : collect(),
            'visit' => $visit,
            'labs' => Lab::query()->active()->orderBy('name')->get(['id', 'name']),
            'doctors' => Doctor::query()->with('staff:id,full_name')->get()->sortBy(fn ($d) => $d->staff->full_name ?? ''),
            'workTypes' => LabWorkType::cases(),
            'canCost' => Gate::allows('lab.view_cost'),
        ];
    }
}; ?>

<div>
    <flux:modal name="lab-order" class="w-full max-w-xl">
        @if ($form)
            <form wire:submit="save" class="flex flex-col gap-4">
                <flux:heading size="lg">{{ $orderId ? __('Change lab order') : __('Send work to a lab') }}</flux:heading>

                @if ($patient)
                    <div class="flex items-center justify-between rounded-md bg-zinc-50 px-3 py-2 text-sm dark:bg-zinc-800">
                        <span><span class="font-medium">{{ $patient->full_name }}</span> <span class="font-mono text-xs text-zinc-500">{{ $patient->patient_code }}</span>
                            {{ $visit ? '· '.__('visit of :date', ['date' => $visit->visit_date->format('j M')]) : '' }}</span>
                        @if (! $orderId && ! $visit)
                            <flux:button size="xs" variant="ghost" wire:click="$set('patientId', null)">{{ __('Change') }}</flux:button>
                        @endif
                    </div>
                @else
                    <flux:input wire:model.live.debounce.300ms="patientSearch" icon="magnifying-glass" :label="__('Patient')" :placeholder="__('Name or patient ID')" />
                    @foreach ($results as $p)
                        <button type="button" wire:key="lp{{ $p->id }}" wire:click="pickPatient({{ $p->id }})" class="rounded border border-zinc-200 px-3 py-1.5 text-start text-sm hover:bg-zinc-50 dark:border-zinc-700 dark:hover:bg-zinc-800">
                            {{ $p->full_name }} <span class="font-mono text-xs text-zinc-500">{{ $p->patient_code }}</span>
                        </button>
                    @endforeach
                @endif
                <flux:error name="patient" />

                <div class="grid gap-3 sm:grid-cols-2">
                    <flux:select wire:model="form.lab_id" :label="__('Lab')" :placeholder="__('Choose…')">
                        @foreach ($labs as $l)
                            <flux:select.option :value="$l->id">{{ $l->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:select wire:model="form.work_type" :label="__('Work')">
                        @foreach ($workTypes as $w)
                            <flux:select.option :value="$w->value">{{ $w->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    @unless ($visit)
                        <flux:select wire:model="form.doctor_id" :label="__('Doctor')" :placeholder="__('Choose…')">
                            @foreach ($doctors as $d)
                                <flux:select.option :value="$d->id">{{ $d->staff->full_name }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    @endunless
                    @if ($visit && $visit->treatments->isNotEmpty() && ! $orderId)
                        <flux:select wire:model="form.treatment_id" :label="__('For treatment')">
                            <flux:select.option value="">{{ __('None') }}</flux:select.option>
                            @foreach ($visit->treatments as $t)
                                <flux:select.option :value="$t->id">{{ $t->describe() }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    @endif
                    <flux:input wire:model="form.tooth_numbers" :label="__('Teeth')" placeholder="11, 21" />
                    <flux:input wire:model="form.shade" :label="__('Shade')" placeholder="A2" />
                    <flux:input type="date" wire:model="form.due_on" :label="__('Due back')" />
                    @if ($canCost)
                        <flux:input wire:model="form.cost" :label="__('Lab charge (৳)')" inputmode="decimal" :placeholder="__('optional')" />
                    @endif
                </div>
                <flux:textarea wire:model="form.instructions" rows="2" :label="__('Instructions for the lab')" />
                @foreach (['lab_id', 'work_type', 'doctor_id', 'treatment_id', 'tooth_numbers', 'shade', 'due_on', 'instructions', 'cost'] as $f)
                    <flux:error :name="'form.'.$f" />
                @endforeach
                <flux:button type="submit" variant="primary" class="self-start">{{ $orderId ? __('Save changes') : __('Create lab order') }}</flux:button>
            </form>
        @endif
    </flux:modal>
</div>
