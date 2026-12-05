<?php

use App\Actions\Imports\ImportBatches;
use App\Imports\ImporterRegistry;
use App\Models\ImportBatch;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/* Data import home (M14-02): what can be imported, starting an import with a file, and
   past imports. */
new #[Title('Import data')] class extends Component {
    use WithFileUploads, WithPagination;

    public string $importer = '';

    /** @var \Livewire\Features\SupportFileUploads\TemporaryUploadedFile|null */
    public $file = null;

    public function mount(): void
    {
        Gate::authorize('imports.view');
    }

    public function start(string $key): void
    {
        Gate::authorize('imports.run');
        $this->importer = $key;
        $this->file = null;
        $this->resetErrorBag();
        $this->modal('upload')->show();
    }

    public function upload(ImportBatches $batches): void
    {
        $this->validate(['file' => ['required', 'file', 'max:'.(int) config('imports.max_file_kb')]], [
            'file.required' => __('Choose a file.'),
            'file.max' => __('The file is larger than :mb MB. Split it into smaller files.', ['mb' => intdiv((int) config('imports.max_file_kb'), 1024)]),
        ]);

        try {
            $batch = $batches->upload($this->importer, $this->file);
        } catch (ValidationException $e) {
            $this->addError('file', collect($e->errors())->flatten()->first());

            return;
        }

        $this->redirectRoute('imports.show', $batch, navigate: true);
    }

    public function with(): array
    {
        $registry = app(ImporterRegistry::class);

        return [
            'importers' => $registry->availableTo(auth()->user()),
            'labels' => array_map(fn ($i) => $i->label(), $registry->all()),
            'batches' => ImportBatch::query()->with('creator:id,name')->latest('id')->paginate(15),
            'maxMb' => intdiv((int) config('imports.max_file_kb'), 1024),
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('Import data') }}</flux:heading>
        <flux:subheading>{{ __('Bring in records from Excel or CSV files. You choose which column goes where, check the result, then import.') }}</flux:subheading>
    </div>

    @can('imports.run')
        @if ($importers === [])
            <flux:callout icon="information-circle" :heading="__('There is nothing you can import yet.')">
                <flux:callout.text>{{ __('Each kind of import also needs the right to add those records, e.g. registering patients.') }}</flux:callout.text>
            </flux:callout>
        @else
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($importers as $key => $imp)
                    <flux:card class="flex flex-col gap-2">
                        <flux:heading>{{ $imp->label() }}</flux:heading>
                        <flux:text class="grow text-sm">{{ $imp->description() }}</flux:text>
                        <div class="flex flex-wrap items-center gap-3">
                            <flux:button size="sm" icon="arrow-up-tray" wire:click="start('{{ $key }}')">{{ __('Import') }}</flux:button>
                            @if ($imp->examples() !== [])
                                <flux:link :href="route('imports.sample', $key)" class="text-sm">{{ __('Download a sample') }}</flux:link>
                            @endif
                        </div>
                    </flux:card>
                @endforeach
            </div>
        @endif
    @endcan

    <div class="flex flex-col gap-2">
        <flux:heading size="lg">{{ __('Past imports') }}</flux:heading>
        <flux:table :paginate="$batches">
            <flux:table.columns>
                <flux:table.column>{{ __('When') }}</flux:table.column>
                <flux:table.column>{{ __('What') }}</flux:table.column>
                <flux:table.column>{{ __('File') }}</flux:table.column>
                <flux:table.column>{{ __('Status') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Rows') }}</flux:table.column>
                <flux:table.column>{{ __('By') }}</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @forelse ($batches as $b)
                    <flux:table.row :key="'b'.$b->id">
                        <flux:table.cell>{{ $b->created_at->format('j M Y, g:i a') }}</flux:table.cell>
                        <flux:table.cell>{{ $labels[$b->importer] ?? $b->importer }}</flux:table.cell>
                        <flux:table.cell>
                            <flux:link :href="route('imports.show', $b)" wire:navigate>{{ $b->file_name }}</flux:link>
                        </flux:table.cell>
                        <flux:table.cell><flux:badge size="sm" :color="$b->status->color()">{{ $b->status->label() }}</flux:badge></flux:table.cell>
                        <flux:table.cell align="end">{{ $b->total_rows ?: '—' }}</flux:table.cell>
                        <flux:table.cell>{{ $b->creator?->name ?? '—' }}</flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="6" class="text-center text-zinc-500">{{ __('Nothing has been imported yet.') }}</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </div>

    @can('imports.run')
    <flux:modal name="upload" class="w-full max-w-lg">
        <form wire:submit="upload" class="flex flex-col gap-4">
            <div>
                <flux:heading size="lg">{{ __('Import :what', ['what' => $labels[$importer] ?? '']) }}</flux:heading>
                <flux:text class="text-sm">{{ __('Excel (.xlsx) or CSV, up to :mb MB. The file needs a row of column names; you will match them to the app\'s fields next.', ['mb' => $maxMb]) }}</flux:text>
            </div>
            <flux:input type="file" wire:model="file" accept=".xlsx,.csv,.txt" :label="__('File')" />
            <div wire:loading wire:target="file" class="text-sm text-zinc-500">{{ __('Uploading…') }}</div>
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="file,upload">{{ __('Continue') }}</flux:button>
            </div>
        </form>
    </flux:modal>
    @endcan
</div>
