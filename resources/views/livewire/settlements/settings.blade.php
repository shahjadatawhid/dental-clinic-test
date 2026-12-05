<?php

use App\Actions\Settlements\SettlementSetup;
use App\Models\SettlementSharedCost;
use App\Settings\Definitions;
use App\Support\Money;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/* Settlement settings (M10-01): the usual period, the first day of the week, payment
   charges, whether doctors see their statements, and clinic costs doctors share. */
new #[Title('Settlement settings')] class extends Component {
    /** @var array<string, mixed> setting key (dots as __) => value */
    public array $form = [];

    public ?int $editingId = null;

    /** @var array<string, mixed> */
    public array $cost = [];

    public string $notice = '';

    public function mount(): void
    {
        Gate::authorize('settlements.view');
        foreach (SettlementSetup::KEYS as $key) {
            $this->form[str_replace('.', '__', $key)] = setting($key);
        }
    }

    public function save(SettlementSetup $setup): void
    {
        $this->resetErrorBag();
        try {
            $setup->saveSettings(collect($this->form)->mapWithKeys(fn ($v, $f) => [str_replace('__', '.', $f) => $v])->all());
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError('form.'.$field, $messages[0]);
            }

            return;
        }
        $this->notice = __('Settings saved.');
    }

    public function newCost(): void
    {
        Gate::authorize('settlements.create');
        $this->editingId = null;
        $this->cost = ['name' => '', 'amount' => '', 'per' => 'week', 'split' => 'equal', 'is_active' => true, 'notes' => ''];
        $this->resetErrorBag();
        $this->modal('cost')->show();
    }

    public function editCost(int $id): void
    {
        Gate::authorize('settlements.create');
        $c = SettlementSharedCost::query()->findOrFail($id);
        $this->editingId = $c->id;
        $this->cost = ['name' => $c->name, 'amount' => (string) $c->amount, 'per' => $c->per, 'split' => $c->split, 'is_active' => $c->is_active, 'notes' => (string) $c->notes];
        $this->resetErrorBag();
        $this->modal('cost')->show();
    }

    public function saveCost(SettlementSetup $setup): void
    {
        $this->resetErrorBag();
        try {
            $c = $setup->saveSharedCost($this->editingId ? SettlementSharedCost::query()->findOrFail($this->editingId) : null, $this->cost);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError('cost.'.$field, $messages[0]);
            }

            return;
        }
        $this->modal('cost')->close();
        $this->notice = __(':name saved.', ['name' => $c->name]);
    }

    public function with(): array
    {
        return [
            'canChange' => Gate::allows('settlements.create'),
            'def' => fn (string $key) => Definitions::find($key),
            'costs' => SettlementSharedCost::query()->orderByDesc('is_active')->orderBy('name')->get(),
            'days' => [6 => __('Saturday'), 0 => __('Sunday'), 1 => __('Monday'), 2 => __('Tuesday'), 3 => __('Wednesday'), 4 => __('Thursday'), 5 => __('Friday')],
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('Settlement settings') }}</flux:heading>
        <flux:subheading>{{ __('Clinic-wide choices used by every doctor\'s settlement plan.') }}</flux:subheading>
    </div>

    @if ($notice !== '')
        <flux:callout variant="success" icon="check-circle" :heading="$notice" />
    @endif

    <form wire:submit="save">
        <fieldset @disabled(! $canChange) class="flex flex-col gap-6">
            <flux:card class="flex flex-col gap-4">
                <flux:heading size="lg">{{ __('Period') }}</flux:heading>
                <div class="grid gap-4 sm:grid-cols-2">
                    <flux:select wire:model="form.settlements__period" :label="__('Doctors are usually settled')">
                        <flux:select.option value="weekly">{{ __('Every week') }}</flux:select.option>
                        <flux:select.option value="monthly">{{ __('Every month') }}</flux:select.option>
                    </flux:select>
                    <flux:select wire:model="form.settlements__week_starts" :label="__('Week starts on')">
                        @foreach ($days as $n => $day)
                            <flux:select.option :value="$n">{{ $day }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
                <flux:checkbox wire:model="form.settlements__doctors_see_own" :label="__('Doctors see their own statements')" :description="__('Approved and paid statements only.')" />
            </flux:card>

            <flux:card class="flex flex-col gap-4">
                <div>
                    <flux:heading size="lg">{{ __('Payment charges') }}</flux:heading>
                    <flux:text class="text-sm">{{ __('What the provider keeps from each payment. Used only by plans that share payment charges with the doctor.') }}</flux:text>
                </div>
                <div class="grid gap-4 sm:grid-cols-4">
                    @foreach (['bkash', 'nagad', 'card', 'bank'] as $m)
                        <flux:field>
                            <flux:label>{{ __($def('settlements.charge_'.$m)->label) }}</flux:label>
                            <div class="flex items-center gap-2">
                                <flux:input type="number" step="0.01" min="0" max="10" wire:model="form.settlements__charge_{{ $m }}" class="max-w-28" />
                                <span class="text-sm text-zinc-500">%</span>
                            </div>
                            <flux:error :name="'form.settlements__charge_'.$m" />
                        </flux:field>
                    @endforeach
                </div>
            </flux:card>

            @if ($canChange)
                <div><flux:button type="submit" variant="primary">{{ __('Save settings') }}</flux:button></div>
            @endif
        </fieldset>
    </form>

    <flux:card class="flex flex-col gap-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <flux:heading size="lg">{{ __('Shared clinic costs') }}</flux:heading>
                <flux:text class="text-sm">{{ __('Fixed costs doctors share in their settlements, e.g. a director\'s fixed share. Only plans that include shared costs take part.') }}</flux:text>
            </div>
            @if ($canChange)
                <flux:button size="sm" icon="plus" wire:click="newCost">{{ __('Add a cost') }}</flux:button>
            @endif
        </div>
        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Cost') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Amount') }}</flux:table.column>
                <flux:table.column>{{ __('Split') }}</flux:table.column>
                <flux:table.column />
            </flux:table.columns>
            <flux:table.rows>
                @forelse ($costs as $c)
                    <flux:table.row :key="'c'.$c->id">
                        <flux:table.cell variant="strong">
                            {{ $c->name }}
                            @unless ($c->is_active)
                                <flux:badge size="sm" color="zinc">{{ __('Not in use') }}</flux:badge>
                            @endunless
                        </flux:table.cell>
                        <flux:table.cell align="end">{{ Money::format($c->amount) }} {{ __(SettlementSharedCost::PER[$c->per]) }}</flux:table.cell>
                        <flux:table.cell>{{ __(SettlementSharedCost::SPLIT[$c->split]) }}</flux:table.cell>
                        <flux:table.cell align="end">
                            @if ($canChange)
                                <flux:button size="xs" variant="ghost" icon="pencil-square" wire:click="editCost({{ $c->id }})">{{ __('Edit') }}</flux:button>
                            @endif
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="4" class="text-center text-zinc-500">{{ __('No shared costs.') }}</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>

    @if ($canChange)
        <flux:modal name="cost" class="w-full max-w-lg">
            <form wire:submit="saveCost" class="flex flex-col gap-4">
                <flux:heading size="lg">{{ $editingId ? __('Edit shared cost') : __('Add a shared cost') }}</flux:heading>
                <flux:input wire:model="cost.name" :label="__('Name')" :placeholder="__('e.g. Director\'s fixed share')" />
                <div class="grid gap-4 sm:grid-cols-2">
                    <flux:input wire:model="cost.amount" :label="__('Amount (৳)')" placeholder="2162.50" />
                    <flux:select wire:model="cost.per" :label="__('Per')">
                        @foreach (SettlementSharedCost::PER as $value => $label)
                            <flux:select.option :value="$value">{{ __($label) }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
                <flux:radio.group wire:model="cost.split" :label="__('Shared')">
                    @foreach (SettlementSharedCost::SPLIT as $value => $label)
                        <flux:radio :value="$value" :label="__($label)" />
                    @endforeach
                </flux:radio.group>
                <flux:checkbox wire:model="cost.is_active" :label="__('In use')" />
                <flux:textarea wire:model="cost.notes" rows="2" :label="__('Notes')" />
                @foreach (['name', 'amount', 'per', 'split', 'notes'] as $f)
                    <flux:error :name="'cost.'.$f" />
                @endforeach
                <flux:button type="submit" variant="primary" class="self-start">{{ __('Save') }}</flux:button>
            </form>
        </flux:modal>
    @endif
</div>
