<?php

use App\Actions\Medicines\SaveMedicine;
use App\Enums\MedicineForm;
use App\Enums\MedicineRoute;
use App\Models\Medicine;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/*
 * The medicine catalog (M06-01): what doctors pick from when prescribing. Managed by
 * medicines.manage (manager); lists are brought in through Import data (M14).
 * Medicines are taken out of use, never deleted.
 */
new #[Title('Medicines')] class extends Component {
    use WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public string $form = '';

    #[Url]
    public string $status = 'active';

    public ?int $editingId = null;

    public array $medicine = [];

    public string $notice = '';

    public function mount(): void
    {
        Gate::authorize('medicines.view');
    }

    public function updating(string $property): void
    {
        if (in_array($property, ['search', 'form', 'status'], true)) {
            $this->resetPage();
        }
    }

    public function create(): void
    {
        Gate::authorize('medicines.manage');
        $this->editingId = null;
        $this->medicine = ['generic_name' => '', 'brand_name' => '', 'strength' => '', 'form' => 'tablet', 'route' => 'oral', 'manufacturer' => '', 'is_active' => true, 'notes' => ''];
        $this->resetErrorBag();
        $this->modal('medicine')->show();
    }

    public function edit(int $id): void
    {
        Gate::authorize('medicines.manage');
        $m = Medicine::findOrFail($id);
        $this->editingId = $m->id;
        $this->medicine = [
            'generic_name' => $m->generic_name, 'brand_name' => (string) $m->brand_name, 'strength' => (string) $m->strength,
            'form' => $m->form->value, 'route' => (string) $m->route?->value, 'manufacturer' => (string) $m->manufacturer,
            'is_active' => $m->is_active, 'notes' => (string) $m->notes,
        ];
        $this->resetErrorBag();
        $this->modal('medicine')->show();
    }

    public function save(SaveMedicine $action): void
    {
        Gate::authorize('medicines.manage');
        $this->resetErrorBag();
        try {
            $m = $action->handle($this->editingId ? Medicine::findOrFail($this->editingId) : null, $this->medicine);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError("medicine.{$field}", $messages[0]);
            }

            return;
        }
        $this->modal('medicine')->close();
        $this->notice = __(':name saved.', ['name' => $m->label()]);
    }

    public function with(): array
    {
        return [
            'medicines' => Medicine::query()
                ->when(trim($this->search) !== '', fn ($q) => $q->search($this->search))
                ->when(MedicineForm::tryFrom($this->form), fn ($q, $f) => $q->where('form', $f))
                ->when($this->status !== 'all', fn ($q) => $q->where('is_active', $this->status === 'active'))
                ->orderBy('generic_name')->orderBy('strength')->orderBy('brand_name')
                ->paginate(50),
            'forms' => MedicineForm::cases(),
            'routes' => MedicineRoute::cases(),
            'canManage' => Gate::allows('medicines.manage'),
            'canImport' => Gate::allows('imports.run') && Gate::allows('medicines.manage'),
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Medicines') }}</flux:heading>
            <flux:subheading>{{ __('The catalog doctors prescribe from. Old prescriptions keep the name they were written with.') }}</flux:subheading>
        </div>
        @if ($canManage)
            <div class="flex gap-2">
                @if ($canImport)
                    <flux:button icon="arrow-up-tray" :href="route('imports.index')" wire:navigate>{{ __('Import') }}</flux:button>
                @endif
                <flux:button variant="primary" icon="plus" wire:click="create">{{ __('Add medicine') }}</flux:button>
            </div>
        @endif
    </div>

    @if ($notice !== '')
        <flux:callout variant="success" icon="check-circle" :heading="$notice" />
    @endif

    <div class="grid gap-3 sm:grid-cols-3">
        <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Generic or brand name, strength')" />
        <flux:select wire:model.live="form">
            <flux:select.option value="">{{ __('All forms') }}</flux:select.option>
            @foreach ($forms as $f)
                <flux:select.option :value="$f->value">{{ $f->label() }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:select wire:model.live="status">
            <flux:select.option value="active">{{ __('In use') }}</flux:select.option>
            <flux:select.option value="inactive">{{ __('Not in use') }}</flux:select.option>
            <flux:select.option value="all">{{ __('All') }}</flux:select.option>
        </flux:select>
    </div>

    <flux:table :paginate="$medicines">
        <flux:table.columns>
            <flux:table.column>{{ __('Generic name') }}</flux:table.column>
            <flux:table.column>{{ __('Brand') }}</flux:table.column>
            <flux:table.column>{{ __('Strength') }}</flux:table.column>
            <flux:table.column>{{ __('Form') }}</flux:table.column>
            <flux:table.column>{{ __('Route') }}</flux:table.column>
            <flux:table.column />
        </flux:table.columns>
        <flux:table.rows>
            @forelse ($medicines as $m)
                <flux:table.row :key="$m->id">
                    <flux:table.cell variant="strong">
                        {{ $m->generic_name }}
                        @unless ($m->is_active)
                            <flux:badge size="sm" color="zinc">{{ __('Not in use') }}</flux:badge>
                        @endunless
                    </flux:table.cell>
                    <flux:table.cell>{{ $m->brand_name }}</flux:table.cell>
                    <flux:table.cell>{{ $m->strength }}</flux:table.cell>
                    <flux:table.cell>{{ $m->form->label() }}</flux:table.cell>
                    <flux:table.cell>{{ $m->route?->label() }}</flux:table.cell>
                    <flux:table.cell align="end">
                        @if ($canManage)
                            <flux:button size="xs" variant="ghost" icon="pencil-square" wire:click="edit({{ $m->id }})">{{ __('Edit') }}</flux:button>
                        @endif
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="6" class="text-center text-zinc-500">{{ __('No medicines found.') }}</flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>

    @if ($canManage)
        <flux:modal name="medicine" class="w-full max-w-lg">
            <form wire:submit="save" class="flex flex-col gap-4">
                <flux:heading size="lg">{{ $editingId ? __('Edit medicine') : __('Add medicine') }}</flux:heading>
                <div class="grid gap-4 sm:grid-cols-2">
                    <flux:input wire:model="medicine.generic_name" :label="__('Generic name')" placeholder="Amoxicillin" />
                    <flux:input wire:model="medicine.brand_name" :label="__('Brand name')" :placeholder="__('optional')" />
                    <flux:input wire:model="medicine.strength" :label="__('Strength')" placeholder="500 mg" />
                    <flux:select wire:model="medicine.form" :label="__('Form')">
                        @foreach ($forms as $f)
                            <flux:select.option :value="$f->value">{{ $f->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:select wire:model="medicine.route" :label="__('Route')">
                        <flux:select.option value="">—</flux:select.option>
                        @foreach ($routes as $r)
                            <flux:select.option :value="$r->value">{{ $r->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:input wire:model="medicine.manufacturer" :label="__('Manufacturer')" :placeholder="__('optional')" />
                </div>
                <flux:checkbox wire:model="medicine.is_active" :label="__('In use')" :description="__('Untick instead of deleting; old prescriptions keep it.')" />
                <flux:textarea wire:model="medicine.notes" rows="2" :label="__('Notes')" />
                @foreach (['generic_name', 'brand_name', 'strength', 'form', 'route', 'manufacturer', 'notes'] as $f)
                    <flux:error :name="'medicine.'.$f" />
                @endforeach
                <flux:button type="submit" variant="primary" class="self-start">{{ __('Save') }}</flux:button>
            </form>
        </flux:modal>
    @endif
</div>
