<?php

use App\Actions\Clinical\PatientFiles;
use App\Enums\FileKind;
use App\Models\Patient;
use App\Models\PatientFile;
use App\Models\Visit;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

/*
 * A patient's X-rays, photos and documents (M05-14): a gallery with upload, preview and
 * remove-with-reason. On the profile it shows everything; inside a visit, that visit's
 * files first and new uploads go to the visit.
 */
new class extends Component {
    use WithFileUploads;

    public Patient $patient;

    public ?int $visitId = null;

    /** @var array<int, \Livewire\Features\SupportFileUploads\TemporaryUploadedFile> */
    public array $uploads = [];

    public array $meta = ['kind' => 'xray', 'caption' => '', 'taken_on' => '', 'tooth_number' => ''];

    public string $kind = '';

    public bool $showRemoved = false;

    public ?int $viewing = null;

    public ?int $removingId = null;

    public string $removeReason = '';

    public ?string $flash = null;

    public function mount(Patient $patient, ?int $visitId = null): void
    {
        Gate::authorize('visits.view');
        $this->patient = $patient;
        $this->visitId = $visitId;
    }

    public function upload(PatientFiles $files): void
    {
        Gate::authorize('visits.create');
        $this->resetErrorBag();
        $this->flash = null;
        $this->validate(['uploads' => ['required', 'array', 'min:1', 'max:10']], ['uploads.required' => __('Choose a file to upload.')]);
        $visit = $this->visitId ? Visit::where('patient_id', $this->patient->id)->find($this->visitId) : null;

        $done = 0;
        foreach ($this->uploads as $i => $file) {
            try {
                $files->upload($this->patient, $file, $this->meta, $visit);
                $done++;
            } catch (ValidationException $e) {
                foreach ($e->errors() as $field => $messages) {
                    $this->addError($field === 'file' ? 'uploads' : "meta.{$field}", ($field === 'file' ? $file->getClientOriginalName().': ' : '').$messages[0]);
                }
            }
        }
        if ($done > 0) {
            $this->flash = trans_choice(':count file added.|:count files added.', $done, ['count' => $done]);
            $this->uploads = [];
            $this->meta = [...$this->meta, 'caption' => '', 'tooth_number' => ''];
        }
    }

    public function preview(int $id): void
    {
        $this->viewing = $this->patient->files()->findOrFail($id)->id;
        $this->modal('file-view')->show();
    }

    public function updatedKind(): void
    {
        $this->viewing = null;
    }

    public function askRemove(int $id): void
    {
        Gate::authorize('visits.create');
        $this->removingId = $id;
        $this->removeReason = '';
        $this->resetErrorBag();
    }

    public function remove(PatientFiles $files): void
    {
        Gate::authorize('visits.create');
        try {
            $files->remove($this->patient->files()->findOrFail($this->removingId), $this->removeReason);
        } catch (ValidationException $e) {
            $this->addError('removeReason', collect($e->errors())->flatten()->first());

            return;
        }
        if ($this->viewing === $this->removingId) {
            $this->viewing = null;
        }
        $this->removingId = null;
        $this->flash = __('File removed.');
    }

    public function with(): array
    {
        $files = $this->patient->files()
            ->with(['media', 'creator:id,name', 'visit:id,visit_date'])
            ->when(! $this->showRemoved, fn ($q) => $q->listed())
            ->when($this->kind !== '', fn ($q) => $q->where('kind', $this->kind))
            ->when($this->visitId, fn ($q) => $q->orderByRaw('visit_id = ? desc', [$this->visitId]))
            ->orderByDesc('taken_on')->orderByDesc('id')
            ->get();

        return [
            'files' => $files,
            'kinds' => FileKind::cases(),
            'canUpload' => Gate::allows('visits.create') && $this->patient->merged_into_id === null,
            'current' => $this->viewing ? $files->firstWhere('id', $this->viewing) ?? $this->patient->files()->find($this->viewing) : null,
        ];
    }
}; ?>

<div class="flex flex-col gap-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <flux:heading size="lg">{{ __('Files') }}</flux:heading>
        <div class="flex flex-wrap items-center gap-3">
            <flux:select wire:model.live="kind" size="sm" class="w-36">
                <flux:select.option value="">{{ __('All kinds') }}</flux:select.option>
                @foreach ($kinds as $k)
                    <flux:select.option :value="$k->value">{{ $k->label() }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:checkbox wire:model.live="showRemoved" :label="__('Show removed')" />
        </div>
    </div>

    @if ($flash)
        <flux:callout variant="success" icon="check-circle" :heading="$flash" />
    @endif

    @if ($canUpload)
        <form wire:submit="upload" class="grid gap-3 rounded-lg border border-dashed border-zinc-300 p-3 sm:grid-cols-6 dark:border-zinc-600">
            <div class="sm:col-span-2">
                <flux:input type="file" wire:model="uploads" multiple accept="image/jpeg,image/png,image/webp,application/pdf" size="sm" :label="__('X-ray, photo or PDF (max 10 MB)')" />
                <div wire:loading wire:target="uploads" class="mt-1 text-xs text-zinc-500">{{ __('Uploading…') }}</div>
            </div>
            <flux:select wire:model="meta.kind" size="sm" :label="__('Kind')">
                @foreach ($kinds as $k)
                    <flux:select.option :value="$k->value">{{ $k->label() }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:input wire:model="meta.caption" size="sm" :label="__('Caption')" :placeholder="__('e.g. OPG, pre-op')" />
            <flux:input wire:model="meta.tooth_number" size="sm" :label="__('Tooth')" maxlength="2" />
            <flux:input type="date" wire:model="meta.taken_on" size="sm" :label="__('Taken on')" />
            <div class="flex flex-col gap-1 sm:col-span-6">
                @foreach (['kind', 'caption', 'tooth_number', 'taken_on'] as $f)
                    <flux:error :name="'meta.'.$f" />
                @endforeach
                @foreach ($errors->get('uploads*') as $messages)
                    @foreach ((array) $messages as $m)
                        <flux:text class="text-sm text-red-600">{{ $m }}</flux:text>
                    @endforeach
                @endforeach
                <flux:button type="submit" size="sm" variant="primary" icon="arrow-up-tray" class="self-start" wire:loading.attr="disabled">{{ __('Add files') }}</flux:button>
            </div>
        </form>
    @endif

    <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
        @forelse ($files as $f)
            <div wire:key="file-{{ $f->id }}" @class(['flex flex-col overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700', 'opacity-50' => $f->removed_at, 'ring-2 ring-indigo-400' => $visitId && $f->visit_id === $visitId])>
                @if ($f->isImage())
                    <button type="button" wire:click="preview({{ $f->id }})" class="block aspect-[4/3] bg-zinc-100 dark:bg-zinc-800">
                        <img src="{{ route('files.show', [$f, 'thumb']) }}" alt="{{ $f->caption ?? $f->kind->label() }}" class="size-full object-contain" loading="lazy">
                    </button>
                @else
                    <a href="{{ route('files.show', $f) }}" target="_blank" class="flex aspect-[4/3] flex-col items-center justify-center gap-1 bg-zinc-100 text-zinc-500 dark:bg-zinc-800">
                        <flux:icon name="document" class="size-10" />
                        <span class="text-xs">PDF</span>
                    </a>
                @endif
                <div class="flex flex-col gap-0.5 p-2 text-xs">
                    <div class="flex items-center gap-1 font-medium">
                        <flux:icon :name="$f->kind->icon()" class="size-3.5" />
                        <span class="truncate">{{ $f->caption ?: $f->kind->label() }}</span>
                    </div>
                    <div class="text-zinc-500">
                        {{ $f->taken_on->format('j M Y') }}
                        {{ $f->tooth_number ? '· '.__('tooth :t', ['t' => $f->tooth_number]) : '' }}
                        {{ $f->creator ? '· '.$f->creator->name : '' }}
                    </div>
                    @if ($f->removed_at)
                        <div class="text-red-600">{{ __('Removed: :reason', ['reason' => $f->remove_reason]) }}</div>
                    @elseif ($canUpload)
                        @if ($removingId === $f->id)
                            <form wire:submit="remove" class="mt-1 flex flex-col gap-1">
                                <flux:input wire:model="removeReason" size="xs" :placeholder="__('Why remove it?')" />
                                <flux:error name="removeReason" />
                                <div class="flex gap-1">
                                    <flux:button type="submit" size="xs" variant="danger">{{ __('Remove') }}</flux:button>
                                    <flux:button size="xs" variant="ghost" wire:click="$set('removingId', null)">{{ __('Keep') }}</flux:button>
                                </div>
                            </form>
                        @else
                            <flux:button size="xs" variant="ghost" class="self-start" wire:click="askRemove({{ $f->id }})">{{ __('Remove') }}</flux:button>
                        @endif
                    @endif
                </div>
            </div>
        @empty
            <flux:text class="col-span-full">{{ __('No files yet.') }}</flux:text>
        @endforelse
    </div>

    <flux:modal name="file-view" class="w-full max-w-5xl">
        @if ($current)
            <div class="flex flex-col gap-3">
                <flux:heading>{{ $current->caption ?: $current->kind->label() }} · {{ $current->taken_on->format('j M Y') }}</flux:heading>
                <img src="{{ route('files.show', $current) }}" alt="{{ $current->caption ?? $current->kind->label() }}" class="max-h-[75vh] w-full object-contain">
                <div class="flex gap-2">
                    <flux:button size="sm" icon="arrow-top-right-on-square" :href="route('files.show', $current)" target="_blank">{{ __('Open full size') }}</flux:button>
                    <flux:button size="sm" icon="arrow-down-tray" :href="route('files.show', [$current, 'download'])">{{ __('Download') }}</flux:button>
                </div>
            </div>
        @endif
    </flux:modal>
</div>
