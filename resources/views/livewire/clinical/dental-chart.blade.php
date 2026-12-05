<?php

use App\Actions\Clinical\DentalChart;
use App\Enums\ToothCondition;
use App\Models\Patient;
use App\Models\Visit;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

/*
 * The dental chart (FDI): every tooth coloured by its latest finding. Click a tooth to see
 * its history and, with visits.create, record a new finding (during a visit if one is
 * given). Permanent and milk teeth; the default view follows the patient's age.
 */
new class extends Component {
    public Patient $patient;

    public ?int $visitId = null;

    /** Smaller teeth, for the visit workspace's side column. */
    public bool $compact = false;

    public string $dentition = 'adult'; // adult | child | both

    public ?string $selected = null;

    public array $form = ['condition' => 'caries', 'surfaces' => '', 'notes' => ''];

    public ?int $voidingId = null;

    public string $voidReason = '';

    /** Upper and lower jaw as the dentist faces the patient: patient's right on the left. */
    public const ADULT = [['18', '17', '16', '15', '14', '13', '12', '11', '21', '22', '23', '24', '25', '26', '27', '28'],
        ['48', '47', '46', '45', '44', '43', '42', '41', '31', '32', '33', '34', '35', '36', '37', '38']];

    public const CHILD = [['55', '54', '53', '52', '51', '61', '62', '63', '64', '65'],
        ['85', '84', '83', '82', '81', '71', '72', '73', '74', '75']];

    public function mount(Patient $patient, ?int $visitId = null, bool $compact = false): void
    {
        Gate::authorize('visits.view');
        $this->patient = $patient;
        $this->visitId = $visitId;
        $this->compact = $compact;
        $age = $patient->age();
        $this->dentition = $age === null || $age >= 13 ? 'adult' : ($age < 6 ? 'child' : 'both');
    }

    public function select(string $tooth): void
    {
        $this->selected = $tooth;
        $this->voidingId = null;
        $this->resetErrorBag();
        $this->modal('tooth')->show();
        $this->dispatch('tooth-selected', tooth: $tooth); // the visit screen fills its treatment form
    }

    public function record(DentalChart $chart): void
    {
        Gate::authorize('visits.create');
        $this->resetErrorBag();
        $visit = $this->visitId ? Visit::where('patient_id', $this->patient->id)->find($this->visitId) : null;

        try {
            $chart->record($this->patient, [...$this->form, 'tooth_number' => $this->selected], $visit);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError("form.{$field}", $messages[0]);
            }

            return;
        }
        $this->form['surfaces'] = '';
        $this->form['notes'] = '';
    }

    public function askVoid(int $id): void
    {
        Gate::authorize('visits.create');
        $this->voidingId = $id;
        $this->voidReason = '';
    }

    public function void(DentalChart $chart): void
    {
        Gate::authorize('visits.create');
        $this->resetErrorBag();
        try {
            $chart->void($this->patient->toothRecords()->findOrFail($this->voidingId), $this->voidReason);
        } catch (ValidationException $e) {
            $this->addError('voidReason', collect($e->errors())->flatten()->first());

            return;
        }
        $this->voidingId = null;
    }

    public function with(DentalChart $chart): array
    {
        return [
            'current' => $chart->current($this->patient),
            'story' => $this->selected ? $chart->story($this->patient, $this->selected) : collect(),
            'treated' => $chart->treatedTeeth($this->patient),
            'conditions' => ToothCondition::cases(),
            'canWrite' => Gate::allows('visits.create') && $this->patient->merged_into_id === null,
            'rows' => match ($this->dentition) {
                'child' => self::CHILD,
                'both' => [self::ADULT[0], self::CHILD[0], self::CHILD[1], self::ADULT[1]],
                default => self::ADULT,
            },
        ];
    }
}; ?>

<div class="flex flex-col gap-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <flux:heading :size="$compact ? 'base' : 'lg'">{{ __('Dental chart') }}</flux:heading>
        <flux:radio.group wire:model.live="dentition" variant="segmented" size="sm">
            <flux:radio value="adult" :label="__('Permanent')" />
            <flux:radio value="child" :label="__('Milk teeth')" />
            <flux:radio value="both" :label="__('Both')" />
        </flux:radio.group>
    </div>

    <div class="overflow-x-auto">
        <div @class(['mx-auto flex w-max flex-col rounded-lg border border-zinc-200 dark:border-zinc-700', 'gap-1 p-3' => ! $compact, 'gap-0.5 p-2' => $compact])>
            @foreach ($rows as $r => $teeth)
                @if ($r === intdiv(count($rows), 2))
                    <div class="my-1 border-t-2 border-dashed border-zinc-300 dark:border-zinc-600"></div>
                @endif
                <div @class(['flex justify-center', 'gap-1' => ! $compact, 'gap-0.5' => $compact])>
                    @foreach ($teeth as $i => $t)
                        @php
                            $finding = $current[$t] ?? null;
                            $cond = $finding?->condition ?? \App\Enums\ToothCondition::Healthy;
                            $midline = $i === intdiv(count($teeth), 2);
                        @endphp
                        <button type="button" wire:key="tooth-{{ $t }}" wire:click="select('{{ $t }}')"
                            title="{{ $t }}{{ $finding ? ' — '.$cond->label().($finding->surfaces ? ' '.$finding->surfaces : '') : '' }}"
                            @class(['relative flex flex-col items-center justify-between rounded-md border-2 py-0.5 leading-none', $cond->classes(),
                                'h-12 w-10 text-[10px]' => ! $compact, 'h-10 w-7 text-[9px]' => $compact,
                                'ms-3' => $midline && ! $compact, 'ms-1.5' => $midline && $compact, 'ring-2 ring-indigo-500 ring-offset-1' => $selected === $t])>
                            @if (in_array($t, $treated, true))
                                <span class="absolute -end-1 -top-1 size-2 rounded-full bg-indigo-500" title="{{ __('Treated here') }}"></span>
                            @endif
                            <span class="font-mono text-zinc-500">{{ $t }}</span>
                            <span @class(['font-bold', 'text-xs' => ! $compact, 'text-[10px]' => $compact])>{{ $cond->mark() }}</span>
                            <span>{{ $finding?->surfaces }}</span>
                        </button>
                    @endforeach
                </div>
            @endforeach
        </div>
    </div>

    <div @class(['flex flex-wrap text-xs', 'gap-2' => ! $compact, 'gap-1 text-[10px]' => $compact])>
        @foreach ($conditions as $c)
            @if ($c !== \App\Enums\ToothCondition::Healthy)
                <span @class(['rounded border px-1.5 py-0.5', $c->classes()])><b>{{ $c->mark() }}</b> {{ $c->label() }}</span>
            @endif
        @endforeach
        <span class="flex items-center gap-1 px-1.5 py-0.5"><span class="size-2 rounded-full bg-indigo-500"></span> {{ __('Treated here') }}</span>
    </div>

    <flux:modal name="tooth" class="w-full max-w-2xl">
        @if ($selected)
        <div class="flex flex-col gap-3">
            <flux:heading size="lg">{{ __('Tooth :t', ['t' => $selected]) }}
                @if (\App\Support\Tooth::isMilkTooth($selected))
                    <flux:badge size="sm">{{ __('milk tooth') }}</flux:badge>
                @endif
                @if (isset($current[$selected]))
                    <flux:badge size="sm">{{ __('now: :c', ['c' => $current[$selected]->condition->label()]) }}</flux:badge>
                @endif
            </flux:heading>

            <div class="flex max-h-80 flex-col divide-y divide-zinc-100 overflow-y-auto text-sm dark:divide-zinc-800">
                @forelse ($story as $i => $e)
                    <div @class(['flex flex-wrap items-start justify-between gap-2 py-1.5', 'text-zinc-400' => $e['removed'] !== null]) wire:key="ts{{ $e['kind'] }}{{ $e['record']?->id ?? $i }}">
                        <span>
                            <span class="text-xs text-zinc-500">{{ $e['date']->format('j M Y') }}</span>
                            <flux:badge size="sm" :color="$e['kind'] === 'finding' ? 'amber' : 'indigo'">{{ $e['kind'] === 'finding' ? __('Finding') : __('Treatment') }}</flux:badge>
                            <span @class(['font-medium', 'line-through' => $e['removed'] !== null])>{{ $e['title'] }}</span>
                            {{ $e['by'] ? '· '.$e['by'] : '' }}
                            {{ $e['detail'] ? '· '.$e['detail'] : '' }}
                            {{ $e['removed'] !== null ? '· '.__('removed: :reason', ['reason' => $e['removed']]) : '' }}
                            @if ($e['visit_id'])
                                · <flux:link :href="route('visits.show', $e['visit_id'])" wire:navigate>{{ __('visit') }}</flux:link>
                            @endif
                        </span>
                        @if ($canWrite && $e['record'] && $e['removed'] === null)
                            <flux:button size="xs" variant="ghost" wire:click="askVoid({{ $e['record']->id }})">{{ __('Remove') }}</flux:button>
                        @endif
                    </div>
                    @if ($e['record'] && $voidingId === $e['record']->id)
                        <form wire:submit="void" class="flex flex-wrap items-end gap-2 py-2" wire:key="tv{{ $e['record']->id }}">
                            <flux:input wire:model="voidReason" size="sm" :label="__('Why remove it?')" class="min-w-56" />
                            <flux:button type="submit" size="sm" variant="danger">{{ __('Remove') }}</flux:button>
                            <flux:error name="voidReason" />
                        </form>
                    @endif
                @empty
                    <div class="py-1.5 text-zinc-500">{{ __('Nothing recorded for this tooth.') }}</div>
                @endforelse
            </div>

            @if ($canWrite)
                <form wire:submit="record" class="grid gap-3 border-t border-zinc-200 pt-3 sm:grid-cols-4 dark:border-zinc-700">
                    <flux:select wire:model.live="form.condition" size="sm" :label="__('Finding')">
                        @foreach ($conditions as $c)
                            <flux:select.option :value="$c->value">{{ $c->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:input wire:model="form.surfaces" size="sm" :label="__('Surfaces')" placeholder="MO" maxlength="9" />
                    <flux:input wire:model="form.notes" size="sm" :label="__('Note')" />
                    <div class="flex items-end"><flux:button type="submit" size="sm" variant="primary" icon="plus">{{ __('Record') }}</flux:button></div>
                    <div class="sm:col-span-4">
                        @foreach (['tooth_number', 'condition', 'surfaces', 'notes'] as $f)
                            <flux:error :name="'form.'.$f" />
                        @endforeach
                    </div>
                </form>
            @endif
        </div>
        @endif
    </flux:modal>
</div>
