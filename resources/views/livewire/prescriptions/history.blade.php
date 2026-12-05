<?php

use App\Actions\Prescriptions\PrintPrescription;
use App\Actions\Prescriptions\ShareLinks;
use App\Enums\PrescriptionStatus;
use App\Enums\ShareChannel;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\PrescriptionShare;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

/*
 * The patient's Prescriptions tab (M06-08): every prescription issued to them, newest
 * first, with its status (current / cancelled / replaced) and the links between a
 * replaced one and its correction. Staff who print (front desk too) print or share from
 * here; changing a prescription happens in its visit.
 */
new class extends Component {
    public Patient $patient;

    public string $show = 'all'; // all | current

    /** The link just made — shown once: ['rx' => id, 'url' => …, 'expires' => …]. */
    public ?array $newLink = null;

    public function mount(Patient $patient): void
    {
        Gate::authorize('prescriptions.view');
        $this->patient = $patient;
    }

    private function prescription(int $id): Prescription
    {
        return $this->patient->prescriptions()->inHistory()->findOrFail($id);
    }

    public function wantPrint(int $id, PrintPrescription $printing): void
    {
        $this->resetErrorBag();
        try {
            $printing->setWantsPrint($this->prescription($id), true);
        } catch (ValidationException $e) {
            $this->addError('rx', collect($e->errors())->flatten()->first());
        }
    }

    public function share(int $id, ShareLinks $links): void
    {
        $this->resetErrorBag();
        try {
            ['share' => $share, 'url' => $url] = $links->create($this->prescription($id));
        } catch (ValidationException $e) {
            $this->addError('rx', collect($e->errors())->flatten()->first());

            return;
        }
        $this->newLink = ['rx' => $id, 'url' => $url, 'expires' => $share->expires_at?->format('j M Y')];
    }

    public function revokeLink(int $shareId, ShareLinks $links): void
    {
        $share = PrescriptionShare::query()
            ->whereHas('prescription', fn ($q) => $q->where('patient_id', $this->patient->id))
            ->findOrFail($shareId);
        $links->revoke($share);
        if ($this->newLink && $this->newLink['rx'] === $share->prescription_id) {
            $this->newLink = null;
        }
    }

    public function with(PrintPrescription $printing): array
    {
        $user = auth()->user();
        $prescriptions = $this->patient->prescriptions()->inHistory()
            ->when($this->show === 'current', fn ($q) => $q->issued())
            ->with(['items', 'doctor.staff:id,full_name', 'replaces:id,prescription_no', 'replacement:id,replaces_id,prescription_no,status', 'shares.sharer:id,name'])
            ->orderByDesc('issued_at')->orderByDesc('id')
            ->get();

        return [
            'prescriptions' => $prescriptions,
            'mayPrint' => $prescriptions->mapWithKeys(fn (Prescription $p) => [$p->id => $printing->mayPrint($user, $p)])->all(),
            'canAskPrint' => setting('prescriptions.printing_enabled') && $user?->can('prescriptions.print'),
            'canShare' => (bool) $user?->can('prescriptions.print'),
            'canOpenVisit' => Gate::allows('visits.view'),
        ];
    }
}; ?>

<div class="flex flex-col gap-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <flux:heading size="lg">{{ __('Prescriptions') }}</flux:heading>
        <flux:radio.group wire:model.live="show" variant="segmented" size="sm">
            <flux:radio value="all" :label="__('All')" />
            <flux:radio value="current" :label="__('Current only')" />
        </flux:radio.group>
    </div>

    <flux:error name="rx" />

    @forelse ($prescriptions as $p)
        @php
            $current = $p->status === \App\Enums\PrescriptionStatus::Issued;
            $prints = $p->shares->where('channel', \App\Enums\ShareChannel::Print);
            $links = $p->shares->where('channel', \App\Enums\ShareChannel::Link)->whereNull('revoked_at')->filter(fn ($l) => $l->expires_at?->isFuture());
        @endphp
        <flux:card wire:key="ph-{{ $p->id }}" @class(['flex flex-col gap-2', 'opacity-60' => ! $current])>
            <div class="flex flex-wrap items-center gap-2">
                <span class="font-mono font-medium">{{ $p->prescription_no }}</span>
                <flux:badge size="sm" :color="$p->status->color()">{{ $p->status->label() }}</flux:badge>
                <span class="text-sm text-zinc-500">{{ $p->issued_at?->format('j M Y') }} · {{ $p->doctor->staff->full_name ?? '' }}</span>
                @if ($canOpenVisit)
                    <flux:link :href="route('visits.show', $p->visit_id)" wire:navigate class="text-sm">{{ __('Visit') }}</flux:link>
                @endif
                <span class="ms-auto flex flex-wrap gap-1">
                    @if ($mayPrint[$p->id])
                        <flux:button size="xs" icon="printer" :href="route('prescriptions.print', $p)" target="_blank">{{ __('Print') }}</flux:button>
                    @elseif ($canAskPrint && $current && ! $p->wants_print)
                        <flux:button size="xs" variant="ghost" icon="printer" wire:click="wantPrint({{ $p->id }})">{{ __('Patient wants a printed copy') }}</flux:button>
                    @endif
                    @if ($canShare && $current)
                        <flux:button size="xs" variant="ghost" icon="link" wire:click="share({{ $p->id }})">{{ __('Share link') }}</flux:button>
                    @endif
                </span>
            </div>

            @if ($p->replaces)
                <flux:text class="text-xs">{{ __('Replaces :no', ['no' => $p->replaces->prescription_no]) }}{{ $p->replace_reason ? ' — '.$p->replace_reason : '' }}</flux:text>
            @endif
            @if ($p->status === \App\Enums\PrescriptionStatus::Replaced && $p->replacement)
                <flux:text class="text-xs">{{ __('Replaced by :no', ['no' => $p->replacement->prescription_no]) }}</flux:text>
            @endif
            @if ($p->status === \App\Enums\PrescriptionStatus::Cancelled)
                <flux:text class="text-xs">{{ __('Cancelled: :reason', ['reason' => $p->cancel_reason]) }}</flux:text>
            @endif

            <ol class="list-decimal ps-5 text-sm">
                @foreach ($p->items as $it)
                    <li wire:key="phi-{{ $it->id }}">
                        <span class="font-medium">{{ $it->medicineLabel() }}</span>
                        <span class="text-zinc-500">{{ $it->directions() }}</span>
                        {{ $it->quantity ? '· '.$it->quantity : '' }}
                    </li>
                @endforeach
            </ol>
            @if ($p->advice)
                <div class="whitespace-pre-line text-sm text-zinc-600 dark:text-zinc-300">{{ $p->advice }}</div>
            @endif
            @if ($p->follow_up_on)
                <div class="text-xs">{{ __('Follow-up: :date', ['date' => $p->follow_up_on->format('D j M Y')]) }}</div>
            @endif

            @if ($newLink && $newLink['rx'] === $p->id)
                <div class="flex flex-col gap-1 rounded-md bg-sky-50 p-2 dark:bg-sky-950" x-data="{ copied: false }">
                    <div class="text-xs">{{ __('Send this link to the patient. It works until :date and is shown only now.', ['date' => $newLink['expires']]) }}</div>
                    <div class="flex items-center gap-2">
                        <input type="text" readonly value="{{ $newLink['url'] }}" class="w-full rounded border border-zinc-300 bg-white px-2 py-1 font-mono text-xs dark:border-zinc-600 dark:bg-zinc-900" onclick="this.select()">
                        <flux:button size="xs" icon="clipboard" x-on:click="navigator.clipboard.writeText('{{ $newLink['url'] }}'); copied = true">
                            <span x-text="copied ? '{{ __('Copied') }}' : '{{ __('Copy') }}'">{{ __('Copy') }}</span>
                        </flux:button>
                    </div>
                </div>
            @endif
            @foreach ($links as $l)
                <div class="flex flex-wrap items-center gap-2 text-xs text-zinc-500" wire:key="phl-{{ $l->id }}">
                    <flux:icon name="link" class="size-3" />
                    {{ __('Link by :name, until :date', ['name' => $l->sharer?->name ?? '?', 'date' => $l->expires_at->format('j M')]) }}
                    · {{ $l->open_count ? trans_choice('opened once|opened :count times', $l->open_count, ['count' => $l->open_count]) : __('not opened yet') }}
                    @if ($canShare)
                        <flux:button size="xs" variant="ghost" wire:click="revokeLink({{ $l->id }})" wire:confirm="{{ __('Switch this link off?') }}">{{ __('Revoke') }}</flux:button>
                    @endif
                </div>
            @endforeach
            @if ($prints->isNotEmpty())
                <div class="text-xs text-zinc-500">
                    {{ trans_choice('Printed once|Printed :count times', $prints->count(), ['count' => $prints->count()]) }}
                    · {{ __('last :when by :name', ['when' => $prints->last()->shared_at->format('j M, H:i'), 'name' => $prints->last()->sharer?->name ?? '?']) }}
                </div>
            @endif
        </flux:card>
    @empty
        <flux:text>{{ $show === 'current' ? __('No current prescriptions.') : __('No prescriptions yet.') }}</flux:text>
    @endforelse
</div>
