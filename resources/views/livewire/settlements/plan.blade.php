<?php

use App\Actions\Settlements\SavePlan;
use App\Models\Doctor;
use App\Models\Procedure;
use App\Models\SettlementPlan;
use App\Settlements\Presets;
use App\Support\Money;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/* One doctor's settlement plan (M10-02): set or change it from a date, starting from a
   preset if wanted; earlier versions are listed below. */
new #[Title('Settlement plan')] class extends Component {
    #[Locked]
    public int $doctorId;

    /** @var array<string, mixed> */
    public array $form = [];

    public string $notice = '';

    public function mount(Doctor $doctor): void
    {
        Gate::authorize('settlements.view');
        $this->doctorId = $doctor->id;
        $latest = SettlementPlan::query()->where('doctor_id', $doctor->id)->orderByDesc('effective_from')->with('rules')->first();
        $this->form = $latest !== null ? $this->fromPlan($latest) : [...Presets::all()['half_after_costs']['form'], 'preset' => 'half_after_costs'];
        $this->form['effective_from'] = today()->toDateString();
        $this->form['notes'] = '';
    }

    /** @return array<string, mixed> */
    private function fromPlan(SettlementPlan $p): array
    {
        $default = $p->rules->first(fn ($r) => $r->type === 'percent' && $r->category === null && $r->procedure_id === null);
        $salary = $p->rules->firstWhere('type', 'per_period');

        return [
            'preset' => $p->preset,
            'basis' => $p->basis,
            'scope' => $p->scope,
            'scope_categories' => $p->scope_categories ?? [],
            'lab_cost' => $p->lab_cost, 'materials' => $p->materials, 'payment_charges' => $p->payment_charges, 'shared_costs' => $p->shared_costs,
            'percent' => $default !== null ? rtrim(rtrim((string) $default->rate, '0'), '.') : null,
            'overrides' => $p->rules->filter(fn ($r) => $r->type === 'percent' && ($r->category !== null || $r->procedure_id !== null))
                ->map(fn ($r) => ['category' => (string) $r->category, 'procedure_id' => (string) $r->procedure_id, 'rate' => rtrim(rtrim((string) $r->rate, '0'), '.')])->values()->all(),
            'per_visit' => $p->rules->firstWhere('type', 'per_visit')?->amount,
            'per_procedure' => $p->rules->where('type', 'per_procedure')->map(fn ($r) => ['procedure_id' => (string) $r->procedure_id, 'amount' => (string) $r->amount])->values()->all(),
            'salary' => $salary?->amount,
            'salary_per' => $salary->per ?? 'month',
            'minimum_amount' => $p->minimum_amount,
            'minimum_per' => $p->minimum_per ?? 'month',
        ];
    }

    public function applyPreset(string $key): void
    {
        $preset = Presets::all()[$key] ?? null;
        if ($preset === null) {
            return;
        }
        $this->form = [...$preset['form'], 'preset' => $key, 'effective_from' => $this->form['effective_from'], 'notes' => $this->form['notes'] ?? ''];
        $this->resetErrorBag();
    }

    public function addOverride(): void
    {
        $this->form['overrides'][] = ['category' => '', 'procedure_id' => '', 'rate' => ''];
    }

    public function addPerProcedure(): void
    {
        $this->form['per_procedure'][] = ['procedure_id' => '', 'amount' => ''];
    }

    public function removeRow(string $list, int $i): void
    {
        unset($this->form[$list][$i]);
        $this->form[$list] = array_values($this->form[$list]);
    }

    public function save(SavePlan $save): void
    {
        $this->resetErrorBag();
        try {
            $plan = $save->handle(Doctor::query()->findOrFail($this->doctorId), $this->form);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError('form.'.$field, $messages[0]);
            }

            return;
        }
        $this->notice = __('Plan saved, in force from :date.', ['date' => $plan->effective_from->format('j M Y')]);
    }

    public function with(): array
    {
        $doctor = Doctor::query()->with('staff')->findOrFail($this->doctorId);

        return [
            'doctor' => $doctor,
            'versions' => SettlementPlan::query()->where('doctor_id', $doctor->id)->with('rules')->orderByDesc('effective_from')->get(),
            'presets' => Presets::all(),
            'categories' => SettlementPlan::categories(),
            'procedures' => Procedure::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'code']),
            'canChange' => Gate::allows('settlements.create'),
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <flux:heading size="xl" level="1">{{ __('Settlement plan — :name', ['name' => $doctor->name]) }}</flux:heading>
            <flux:subheading>{{ __('A change applies from the date you choose. Earlier periods keep the rules they had.') }}</flux:subheading>
        </div>
        <flux:button size="sm" variant="ghost" icon="arrow-left" :href="route('settlements.plans')" wire:navigate>{{ __('All plans') }}</flux:button>
    </div>

    @if ($notice !== '')
        <flux:callout variant="success" icon="check-circle" :heading="$notice" />
    @endif

    @if ($canChange)
        <form wire:submit="save" class="flex flex-col gap-5">
            {{-- Start from a preset --}}
            <flux:card class="flex flex-col gap-3">
                <flux:heading size="lg">{{ __('Start from') }}</flux:heading>
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($presets as $key => $p)
                        <button type="button" wire:click="applyPreset('{{ $key }}')" @class(['rounded-lg border p-3 text-left text-sm transition hover:border-zinc-400', 'border-blue-500 ring-1 ring-blue-500' => ($form['preset'] ?? null) === $key, 'border-zinc-200 dark:border-zinc-700' => ($form['preset'] ?? null) !== $key])>
                            <div class="font-medium">{{ $p['label'] }}</div>
                            <div class="text-zinc-500">{{ $p['description'] }}</div>
                        </button>
                    @endforeach
                </div>
                <flux:text class="text-sm">{{ __('A preset only fills in the form below; change anything you like.') }}</flux:text>
            </flux:card>

            {{-- 1. Income --}}
            <flux:card class="flex flex-col gap-4">
                <flux:heading size="lg">{{ __('1. Which income counts') }}</flux:heading>
                <flux:radio.group wire:model="form.basis" :label="__('Count')">
                    @foreach (SettlementPlan::BASES as $value => $label)
                        <flux:radio :value="$value" :label="__($label)" />
                    @endforeach
                </flux:radio.group>
                <flux:radio.group wire:model.live="form.scope" :label="__('Procedures')">
                    @foreach (SettlementPlan::SCOPES as $value => $label)
                        <flux:radio :value="$value" :label="__($label)" />
                    @endforeach
                </flux:radio.group>
                @if (($form['scope'] ?? 'all') !== 'all')
                    <div class="grid gap-2 sm:grid-cols-3">
                        @foreach ($categories as $value => $label)
                            <flux:checkbox wire:model="form.scope_categories" :value="$value" :label="$label" />
                        @endforeach
                    </div>
                    <flux:error name="form.scope_categories" />
                @endif
                <flux:text class="text-sm text-zinc-500">{{ __('Only procedures marked "Counts for doctor share" in the procedure list are counted. Old dues and history from before go-live never count.') }}</flux:text>
            </flux:card>

            {{-- 2. Deductions --}}
            <flux:card class="flex flex-col gap-4">
                <flux:heading size="lg">{{ __('2. Costs, and who bears them') }}</flux:heading>
                <div class="grid gap-4 sm:grid-cols-2">
                    @foreach (SettlementPlan::DEDUCTIONS as $key => $label)
                        <flux:select wire:model="form.{{ $key }}" :label="__($label)">
                            @foreach (SettlementPlan::BEARERS as $value => $bearer)
                                <flux:select.option :value="$value">{{ __($bearer) }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    @endforeach
                </div>
                <flux:text class="text-sm text-zinc-500">
                    {{ __('Payment charges and shared clinic costs are set on') }}
                    <flux:link :href="route('settlements.settings')" wire:navigate>{{ __('Settlement settings') }}</flux:link>.
                </flux:text>
            </flux:card>

            {{-- 3. Share --}}
            <flux:card class="flex flex-col gap-4">
                <flux:heading size="lg">{{ __('3. What the doctor gets') }}</flux:heading>
                <div class="flex items-end gap-2">
                    <flux:input type="number" step="0.01" min="0" max="100" wire:model="form.percent" :label="__('Percentage of the income left')" class="max-w-40" />
                    <span class="pb-2 text-sm text-zinc-500">%</span>
                </div>
                <flux:error name="form.percent" />

                <div class="flex flex-col gap-2">
                    <flux:text class="text-sm font-medium">{{ __('Different percentage for some work') }}</flux:text>
                    @foreach ($form['overrides'] ?? [] as $i => $o)
                        <div class="flex flex-wrap items-end gap-2" wire:key="ov-{{ $i }}">
                            <flux:select size="sm" wire:model="form.overrides.{{ $i }}.category" class="max-w-48" :aria-label="__('Category')">
                                <flux:select.option value="">{{ __('— or a procedure —') }}</flux:select.option>
                                @foreach ($categories as $value => $label)
                                    <flux:select.option :value="$value">{{ $label }}</flux:select.option>
                                @endforeach
                            </flux:select>
                            <flux:select size="sm" wire:model="form.overrides.{{ $i }}.procedure_id" class="max-w-56" :aria-label="__('Procedure')">
                                <flux:select.option value="">{{ __('— or a category —') }}</flux:select.option>
                                @foreach ($procedures as $proc)
                                    <flux:select.option :value="$proc->id">{{ $proc->name }}</flux:select.option>
                                @endforeach
                            </flux:select>
                            <flux:input size="sm" type="number" step="0.01" wire:model="form.overrides.{{ $i }}.rate" class="max-w-24" :aria-label="__('Percentage')" />
                            <span class="text-sm text-zinc-500">%</span>
                            <flux:button size="sm" variant="ghost" icon="x-mark" wire:click="removeRow('overrides', {{ $i }})" :aria-label="__('Remove')" />
                        </div>
                    @endforeach
                    <div><flux:button size="sm" icon="plus" wire:click="addOverride">{{ __('Add an exception') }}</flux:button></div>
                    <flux:error name="form.overrides" />
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <flux:input wire:model="form.per_visit" :label="__('Fixed amount per visit (৳)')" :placeholder="__('optional')" />
                    <div class="flex items-end gap-2">
                        <flux:input wire:model="form.salary" :label="__('Salary / retainer (৳)')" :placeholder="__('optional')" />
                        <flux:select wire:model="form.salary_per" class="max-w-32" :aria-label="__('Per')">
                            <flux:select.option value="month">{{ __('a month') }}</flux:select.option>
                            <flux:select.option value="week">{{ __('a week') }}</flux:select.option>
                        </flux:select>
                    </div>
                </div>

                <div class="flex flex-col gap-2">
                    <flux:text class="text-sm font-medium">{{ __('Fixed amount per procedure') }}</flux:text>
                    @foreach ($form['per_procedure'] ?? [] as $i => $r)
                        <div class="flex flex-wrap items-end gap-2" wire:key="pp-{{ $i }}">
                            <flux:select size="sm" wire:model="form.per_procedure.{{ $i }}.procedure_id" class="max-w-64" :aria-label="__('Procedure')">
                                <flux:select.option value="">{{ __('Choose a procedure') }}</flux:select.option>
                                @foreach ($procedures as $proc)
                                    <flux:select.option :value="$proc->id">{{ $proc->name }}</flux:select.option>
                                @endforeach
                            </flux:select>
                            <flux:input size="sm" wire:model="form.per_procedure.{{ $i }}.amount" class="max-w-32" :placeholder="__('৳ amount')" :aria-label="__('Amount')" />
                            <flux:button size="sm" variant="ghost" icon="x-mark" wire:click="removeRow('per_procedure', {{ $i }})" :aria-label="__('Remove')" />
                        </div>
                    @endforeach
                    <div><flux:button size="sm" icon="plus" wire:click="addPerProcedure">{{ __('Add a procedure') }}</flux:button></div>
                </div>

                <div class="flex items-end gap-2">
                    <flux:input wire:model="form.minimum_amount" :label="__('At least (minimum guarantee, ৳)')" :placeholder="__('optional')" />
                    <flux:select wire:model="form.minimum_per" class="max-w-32" :aria-label="__('Per')">
                        <flux:select.option value="month">{{ __('a month') }}</flux:select.option>
                        <flux:select.option value="week">{{ __('a week') }}</flux:select.option>
                    </flux:select>
                </div>
                @foreach (['per_visit', 'salary', 'minimum_amount', 'per_procedure'] as $f)
                    <flux:error :name="'form.'.$f" />
                @endforeach
                @foreach ($errors->getMessages() as $key => $messages)
                    @if (str_starts_with($key, 'form.overrides.') || str_starts_with($key, 'form.per_procedure.'))
                        <flux:text class="text-sm text-red-600">{{ $messages[0] }}</flux:text>
                        @break
                    @endif
                @endforeach
            </flux:card>

            {{-- When --}}
            <flux:card class="flex flex-col gap-4">
                <div class="grid gap-4 sm:grid-cols-2">
                    <flux:input type="date" wire:model="form.effective_from" :label="__('In force from')" />
                    <flux:input wire:model="form.notes" :label="__('Notes')" :placeholder="__('e.g. as agreed on 1 Dec')" />
                </div>
                <flux:error name="form.effective_from" />
                <div><flux:button type="submit" variant="primary">{{ __('Save plan') }}</flux:button></div>
            </flux:card>
        </form>
    @endif

    <div class="flex flex-col gap-2">
        <flux:heading size="lg">{{ __('Versions') }}</flux:heading>
        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('From') }}</flux:table.column>
                <flux:table.column>{{ __('To') }}</flux:table.column>
                <flux:table.column>{{ __('Plan') }}</flux:table.column>
                <flux:table.column>{{ __('Counts') }}</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @forelse ($versions as $v)
                    <flux:table.row :key="'v'.$v->id">
                        <flux:table.cell>{{ $v->effective_from->format('j M Y') }}</flux:table.cell>
                        <flux:table.cell>{{ $v->effective_to?->format('j M Y') ?? __('until changed') }}</flux:table.cell>
                        <flux:table.cell class="text-sm">
                            @if ($v->preset)
                                <flux:badge size="sm">{{ $presets[$v->preset]['label'] ?? $v->preset }}</flux:badge>
                            @endif
                            {{ $v->summary() }}
                            @if ($v->notes)
                                <div class="text-xs text-zinc-500">{{ $v->notes }}</div>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell class="text-sm">{{ __(SettlementPlan::BASES[$v->basis]) }}</flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="4" class="text-center text-zinc-500">{{ __('No plan yet.') }}</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </div>
</div>
