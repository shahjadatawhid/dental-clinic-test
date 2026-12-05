<?php

use App\Actions\Patients\MergePatients;
use App\Models\ImportBatch;
use App\Models\Patient;
use App\Services\DuplicatePatients;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/* Duplicate review (M14-08): patient records that may be one person — after an import,
   or any time. Merge them into one record, or mark them as different people. */
new #[Title('Possible duplicates')] class extends Component {
    /** Only groups touching patients this import added. */
    #[Url]
    public string $batch = '';

    /** @var array<string, string> group key => id of the record to keep */
    public array $keep = [];

    /** @var array<string, string> group key => reason */
    public array $reason = [];

    public string $notice = '';

    public function mount(): void
    {
        Gate::authorize('patients.merge');
    }

    /** @param list<int> $ids */
    public function merge(string $group, array $ids): void
    {
        Gate::authorize('patients.merge');
        $keepId = (int) ($this->keep[$group] ?? $ids[0]);
        if (! in_array($keepId, $ids, true)) {
            return;
        }
        $keep = Patient::query()->findOrFail($keepId);
        try {
            foreach (array_diff($ids, [$keepId]) as $id) {
                app(MergePatients::class)->handle(Patient::query()->findOrFail($id), $keep->fresh(), $this->reason[$group] ?? '');
            }
        } catch (ValidationException $e) {
            $this->addError('reason.'.$group, collect($e->errors())->flatten()->first());

            return;
        }
        unset($this->keep[$group], $this->reason[$group]);
        $this->notice = __('Merged into :code.', ['code' => $keep->patient_code]);
    }

    /** @param list<int> $ids */
    public function different(array $ids): void
    {
        Gate::authorize('patients.merge');
        $patients = Patient::query()->whereIn('id', $ids)->get()->values();
        foreach ($patients as $i => $a) {
            foreach ($patients->slice($i + 1) as $b) {
                app(DuplicatePatients::class)->dismiss($a, $b);
            }
        }
        $this->notice = __('Marked as different people; they won\'t be shown together again.');
    }

    public function with(): array
    {
        $batchId = ctype_digit($this->batch) ? (int) $this->batch : null;
        $groups = app(DuplicatePatients::class)->groups($batchId);
        $ids = collect($groups)->flatMap(fn ($g) => collect($g['patients'])->pluck('id'))->all();
        // The oldest record is kept unless staff choose another.
        foreach ($groups as $g) {
            $this->keep['g'.implode('-', collect($g['patients'])->pluck('id')->all())] ??= (string) $g['patients'][0]->id;
        }

        return [
            'groups' => $groups,
            'visits' => \App\Models\Visit::query()->whereIn('patient_id', $ids)->selectRaw('patient_id, count(*) as n')->groupBy('patient_id')->pluck('n', 'patient_id'),
            'importBatch' => $batchId !== null ? ImportBatch::query()->find($batchId) : null,
            'kinds' => [
                DuplicatePatients::SAME_CODE => [__('Same old ID'), 'red'],
                DuplicatePatients::SAME_PERSON => [__('Same name and mobile'), 'red'],
                DuplicatePatients::SAME_NAME => [__('Same name, similar age'), 'amber'],
            ],
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('Possible duplicates') }}</flux:heading>
        <flux:subheading>{{ __('Records that may be the same person. Merge them into one, or mark them as different people. A shared mobile alone is a family and is not listed.') }}</flux:subheading>
    </div>

    @if ($importBatch)
        <flux:callout icon="funnel" :heading="__('Only records touching the import of :file.', ['file' => $importBatch->file_name])">
            <flux:callout.text><flux:link :href="route('patients.duplicates')" wire:navigate>{{ __('Show all') }}</flux:link></flux:callout.text>
        </flux:callout>
    @endif

    @if ($notice !== '')
        <flux:callout variant="success" icon="check-circle" :heading="$notice" />
    @endif

    @forelse ($groups as $g)
        @php($ids = collect($g['patients'])->pluck('id')->all())
        @php($key = 'g'.implode('-', $ids))
        <flux:card class="flex flex-col gap-3" wire:key="{{ $key }}">
            <div class="flex items-center gap-2">
                <flux:badge size="sm" :color="$kinds[$g['kind']][1]">{{ $kinds[$g['kind']][0] }}</flux:badge>
                <flux:text class="text-sm">{{ trans_choice('{2}Two records|[3,*]:count records', count($ids), ['count' => count($ids)]) }}</flux:text>
            </div>
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Keep') }}</flux:table.column>
                    <flux:table.column>{{ __('Patient') }}</flux:table.column>
                    <flux:table.column>{{ __('Old ID') }}</flux:table.column>
                    <flux:table.column>{{ __('Mobile') }}</flux:table.column>
                    <flux:table.column>{{ __('Age') }}</flux:table.column>
                    <flux:table.column>{{ __('Registered') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Visits') }}</flux:table.column>
                </flux:table.columns>
                <flux:table.rows>
                    @foreach ($g['patients'] as $p)
                        <flux:table.row :key="$key.'p'.$p->id">
                            <flux:table.cell>
                                <input type="radio" name="keep-{{ $key }}" value="{{ $p->id }}" wire:model="keep.{{ $key }}" aria-label="{{ __('Keep :code', ['code' => $p->patient_code]) }}" />
                            </flux:table.cell>
                            <flux:table.cell variant="strong">
                                <flux:link :href="route('patients.show', $p)" wire:navigate>{{ $p->full_name }}</flux:link>
                                <span class="text-xs text-zinc-500">{{ $p->patient_code }}</span>
                            </flux:table.cell>
                            <flux:table.cell>{{ $p->legacy_code ?? '—' }}</flux:table.cell>
                            <flux:table.cell>{{ $p->phone ?? '—' }}</flux:table.cell>
                            <flux:table.cell>{{ $p->age() ?? '—' }}</flux:table.cell>
                            <flux:table.cell>{{ $p->registered_on?->format('j M Y') }}</flux:table.cell>
                            <flux:table.cell align="end">{{ $visits[$p->id] ?? 0 }}</flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
            <div class="flex flex-wrap items-end gap-2">
                <flux:input size="sm" wire:model="reason.{{ $key }}" :placeholder="__('Why they are one person, e.g. same patient entered twice')" class="max-w-md" :aria-label="__('Reason')" />
                <flux:button size="sm" variant="primary" wire:click="merge('{{ $key }}', {{ json_encode($ids) }})" wire:confirm="{{ __('Merge these records into the one marked Keep? This cannot be undone.') }}">{{ __('Merge into the kept record') }}</flux:button>
                <flux:button size="sm" variant="ghost" wire:click="different({{ json_encode($ids) }})">{{ __('Different people') }}</flux:button>
            </div>
            @error('reason.'.$key) <flux:text class="text-sm text-red-600">{{ $message }}</flux:text> @enderror
        </flux:card>
    @empty
        <flux:callout icon="check-circle" :heading="__('No possible duplicates found.')" />
    @endforelse
</div>
