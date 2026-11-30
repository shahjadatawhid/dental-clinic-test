<?php

use App\Actions\Lab\SaveLab;
use App\Models\Lab;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/* Dental labs (M11-01): who the clinic sends work to. Each is also a payee for its bills. */
new #[Title('Labs')] class extends Component {
    public ?int $editingId = null;

    public array $form = [];

    public string $notice = '';

    public function mount(): void
    {
        Gate::authorize('lab.view');
    }

    public function create(): void
    {
        Gate::authorize('lab.update');
        $this->editingId = null;
        $this->form = ['name' => '', 'contact_person' => '', 'phone' => '', 'address' => '', 'notes' => '', 'is_active' => true];
        $this->resetErrorBag();
        $this->modal('lab')->show();
    }

    public function edit(int $id): void
    {
        Gate::authorize('lab.update');
        $l = Lab::findOrFail($id);
        $this->editingId = $l->id;
        $this->form = ['name' => $l->name, 'contact_person' => (string) $l->contact_person, 'phone' => (string) $l->phone,
            'address' => (string) $l->address, 'notes' => (string) $l->notes, 'is_active' => $l->is_active];
        $this->resetErrorBag();
        $this->modal('lab')->show();
    }

    public function save(SaveLab $action): void
    {
        $this->resetErrorBag();
        try {
            $l = $action->handle($this->editingId ? Lab::findOrFail($this->editingId) : null, $this->form);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $f => $m) {
                $this->addError("form.{$f}", $m[0]);
            }

            return;
        }
        $this->modal('lab')->close();
        $this->notice = __(':name saved.', ['name' => $l->name]);
    }

    public function with(): array
    {
        return [
            'labs' => Lab::query()->withCount(['orders as at_lab' => fn ($q) => $q->where('status', 'sent')])->orderByDesc('is_active')->orderBy('name')->get(),
            'canManage' => Gate::allows('lab.update'),
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Labs') }}</flux:heading>
            <flux:subheading>{{ __('Dental labs the clinic sends work to. Each is also a payee, so its bills are paid by voucher.') }}</flux:subheading>
        </div>
        @if ($canManage)
            <flux:button variant="primary" icon="plus" wire:click="create">{{ __('Add lab') }}</flux:button>
        @endif
    </div>

    @if ($notice !== '')
        <flux:callout variant="success" icon="check-circle" :heading="$notice" />
    @endif

    <flux:table>
        <flux:table.columns>
            <flux:table.column>{{ __('Lab') }}</flux:table.column>
            <flux:table.column>{{ __('Contact') }}</flux:table.column>
            <flux:table.column>{{ __('Phone') }}</flux:table.column>
            <flux:table.column align="end">{{ __('At the lab now') }}</flux:table.column>
            <flux:table.column />
        </flux:table.columns>
        <flux:table.rows>
            @forelse ($labs as $l)
                <flux:table.row :key="'lab'.$l->id">
                    <flux:table.cell variant="strong">
                        {{ $l->name }}
                        @unless ($l->is_active)
                            <flux:badge size="sm" color="zinc">{{ __('Not in use') }}</flux:badge>
                        @endunless
                        @if ($l->address)
                            <div class="text-xs font-normal text-zinc-500">{{ $l->address }}</div>
                        @endif
                    </flux:table.cell>
                    <flux:table.cell>{{ $l->contact_person }}</flux:table.cell>
                    <flux:table.cell class="font-mono text-sm">{{ $l->phone }}</flux:table.cell>
                    <flux:table.cell align="end">{{ $l->at_lab }}</flux:table.cell>
                    <flux:table.cell align="end">
                        @if ($canManage)
                            <flux:button size="xs" variant="ghost" icon="pencil-square" wire:click="edit({{ $l->id }})" :aria-label="__('Edit')" />
                        @endif
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="5" class="text-center text-zinc-500">{{ __('No labs yet.') }}</flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>

    @if ($canManage)
        <flux:modal name="lab" class="w-full max-w-md">
            <form wire:submit="save" class="flex flex-col gap-4">
                <flux:heading size="lg">{{ $editingId ? __('Edit lab') : __('Add lab') }}</flux:heading>
                <flux:input wire:model="form.name" :label="__('Name')" />
                <div class="grid grid-cols-2 gap-3">
                    <flux:input wire:model="form.contact_person" :label="__('Contact person')" />
                    <flux:input wire:model="form.phone" :label="__('Phone')" />
                </div>
                <flux:input wire:model="form.address" :label="__('Address')" />
                <flux:input wire:model="form.notes" :label="__('Notes')" :placeholder="__('e.g. pickup days, bKash number')" />
                <flux:checkbox wire:model="form.is_active" :label="__('In use')" />
                @foreach (['name', 'contact_person', 'phone', 'address', 'notes'] as $f)
                    <flux:error :name="'form.'.$f" />
                @endforeach
                <flux:button type="submit" variant="primary" class="self-start">{{ __('Save') }}</flux:button>
            </form>
        </flux:modal>
    @endif
</div>
