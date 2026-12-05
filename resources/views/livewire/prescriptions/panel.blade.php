<?php

use App\Actions\Prescriptions\Prescriptions;
use App\Actions\Prescriptions\PrescriptionTemplates;
use App\Actions\Prescriptions\PrintPrescription;
use App\Actions\Prescriptions\ShareLinks;
use App\Authorization\VisitAccess;
use App\Enums\AlertType;
use App\Enums\MedicineRoute;
use App\Enums\PrescriptionStatus;
use App\Models\Medicine;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Models\Visit;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

/*
 * The prescription panel inside a visit (M06-03): search the catalog, add lines with the
 * doctor's own directions, advice and follow-up, then issue. Quick choices only fill in
 * text; nothing is calculated. Issued prescriptions of the visit are listed above.
 */
new class extends Component {
    public Visit $visit;

    public string $search = '';

    public ?int $editingItemId = null;

    public array $line = [];

    public array $details = ['advice' => '', 'follow_up_on' => '', 'wants_print' => false];

    public ?string $flash = null;

    /** A pending cancel / replace: ['kind' => cancel|replace, 'id' => int]. */
    public ?array $acting = null;

    public string $reason = '';

    /** The link just made — shown once (only its hash is stored): ['rx' => id, 'url' => …, 'expires' => …]. */
    public ?array $newLink = null;

    /** Templates (M06-07) */
    public string $templateId = '';

    public string $templateName = '';

    public bool $savingTemplate = false;

    public bool $managingTemplates = false;

    public const FREQUENCIES = ['1+0+1', '1+1+1', '0+0+1', '1+0+0', '1+1+1+1'];

    public const DURATIONS = ['3 days', '5 days', '7 days', '10 days'];

    public const INSTRUCTIONS = ['After meals', 'Before meals', 'খাবারের পরে', 'খাবারের আগে', 'When needed for pain'];

    public function mount(Visit $visit): void
    {
        Gate::authorize('prescriptions.view');
        $this->visit = $visit;
        $this->resetLine();
        $this->loadDetails();
    }

    private function loadDetails(): void
    {
        $draft = $this->draft();
        $this->details = $draft
            ? ['advice' => (string) $draft->advice, 'follow_up_on' => (string) $draft->follow_up_on?->toDateString(), 'wants_print' => $draft->wants_print]
            : ['advice' => '', 'follow_up_on' => '', 'wants_print' => false];
    }

    private function draft(): ?Prescription
    {
        return $this->visit->prescriptions()->where('status', PrescriptionStatus::Draft->value)->first();
    }

    private function resetLine(): void
    {
        $this->editingItemId = null;
        $this->line = ['medicine_id' => null, 'dose' => '', 'frequency' => '', 'duration' => '', 'quantity' => '', 'route' => '', 'instructions' => ''];
    }

    public function pick(int $medicineId): void
    {
        $this->line['medicine_id'] = Medicine::query()->active()->findOrFail($medicineId)->id;
        $this->search = '';
        $this->resetErrorBag();
    }

    /** Quick choices: put the text in the field; the doctor can still edit it. */
    public function quick(string $field, string $value): void
    {
        abort_unless(in_array($field, ['frequency', 'duration', 'instructions'], true), 404);
        $this->line[$field] = $value;
    }

    public function saveLine(Prescriptions $rx): void
    {
        $this->resetErrorBag();
        $this->flash = null;
        try {
            if ($this->editingItemId) {
                $rx->updateItem($this->item($this->editingItemId), $this->line);
            } else {
                $rx->addItem($this->draft() ?? $rx->draftFor($this->visit), $this->line);
            }
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError($field === 'prescription' ? 'prescription' : "line.{$field}", $messages[0]);
            }

            return;
        }
        $this->resetLine();
    }

    public function editLine(int $id): void
    {
        $item = $this->item($id);
        $this->editingItemId = $item->id;
        $this->line = [
            'medicine_id' => $item->medicine_id, 'dose' => (string) $item->dose, 'frequency' => (string) $item->frequency,
            'duration' => (string) $item->duration, 'quantity' => (string) $item->quantity,
            'route' => (string) $item->route?->value, 'instructions' => (string) $item->instructions,
        ];
        $this->resetErrorBag();
    }

    public function cancelLine(): void
    {
        $this->resetLine();
        $this->resetErrorBag();
    }

    public function removeLine(int $id, Prescriptions $rx): void
    {
        $this->run(fn () => $rx->removeItem($this->item($id)));
        if ($this->editingItemId === $id) {
            $this->resetLine();
        }
    }

    public function move(int $id, int $direction, Prescriptions $rx): void
    {
        $this->run(fn () => $rx->moveItem($this->item($id), $direction));
    }

    public function updatedDetails(): void
    {
        $draft = $this->draft();
        if ($draft) {
            $this->run(fn () => app(Prescriptions::class)->updateDetails($draft, $this->details), 'details');
        }
    }

    public function issue(Prescriptions $rx): void
    {
        $draft = $this->draft();
        if ($draft === null) {
            $this->addError('prescription', __('Add at least one medicine before issuing.'));

            return;
        }
        $this->run(function () use ($rx, $draft) {
            $rx->updateDetails($draft, $this->details);
            $issued = $rx->issue($draft);
            $this->flash = __('Prescription :no issued.', ['no' => $issued->prescription_no]);
            $this->details = ['advice' => '', 'follow_up_on' => '', 'wants_print' => false];
            $this->resetLine();
        }, 'details');
    }

    public function ask(string $kind, int $id): void
    {
        abort_unless(in_array($kind, ['cancel', 'replace'], true), 404);
        $this->acting = ['kind' => $kind, 'id' => $id];
        $this->reason = '';
        $this->resetErrorBag();
    }

    public function confirm(Prescriptions $rx): void
    {
        if ($this->acting === null) {
            return;
        }
        $this->resetErrorBag();
        $this->flash = null;
        $target = $this->visit->prescriptions()->findOrFail($this->acting['id']);
        try {
            if ($this->acting['kind'] === 'cancel') {
                $rx->cancel($target, $this->reason);
                $this->flash = __('Prescription :no cancelled.', ['no' => $target->prescription_no]);
            } else {
                $rx->replace($target, $this->reason);
                $this->loadDetails();
                $this->flash = __('Correct the copy below and issue it; :no stays valid until then.', ['no' => $target->prescription_no]);
            }
        } catch (ValidationException $e) {
            $this->addError('reason', collect($e->errors())->flatten()->first());

            return;
        }
        $this->acting = null;
    }

    /** The patient asks for a printed copy after it was issued. */
    public function wantPrint(int $id, PrintPrescription $printing): void
    {
        $this->resetErrorBag();
        try {
            $printing->setWantsPrint($this->visit->prescriptions()->findOrFail($id), true);
        } catch (ValidationException $e) {
            $this->addError('prescription', collect($e->errors())->flatten()->first());
        }
    }

    public function share(int $id, ShareLinks $links): void
    {
        $this->resetErrorBag();
        try {
            ['share' => $share, 'url' => $url] = $links->create($this->visit->prescriptions()->findOrFail($id));
        } catch (ValidationException $e) {
            $this->addError('prescription', collect($e->errors())->flatten()->first());

            return;
        }
        $this->newLink = ['rx' => $id, 'url' => $url, 'expires' => $share->expires_at?->format('j M Y')];
    }

    public function revokeLink(int $shareId, ShareLinks $links): void
    {
        $share = \App\Models\PrescriptionShare::query()
            ->whereHas('prescription', fn ($q) => $q->where('visit_id', $this->visit->id))
            ->findOrFail($shareId);
        $links->revoke($share);
        if ($this->newLink && $this->newLink['rx'] === $share->prescription_id) {
            $this->newLink = null;
        }
    }

    public function applyTemplate(PrescriptionTemplates $templates, Prescriptions $rx): void
    {
        $this->resetErrorBag();
        $this->flash = null;
        $template = $templates->mine()->firstWhere('id', (int) $this->templateId);
        if ($template === null) {
            $this->addError('template', __('Choose one of your templates.'));

            return;
        }
        try {
            $result = $templates->apply($template, $this->draft() ?? $rx->draftFor($this->visit));
        } catch (ValidationException $e) {
            $this->addError('template', collect($e->errors())->flatten()->first());

            return;
        }
        $this->templateId = '';
        $this->loadDetails();
        $this->flash = trans_choice(':count line added from ":name" — check each one before issuing.|:count lines added from ":name" — check each one before issuing.', $result['added'], ['count' => $result['added'], 'name' => $template->name])
            .($result['skipped'] ? ' '.__('Left out (no longer in use): :list.', ['list' => implode(', ', $result['skipped'])]) : '');
    }

    public function saveTemplate(PrescriptionTemplates $templates): void
    {
        $this->resetErrorBag();
        $draft = $this->draft();
        if ($draft === null) {
            return;
        }
        try {
            $t = $templates->saveFrom($draft, $this->templateName);
        } catch (ValidationException $e) {
            $this->addError('templateName', collect($e->errors())->flatten()->first());

            return;
        }
        $this->savingTemplate = false;
        $this->templateName = '';
        $this->flash = __('Saved as template ":name".', ['name' => $t->name]);
    }

    public function deleteTemplate(int $id, PrescriptionTemplates $templates): void
    {
        $template = $templates->mine()->firstWhere('id', $id);
        abort_if($template === null, 404);
        $templates->delete($template);
    }

    public function discard(Prescriptions $rx): void
    {
        $draft = $this->draft();
        if ($draft) {
            $this->run(fn () => $rx->discard($draft));
            $this->resetLine();
            $this->loadDetails();
        }
    }

    private function run(callable $action, string $prefix = ''): void
    {
        $this->resetErrorBag();
        try {
            $action();
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError($field === 'prescription' || $prefix === '' ? 'prescription' : "{$prefix}.{$field}", $messages[0]);
            }
        }
    }

    private function item(int $id): PrescriptionItem
    {
        return PrescriptionItem::query()->whereHas('prescription', fn ($q) => $q->where('visit_id', $this->visit->id))->findOrFail($id);
    }

    public function with(): array
    {
        $draft = $this->draft()?->load(['items', 'replaces:id,prescription_no']);
        $term = trim($this->search);
        $user = auth()->user();
        $canCreate = $this->visit->isOpen() && VisitAccess::mayWrite($user, $this->visit, 'prescriptions.create');
        $canVoid = VisitAccess::mayWrite($user, $this->visit, 'prescriptions.void');

        return [
            'draft' => $draft,
            'issued' => $issued = $this->visit->prescriptions()->inHistory()
                ->with(['items', 'replacement:id,replaces_id,prescription_no,status', 'replaces:id,prescription_no', 'shares.sharer:id,name'])
                ->latest('id')->get(),
            'mayPrint' => $issued->mapWithKeys(fn (Prescription $p) => [$p->id => app(PrintPrescription::class)->mayPrint($user, $p)])->all(),
            'canAskPrint' => setting('prescriptions.printing_enabled') && $user?->can('prescriptions.print'),
            'canShare' => (bool) $user?->can('prescriptions.print'),
            'templates' => app(PrescriptionTemplates::class)->mine(),
            'results' => mb_strlen($term) >= 2
                ? Medicine::query()->active()->search($term)->orderBy('generic_name')->orderBy('strength')->limit(12)->get()
                : collect(),
            'chosen' => $this->line['medicine_id'] ? Medicine::find($this->line['medicine_id']) : null,
            // A new prescription only while the visit is open; a replacement any time.
            'canWrite' => $draft?->replaces_id !== null ? $canVoid : $canCreate,
            'canVoid' => $canVoid,
            'allergies' => Gate::allows('patients.view_alerts')
                ? $this->visit->patient->activeAlerts->whereIn('type', [AlertType::Allergy, AlertType::Medication])
                : collect(),
            'routes' => MedicineRoute::cases(),
            'frequencies' => self::FREQUENCIES,
            'durations' => self::DURATIONS,
            'instructionChoices' => self::INSTRUCTIONS,
        ];
    }
}; ?>

<div class="flex flex-col gap-4">
    <div class="flex items-center justify-between">
        <flux:heading size="lg">{{ __('Prescription') }}</flux:heading>
    </div>

    @if ($allergies->isNotEmpty())
        <div class="rounded-md bg-red-50 px-3 py-2 text-sm text-red-800 dark:bg-red-950 dark:text-red-200">
            <span class="font-semibold">⚠ {{ __('Check before prescribing:') }}</span>
            {{ $allergies->map(fn ($a) => $a->type->label().': '.$a->title)->implode(' · ') }}
        </div>
    @endif

    @if ($flash)
        <flux:callout variant="success" icon="check-circle" :heading="$flash" />
    @endif

    {{-- Issued in this visit --}}
    @foreach ($issued as $p)
        <div wire:key="rx-{{ $p->id }}" @class(['rounded-lg border border-zinc-200 p-3 text-sm dark:border-zinc-700', 'opacity-60' => ! $p->status->isCurrent()])>
            <div class="mb-1 flex flex-wrap items-center gap-2">
                <span class="font-mono font-medium">{{ $p->prescription_no }}</span>
                <flux:badge size="sm" :color="$p->status->color()">{{ $p->status->label() }}</flux:badge>
                <span class="text-xs text-zinc-500">{{ $p->issued_at?->format('j M Y, H:i') }}</span>
                @if ($p->replaces)
                    <span class="text-xs text-zinc-500">{{ __('replaces :no', ['no' => $p->replaces->prescription_no]) }} {{ $p->replace_reason ? '('.$p->replace_reason.')' : '' }}</span>
                @endif
                @if ($p->status === \App\Enums\PrescriptionStatus::Replaced && $p->replacement)
                    <span class="text-xs text-zinc-500">{{ __('replaced by :no', ['no' => $p->replacement->prescription_no]) }}</span>
                @endif
                @if ($p->status === \App\Enums\PrescriptionStatus::Cancelled)
                    <span class="text-xs text-zinc-500">{{ __('Cancelled: :reason', ['reason' => $p->cancel_reason]) }}</span>
                @endif
                <span class="ms-auto flex gap-1">
                    @if ($mayPrint[$p->id])
                        <flux:button size="xs" icon="printer" :href="route('prescriptions.print', $p)" target="_blank">{{ __('Print') }}</flux:button>
                    @elseif ($canAskPrint && $p->status->isCurrent() && ! $p->wants_print)
                        <flux:button size="xs" variant="ghost" icon="printer" wire:click="wantPrint({{ $p->id }})">{{ __('Patient wants a printed copy') }}</flux:button>
                    @endif
                    @if ($canShare && $p->status->isCurrent())
                        <flux:button size="xs" variant="ghost" icon="link" wire:click="share({{ $p->id }})">{{ __('Share link') }}</flux:button>
                    @endif
                </span>
                @if ($canVoid && $p->status->isCurrent() && ! $draft)
                    <span class="flex gap-1">
                        <flux:button size="xs" variant="ghost" wire:click="ask('replace', {{ $p->id }})">{{ __('Replace') }}</flux:button>
                        <flux:button size="xs" variant="ghost" wire:click="ask('cancel', {{ $p->id }})">{{ __('Cancel') }}</flux:button>
                    </span>
                @endif
            </div>
            <ol class="list-decimal ps-5">
                @foreach ($p->items as $it)
                    <li wire:key="rxi-{{ $it->id }}"><span class="font-medium">{{ $it->medicineLabel() }}</span> <span class="text-zinc-500">{{ $it->directions() }}</span></li>
                @endforeach
            </ol>
            @if ($p->advice)
                <div class="mt-1 whitespace-pre-line text-zinc-600 dark:text-zinc-300">{{ $p->advice }}</div>
            @endif
            @if ($p->follow_up_on)
                <div class="mt-1 text-xs">{{ __('Follow-up: :date', ['date' => $p->follow_up_on->format('D j M Y')]) }}</div>
            @endif
            @if ($newLink && $newLink['rx'] === $p->id)
                <div class="mt-2 flex flex-col gap-1 rounded-md bg-sky-50 p-2 dark:bg-sky-950" x-data="{ copied: false }">
                    <div class="text-xs">{{ __('Send this link to the patient. It works until :date and is shown only now.', ['date' => $newLink['expires']]) }}</div>
                    <div class="flex items-center gap-2">
                        <input type="text" readonly value="{{ $newLink['url'] }}" class="w-full rounded border border-zinc-300 bg-white px-2 py-1 font-mono text-xs dark:border-zinc-600 dark:bg-zinc-900" onclick="this.select()">
                        <flux:button size="xs" icon="clipboard" x-on:click="navigator.clipboard.writeText('{{ $newLink['url'] }}'); copied = true">
                            <span x-text="copied ? '{{ __('Copied') }}' : '{{ __('Copy') }}'">{{ __('Copy') }}</span>
                        </flux:button>
                    </div>
                </div>
            @endif
            @php $links = $p->shares->where('channel', \App\Enums\ShareChannel::Link)->whereNull('revoked_at')->filter(fn ($l) => $l->expires_at?->isFuture()); @endphp
            @foreach ($links as $l)
                <div class="mt-1 flex flex-wrap items-center gap-2 text-xs text-zinc-500" wire:key="sl-{{ $l->id }}">
                    <flux:icon name="link" class="size-3" />
                    {{ __('Link by :name, until :date', ['name' => $l->sharer?->name ?? '?', 'date' => $l->expires_at->format('j M')]) }}
                    · {{ $l->open_count ? trans_choice('opened once|opened :count times', $l->open_count, ['count' => $l->open_count]) : __('not opened yet') }}
                    @if ($canShare)
                        <flux:button size="xs" variant="ghost" wire:click="revokeLink({{ $l->id }})" wire:confirm="{{ __('Switch this link off?') }}">{{ __('Revoke') }}</flux:button>
                    @endif
                </div>
            @endforeach
            @php $prints = $p->shares->where('channel', \App\Enums\ShareChannel::Print); @endphp
            @if ($prints->isNotEmpty())
                <div class="mt-1 text-xs text-zinc-500">
                    {{ trans_choice('Printed once|Printed :count times', $prints->count(), ['count' => $prints->count()]) }}
                    · {{ __('last :when by :name', ['when' => $prints->last()->shared_at->format('j M, H:i'), 'name' => $prints->last()->sharer?->name ?? '?']) }}
                </div>
            @endif
            @if ($acting && $acting['id'] === $p->id)
                <form wire:submit="confirm" class="mt-2 flex flex-wrap items-end gap-2 border-t border-zinc-200 pt-2 dark:border-zinc-700">
                    <flux:input wire:model="reason" size="sm" class="min-w-64"
                        :label="$acting['kind'] === 'cancel' ? __('Why cancel it?') : __('Why replace it?')"
                        :placeholder="$acting['kind'] === 'cancel' ? __('e.g. written for the wrong patient') : __('e.g. dose corrected')" />
                    <flux:button type="submit" size="sm" :variant="$acting['kind'] === 'cancel' ? 'danger' : 'primary'">{{ $acting['kind'] === 'cancel' ? __('Cancel prescription') : __('Start the corrected copy') }}</flux:button>
                    <flux:button size="sm" variant="ghost" wire:click="$set('acting', null)">{{ __('Back') }}</flux:button>
                    <div class="w-full"><flux:error name="reason" /></div>
                </form>
            @endif
        </div>
    @endforeach

    @if ($canWrite)
        @if ($draft?->replaces)
            <flux:callout variant="warning" icon="arrow-path" :heading="__('Corrected copy of :no', ['no' => $draft->replaces->prescription_no])" :text="$draft->replace_reason" />
        @endif
        {{-- The draft's lines --}}
        @if ($draft && $draft->items->isNotEmpty())
            <div class="flex flex-col divide-y divide-zinc-100 rounded-lg border border-amber-200 text-sm dark:divide-zinc-800 dark:border-amber-900">
                @foreach ($draft->items as $i => $it)
                    <div wire:key="dl-{{ $it->id }}" @class(['flex flex-wrap items-center justify-between gap-2 px-3 py-2', 'bg-amber-50 dark:bg-amber-950' => $editingItemId === $it->id])>
                        <span>
                            <span class="me-1 text-zinc-500">{{ $i + 1 }}.</span>
                            <span class="font-medium">{{ $it->medicineLabel() }}</span>
                            <span class="text-zinc-500">{{ $it->directions() }}</span>
                            {{ $it->quantity ? '· '.__('Qty: :q', ['q' => $it->quantity]) : '' }}
                        </span>
                        <span class="flex gap-1">
                            <flux:button size="xs" variant="ghost" icon="chevron-up" wire:click="move({{ $it->id }}, -1)" :aria-label="__('Move up')" :disabled="$i === 0" />
                            <flux:button size="xs" variant="ghost" icon="chevron-down" wire:click="move({{ $it->id }}, 1)" :aria-label="__('Move down')" :disabled="$i === $draft->items->count() - 1" />
                            <flux:button size="xs" variant="ghost" icon="pencil-square" wire:click="editLine({{ $it->id }})" :aria-label="__('Edit')" />
                            <flux:button size="xs" variant="ghost" icon="x-mark" wire:click="removeLine({{ $it->id }})" :aria-label="__('Remove')" />
                        </span>
                    </div>
                @endforeach
            </div>
        @endif

        {{-- Templates: fill the draft from a saved set; still reviewed line by line --}}
        @if ($templates->isNotEmpty() || ($draft && $draft->items->isNotEmpty()))
            <div class="flex flex-wrap items-end gap-2">
                @if ($templates->isNotEmpty())
                    <flux:select wire:model="templateId" size="sm" :label="__('Use a template')" class="min-w-56">
                        <flux:select.option value="">{{ __('Choose…') }}</flux:select.option>
                        @foreach ($templates as $t)
                            <flux:select.option :value="$t->id">{{ $t->name }} ({{ count($t->lines) }})</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:button size="sm" wire:click="applyTemplate">{{ __('Add its medicines') }}</flux:button>
                    <flux:button size="sm" variant="ghost" wire:click="$toggle('managingTemplates')">{{ __('My templates') }}</flux:button>
                @endif
                @if ($draft && $draft->items->isNotEmpty() && ! $savingTemplate)
                    <flux:button size="sm" variant="ghost" icon="bookmark" wire:click="$set('savingTemplate', true)">{{ __('Save as template') }}</flux:button>
                @endif
            </div>
            <flux:error name="template" />
            @if ($savingTemplate)
                <form wire:submit="saveTemplate" class="flex flex-wrap items-end gap-2">
                    <flux:input wire:model="templateName" size="sm" :label="__('Template name')" :placeholder="__('e.g. Extraction aftercare')" class="min-w-56" />
                    <flux:button type="submit" size="sm" variant="primary">{{ __('Save') }}</flux:button>
                    <flux:button size="sm" variant="ghost" wire:click="$set('savingTemplate', false)">{{ __('Cancel') }}</flux:button>
                    <div class="w-full"><flux:error name="templateName" /></div>
                </form>
            @endif
            @if ($managingTemplates)
                <div class="flex flex-col divide-y divide-zinc-100 rounded border border-zinc-200 text-sm dark:divide-zinc-800 dark:border-zinc-700">
                    @foreach ($templates as $t)
                        <div class="flex items-center justify-between px-3 py-1.5" wire:key="tpl-{{ $t->id }}">
                            <span>{{ $t->name }} <span class="text-xs text-zinc-500">{{ trans_choice(':count medicine|:count medicines', count($t->lines), ['count' => count($t->lines)]) }} · {{ __('used :n times', ['n' => $t->times_used]) }}</span></span>
                            <flux:button size="xs" variant="ghost" icon="trash" wire:click="deleteTemplate({{ $t->id }})" wire:confirm="{{ __('Delete this template?') }}" :aria-label="__('Delete')" />
                        </div>
                    @endforeach
                </div>
            @endif
        @endif

        {{-- Add / edit a line --}}
        <form wire:submit="saveLine" class="flex flex-col gap-3 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
            @if ($chosen)
                <div class="flex items-center justify-between gap-2">
                    <span class="font-medium">{{ $chosen->label() }}</span>
                    <flux:button size="xs" variant="ghost" wire:click="$set('line.medicine_id', null)">{{ __('Change medicine') }}</flux:button>
                </div>
                <div class="grid gap-3 sm:grid-cols-4">
                    <flux:input wire:model="line.dose" size="sm" :label="__('Dose')" :placeholder="__('1 tablet')" />
                    <flux:input wire:model="line.frequency" size="sm" :label="__('How often')" placeholder="1+0+1" />
                    <flux:input wire:model="line.duration" size="sm" :label="__('For how long')" :placeholder="__('5 days')" />
                    <flux:input wire:model="line.quantity" size="sm" :label="__('Quantity')" :placeholder="__('15 tablets')" />
                </div>
                <div class="flex flex-wrap gap-1 text-xs">
                    @foreach ($frequencies as $f)
                        <flux:button size="xs" wire:click="quick('frequency', '{{ $f }}')">{{ $f }}</flux:button>
                    @endforeach
                    <span class="mx-1 text-zinc-300">|</span>
                    @foreach ($durations as $d)
                        <flux:button size="xs" wire:click="quick('duration', '{{ $d }}')">{{ __($d) }}</flux:button>
                    @endforeach
                </div>
                <div class="grid gap-3 sm:grid-cols-4">
                    <div class="sm:col-span-3">
                        <flux:input wire:model="line.instructions" size="sm" :label="__('Instructions')" :placeholder="__('After meals')" />
                    </div>
                    <flux:select wire:model="line.route" size="sm" :label="__('Route')">
                        <flux:select.option value="">{{ __('Usual') }}</flux:select.option>
                        @foreach ($routes as $r)
                            <flux:select.option :value="$r->value">{{ $r->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
                <div class="flex flex-wrap gap-1 text-xs">
                    @foreach ($instructionChoices as $text)
                        <flux:button size="xs" wire:click="quick('instructions', '{{ $text }}')">{{ $text }}</flux:button>
                    @endforeach
                </div>
                <div class="flex gap-2">
                    <flux:button type="submit" size="sm" variant="primary" :icon="$editingItemId ? 'check' : 'plus'">{{ $editingItemId ? __('Save line') : __('Add to prescription') }}</flux:button>
                    @if ($editingItemId)
                        <flux:button size="sm" variant="ghost" wire:click="cancelLine">{{ __('Cancel') }}</flux:button>
                    @endif
                </div>
            @else
                <flux:input wire:model.live.debounce.250ms="search" icon="magnifying-glass" size="sm" :placeholder="__('Search medicine: generic or brand name, strength')" />
                @if ($results->isNotEmpty())
                    <div class="flex flex-col divide-y divide-zinc-100 rounded border border-zinc-200 text-sm dark:divide-zinc-800 dark:border-zinc-700">
                        @foreach ($results as $m)
                            <button type="button" wire:key="mr-{{ $m->id }}" wire:click="pick({{ $m->id }})" class="px-3 py-1.5 text-start hover:bg-zinc-50 dark:hover:bg-zinc-800">
                                {{ $m->label() }}
                            </button>
                        @endforeach
                    </div>
                @elseif (mb_strlen(trim($search)) >= 2)
                    <flux:text class="text-sm">{{ __('No medicine found. Ask the manager to add it to the catalog.') }}</flux:text>
                @endif
            @endif
            @foreach (['medicine_id', 'dose', 'frequency', 'duration', 'quantity', 'route', 'instructions'] as $f)
                <flux:error :name="'line.'.$f" />
            @endforeach
        </form>

        {{-- Advice, follow-up, issue --}}
        @if ($draft)
            <div class="grid gap-3 sm:grid-cols-3">
                <div class="sm:col-span-2">
                    <flux:textarea wire:model.blur="details.advice" rows="3" :label="__('Advice')" :placeholder="__('e.g. Warm salt-water rinses; avoid hard food on the left side')" />
                </div>
                <div class="flex flex-col gap-3">
                    <flux:input type="date" wire:model.blur="details.follow_up_on" :label="__('Follow-up')" />
                    <flux:checkbox wire:model.live="details.wants_print" :label="__('Patient wants a printed copy')" />
                </div>
            </div>
            @foreach (['advice', 'follow_up_on', 'wants_print'] as $f)
                <flux:error :name="'details.'.$f" />
            @endforeach
            <div class="flex flex-wrap gap-2">
                <flux:button variant="primary" icon="check-badge" wire:click="issue" wire:confirm="{{ __('Issue this prescription? After this it can only be cancelled or replaced.') }}">
                    {{ $draft->replaces ? __('Issue corrected prescription') : __('Issue prescription') }}
                </flux:button>
                <flux:button variant="ghost" wire:click="discard" wire:confirm="{{ __('Throw away this draft?') }}">{{ __('Discard draft') }}</flux:button>
            </div>
        @endif
        <flux:error name="prescription" />
    @elseif ($issued->isEmpty())
        <flux:text class="text-sm">{{ __('No prescription in this visit.') }}</flux:text>
    @endif
</div>
