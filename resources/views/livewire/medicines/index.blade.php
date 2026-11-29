<?php

use App\Actions\Medicines\ImportMedicines;
use App\Actions\Medicines\SaveMedicine;
use App\Enums\MedicineForm;
use App\Enums\MedicineRoute;
use App\Models\Medicine;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/*
 * The medicine catalog (M06-01): what doctors pick from when prescribing. Managed by
 * medicines.manage (manager); CSV import with a preview before anything is added.
 * Medicines are taken out of use, never deleted.
 */
new #[Title('Medicines')] class extends Component {
    use WithFileUploads, WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public string $form = '';

    #[Url]
    public string $status = 'active';

    public ?int $editingId = null;

    public array $medicine = [];

    /** @var \Livewire\Features\SupportFileUploads\TemporaryUploadedFile|null */
    public $csv = null;

    /** @var array{new: list<array<string, mixed>>, existing: list<array<string, mixed>>, errors: list<array{line: int, message: string}>}|null */
    public ?array $preview = null;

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

    public function openImport(): void
    {
        Gate::authorize('medicines.manage');
        $this->csv = null;
        $this->preview = null;
        $this->resetErrorBag();
        $this->modal('import')->show();
    }

    public function updatedCsv(ImportMedicines $import): void
    {
        Gate::authorize('medicines.manage');
        $this->preview = null;
        $this->resetErrorBag();
        $this->validate(['csv' => ['required', 'file', 'max:2048', 'mimes:csv,txt']], ['csv.mimes' => __('Choose a .csv file (Excel: Save As → CSV UTF-8).')]);
        try {
            $this->preview = $import->read($this->csv->getRealPath());
        } catch (ValidationException $e) {
            $this->addError('csv', collect($e->errors())->flatten()->first());
        }
    }

    public function import(ImportMedicines $import): void
    {
        Gate::authorize('medicines.manage');
        if ($this->csv === null || $this->preview === null) {
            return;
        }
        try {
            $added = $import->import($this->csv->getRealPath(), $this->csv->getClientOriginalName());
        } catch (ValidationException $e) {
            $this->addError('csv', collect($e->errors())->flatten()->first());

            return;
        }
        $this->modal('import')->close();
        $this->csv = null;
        $this->preview = null;
        $this->notice = trans_choice(':count medicine imported.|:count medicines imported.', $added, ['count' => $added]);
    }

    public function sample()
    {
        Gate::authorize('medicines.manage');

        return response()->streamDownload(function () {
            echo "\xEF\xBB\xBF"."generic_name,brand_name,strength,form,route,manufacturer\n"
                ."Amoxicillin,,500 mg,Cap,oral,\n"
                ."Chlorhexidine gluconate,,0.2%,mouthwash,rinse,\n";
        }, 'medicines-sample.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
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
                <flux:button icon="arrow-up-tray" wire:click="openImport">{{ __('Import CSV') }}</flux:button>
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

        <flux:modal name="import" class="w-full max-w-2xl">
            <div class="flex flex-col gap-4">
                <flux:heading size="lg">{{ __('Import medicines from CSV') }}</flux:heading>
                <flux:text>
                    {{ __('Columns: generic_name and form (required), brand_name, strength, route, manufacturer. Medicines already in the catalog are skipped, never changed.') }}
                    <flux:link wire:click="sample" class="cursor-pointer">{{ __('Download a sample') }}</flux:link>
                </flux:text>
                <flux:input type="file" wire:model="csv" accept=".csv,text/csv" />
                <div wire:loading wire:target="csv" class="text-sm text-zinc-500">{{ __('Checking the file…') }}</div>
                <flux:error name="csv" />

                @if ($preview)
                    <div class="flex flex-wrap gap-2">
                        <flux:badge color="green">{{ __(':n new', ['n' => count($preview['new'])]) }}</flux:badge>
                        <flux:badge color="zinc">{{ __(':n already in the catalog', ['n' => count($preview['existing'])]) }}</flux:badge>
                        <flux:badge :color="count($preview['errors']) ? 'red' : 'zinc'">{{ __(':n with problems', ['n' => count($preview['errors'])]) }}</flux:badge>
                    </div>
                    @if ($preview['errors'])
                        <div class="max-h-40 overflow-y-auto rounded border border-red-200 p-2 text-sm dark:border-red-900">
                            @foreach ($preview['errors'] as $e)
                                <div wire:key="ie{{ $e['line'] }}">{{ __('Line :n: :message', ['n' => $e['line'], 'message' => $e['message']]) }}</div>
                            @endforeach
                        </div>
                    @endif
                    @if ($preview['new'])
                        <div class="max-h-48 overflow-y-auto text-sm">
                            @foreach (array_slice($preview['new'], 0, 20) as $r)
                                <div wire:key="in{{ $r['line'] }}">{{ $r['label'] }}</div>
                            @endforeach
                            @if (count($preview['new']) > 20)
                                <div class="text-zinc-500">{{ __('…and :n more', ['n' => count($preview['new']) - 20]) }}</div>
                            @endif
                        </div>
                        <flux:button variant="primary" class="self-start" wire:click="import" wire:loading.attr="disabled">
                            {{ trans_choice('Add :count medicine|Add :count medicines', count($preview['new']), ['count' => count($preview['new'])]) }}
                        </flux:button>
                    @endif
                @endif
            </div>
        </flux:modal>
    @endif
</div>
