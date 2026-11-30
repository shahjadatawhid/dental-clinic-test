<?php

use App\Actions\Billing\Refunds;
use App\Enums\RefundStatus;
use App\Models\Refund;
use App\Support\Money;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/*
 * Refunds (M07-13): requests waiting for a decision first. Approving writes the payment
 * voucher that pays the money out; rejecting needs a reason.
 */
new #[Title('Refunds')] class extends Component {
    use WithPagination;

    #[Url]
    public string $status = 'requested'; // requested | approved | paid | closed (rejected + cancelled) | all

    public ?int $rejectingId = null;

    public string $rejectReason = '';

    public ?string $flash = null;

    public function mount(): void
    {
        abort_unless(Gate::any(['refunds.request', 'refunds.approve']), 403);
    }

    public function updatingStatus(): void
    {
        $this->resetPage();
    }

    public function approve(int $id, Refunds $refunds): void
    {
        $this->resetErrorBag();
        try {
            $r = $refunds->approve(Refund::findOrFail($id));
        } catch (ValidationException $e) {
            $this->addError('refund', collect($e->errors())->flatten()->first());

            return;
        }
        $this->flash = __('Approved. Pay it out with voucher :no.', ['no' => $r->voucher->voucher_no]);
    }

    public function askReject(int $id): void
    {
        Gate::authorize('refunds.approve');
        $this->rejectingId = $id;
        $this->rejectReason = '';
        $this->resetErrorBag();
    }

    public function reject(Refunds $refunds): void
    {
        $this->resetErrorBag();
        try {
            $refunds->reject(Refund::findOrFail($this->rejectingId), $this->rejectReason);
        } catch (ValidationException $e) {
            $this->addError('rejectReason', collect($e->errors())->flatten()->first());

            return;
        }
        $this->rejectingId = null;
        $this->flash = __('Refund rejected; the money is the patient\'s credit again.');
    }

    public function approveWriteOff(int $id, \App\Actions\Billing\WriteOffs $writeOffs): void
    {
        $this->resetErrorBag();
        try {
            $w = $writeOffs->approve(\App\Models\WriteOff::findOrFail($id));
        } catch (ValidationException $e) {
            $this->addError('refund', collect($e->errors())->flatten()->first());

            return;
        }
        $this->flash = __(':amount written off.', ['amount' => Money::format($w->amount)]);
    }

    public function with(): array
    {
        return [
            'writeOffsWaiting' => \App\Models\WriteOff::query()->with(['patient:id,full_name,patient_code', 'invoice:id,invoice_no,balance', 'creator:id,name'])
                ->where('status', \App\Models\WriteOff::REQUESTED)->latest('id')->get(),
            'refunds' => Refund::query()->with(['patient:id,full_name,patient_code', 'receipt:id,voucher_no', 'invoice:id,invoice_no', 'voucher:id,voucher_no,status', 'creator:id,name', 'decider:id,name'])
                ->when($this->status === 'closed', fn ($q) => $q->whereIn('status', [RefundStatus::Rejected->value, RefundStatus::Cancelled->value]))
                ->when(in_array($this->status, ['requested', 'approved', 'paid'], true), fn ($q) => $q->where('status', $this->status))
                ->latest('id')->paginate(30),
            'waiting' => Refund::query()->where('status', RefundStatus::Requested->value)->count(),
            'canApprove' => Gate::allows('refunds.approve'),
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('Refunds & write-offs') }}</flux:heading>
        <flux:subheading>{{ __('Money given back to patients from what they paid that is not on a bill. Asked for from the patient\'s Billing tab.') }}</flux:subheading>
    </div>

    @if ($writeOffsWaiting->isNotEmpty())
        <flux:card class="flex flex-col gap-2">
            <flux:heading>{{ __('Write-offs waiting (:n)', ['n' => $writeOffsWaiting->count()]) }}</flux:heading>
            @foreach ($writeOffsWaiting as $w)
                <div class="flex flex-wrap items-center justify-between gap-2 text-sm" wire:key="wow{{ $w->id }}">
                    <span>
                        <span class="font-medium">{{ Money::format($w->amount) }}</span>
                        · <flux:link :href="route('billing.invoice', $w->invoice_id)" wire:navigate class="font-mono">{{ $w->invoice->invoice_no }}</flux:link>
                        ({{ __('due :due', ['due' => Money::format($w->invoice->balance)]) }})
                        · {{ $w->patient->full_name }} · {{ $w->reason }}
                        <span class="text-xs text-zinc-500">· {{ __('asked by :name', ['name' => $w->creator?->name ?? '?']) }}</span>
                    </span>
                    @if ($canApprove)
                        <span class="flex gap-1">
                            <flux:button size="xs" variant="primary" wire:click="approveWriteOff({{ $w->id }})" wire:confirm="{{ __('Write off :amount?', ['amount' => Money::format($w->amount)]) }}">{{ __('Approve') }}</flux:button>
                            <flux:button size="xs" variant="ghost" :href="route('billing.invoice', $w->invoice_id)" wire:navigate>{{ __('Open bill to reject') }}</flux:button>
                        </span>
                    @endif
                </div>
            @endforeach
        </flux:card>
    @endif

    <flux:radio.group wire:model.live="status" variant="segmented" size="sm">
        <flux:radio value="requested" :label="__('Waiting (:n)', ['n' => $waiting])" />
        <flux:radio value="approved" :label="__('Approved')" />
        <flux:radio value="paid" :label="__('Paid')" />
        <flux:radio value="closed" :label="__('Rejected / cancelled')" />
        <flux:radio value="all" :label="__('All')" />
    </flux:radio.group>

    @if ($flash)
        <flux:callout variant="success" icon="check-circle" :heading="$flash" />
    @endif
    @error('refund')
        <flux:callout variant="danger" icon="x-circle" :heading="$message" />
    @enderror

    <div class="flex flex-col gap-3">
        @forelse ($refunds as $r)
            <flux:card wire:key="rf-{{ $r->id }}" class="flex flex-col gap-2">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <div class="flex items-center gap-2">
                            <span class="text-lg font-semibold">{{ Money::format($r->amount) }}</span>
                            <flux:badge size="sm" :color="$r->status->color()">{{ $r->status->label() }}</flux:badge>
                            <span class="text-sm text-zinc-500">{{ __('by :method', ['method' => $r->method->label()]) }}</span>
                        </div>
                        <div class="text-sm">
                            <flux:link :href="route('patients.show', ['patient' => $r->patient_id, 'tab' => 'billing'])" wire:navigate>{{ $r->patient->full_name }}</flux:link>
                            <span class="font-mono text-xs text-zinc-500">{{ $r->patient->patient_code }}</span>
                            · {{ __('from :no', ['no' => $r->receipt->voucher_no]) }}
                            {{ $r->invoice ? '· '.__('about :no', ['no' => $r->invoice->invoice_no]) : '' }}
                        </div>
                        <div class="text-sm text-zinc-600 dark:text-zinc-300">{{ $r->reason }}</div>
                        <div class="text-xs text-zinc-500">
                            {{ __('Asked by :name on :date', ['name' => $r->creator?->name ?? '?', 'date' => $r->requested_on->format('j M Y')]) }}
                            {{ $r->decider ? '· '.__(':status by :name', ['status' => $r->status === \App\Enums\RefundStatus::Rejected ? __('rejected') : __('decided'), 'name' => $r->decider->name]) : '' }}
                            {{ $r->decision_note ? '· '.$r->decision_note : '' }}
                        </div>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        @if ($r->voucher)
                            <flux:button size="sm" icon="document-minus" :href="route('expenses.voucher', $r->payment_voucher_id)" wire:navigate>{{ $r->voucher->voucher_no }} · {{ $r->voucher->status->label() }}</flux:button>
                        @endif
                        @if ($canApprove && $r->status === \App\Enums\RefundStatus::Requested)
                            <flux:button size="sm" variant="primary" wire:click="approve({{ $r->id }})" wire:confirm="{{ __('Approve giving back :amount?', ['amount' => Money::format($r->amount)]) }}">{{ __('Approve') }}</flux:button>
                            <flux:button size="sm" variant="ghost" wire:click="askReject({{ $r->id }})">{{ __('Reject') }}</flux:button>
                        @endif
                    </div>
                </div>
                @if ($rejectingId === $r->id)
                    <form wire:submit="reject" class="flex flex-wrap items-end gap-2">
                        <flux:input wire:model="rejectReason" size="sm" :label="__('Why not?')" class="min-w-64" />
                        <flux:button type="submit" size="sm" variant="danger">{{ __('Reject') }}</flux:button>
                        <flux:button size="sm" variant="ghost" wire:click="$set('rejectingId', null)">{{ __('Back') }}</flux:button>
                        <div class="w-full"><flux:error name="rejectReason" /></div>
                    </form>
                @endif
            </flux:card>
        @empty
            <flux:text>{{ __('No refunds here.') }}</flux:text>
        @endforelse
        {{ $refunds->links() }}
    </div>
</div>
