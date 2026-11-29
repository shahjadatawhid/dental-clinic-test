<?php

use App\Actions\Clinical\TreatmentPlans;
use App\Enums\PlanItemStatus;
use App\Enums\TreatmentPlanStatus;
use App\Models\Patient;
use App\Models\Procedure;
use App\Models\TreatmentPlan;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

/*
 * A patient's treatment plans (M05-11): propose items with an estimate, record the
 * patient's decision, follow progress. Shown on the profile; doctors write, others with
 * visits.view read.
 */
new class extends Component {
    public Patient $patient;

    public bool $creating = false;

    public array $plan = ['title' => '', 'notes' => ''];

    /** Which plan the item form is open on. */
    public ?int $addingTo = null;

    public array $item = ['procedure_id' => '', 'tooth_number' => '', 'surface' => '', 'estimated_price' => '', 'notes' => ''];

    /** A pending decision: ['kind' => accept|reject|cancel|cancelItem, 'id' => int]. */
    public ?array $acting = null;

    public string $note = '';

    public ?string $flash = null;

    public function mount(Patient $patient): void
    {
        Gate::authorize('visits.view');
        $this->patient = $patient;
    }

    public function startPlan(): void
    {
        Gate::authorize('visits.create');
        $this->creating = true;
        $this->plan = ['title' => '', 'notes' => ''];
        $this->resetErrorBag();
    }

    public function createPlan(TreatmentPlans $plans): void
    {
        $this->run(function () use ($plans) {
            $p = $plans->create($this->patient, $this->plan);
            $this->creating = false;
            $this->addingTo = $p->id;
            $this->flash = __('Plan created — now add its items.');
        }, 'plan');
    }

    public function openItem(int $planId): void
    {
        $this->addingTo = $planId;
        $this->item = ['procedure_id' => '', 'tooth_number' => '', 'surface' => '', 'estimated_price' => '', 'notes' => ''];
        $this->resetErrorBag();
    }

    /** Picking a procedure fills in its catalog price as the starting estimate. */
    public function updatedItemProcedureId(mixed $id): void
    {
        $procedure = Procedure::find((int) $id);
        $this->item['estimated_price'] = $procedure ? $procedure->priceOn(today()) : '';
    }

    public function addItem(TreatmentPlans $plans): void
    {
        $this->run(function () use ($plans) {
            $plans->addItem($this->planById($this->addingTo), $this->item);
            $this->openItem((int) $this->addingTo);
        }, 'item');
    }

    public function removeItem(int $itemId, TreatmentPlans $plans): void
    {
        $this->run(fn () => $plans->removeItem($this->itemById($itemId)), 'item');
    }

    public function ask(string $kind, int $id): void
    {
        abort_unless(in_array($kind, ['accept', 'reject', 'cancel', 'cancelItem'], true), 404);
        $this->acting = ['kind' => $kind, 'id' => $id];
        $this->note = '';
        $this->resetErrorBag();
    }

    public function confirm(TreatmentPlans $plans): void
    {
        if ($this->acting === null) {
            return;
        }
        ['kind' => $kind, 'id' => $id] = $this->acting;
        $this->run(function () use ($plans, $kind, $id) {
            match ($kind) {
                'accept' => $plans->accept($this->planById($id), $this->note),
                'reject' => $plans->reject($this->planById($id), $this->note),
                'cancel' => $plans->cancel($this->planById($id), $this->note),
                'cancelItem' => $plans->cancelItem($this->itemById($id), $this->note),
            };
            $this->flash = match ($kind) {
                'accept' => __('Plan accepted.'),
                'reject' => __('Plan marked as rejected.'),
                'cancel' => __('Plan cancelled.'),
                default => __('Item cancelled.'),
            };
            $this->acting = null;
        }, 'note');
    }

    private function run(callable $action, string $errorKey): void
    {
        $this->resetErrorBag();
        $this->flash = null;
        try {
            $action();
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $key = match ($errorKey) {
                    'plan' => "plan.{$field}",
                    'item' => in_array($field, ['plan'], true) ? 'item.plan' : "item.{$field}",
                    default => 'note',
                };
                $this->addError($key, $messages[0]);
            }
        }
    }

    private function planById(?int $id): TreatmentPlan
    {
        return $this->patient->treatmentPlans()->findOrFail($id);
    }

    private function itemById(int $id): \App\Models\TreatmentPlanItem
    {
        return \App\Models\TreatmentPlanItem::query()
            ->whereHas('plan', fn ($q) => $q->where('patient_id', $this->patient->id))
            ->findOrFail($id);
    }

    public function with(): array
    {
        $plans = $this->patient->treatmentPlans()
            ->with(['items.procedure:id,name', 'items.treatment.visit:id,visit_date', 'doctor.staff:id,full_name', 'decider:id,name'])
            ->latest('id')->get()
            ->sortBy(fn (TreatmentPlan $p) => $p->status->isOpen() ? 0 : 1)->values();
        $user = auth()->user();

        return [
            'plans' => $plans,
            'mayChange' => $plans->mapWithKeys(fn (TreatmentPlan $p) => [$p->id => $user !== null && TreatmentPlans::mayChange($user, $p)])->all(),
            'canCreate' => Gate::allows('visits.create') && $this->patient->merged_into_id === null,
            'procedures' => $this->addingTo ? Procedure::query()->active()->orderBy('name')->get(['id', 'name']) : collect(),
        ];
    }
}; ?>

<div class="flex flex-col gap-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <flux:heading size="lg">{{ __('Treatment plans') }}</flux:heading>
        @if ($canCreate && ! $creating)
            <flux:button size="sm" icon="plus" wire:click="startPlan">{{ __('New plan') }}</flux:button>
        @endif
    </div>

    @if ($flash)
        <flux:callout variant="success" icon="check-circle" :heading="$flash" />
    @endif

    @if ($creating)
        <flux:card>
            <form wire:submit="createPlan" class="flex flex-col gap-3">
                <flux:input wire:model="plan.title" :label="__('Title')" :placeholder="__('e.g. Upper right RCT and crown')" />
                <flux:textarea wire:model="plan.notes" :label="__('Notes')" rows="2" />
                <div class="flex gap-2">
                    <flux:button type="submit" variant="primary" size="sm">{{ __('Create plan') }}</flux:button>
                    <flux:button size="sm" variant="ghost" wire:click="$set('creating', false)">{{ __('Cancel') }}</flux:button>
                </div>
            </form>
        </flux:card>
    @endif

    @forelse ($plans as $p)
        @php
            $progress = $p->progress();
            $can = $mayChange[$p->id] && $p->status->isOpen();
        @endphp
        <flux:card wire:key="plan-{{ $p->id }}" class="flex flex-col gap-3">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <flux:heading>{{ $p->title }}
                        <flux:badge size="sm" :color="$p->status->color()">{{ $p->status->label() }}</flux:badge>
                    </flux:heading>
                    <flux:text class="text-xs">
                        {{ $p->doctor->staff->full_name ?? '' }} · {{ $p->created_at->format('j M Y') }}
                        {{ $p->decided_at ? '· '.$p->status->label().' '.$p->decided_at->format('j M Y').($p->decision_note ? ' ('.$p->decision_note.')' : '') : '' }}
                        {{ $p->cancel_reason ? '· '.__('Cancelled: :reason', ['reason' => $p->cancel_reason]) : '' }}
                    </flux:text>
                    @if ($p->notes)
                        <flux:text class="mt-1">{{ $p->notes }}</flux:text>
                    @endif
                </div>
                <div class="text-end">
                    <div class="text-lg font-semibold">{{ \App\Support\Money::format($p->estimated_total) }}</div>
                    <flux:text class="text-xs">{{ __('estimate') }}</flux:text>
                </div>
            </div>

            @if ($p->status->isAgreed() || $p->status === \App\Enums\TreatmentPlanStatus::Done)
                <div>
                    <div class="h-2 overflow-hidden rounded bg-zinc-200 dark:bg-zinc-700">
                        <div class="h-2 bg-green-500" style="width: {{ $progress['percent'] }}%"></div>
                    </div>
                    <flux:text class="mt-1 text-xs">
                        {{ __(':done of :total done (:percent%) · :amount of the estimate', ['done' => $progress['done'], 'total' => $progress['total'], 'percent' => $progress['percent'], 'amount' => \App\Support\Money::format($progress['done_amount'])]) }}
                    </flux:text>
                </div>
            @endif

            <div class="flex flex-col divide-y divide-zinc-100 text-sm dark:divide-zinc-800">
                @forelse ($p->items as $it)
                    <div wire:key="pi-{{ $it->id }}" @class(['flex flex-wrap items-center justify-between gap-2 py-1.5', 'text-zinc-400' => $it->status === \App\Enums\PlanItemStatus::Cancelled])>
                        <span>
                            <span class="me-1 font-mono text-xs text-zinc-500">{{ $it->sequence }}.</span>
                            <span @class(['line-through' => $it->status === \App\Enums\PlanItemStatus::Cancelled])>{{ $it->describe() }}</span>
                            {{ $it->notes ? '· '.$it->notes : '' }}
                            {{ $it->cancel_reason ? '· '.__('cancelled: :reason', ['reason' => $it->cancel_reason]) : '' }}
                            @if ($it->treatment)
                                · <flux:link :href="route('visits.show', $it->treatment->visit_id)" wire:navigate>{{ __('done :date', ['date' => $it->treatment->visit->visit_date->format('j M Y')]) }}</flux:link>
                            @endif
                        </span>
                        <span class="flex items-center gap-2">
                            <span class="tabular-nums">{{ \App\Support\Money::format($it->estimated_price) }}</span>
                            <flux:badge size="sm" :color="$it->status->color()">{{ $it->status->label() }}</flux:badge>
                            @if ($can && $p->status === \App\Enums\TreatmentPlanStatus::Proposed)
                                <flux:button size="xs" variant="ghost" icon="x-mark" wire:click="removeItem({{ $it->id }})" :aria-label="__('Remove')" />
                            @elseif ($can && $it->status === \App\Enums\PlanItemStatus::Planned)
                                <flux:button size="xs" variant="ghost" wire:click="ask('cancelItem', {{ $it->id }})">{{ __('Cancel item') }}</flux:button>
                            @endif
                        </span>
                    </div>
                @empty
                    <div class="py-1.5 text-zinc-500">{{ __('No items yet.') }}</div>
                @endforelse
            </div>

            @if ($can && $addingTo === $p->id)
                <form wire:submit="addItem" class="grid gap-3 border-t border-zinc-200 pt-3 sm:grid-cols-6 dark:border-zinc-700">
                    <div class="sm:col-span-2">
                        <flux:select wire:model.live="item.procedure_id" size="sm" :label="__('Procedure')" :placeholder="__('Choose…')">
                            @foreach ($procedures as $pr)
                                <flux:select.option :value="$pr->id">{{ $pr->name }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>
                    <flux:input wire:model="item.tooth_number" size="sm" :label="__('Tooth')" maxlength="2" />
                    <flux:input wire:model="item.surface" size="sm" :label="__('Surface')" maxlength="9" />
                    <flux:input wire:model="item.estimated_price" size="sm" :label="__('Estimate (৳)')" />
                    <div class="flex items-end"><flux:button type="submit" size="sm" variant="primary" icon="plus">{{ __('Add') }}</flux:button></div>
                    <div class="sm:col-span-6">
                        <flux:input wire:model="item.notes" size="sm" :placeholder="__('Note (optional)')" />
                        @foreach (['plan', 'procedure_id', 'tooth_number', 'surface', 'estimated_price', 'notes'] as $f)
                            <flux:error :name="'item.'.$f" />
                        @endforeach
                    </div>
                </form>
            @endif

            @if ($acting && (($acting['kind'] !== 'cancelItem' && $acting['id'] === $p->id) || ($acting['kind'] === 'cancelItem' && $p->items->contains('id', $acting['id']))))
                <form wire:submit="confirm" class="flex flex-wrap items-end gap-2 border-t border-zinc-200 pt-3 dark:border-zinc-700">
                    <flux:input wire:model="note" size="sm" class="min-w-64"
                        :label="match ($acting['kind']) { 'accept' => __('Who agreed? (optional, e.g. mother, by phone)'), 'reject' => __('Why did the patient decline?'), 'cancel' => __('Why cancel the plan?'), default => __('Why is this item no longer needed?') }" />
                    <flux:button type="submit" size="sm" :variant="$acting['kind'] === 'accept' ? 'primary' : 'danger'">{{ __('Confirm') }}</flux:button>
                    <flux:button size="sm" variant="ghost" wire:click="$set('acting', null)">{{ __('Back') }}</flux:button>
                    <div class="w-full"><flux:error name="note" /></div>
                </form>
            @elseif ($can)
                <div class="flex flex-wrap gap-2 border-t border-zinc-200 pt-3 dark:border-zinc-700">
                    @if ($addingTo !== $p->id)
                        <flux:button size="sm" icon="plus" wire:click="openItem({{ $p->id }})">{{ __('Add item') }}</flux:button>
                    @endif
                    @if ($p->status === \App\Enums\TreatmentPlanStatus::Proposed)
                        <flux:button size="sm" variant="primary" wire:click="ask('accept', {{ $p->id }})">{{ __('Patient accepted') }}</flux:button>
                        <flux:button size="sm" wire:click="ask('reject', {{ $p->id }})">{{ __('Patient declined') }}</flux:button>
                    @endif
                    <flux:button size="sm" variant="ghost" wire:click="ask('cancel', {{ $p->id }})">{{ __('Cancel plan') }}</flux:button>
                </div>
                <flux:error name="item.plan" />
            @endif
        </flux:card>
    @empty
        @unless ($creating)
            <flux:text>{{ __('No treatment plans yet.') }}</flux:text>
        @endunless
    @endforelse
</div>
