<?php

use App\Actions\Billing\Refunds;
use App\Enums\PaymentMethod;
use App\Models\Patient;
use App\Models\Receipt;
use App\Services\BalanceService;
use App\Support\Money;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/*
 * Ask for a refund (M07-13): from money the patient paid that is not on a bill, picked by
 * receipt. Opened with the `open-refund` event. A manager or accountant approves it on
 * the Refunds page.
 */
new class extends Component {
    public ?int $patientId = null;

    public array $form = [];

    public ?string $done = null;

    #[On('open-refund')]
    public function open(int $patientId): void
    {
        Gate::authorize('refunds.request');
        $this->reset();
        $this->resetErrorBag();
        $this->patientId = Patient::findOrFail($patientId)->id;
        $free = app(BalanceService::class)->freeOnReceipts($this->patientId);
        $first = array_key_first($free);
        $this->form = ['receipt_id' => (string) $first, 'amount' => $first ? Money::fromPaisa($free[$first]) : '', 'method' => 'cash', 'reason' => '', 'invoice_id' => ''];
        $this->modal('refund-form')->show();
    }

    public function updatedFormReceiptId(): void
    {
        $free = app(BalanceService::class)->freeOnReceipts((int) $this->patientId)[(int) $this->form['receipt_id']] ?? 0;
        $this->form['amount'] = $free > 0 ? Money::fromPaisa($free) : '';
    }

    public function save(Refunds $refunds): void
    {
        $this->resetErrorBag();
        try {
            $r = $refunds->request(Patient::findOrFail($this->patientId), $this->form);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $f => $m) {
                $this->addError("form.{$f}", $m[0]);
            }

            return;
        }
        $this->done = __('Refund of :amount asked for — a manager or accountant approves it on the Refunds page.', ['amount' => Money::format($r->amount)]);
        $this->dispatch('refund-requested', patientId: $this->patientId);
    }

    public function with(): array
    {
        $patient = $this->patientId ? Patient::find($this->patientId) : null;
        $free = $patient ? app(BalanceService::class)->freeOnReceipts($patient->id) : [];

        return [
            'patient' => $patient,
            'receipts' => Receipt::query()->whereIn('id', array_keys($free))->orderBy('receipt_date')->get()->map(fn ($r) => ['receipt' => $r, 'free' => Money::fromPaisa($free[$r->id])]),
            'bills' => $patient ? $patient->invoices()->whereNotNull('invoice_no')->latest('invoice_date')->limit(20)->get(['id', 'invoice_no', 'invoice_date']) : collect(),
            'methods' => PaymentMethod::cases(),
        ];
    }
}; ?>

<div>
    <flux:modal name="refund-form" class="w-full max-w-md">
        @if ($patient)
            <div class="flex flex-col gap-4">
                <flux:heading size="lg">{{ __('Refund for :name', ['name' => $patient->full_name]) }}</flux:heading>
                @if ($done)
                    <flux:callout variant="success" icon="check-circle" :heading="$done" />
                    <flux:modal.close><flux:button class="self-start">{{ __('Close') }}</flux:button></flux:modal.close>
                @elseif ($receipts->isEmpty())
                    <flux:text>{{ __('Nothing to refund: all money paid is on bills or already being refunded. To give back money that is on a bill, correct that bill first.') }}</flux:text>
                @else
                    <form wire:submit="save" class="flex flex-col gap-4">
                        <flux:select wire:model.live="form.receipt_id" :label="__('From receipt')">
                            @foreach ($receipts as $row)
                                <flux:select.option :value="$row['receipt']->id">{{ $row['receipt']->voucher_no }} · {{ $row['receipt']->receipt_date->format('j M Y') }} · {{ __(':amount free', ['amount' => Money::format($row['free'])]) }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <div class="grid grid-cols-2 gap-3">
                            <flux:input wire:model="form.amount" :label="__('Amount (৳)')" inputmode="decimal" />
                            <flux:select wire:model="form.method" :label="__('Give back by')">
                                @foreach ($methods as $m)
                                    <flux:select.option :value="$m->value">{{ $m->label() }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        </div>
                        <flux:select wire:model="form.invoice_id" :label="__('About bill')">
                            <flux:select.option value="">{{ __('None') }}</flux:select.option>
                            @foreach ($bills as $b)
                                <flux:select.option :value="$b->id">{{ $b->invoice_no }} · {{ $b->invoice_date->format('j M Y') }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:input wire:model="form.reason" :label="__('Why')" :placeholder="__('e.g. treatment not done, paid twice')" />
                        @foreach (['receipt_id', 'amount', 'method', 'invoice_id', 'reason'] as $f)
                            <flux:error :name="'form.'.$f" />
                        @endforeach
                        <flux:button type="submit" variant="primary" class="self-start">{{ __('Ask for refund') }}</flux:button>
                    </form>
                @endif
            </div>
        @endif
    </flux:modal>
</div>
