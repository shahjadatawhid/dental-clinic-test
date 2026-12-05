<?php

use App\Actions\Imports\ImportBatches;
use App\Imports\RowReader;
use App\Imports\SpreadsheetReader;
use App\Imports\ValueParser;
use App\Models\ImportBatch;
use App\Models\ImportTemplate;
use App\Services\ImportReconciliation;
use App\Support\Money;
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

    public string $revertReason = '';

    /** The check against the file (M14-09), worked out on request: it reads the whole file. */
    public ?array $reconciliation = null;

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

    public function start(): void
    {
        $this->attempt(fn ($b, $batch) => $b->start($batch));
    }

    public function reconcile(): void
    {
        Gate::authorize('imports.view');
        $this->reconciliation = app(ImportReconciliation::class)->check($this->batch());
    }

    public function revert(): void
    {
        try {
            app(ImportBatches::class)->revert($this->batch(), $this->revertReason);
        } catch (ValidationException $e) {
            $this->addError('revertReason', collect($e->errors())->flatten()->first());

            return;
        }
        $this->resetErrorBag('revertReason');
        $this->revertReason = '';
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
            'canRun' => $importer->allows(auth()->user()),
            'kept' => $batch->records()->whereNotNull('kept_reason')->orderBy('row_number')->limit(100)->get(),
            'keptCount' => $batch->records()->whereNotNull('kept_reason')->count(),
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
        @if ($batch->status->isEditable())
            <flux:callout icon="information-circle" :heading="__('You may look at this import but not change it.')" />
        @endif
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
                @if ($batch->header_row > 1)
                    <flux:callout icon="information-circle" :heading="__('The column names were found on row :row. If that is wrong, change it under File.', ['row' => $batch->header_row])" />
                @endif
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

                <flux:card class="flex flex-col gap-3">
                    <flux:heading>{{ __('Nothing has been saved yet.') }}</flux:heading>
                    @if ($preview['new'] + $preview['existing'] > 0 && ! $preview['too_many'])
                        <flux:text>{{ __('Start the import to add :n records. Rows with errors are left out and listed in an error file you can fix and import again.', ['n' => number_format($preview['new'])]) }}</flux:text>
                        <div><flux:button variant="primary" icon="play" wire:click="start" wire:confirm="{{ __('Start the import now?') }}">{{ __('Start import') }}</flux:button></div>
                    @else
                        <flux:text>{{ __('There is nothing to import. Change the columns, values or options and check again.') }}</flux:text>
                    @endif
                </flux:card>
            @endif
        @endif
    @endif

    {{-- After the import has started (M14-03) --}}
    @if (! $batch->status->isEditable())
        @if (in_array($batch->status->value, ['queued', 'running'], true))
            <flux:card wire:poll.2s class="flex flex-col gap-3">
                <flux:heading>{{ $batch->status === \App\Enums\ImportBatchStatus::Queued ? __('Waiting to start…') : __('Importing…') }}</flux:heading>
                <div class="h-2 w-full overflow-hidden rounded bg-zinc-200 dark:bg-zinc-700">
                    <div class="h-2 bg-blue-600 transition-all" style="width: {{ $batch->progress() }}%"></div>
                </div>
                <flux:text class="text-sm">{{ __(':done of :total rows', ['done' => number_format($batch->processed_rows), 'total' => number_format($batch->total_rows)]) }} · {{ __(':n added', ['n' => number_format($batch->created_count)]) }}</flux:text>
                <flux:text class="text-sm text-zinc-500">{{ __('You can leave this page; the import carries on. If it stays waiting, the background worker is not running — ask your administrator.') }}</flux:text>
            </flux:card>
        @else
            @if ($batch->status === \App\Enums\ImportBatchStatus::Failed)
                <flux:callout variant="danger" icon="exclamation-triangle" :heading="__('The import stopped part way.')">
                    <flux:callout.text>{{ $batch->failure }} {{ __('Rows saved before it stopped are kept; importing the file again adds only the rest.') }}</flux:callout.text>
                </flux:callout>
            @endif

            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                @foreach (['processed_rows' => 'Rows read', 'created_count' => 'Added', 'updated_count' => 'Filled in', 'skipped_count' => 'Left out', 'failed_count' => 'With errors'] as $k => $label)
                    <flux:card>
                        <div class="text-sm text-zinc-500">{{ __($label) }}</div>
                        <div @class(['text-xl font-semibold', 'text-green-600' => $k === 'created_count' && $batch->$k > 0, 'text-red-600' => $k === 'failed_count' && $batch->$k > 0])>{{ number_format($batch->$k) }}</div>
                    </flux:card>
                @endforeach
            </div>
            <flux:text class="text-sm text-zinc-500">
                {{ __('Started :start, finished :end.', ['start' => $batch->started_at?->format('j M Y, g:i a') ?? '—', 'end' => $batch->finished_at?->format('g:i a') ?? '—']) }}
                {{ __('"Left out" counts rows skipped by a rule, already in the app, or repeated in the file.') }}
            </flux:text>

            @if ($batch->error_file_path)
                <div>
                    <flux:button icon="arrow-down-tray" :href="route('imports.errors', $batch)">{{ __('Download the rows with errors') }}</flux:button>
                </div>
            @endif

            @if ($batch->importer === 'patients' && $batch->created_count > 0 && auth()->user()->can('patients.merge'))
                <div>
                    <flux:button icon="document-duplicate" :href="route('patients.duplicates', ['batch' => $batch->id])" wire:navigate>{{ __('Check the new patients for duplicates') }}</flux:button>
                </div>
            @endif

            {{-- M14-09: check against the file --}}
            <flux:card class="flex flex-col gap-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <flux:heading>{{ __('Check against the file') }}</flux:heading>
                    <flux:button size="sm" icon="scale" wire:click="reconcile">{{ $reconciliation ? __('Check again') : __('Check') }}</flux:button>
                </div>
                <div wire:loading wire:target="reconcile" class="text-sm text-zinc-500">{{ __('Reading the file…') }}</div>
                @if ($reconciliation)
                    @php($rc = $reconciliation['rows'])
                    @if ($rc['accounted'])
                        <flux:callout variant="success" icon="check-circle" :heading="__('All :n rows are accounted for.', ['n' => number_format($rc['read'])])">
                            <flux:callout.text>{{ __(':c added, :u filled in, :s left out, :f with errors.', ['c' => $rc['created'], 'u' => $rc['updated'], 's' => $rc['skipped'], 'f' => $rc['failed']]) }}</flux:callout.text>
                        </flux:callout>
                    @else
                        <flux:callout variant="danger" icon="exclamation-triangle" :heading="__('The counts do not add up to the rows read. The import probably stopped part way.')" />
                    @endif
                    <flux:text class="text-sm">
                        {{ __(':n of the records it added are in the app now.', ['n' => number_format($rc['still_in'])]) }}
                        @if ($rc['undone'] > 0) {{ __(':n were undone.', ['n' => number_format($rc['undone'])]) }} @endif
                        @if ($rc['kept'] > 0) {{ __(':n stayed on undo because they were in use.', ['n' => number_format($rc['kept'])]) }} @endif
                    </flux:text>

                    @if ($reconciliation['money'])
                        @php($mt = $reconciliation['money']['totals'])
                        <flux:table>
                            <flux:table.columns>
                                <flux:table.column>{{ __('Month') }}</flux:table.column>
                                <flux:table.column align="end">{{ __('In the file') }}</flux:table.column>
                                <flux:table.column align="end">{{ __('Left out') }}</flux:table.column>
                                <flux:table.column align="end">{{ __('With errors') }}</flux:table.column>
                                <flux:table.column align="end">{{ __('Added now') }}</flux:table.column>
                                <flux:table.column align="end">{{ __('Already in the app') }}</flux:table.column>
                            </flux:table.columns>
                            <flux:table.rows>
                                @foreach ([...$reconciliation['money']['months'], $mt] as $m)
                                    <flux:table.row :key="'rc'.$m['month']">
                                        <flux:table.cell variant="strong">{{ $m['month'] === 'total' ? __('Total') : \Illuminate\Support\Carbon::parse($m['month'].'-01')->format('M Y') }}</flux:table.cell>
                                        <flux:table.cell align="end">{{ Money::format($m['file']) }}</flux:table.cell>
                                        <flux:table.cell align="end">{{ Money::format($m['left_out']) }}</flux:table.cell>
                                        <flux:table.cell align="end" @class(['text-red-600' => $m['errors'] !== '0.00'])>{{ Money::format($m['errors']) }}</flux:table.cell>
                                        <flux:table.cell align="end">{{ Money::format($m['added']) }}</flux:table.cell>
                                        <flux:table.cell align="end">{{ Money::format($m['earlier']) }}</flux:table.cell>
                                    </flux:table.row>
                                @endforeach
                            </flux:table.rows>
                        </flux:table>
                        <flux:text class="text-sm text-zinc-500">
                            {{ __('In the file = left out + with errors + added now + already in the app. "Already in the app" is from an earlier import of the same rows, or rows repeated in the file.') }}
                            @if ($reconciliation['money']['unreadable'] > 0)
                                {{ __(':n rows had an amount that could not be read; they are listed in the error file.', ['n' => $reconciliation['money']['unreadable']]) }}
                            @endif
                        </flux:text>
                    @elseif (! $reconciliation['file_kept'])
                        <flux:text class="text-sm text-zinc-500">{{ __('The uploaded file is no longer kept, so amounts can\'t be checked against it.') }}</flux:text>
                    @endif
                @endif
            </flux:card>

            @if ($batch->status === \App\Enums\ImportBatchStatus::Reverted)
                <flux:callout icon="arrow-uturn-left" color="amber" :heading="__('This import was undone on :date.', ['date' => $batch->reverted_at?->format('j M Y, g:i a')])">
                    <flux:callout.text>
                        {{ __('Reason: :reason', ['reason' => $batch->revert_reason]) }}
                        @if ($kept->isNotEmpty())
                            <br>{{ trans_choice('{1}One record was kept because it is in use:|[2,*]:count records were kept because they are in use:', $keptCount, ['count' => $keptCount]) }}
                        @endif
                    </flux:callout.text>
                </flux:callout>
                @if ($kept->isNotEmpty())
                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>{{ __('Row') }}</flux:table.column>
                            <flux:table.column>{{ __('Why it stayed') }}</flux:table.column>
                        </flux:table.columns>
                        <flux:table.rows>
                            @foreach ($kept as $r)
                                <flux:table.row :key="'k'.$r->id">
                                    <flux:table.cell>{{ $r->row_number }}</flux:table.cell>
                                    <flux:table.cell class="text-sm">{{ $r->kept_reason }}</flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                @endif
            @elseif ($canRun && $batch->created_count > 0)
                <flux:card class="flex flex-col gap-3">
                    <flux:heading>{{ __('Undo this import') }}</flux:heading>
                    <flux:text class="text-sm">{{ __('Records it added are cancelled or made inactive (nothing is deleted), except those used since — they stay and are listed. Records it only filled in keep their new values.') }}</flux:text>
                    <form wire:submit="revert" class="flex flex-wrap items-end gap-2">
                        <flux:input wire:model="revertReason" :label="__('Why')" class="max-w-md" />
                        <flux:button type="submit" variant="danger" wire:confirm="{{ __('Undo this import?') }}">{{ __('Undo import') }}</flux:button>
                    </form>
                    @error('revertReason') <flux:text class="text-sm text-red-600">{{ $message }}</flux:text> @enderror
                </flux:card>
            @endif
        @endif
    @endif
</div>
