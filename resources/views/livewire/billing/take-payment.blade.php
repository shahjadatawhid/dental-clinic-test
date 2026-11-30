<?php

use App\Actions\Billing\RecordPayment;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Models\Invoice;
use App\Models\Patient;
use App\Support\Money;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/*
 * "Take payment": how much, how (split across methods), and for which bills — with the
 * totals worked out live as reception types. Opened with the `take-payment` event.
 */
new class extends Component {
    public ?int $patientId = null;

    /** @var list<array{method: string, amount: string, reference: string}> */
    public array $methods = [];

    public string $mode = 'oldest'; // oldest | choose | advance (keep it all as credit, M07-12)

    /** @var array<int|string, string> invoice id => amount to put on it (choose mode) */
    public array $toBill = [];

    public string $notes = '';

    public ?string $doneMessage = null;

    public ?int $receiptId = null;

    #[On('take-payment')]
    public function open(int $patientId, ?int $invoiceId = null): void
    {
        Gate::authorize('payments.create');
        $this->reset();
        $this->resetErrorBag();
        $this->patientId = Patient::findOrFail($patientId)->id;
        $this->methods = [['method' => 'cash', 'amount' => '', 'reference' => '']];

        if ($invoiceId) {
            // Paying a particular bill: suggest its due amount, on that bill.
            $invoice = Invoice::where('patient_id', $patientId)->findOrFail($invoiceId);
            $this->mode = 'choose';
            $this->toBill[$invoice->id] = $invoice->balance;
            $this->methods[0]['amount'] = $invoice->balance;
        }

        $this->modal('take-payment')->show();
    }

    public function addMethod(): void
    {
        if (count($this->methods) < 4) {
            $this->methods[] = ['method' => 'bkash', 'amount' => '', 'reference' => ''];
        }
    }

    public function removeMethod(int $i): void
    {
        unset($this->methods[$i]);
        $this->methods = array_values($this->methods);
    }

    public function save(RecordPayment $action): void
    {
        Gate::authorize('payments.create');
        $this->resetErrorBag();
        $patient = Patient::findOrFail($this->patientId);

        $allocations = $this->mode === 'choose'
            ? collect($this->toBill)->map(fn ($amount, $id) => ['invoice_id' => (int) $id, 'amount' => $amount])->values()->all()
            : null;

        try {
            $receipt = $action->handle($patient, [
                'methods' => $this->methods, 'allocations' => $allocations, 'notes' => $this->notes,
                'as_advance' => $this->mode === 'advance',
            ]);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError($field, $messages[0]);
            }

            return;
        }

        $due = $this->dueFor($patient);
        $this->doneMessage = __(':rv — :amount received. :name now owes :due.', [
            'rv' => $receipt->voucher_no, 'amount' => Money::format($receipt->amount),
            'name' => $patient->full_name, 'due' => Money::format($due),
        ]);
        $this->receiptId = $receipt->id;
        $this->dispatch('payment-recorded', patientId: $patient->id);
    }

    private function dueFor(Patient $patient): string
    {
        return app(\App\Services\BalanceService::class)->forPatient($patient)['due'];
    }

    public function with(): array
    {
        $patient = $this->patientId ? Patient::find($this->patientId) : null;
        $unpaid = $patient
            ? Invoice::where('patient_id', $patient->id)
                ->whereIn('status', [InvoiceStatus::Issued->value, InvoiceStatus::PartiallyPaid->value])
                ->orderBy('invoice_date')->orderBy('id')->get()
            : collect();

        // Live totals (string money, never floats). Unreadable amounts count as 0 here;
        // RecordPayment reports them properly on save.
        $paisa = fn (?string $v) => ($n = Money::normalize((string) $v)) ? Money::toPaisa($n) : 0;
        $received = array_sum(array_map(fn ($m) => $paisa($m['amount'] ?? ''), $this->methods));
        if ($this->mode === 'advance') {
            $allocated = 0;
        } elseif ($this->mode === 'choose') {
            $allocated = array_sum(array_map($paisa, $this->toBill));
        } else {
            $left = $received;
            $allocated = 0;
            foreach ($unpaid as $inv) {
                $part = min(max($left, 0), Money::toPaisa($inv->balance));
                $allocated += $part;
                $left -= $part;
            }
        }

        return [
            'patient' => $patient,
            'unpaid' => $unpaid,
            'due' => $patient ? $this->dueFor($patient) : '0.00',
            'patientCredit' => $patient ? app(\App\Services\BalanceService::class)->forPatient($patient)['credit'] : '0.00',
            'received' => Money::fromPaisa($received),
            'allocated' => Money::fromPaisa($allocated),
            'credit' => Money::fromPaisa(max(0, $received - $allocated)),
            'overAllocated' => $allocated > $received,
            'methodOptions' => PaymentMethod::cases(),
        ];
    }
}; ?>

<div>
    <flux:modal name="take-payment" class="w-full max-w-xl">
        @if ($patient)
            <div class="flex flex-col gap-5">
                <div>
                    <flux:heading size="lg">{{ __('Take payment') }}</flux:heading>
                    <flux:subheading>{{ $patient->summary() }} · <span class="font-mono">{{ $patient->patient_code }}</span> · {{ __('owes :due', ['due' => Money::format($due)]) }}
                        @if (Money::toPaisa($patientCredit) > 0) · {{ __('advance :credit', ['credit' => Money::format($patientCredit)]) }} @endif
                    </flux:subheading>
                </div>

                @if ($doneMessage)
                    <flux:callout variant="success" icon="check-circle" :heading="$doneMessage" />
                    <div class="flex gap-2">
                        @if ($receiptId)
                            <flux:button variant="primary" icon="printer" :href="route('billing.receipt.print', $receiptId)" target="_blank">{{ __('Print receipt') }}</flux:button>
                        @endif
                        <flux:modal.close><flux:button>{{ __('Close') }}</flux:button></flux:modal.close>
                    </div>
                @else
                    <form wire:submit="save" class="flex flex-col gap-5">
                        {{-- How the money came in --}}
                        <div class="flex flex-col gap-2">
                            <flux:label>{{ __('Received') }}</flux:label>
                            @foreach ($methods as $i => $m)
                                <div class="grid grid-cols-12 items-start gap-2" wire:key="method-{{ $i }}">
                                    <div class="col-span-4">
                                        <flux:select wire:model.live="methods.{{ $i }}.method" size="sm">
                                            @foreach ($methodOptions as $opt)
                                                <flux:select.option :value="$opt->value">{{ $opt->label() }}</flux:select.option>
                                            @endforeach
                                        </flux:select>
                                    </div>
                                    <div class="col-span-3">
                                        <flux:input wire:model.live.debounce.400ms="methods.{{ $i }}.amount" size="sm" inputmode="decimal" placeholder="৳" />
                                    </div>
                                    <div class="col-span-4">
                                        @if (\App\Enums\PaymentMethod::tryFrom($m['method'])?->needsReference())
                                            <flux:input wire:model="methods.{{ $i }}.reference" size="sm" :placeholder="__('Transaction ref.')" />
                                        @endif
                                    </div>
                                    <div class="col-span-1">
                                        @if (count($methods) > 1)
                                            <flux:button size="sm" variant="ghost" icon="x-mark" wire:click="removeMethod({{ $i }})" :aria-label="__('Remove')" />
                                        @endif
                                    </div>
                                    <div class="col-span-12">
                                        <flux:error name="methods.{{ $i }}.amount" />
                                        <flux:error name="methods.{{ $i }}.reference" />
                                        <flux:error name="methods.{{ $i }}.method" />
                                    </div>
                                </div>
                            @endforeach
                            @if (count($methods) < 4)
                                <flux:button size="xs" variant="ghost" icon="plus" class="self-start" wire:click="addMethod">{{ __('Split: add another method') }}</flux:button>
                            @endif
                            <flux:error name="methods" />
                        </div>

                        {{-- Which bills it pays --}}
                        @if ($unpaid->isNotEmpty())
                            <div class="flex flex-col gap-2">
                                <flux:radio.group wire:model.live="mode" variant="segmented" size="sm" :label="__('Pay')">
                                    <flux:radio value="oldest" :label="__('Oldest bills first')" />
                                    <flux:radio value="choose" :label="__('Choose bills')" />
                                    <flux:radio value="advance" :label="__('As advance')" />
                                </flux:radio.group>
                                @if ($mode === 'advance')
                                    <flux:text class="text-sm">{{ __('Kept as the patient\'s advance (e.g. a deposit before treatment); use it on a bill later.') }}</flux:text>
                                @endif
                                <div class="flex flex-col divide-y divide-zinc-100 rounded-lg border border-zinc-200 dark:divide-zinc-800 dark:border-zinc-700">
                                    @foreach ($unpaid as $inv)
                                        <div class="flex items-center justify-between gap-3 px-3 py-2 text-sm" wire:key="bill-{{ $inv->id }}">
                                            <span><span class="font-mono">{{ $inv->invoice_no }}</span> · {{ $inv->invoice_date->format('j M') }} · {{ __('due :due', ['due' => Money::format($inv->balance)]) }}</span>
                                            @if ($mode === 'choose')
                                                <flux:input wire:model.live.debounce.400ms="toBill.{{ $inv->id }}" size="sm" class="max-w-28" inputmode="decimal" placeholder="0" />
                                            @endif
                                        </div>
                                    @endforeach
                                </div>
                                <flux:error name="allocations" />
                                @foreach ($errors->getMessages() as $key => $msgs)
                                    @if (str_starts_with($key, 'allocations.'))
                                        <flux:text class="text-sm text-red-600">{{ $msgs[0] }}</flux:text>
                                    @endif
                                @endforeach
                            </div>
                        @else
                            <flux:text class="text-sm">{{ __('No unpaid bills — this will be kept as an advance.') }}</flux:text>
                        @endif

                        {{-- Live summary --}}
                        <div class="grid grid-cols-3 gap-2 rounded-lg bg-zinc-50 p-3 text-center text-sm dark:bg-zinc-800">
                            <div><div class="text-zinc-500">{{ __('Received') }}</div><div class="text-lg font-semibold">{{ Money::format($received) }}</div></div>
                            <div><div class="text-zinc-500">{{ __('To bills') }}</div><div @class(['text-lg font-semibold', 'text-red-600' => $overAllocated])>{{ Money::format($allocated) }}</div></div>
                            <div><div class="text-zinc-500">{{ __('Advance') }}</div><div class="text-lg font-semibold">{{ Money::format($credit) }}</div></div>
                        </div>

                        <flux:input wire:model="notes" :label="__('Note')" :placeholder="__('optional')" />
                        <flux:error name="patient_id" />
                        <flux:button type="submit" variant="primary" class="self-start">{{ __('Record payment') }}</flux:button>
                    </form>
                @endif
            </div>
        @endif
    </flux:modal>
</div>
