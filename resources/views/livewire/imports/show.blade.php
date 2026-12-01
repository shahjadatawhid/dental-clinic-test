<?php

use App\Actions\Imports\ImportBatches;
use App\Imports\RowReader;
use App\Imports\SpreadsheetReader;
use App\Imports\ValueParser;
use App\Models\ImportBatch;
use App\Models\ImportTemplate;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/* The import wizard (M14-02): sheet and header row → columns → values → options → check
   (dry run). Running the import and its result come in M14-03. */
new #[Title('Import')] class extends Component {
    public const STEPS = ['file' => 'File', 'columns' => 'Columns', 'values' => 'Values', 'options' => 'Options', 'check' => 'Check'];

    #[Locked]
    public int $batchId;

    #[Url]
    public string $step = 'columns';

    public int $sheet = 0;

    public int $headerRow = 1;

    /** @var array<int, string> column index => field key ('' = don't import) */
    public array $mapping = [];

    /** @var array<string, list<array{key: string, value: string, count: int, choice: string}>> */
    public array $values = [];

    /** @var array<string, bool> */
    public array $more = [];

    public string $dateFormat = 'auto';

    public string $onExisting = 'skip';

    /** @var list<array{column: int|string, op: string, value: string}> */
    public array $skip = [];

    public ?array $preview = null;

    public string $templateName = '';

    public function mount(ImportBatch $batch): void
    {
        Gate::authorize('imports.view');
        $this->batchId = $batch->id;
        $this->load($batch);
        if (! array_key_exists($this->step, self::STEPS)) {
            $this->step = 'columns';
        }
        if ($this->step === 'values') {
            $this->loadValues();
        }
    }

    private function batch(): ImportBatch
    {
        return ImportBatch::query()->findOrFail($this->batchId);
    }

    private function load(ImportBatch $batch): void
    {
        $this->sheet = $batch->sheet_index;
        $this->headerRow = $batch->header_row;
        $this->mapping = [];
        foreach (array_keys($batch->headers ?? []) as $i) {
            $this->mapping[$i] = ($batch->mapping ?? [])[$i] ?? '';
        }
        $this->dateFormat = (string) $batch->option('date_format', 'auto');
        $this->onExisting = (string) $batch->option('on_existing', 'skip');
        $this->skip = array_map(fn ($r) => ['column' => (string) $r['column'], 'op' => $r['op'], 'value' => $r['value'] ?? ''], (array) $batch->option('skip', []));
    }

    private function attempt(callable $action): bool
    {
        try {
            $action(app(ImportBatches::class), $this->batch());
        } catch (ValidationException $e) {
            $this->addError('wizard', collect($e->errors())->flatten()->first());

            return false;
        }
        $this->resetErrorBag();

        return true;
    }

    public function go(string $step): void
    {
        if (! array_key_exists($step, self::STEPS)) {
            return;
        }
        $this->resetErrorBag();
        $this->step = $step;
        if ($step === 'values') {
            $this->loadValues();
        }
    }

    public function saveFile(): void
    {
        if ($this->attempt(fn ($b, $batch) => $b->chooseSheet($batch, $this->sheet, $this->headerRow))) {
            $this->load($this->batch());
            $this->go('columns');
        }
    }

    public function saveColumns(): void
    {
        if ($this->attempt(fn ($b, $batch) => $b->saveMapping($batch, $this->mapping))) {
            $this->go($this->hasValueFields() ? 'values' : 'options');
        }
    }

    public function useTemplate(int $id): void
    {
        $template = ImportTemplate::query()->findOrFail($id);
        if ($this->attempt(fn ($b, $batch) => $b->applyTemplate($batch, $template))) {
            $this->load($this->batch());
        }
    }

    public function saveValues(): void
    {
        $map = [];
        foreach ($this->values as $key => $list) {
            foreach ($list as $v) {
                $map[$key][$v['key']] = $v['choice'];
            }
        }
        if ($this->attempt(fn ($b, $batch) => $b->saveValueMap($batch, $map))) {
            $this->go('options');
        }
    }

    public function addSkip(): void
    {
        $this->skip[] = ['column' => '0', 'op' => 'equals', 'value' => ''];
    }

    public function removeSkip(int $i): void
    {
        unset($this->skip[$i]);
        $this->skip = array_values($this->skip);
    }

    public function saveOptions(): void
    {
        if ($this->attempt(fn ($b, $batch) => $b->saveOptions($batch, ['date_format' => $this->dateFormat, 'on_existing' => $this->onExisting, 'skip' => $this->skip]))) {
            $this->check();
        }
    }

    public function check(): void
    {
        $this->attempt(function ($b, $batch) {
            $this->preview = $b->preview($batch);
        });
        $this->step = 'check';
    }

    public function saveTemplate(): void
    {
        if ($this->attempt(fn ($b, $batch) => $b->saveTemplate($batch, $this->templateName))) {
            $this->templateName = '';
            $this->dispatch('template-saved');
        }
    }

    private function hasValueFields(): bool
    {
        $importer = $this->batch()->importerInstance();
        foreach ($this->mapping as $key) {
            if ($key !== '' && $importer->field($key)?->type->needsValueMapping()) {
                return true;
            }
        }

        return false;
    }

    private function loadValues(): void
    {
        try {
            $found = app(ImportBatches::class)->fileValues($this->batch());
        } catch (ValidationException $e) {
            $this->addError('wizard', collect($e->errors())->flatten()->first());

            return;
        }
        $this->values = array_map(fn ($f) => $f['values'], $found);
        $this->more = array_map(fn ($f) => $f['more'], $found);
    }

    public function with(): array
    {
        $batch = $this->batch();
        $importer = $batch->importerInstance();
        $actions = app(ImportBatches::class);
        $canEdit = $importer->allows(auth()->user()) && $batch->status->isEditable();

        $choices = [];
        foreach ($importer->fields() as $field) {
            if ($field->type->needsValueMapping() && in_array($field->key, $this->mapping, true)) {
                $choices[$field->key] = $actions->choices($field);
            }
        }

        return [
            'batch' => $batch,
            'steps' => self::STEPS,
            'importer' => $importer,
            'canEdit' => $canEdit,
            'headers' => $batch->headers ?? [],
            'sheets' => (array) $batch->option('sheets', []),
            'samples' => $canEdit && $this->step === 'columns' ? rescue(fn () => $actions->samples($batch), [], false) : [],
            'templates' => ImportTemplate::query()->where('importer', $batch->importer)->orderBy('name')->get(['id', 'name']),
            'choices' => $choices,
            'mapped' => array_values(array_filter(array_map(fn ($k) => $k === '' ? null : $importer->field($k), $this->mapping))),
            'letter' => fn (int $i) => SpreadsheetReader::letter($i),
            'dateFormats' => ValueParser::DATE_FORMATS,
            'skipOps' => RowReader::SKIP_OPS,
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <flux:heading size="xl" level="1">{{ __('Import :what', ['what' => $importer->label()]) }}</flux:heading>
            <flux:subheading>
                {{ $batch->file_name }}@if ($batch->sheet_name && count($sheets) > 1) · {{ $batch->sheet_name }}@endif
                · <flux:badge size="sm" :color="$batch->status->color()">{{ $batch->status->label() }}</flux:badge>
            </flux:subheading>
        </div>
        <flux:button size="sm" variant="ghost" icon="arrow-left" :href="route('imports.index')" wire:navigate>{{ __('All imports') }}</flux:button>
    </div>

    @if (! $canEdit)
        <flux:callout icon="information-circle" :heading="$batch->status->isEditable() ? __('You may look at this import but not change it.') : __('This import has already run.')" />
    @else
        <flux:navbar class="-mb-2 flex-wrap">
            @foreach ($steps as $key => $label)
                <flux:navbar.item wire:click="go('{{ $key }}')" :current="$step === $key">{{ $loop->iteration }}. {{ __($label) }}</flux:navbar.item>
            @endforeach
        </flux:navbar>

        @error('wizard')
            <flux:callout variant="danger" icon="exclamation-triangle" :heading="$message" />
        @enderror

        {{-- 1. Sheet and header row --}}
        @if ($step === 'file')
            <flux:card class="flex flex-col gap-4">
                <flux:text>{{ __('Which sheet holds the records, and on which row are the column names?') }}</flux:text>
                <div class="grid gap-3 sm:grid-cols-2">
                    <flux:select wire:model="sheet" :label="__('Sheet')">
                        @foreach ($sheets as $i => $name)
                            <flux:select.option :value="$i">{{ $name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:input type="number" min="1" max="1000" wire:model="headerRow" :label="__('Row with column names')" />
                </div>
                <div><flux:button variant="primary" wire:click="saveFile">{{ __('Read this sheet') }}</flux:button></div>
            </flux:card>
        @endif

        {{-- 2. Columns --}}
        @if ($step === 'columns')
            <flux:card class="flex flex-col gap-4">
                <div class="flex flex-wrap items-end justify-between gap-3">
                    <flux:text>{{ __('Choose where each column goes. Fields marked * must have a column. Columns set to "Don\'t import" are left out.') }}</flux:text>
                    @if ($templates->isNotEmpty())
                        <flux:dropdown>
                            <flux:button size="sm" icon:trailing="chevron-down">{{ __('Use a saved mapping') }}</flux:button>
                            <flux:menu>
                                @foreach ($templates as $t)
                                    <flux:menu.item wire:click="useTemplate({{ $t->id }})">{{ $t->name }}</flux:menu.item>
                                @endforeach
                            </flux:menu>
                        </flux:dropdown>
                    @endif
                </div>
                <flux:table>
                    <flux:table.columns>
                        <flux:table.column>{{ __('Column in your file') }}</flux:table.column>
                        <flux:table.column>{{ __('Example values') }}</flux:table.column>
                        <flux:table.column>{{ __('Goes to') }}</flux:table.column>
                    </flux:table.columns>
                    <flux:table.rows>
                        @foreach ($headers as $i => $header)
                            <flux:table.row :key="'col'.$i">
                                <flux:table.cell variant="strong"><span class="text-xs text-zinc-500">{{ $letter($i) }}</span> {{ $header }}</flux:table.cell>
                                <flux:table.cell class="text-sm text-zinc-500">{{ implode(' · ', $samples[$i] ?? []) ?: '—' }}</flux:table.cell>
                                <flux:table.cell>
                                    <flux:select size="sm" wire:model="mapping.{{ $i }}" :aria-label="__('Field for :column', ['column' => $header])">
                                        <flux:select.option value="">{{ __('Don\'t import') }}</flux:select.option>
                                        @foreach ($importer->fields() as $field)
                                            <flux:select.option :value="$field->key">{{ $field->label }}{{ $field->required ? ' *' : '' }}</flux:select.option>
                                        @endforeach
                                    </flux:select>
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
                <div class="flex flex-wrap gap-2">
                    <flux:button variant="primary" wire:click="saveColumns">{{ __('Next') }}</flux:button>
                    <flux:button variant="ghost" wire:click="go('file')">{{ __('Other sheet or header row') }}</flux:button>
                </div>
            </flux:card>
        @endif

        {{-- 3. Values --}}
        @if ($step === 'values')
            <flux:card class="flex flex-col gap-6">
                <flux:text>{{ __('Your file names some things its own way. Say what each one is in the app. Rows with a value left unmatched will be reported as errors.') }}</flux:text>
                @forelse ($values as $key => $list)
                    <div class="flex flex-col gap-2">
                        <flux:heading>{{ $importer->field($key)?->label }}</flux:heading>
                        @if ($more[$key] ?? false)
                            <flux:text class="text-sm text-amber-600">{{ __('Only the first :n different values are listed.', ['n' => \App\Actions\Imports\ImportBatches::MAX_VALUES]) }}</flux:text>
                        @endif
                        <flux:table>
                            <flux:table.columns>
                                <flux:table.column>{{ __('In your file') }}</flux:table.column>
                                <flux:table.column align="end">{{ __('Rows') }}</flux:table.column>
                                <flux:table.column>{{ __('In the app') }}</flux:table.column>
                            </flux:table.columns>
                            <flux:table.rows>
                                @foreach ($list as $n => $v)
                                    <flux:table.row :key="$key.'v'.$n">
                                        <flux:table.cell variant="strong">{{ $v['value'] }}</flux:table.cell>
                                        <flux:table.cell align="end">{{ $v['count'] }}</flux:table.cell>
                                        <flux:table.cell>
                                            <flux:select size="sm" wire:model="values.{{ $key }}.{{ $n }}.choice" :aria-label="__('Match for :value', ['value' => $v['value']])">
                                                <flux:select.option value="">{{ __('— not matched —') }}</flux:select.option>
                                                @foreach ($choices[$key] ?? [] as $value => $label)
                                                    <flux:select.option :value="$value">{{ $label }}</flux:select.option>
                                                @endforeach
                                            </flux:select>
                                        </flux:table.cell>
                                    </flux:table.row>
                                @endforeach
                            </flux:table.rows>
                        </flux:table>
                    </div>
                @empty
                    <flux:text>{{ __('No column here needs matching.') }}</flux:text>
                @endforelse
                <div><flux:button variant="primary" wire:click="saveValues">{{ __('Next') }}</flux:button></div>
            </flux:card>
        @endif

        {{-- 4. Options --}}
        @if ($step === 'options')
            <flux:card class="flex flex-col gap-5">
                <flux:select wire:model="dateFormat" :label="__('Dates in the file are written as')" class="max-w-md">
                    @foreach ($dateFormats as $value => $label)
                        <flux:select.option :value="$value">{{ __($label) }}</flux:select.option>
                    @endforeach
                </flux:select>

                @if ($importer->canUpdate())
                    <flux:radio.group wire:model="onExisting" :label="__('Records already in the app')">
                        @foreach (\App\Actions\Imports\ImportBatches::ON_EXISTING as $value => $label)
                            <flux:radio :value="$value" :label="__($label)" />
                        @endforeach
                    </flux:radio.group>
                @endif

                <div class="flex flex-col gap-2">
                    <flux:heading>{{ __('Rows to leave out') }}</flux:heading>
                    <flux:text class="text-sm">{{ __('For rows that are not real records, e.g. "No patient" or "Holiday".') }}</flux:text>
                    @foreach ($skip as $i => $rule)
                        <div class="flex flex-wrap items-end gap-2" wire:key="skip-{{ $i }}">
                            <flux:select size="sm" wire:model="skip.{{ $i }}.column" class="max-w-56" :aria-label="__('Column')">
                                @foreach ($headers as $c => $header)
                                    <flux:select.option :value="$c">{{ $letter($c) }} · {{ $header }}</flux:select.option>
                                @endforeach
                            </flux:select>
                            <flux:select size="sm" wire:model.live="skip.{{ $i }}.op" class="max-w-40" :aria-label="__('Condition')">
                                @foreach ($skipOps as $op => $label)
                                    <flux:select.option :value="$op">{{ __($label) }}</flux:select.option>
                                @endforeach
                            </flux:select>
                            @if ($rule['op'] !== 'empty')
                                <flux:input size="sm" wire:model="skip.{{ $i }}.value" class="max-w-56" :aria-label="__('Value')" />
                            @endif
                            <flux:button size="sm" variant="ghost" icon="x-mark" wire:click="removeSkip({{ $i }})" :aria-label="__('Remove')" />
                        </div>
                    @endforeach
                    <div><flux:button size="sm" icon="plus" wire:click="addSkip">{{ __('Add a rule') }}</flux:button></div>
                </div>

                <div><flux:button variant="primary" wire:click="saveOptions">{{ __('Check the file') }}</flux:button></div>
            </flux:card>
        @endif

        {{-- 5. Check (dry run) --}}
        @if ($step === 'check')
            <div wire:loading wire:target="check,saveOptions" class="text-sm text-zinc-500">{{ __('Reading every row…') }}</div>
            @if ($preview === null)
                <flux:card class="flex flex-col gap-3">
                    <flux:text>{{ __('Read every row as the import would, without saving anything.') }}</flux:text>
                    <div><flux:button variant="primary" wire:click="check">{{ __('Check the file') }}</flux:button></div>
                </flux:card>
            @else
                @if ($preview['too_many'])
                    <flux:callout variant="warning" icon="exclamation-triangle" :heading="__('The file has more than :n rows. Split it into smaller files.', ['n' => number_format(config('imports.max_rows'))])" />
                @endif
                <div class="grid gap-3 sm:grid-cols-3 lg:grid-cols-6">
                    @foreach (['total' => 'Rows read', 'new' => 'Will be added', 'existing' => 'Already in the app', 'repeated' => 'Repeated in the file', 'skipped' => 'Left out', 'failed' => 'With errors'] as $k => $label)
                        <flux:card>
                            <div class="text-sm text-zinc-500">{{ __($label) }}</div>
                            <div @class(['text-xl font-semibold', 'text-green-600' => $k === 'new' && $preview[$k] > 0, 'text-red-600' => $k === 'failed' && $preview[$k] > 0])>{{ number_format($preview[$k]) }}</div>
                        </flux:card>
                    @endforeach
                </div>
                @if ($preview['existing'] > 0)
                    <flux:text class="text-sm">{{ $onExisting === 'update' ? __('Records already in the app will have their blank fields filled in.') : __('Records already in the app will be left as they are.') }}</flux:text>
                @endif

                @if ($preview['errors'] !== [])
                    <div class="flex flex-col gap-2">
                        <flux:heading>{{ __('Rows with errors') }}</flux:heading>
                        <flux:text class="text-sm">{{ __('These rows will be left out. Fix them in the file and import it again, or change the matching above.') }}</flux:text>
                        <flux:table>
                            <flux:table.columns>
                                <flux:table.column>{{ __('Row') }}</flux:table.column>
                                <flux:table.column>{{ __('What is wrong') }}</flux:table.column>
                            </flux:table.columns>
                            <flux:table.rows>
                                @foreach ($preview['errors'] as $e)
                                    <flux:table.row :key="'e'.$e['row']">
                                        <flux:table.cell>{{ $e['row'] }}</flux:table.cell>
                                        <flux:table.cell class="text-sm">{{ implode(' ', $e['messages']) }}</flux:table.cell>
                                    </flux:table.row>
                                @endforeach
                            </flux:table.rows>
                        </flux:table>
                        @if ($preview['failed'] > count($preview['errors']))
                            <flux:text class="text-sm">{{ __('…and :n more.', ['n' => $preview['failed'] - count($preview['errors'])]) }}</flux:text>
                        @endif
                    </div>
                @endif

                @foreach (['new' => 'First rows to be added', 'existing' => 'First rows already in the app'] as $kind => $title)
                    @if ($preview['samples'][$kind] !== [])
                        <div class="flex flex-col gap-2">
                            <flux:heading>{{ __($title) }}</flux:heading>
                            <flux:table>
                                <flux:table.columns>
                                    <flux:table.column>{{ __('Row') }}</flux:table.column>
                                    @foreach ($mapped as $field)
                                        <flux:table.column>{{ $field->label }}</flux:table.column>
                                    @endforeach
                                </flux:table.columns>
                                <flux:table.rows>
                                    @foreach ($preview['samples'][$kind] as $s)
                                        <flux:table.row :key="$kind.$s['row']">
                                            <flux:table.cell>{{ $s['row'] }}</flux:table.cell>
                                            @foreach ($mapped as $field)
                                                @php($v = $s['values'][$field->key] ?? null)
                                                <flux:table.cell class="text-sm">
                                                    @if ($v === null)
                                                        —
                                                    @elseif ($v === \App\Imports\ValueParser::CREATE)
                                                        <span class="text-zinc-500">{{ __('new') }}</span>
                                                    @elseif (is_bool($v))
                                                        {{ $v ? __('Yes') : __('No') }}
                                                    @else
                                                        {{ $choices[$field->key][(string) $v] ?? $v }}
                                                    @endif
                                                </flux:table.cell>
                                            @endforeach
                                        </flux:table.row>
                                    @endforeach
                                </flux:table.rows>
                            </flux:table>
                        </div>
                    @endif
                @endforeach

                <flux:card class="flex flex-col gap-3">
                    <flux:heading>{{ __('Save this mapping for next time') }}</flux:heading>
                    <form wire:submit="saveTemplate" class="flex flex-wrap items-end gap-2">
                        <flux:input wire:model="templateName" :placeholder="__('e.g. Monthly patient list')" class="max-w-xs" :aria-label="__('Name')" />
                        <flux:button type="submit">{{ __('Save mapping') }}</flux:button>
                        <span x-data="{ shown: false }" x-on:template-saved.window="shown = true; setTimeout(() => shown = false, 2500)" x-show="shown" class="text-sm text-green-600">{{ __('Saved.') }}</span>
                    </form>
                </flux:card>

                <flux:callout icon="information-circle" :heading="__('Nothing has been saved yet.')">
                    <flux:callout.text>{{ __('This was a check only; the records have not been added.') }}</flux:callout.text>
                </flux:callout>
            @endif
        @endif
    @endif
</div>
