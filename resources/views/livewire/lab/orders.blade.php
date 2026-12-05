<?php

use App\Actions\Lab\LabOrders;
use App\Enums\LabOrderStatus;
use App\Models\Lab;
use App\Models\LabOrder;
use App\Support\Money;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/*
 * Lab orders (M11-02): what is with which lab, and moving each along — send, received
 * back, fitted — or cancel / remake with a reason. Patients are shown by name and code
 * only (enough for the lab coordinator).
 */
new #[Title('Lab orders')] class extends Component {
    use WithPagination;

    #[Url]
    public string $status = 'open'; // open (not sent + at lab + back) | created | sent | received | fitted | cancelled | overdue | all

    #[Url]
    public string $lab = '';

    /** The step being done: ['kind' => send|receive|fit|cancel|remake|cost, 'id' => int]. */
    public ?array $acting = null;

    public string $date = '';

    public string $dueOn = '';

    public string $text = '';

    public ?string $flash = null;

    public function mount(): void
    {
        Gate::authorize('lab.view');
    }

    public function updating(string $p): void
    {
        if (in_array($p, ['status', 'lab'], true)) {
            $this->resetPage();
        }
    }

    #[On('lab-order-saved')]
    public function saved(string $orderNo): void
    {
        $this->flash = __('Lab order :no saved.', ['no' => $orderNo]);
    }

    public function ask(string $kind, int $id): void
    {
        abort_unless(in_array($kind, ['send', 'receive', 'fit', 'cancel', 'remake', 'cost'], true), 404);
        $this->acting = ['kind' => $kind, 'id' => $id];
        $order = LabOrder::findOrFail($id);
        $this->date = today()->toDateString();
        $this->dueOn = (string) $order->due_on?->toDateString();
        $this->text = $kind === 'cost' ? (string) $order->cost : '';
        $this->resetErrorBag();
    }

    public function confirm(LabOrders $orders): void
    {
        if ($this->acting === null) {
            return;
        }
        $order = LabOrder::findOrFail($this->acting['id']);
        $this->resetErrorBag();
        $this->flash = null;
        try {
            $result = match ($this->acting['kind']) {
                'send' => $orders->send($order, $this->date, $this->dueOn ?: null),
                'receive' => $orders->receive($order, $this->date),
                'fit' => $orders->fit($order, $this->date),
                'cancel' => $orders->cancel($order, $this->text),
                'remake' => $orders->remake($order, $this->text),
                'cost' => $orders->setCost($order, $this->text),
            };
        } catch (ValidationException $e) {
            $this->addError('step', collect($e->errors())->flatten()->first());

            return;
        }
        $this->flash = $this->acting['kind'] === 'remake'
            ? __('Remake :no created — send it to the lab when ready.', ['no' => $result->order_no])
            : __(':no updated.', ['no' => $order->order_no]);
        $this->acting = null;
    }

    public function with(): array
    {
        return [
            'orders' => LabOrder::query()
                ->with(['patient:id,full_name,patient_code', 'doctor.staff:id,full_name', 'lab:id,name', 'remakeOf:id,order_no', 'remake:id,remake_of_id,order_no'])
                ->when($this->status === 'open', fn ($q) => $q->whereIn('status', [LabOrderStatus::Created->value, LabOrderStatus::Sent->value, LabOrderStatus::Received->value]))
                ->when($this->status === 'overdue', fn ($q) => $q->overdue())
                ->when(LabOrderStatus::tryFrom($this->status), fn ($q, $s) => $q->where('status', $s->value))
                ->when((int) $this->lab, fn ($q, $id) => $q->where('lab_id', $id))
                ->orderByRaw("case status when 'sent' then 0 when 'created' then 1 when 'received' then 2 else 3 end")
                ->orderBy('due_on')->orderByDesc('id')
                ->paginate(30),
            'overdueCount' => LabOrder::query()->overdue()->count(),
            'labs' => Lab::query()->orderBy('name')->get(['id', 'name']),
            'canCreate' => Gate::allows('lab.create'),
            'canMove' => Gate::allows('lab.update'),
            'canCost' => Gate::allows('lab.view_cost'),
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Lab orders') }}</flux:heading>
            <flux:subheading>{{ __('Work at the labs, from sending to fitting.') }}</flux:subheading>
        </div>
        @if ($canCreate)
            <flux:button variant="primary" icon="plus" x-on:click="$wire.dispatch('open-lab-order')">{{ __('New lab order') }}</flux:button>
        @endif
    </div>

    <div class="flex flex-wrap items-end gap-3">
        <flux:select wire:model.live="status" class="max-w-56">
            <flux:select.option value="open">{{ __('Open (not fitted)') }}</flux:select.option>
            <flux:select.option value="overdue">{{ __('Overdue (:n)', ['n' => $overdueCount]) }}</flux:select.option>
            @foreach (\App\Enums\LabOrderStatus::cases() as $s)
                <flux:select.option :value="$s->value">{{ $s->label() }}</flux:select.option>
            @endforeach
            <flux:select.option value="all">{{ __('All') }}</flux:select.option>
        </flux:select>
        <flux:select wire:model.live="lab" class="max-w-56">
            <flux:select.option value="">{{ __('All labs') }}</flux:select.option>
            @foreach ($labs as $l)
                <flux:select.option :value="$l->id">{{ $l->name }}</flux:select.option>
            @endforeach
        </flux:select>
        @if ($overdueCount > 0 && $status !== 'overdue')
            <flux:button size="sm" variant="ghost" icon="exclamation-triangle" class="text-red-600" wire:click="$set('status', 'overdue')">{{ trans_choice(':count order overdue|:count orders overdue', $overdueCount, ['count' => $overdueCount]) }}</flux:button>
        @endif
    </div>

    @if ($flash)
        <flux:callout variant="success" icon="check-circle" :heading="$flash" />
    @endif

    <div class="flex flex-col gap-3">
        @forelse ($orders as $o)
            @php $overdue = $o->isOverdue(); @endphp
            <flux:card wire:key="lo{{ $o->id }}" @class(['flex flex-col gap-2', 'border-red-300 dark:border-red-800' => $overdue])>
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-mono font-medium">{{ $o->order_no }}</span>
                            <flux:badge size="sm" :color="$o->status->color()">{{ $o->status->label() }}</flux:badge>
                            @if ($overdue)
                                <flux:badge size="sm" color="red">{{ __('Overdue since :date', ['date' => $o->due_on->format('j M')]) }}</flux:badge>
                            @endif
                            <span class="text-sm">{{ $o->work_type->label() }}{{ $o->tooth_numbers ? ' · '.$o->tooth_numbers : '' }}{{ $o->shade ? ' · '.__('shade :s', ['s' => $o->shade]) : '' }}</span>
                        </div>
                        <div class="text-sm">
                            {{ $o->patient->full_name }} <span class="font-mono text-xs text-zinc-500">{{ $o->patient->patient_code }}</span>
                            · {{ $o->lab->name }} · {{ $o->doctor->staff->full_name ?? '' }}
                        </div>
                        <div class="text-xs text-zinc-500">
                            {{ $o->sent_on ? __('sent :d', ['d' => $o->sent_on->format('j M')]) : __('not sent') }}
                            {{ $o->due_on ? '· '.__('due :d', ['d' => $o->due_on->format('j M')]) : '' }}
                            {{ $o->received_on ? '· '.__('back :d', ['d' => $o->received_on->format('j M')]) : '' }}
                            {{ $o->fitted_on ? '· '.__('fitted :d', ['d' => $o->fitted_on->format('j M')]) : '' }}
                            {{ $o->remakeOf ? '· '.__('remake of :no (:reason)', ['no' => $o->remakeOf->order_no, 'reason' => $o->remake_reason]) : '' }}
                            {{ $o->remake ? '· '.__('remade as :no', ['no' => $o->remake->order_no]) : '' }}
                            {{ $o->cancel_reason ? '· '.__('cancelled: :r', ['r' => $o->cancel_reason]) : '' }}
                        </div>
                        @if ($o->instructions)
                            <div class="text-sm text-zinc-600 dark:text-zinc-300">{{ $o->instructions }}</div>
                        @endif
                        @if ($canCost)
                            <div class="text-xs">{{ $o->cost !== null ? __('Lab charge :amount · :status', ['amount' => Money::format($o->cost), 'status' => $o->payment_status]) : __('Lab charge not entered') }}</div>
                        @endif
                    </div>
                    <div class="flex flex-wrap gap-1">
                        @if ($canCreate && $o->status === \App\Enums\LabOrderStatus::Created)
                            <flux:button size="xs" variant="ghost" icon="pencil-square" x-on:click="$wire.dispatch('open-lab-order', { orderId: {{ $o->id }} })">{{ __('Change') }}</flux:button>
                        @endif
                        @if ($canMove)
                            @switch($o->status)
                                @case(\App\Enums\LabOrderStatus::Created)
                                    <flux:button size="xs" variant="primary" wire:click="ask('send', {{ $o->id }})">{{ __('Sent to lab') }}</flux:button>
                                    @break
                                @case(\App\Enums\LabOrderStatus::Sent)
                                    <flux:button size="xs" variant="primary" wire:click="ask('receive', {{ $o->id }})">{{ __('Back from lab') }}</flux:button>
                                    @break
                                @case(\App\Enums\LabOrderStatus::Received)
                                    <flux:button size="xs" variant="primary" wire:click="ask('fit', {{ $o->id }})">{{ __('Fitted') }}</flux:button>
                                    <flux:button size="xs" variant="ghost" wire:click="ask('remake', {{ $o->id }})">{{ __('Remake') }}</flux:button>
                                    @break
                                @case(\App\Enums\LabOrderStatus::Fitted)
                                    @unless ($o->remake)
                                        <flux:button size="xs" variant="ghost" wire:click="ask('remake', {{ $o->id }})">{{ __('Remake') }}</flux:button>
                                    @endunless
                                    @break
                            @endswitch
                            @if (in_array($o->status, [\App\Enums\LabOrderStatus::Created, \App\Enums\LabOrderStatus::Sent, \App\Enums\LabOrderStatus::Received], true))
                                <flux:button size="xs" variant="ghost" wire:click="ask('cancel', {{ $o->id }})">{{ __('Cancel') }}</flux:button>
                            @endif
                        @endif
                        @if ($canCost && $o->status !== \App\Enums\LabOrderStatus::Cancelled)
                            <flux:button size="xs" variant="ghost" wire:click="ask('cost', {{ $o->id }})">{{ __('Lab charge') }}</flux:button>
                        @endif
                    </div>
                </div>

                @if ($acting && $acting['id'] === $o->id)
                    <form wire:submit="confirm" class="flex flex-wrap items-end gap-2 border-t border-zinc-200 pt-2 dark:border-zinc-700">
                        @if (in_array($acting['kind'], ['send', 'receive', 'fit'], true))
                            <flux:input type="date" wire:model="date" size="sm" :label="match ($acting['kind']) { 'send' => __('Sent on'), 'receive' => __('Back on'), default => __('Fitted on') }" />
                            @if ($acting['kind'] === 'send')
                                <flux:input type="date" wire:model="dueOn" size="sm" :label="__('Due back')" />
                            @endif
                        @else
                            <flux:input wire:model="text" size="sm" class="min-w-64"
                                :label="match ($acting['kind']) { 'cancel' => __('Why cancel?'), 'remake' => __('Why remake?'), default => __('Lab charge (৳)') }" />
                        @endif
                        <flux:button type="submit" size="sm" variant="primary">{{ __('Confirm') }}</flux:button>
                        <flux:button size="sm" variant="ghost" wire:click="$set('acting', null)">{{ __('Back') }}</flux:button>
                        <div class="w-full"><flux:error name="step" /></div>
                    </form>
                @endif
            </flux:card>
        @empty
            <flux:text>{{ __('No lab orders here.') }}</flux:text>
        @endforelse
        {{ $orders->links() }}
    </div>

    <livewire:lab.order-form />
</div>
