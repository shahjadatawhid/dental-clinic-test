<?php

use App\Actions\Inventory\Purchases;
use App\Enums\PayeeType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentVoucherStatus;
use App\Models\InventoryItem;
use App\Models\Payee;
use App\Models\Purchase;
use App\Support\Money;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/* Purchases from suppliers (M12-03): enter the supplier's bill, its items go into stock as
   batches, and a draft payment voucher is written for the accountant to pay. */
new #[Title('Purchases')] class extends Component {
    use WithPagination;

    #[Url]
    public string $supplier = '';

    public array $form = [];

    public array $lines = [];

    public string $newSupplier = '';

    public string $notice = '';

    public ?int $openId = null;

    public string $redoMethod = 'cash';

    public function mount(): void
    {
        Gate::authorize('inventory.view');
    }

    public function updatingSupplier(): void
    {
        $this->resetPage();
    }

    public function create(): void
    {
        Gate::authorize('inventory.manage');
        $this->form = ['payee_id' => '', 'supplier_bill_no' => '', 'purchased_on' => today()->toDateString(), 'method' => 'cash', 'reference' => '', 'notes' => ''];
        $this->lines = [$this->blankLine(), $this->blankLine()];
        $this->newSupplier = '';
        $this->resetErrorBag();
        $this->modal('purchase')->show();
    }

    public function addLine(): void
    {
        $this->lines[] = $this->blankLine();
    }

    public function removeLine(int $i): void
    {
        unset($this->lines[$i]);
        $this->lines = array_values($this->lines);
    }

    public function addSupplier(): void
    {
        Gate::authorize('inventory.manage');
        $name = trim($this->newSupplier);
        if (mb_strlen($name) < 2) {
            $this->addError('newSupplier', __('Enter the supplier\'s name.'));

            return;
        }
        $payee = Payee::query()->where('name', $name)->first()
            ?? Payee::create(['name' => $name, 'type' => PayeeType::Supplier->value, 'is_active' => true]);
        $this->form['payee_id'] = (string) $payee->id;
        $this->newSupplier = '';
    }

    public function save(Purchases $purchases): void
    {
        $this->resetErrorBag();
        try {
            $p = $purchases->record([...$this->form, 'lines' => $this->lines]);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $f => $m) {
                $this->addError(str_starts_with($f, 'lines') ? $f : "form.{$f}", $m[0]);
            }

            return;
        }
        $this->modal('purchase')->close();
        $this->openId = $p->id;
        $this->notice = $p->voucher
            ? __(':no saved; stock received. Voucher :pv is waiting for approval.', ['no' => $p->purchase_no, 'pv' => $p->voucher->voucher_no])
            : __(':no saved; stock received.', ['no' => $p->purchase_no]);
    }

    public function toggle(int $id): void
    {
        $this->openId = $this->openId === $id ? null : $id;
    }

    public function rewriteVoucher(int $id, Purchases $purchases): void
    {
        $this->resetErrorBag();
        try {
            $pv = $purchases->writeVoucher(Purchase::findOrFail($id), $this->redoMethod);
        } catch (ValidationException $e) {
            $this->addError('redo', collect($e->errors())->flatten()->first());

            return;
        }
        $this->notice = __('Voucher :pv written.', ['pv' => $pv->voucher_no]);
    }

    private function blankLine(): array
    {
        return ['item_id' => '', 'qty' => '', 'unit_cost' => '', 'batch_no' => '', 'expiry_on' => ''];
    }

    public function with(): array
    {
        $items = InventoryItem::query()->active()->orderBy('name')->get(['id', 'name', 'unit', 'track_expiry'])->keyBy('id');
        $formTotal = 0;
        foreach ($this->lines as $l) {
            $c = Money::normalize((string) ($l['unit_cost'] ?? ''));
            $q = str_replace(',', '', (string) ($l['qty'] ?? ''));
            if ($c !== null && is_numeric($q)) {
                $formTotal += (int) round((float) $q * Money::toPaisa($c));
            }
        }

        return [
            'purchases' => Purchase::query()->with(['payee', 'voucher', 'items.item'])
                ->when($this->supplier !== '', fn ($q) => $q->where('payee_id', (int) $this->supplier))
                ->latest('purchased_on')->latest('id')->paginate(30),
            'suppliers' => Payee::query()->where('is_active', true)->where('type', PayeeType::Supplier->value)->orderBy('name')->get(['id', 'name']),
            'items' => $items,
            'methods' => PaymentMethod::cases(),
            'formTotal' => Money::fromPaisa($formTotal),
            'canManage' => Gate::allows('inventory.manage') && Gate::allows('inventory.adjust'),
            'canSeeVoucher' => Gate::allows('expenses.view'),
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Purchases') }}</flux:heading>
            <flux:subheading>{{ __('Supplier bills. Their items go into stock; a voucher is written for the payment.') }}</flux:subheading>
        </div>
        @if ($canManage)
            <flux:button variant="primary" icon="plus" wire:click="create">{{ __('New purchase') }}</flux:button>
        @endif
    </div>

    @if ($notice !== '')
        <flux:callout variant="success" icon="check-circle" :heading="$notice" />
    @endif
    <flux:error name="redo" />

    <flux:select wire:model.live="supplier" class="max-w-64">
        <flux:select.option value="">{{ __('All suppliers') }}</flux:select.option>
        @foreach ($suppliers as $s)
            <flux:select.option :value="$s->id">{{ $s->name }}</flux:select.option>
        @endforeach
    </flux:select>

    <flux:table :paginate="$purchases">
        <flux:table.columns>
            <flux:table.column>{{ __('Purchase') }}</flux:table.column>
            <flux:table.column>{{ __('Supplier') }}</flux:table.column>
            <flux:table.column>{{ __('Date') }}</flux:table.column>
            <flux:table.column align="end">{{ __('Total') }}</flux:table.column>
            <flux:table.column>{{ __('Payment') }}</flux:table.column>
        </flux:table.columns>
        <flux:table.rows>
            @forelse ($purchases as $p)
                <flux:table.row :key="'pur'.$p->id">
                    <flux:table.cell variant="strong">
                        <button type="button" class="font-mono underline-offset-2 hover:underline" wire:click="toggle({{ $p->id }})">{{ $p->purchase_no }}</button>
                        @if ($p->supplier_bill_no)
                            <span class="text-xs text-zinc-500">{{ __('bill :no', ['no' => $p->supplier_bill_no]) }}</span>
                        @endif
                    </flux:table.cell>
                    <flux:table.cell>{{ $p->payee->name }}</flux:table.cell>
                    <flux:table.cell>{{ $p->purchased_on->format('j M Y') }}</flux:table.cell>
                    <flux:table.cell align="end">{{ Money::format($p->total) }}</flux:table.cell>
                    <flux:table.cell>
                        @if ($p->voucher)
                            @if ($canSeeVoucher)
                                <a href="{{ route('expenses.voucher', $p->voucher) }}" wire:navigate class="font-mono text-sm underline-offset-2 hover:underline">{{ $p->voucher->voucher_no }}</a>
                            @else
                                <span class="font-mono text-sm">{{ $p->voucher->voucher_no }}</span>
                            @endif
                            <flux:badge size="sm" :color="$p->voucher->status->color()">{{ $p->voucher->status->label() }}</flux:badge>
                        @else
                            <span class="text-zinc-500">{{ __('No voucher') }}</span>
                        @endif
                    </flux:table.cell>
                </flux:table.row>
                @if ($openId === $p->id)
                    <flux:table.row :key="'purd'.$p->id">
                        <flux:table.cell colspan="5" class="bg-zinc-50 dark:bg-zinc-800/50">
                            <div class="flex flex-col gap-1 text-sm">
                                @foreach ($p->items as $line)
                                    <div class="flex justify-between gap-3">
                                        <span>
                                            {{ $line->item->name }} — {{ $line->item->qty($line->qty) }} × {{ Money::format($line->unit_cost) }}
                                            @if ($line->batch_no) <span class="text-zinc-500">· {{ __('batch :no', ['no' => $line->batch_no]) }}</span> @endif
                                            @if ($line->expiry_on) <span class="text-zinc-500">· {{ __('expires :date', ['date' => $line->expiry_on->format('j M Y')]) }}</span> @endif
                                        </span>
                                        <span>{{ Money::format($line->line_total) }}</span>
                                    </div>
                                @endforeach
                                @if ($p->notes)
                                    <flux:text class="mt-1">{{ $p->notes }}</flux:text>
                                @endif
                                @if ($canManage && (float) $p->total > 0 && ($p->voucher === null || $p->voucher->status === PaymentVoucherStatus::Void))
                                    <div class="mt-2 flex items-end gap-2">
                                        <flux:select wire:model="redoMethod" size="sm" class="max-w-40">
                                            @foreach ($methods as $m)
                                                <flux:select.option :value="$m->value">{{ $m->label() }}</flux:select.option>
                                            @endforeach
                                        </flux:select>
                                        <flux:button size="sm" wire:click="rewriteVoucher({{ $p->id }})">{{ __('Write a new voucher') }}</flux:button>
                                    </div>
                                @endif
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @endif
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="5" class="text-center text-zinc-500">{{ __('No purchases yet.') }}</flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>

    @if ($canManage)
        <flux:modal name="purchase" class="w-full max-w-4xl">
            <form wire:submit="save" class="flex flex-col gap-4">
                <flux:heading size="lg">{{ __('New purchase') }}</flux:heading>
                <div class="grid gap-3 sm:grid-cols-3">
                    <flux:select wire:model="form.payee_id" :label="__('Supplier')">
                        <flux:select.option value="">{{ __('Choose…') }}</flux:select.option>
                        @foreach ($suppliers as $s)
                            <flux:select.option :value="$s->id">{{ $s->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:input wire:model="form.supplier_bill_no" :label="__('Supplier bill no.')" :placeholder="__('optional')" />
                    <flux:input type="date" wire:model="form.purchased_on" :label="__('Date')" />
                </div>
                <div class="flex items-end gap-2">
                    <flux:input wire:model="newSupplier" size="sm" :placeholder="__('New supplier name')" class="max-w-64" />
                    <flux:button size="sm" wire:click="addSupplier">{{ __('Add supplier') }}</flux:button>
                    <flux:error name="newSupplier" />
                </div>

                <div class="flex flex-col gap-2">
                    <div class="hidden grid-cols-12 gap-2 text-xs font-medium text-zinc-500 sm:grid">
                        <span class="col-span-4">{{ __('Item') }}</span><span class="col-span-2">{{ __('Qty') }}</span><span class="col-span-2">{{ __('Price each') }}</span>
                        <span class="col-span-2">{{ __('Batch no.') }}</span><span class="col-span-2">{{ __('Expiry') }}</span>
                    </div>
                    @foreach ($lines as $i => $line)
                        <div class="grid grid-cols-12 items-start gap-2" wire:key="line-{{ $i }}">
                            <div class="col-span-12 sm:col-span-4">
                                <flux:select wire:model.live="lines.{{ $i }}.item_id" size="sm">
                                    <flux:select.option value="">{{ __('Choose item…') }}</flux:select.option>
                                    @foreach ($items as $it)
                                        <flux:select.option :value="$it->id">{{ $it->name }} ({{ __($it->unit) }})</flux:select.option>
                                    @endforeach
                                </flux:select>
                                <flux:error :name="'lines.'.$i.'.item_id'" />
                            </div>
                            <div class="col-span-4 sm:col-span-2"><flux:input wire:model.live.debounce.400ms="lines.{{ $i }}.qty" size="sm" inputmode="decimal" placeholder="10" /><flux:error :name="'lines.'.$i.'.qty'" /></div>
                            <div class="col-span-4 sm:col-span-2"><flux:input wire:model.live.debounce.400ms="lines.{{ $i }}.unit_cost" size="sm" inputmode="decimal" placeholder="0" /><flux:error :name="'lines.'.$i.'.unit_cost'" /></div>
                            <div class="col-span-4 sm:col-span-2"><flux:input wire:model="lines.{{ $i }}.batch_no" size="sm" /></div>
                            <div class="col-span-10 sm:col-span-1">
                                <flux:input type="date" wire:model="lines.{{ $i }}.expiry_on" size="sm" />
                                <flux:error :name="'lines.'.$i.'.expiry_on'" />
                            </div>
                            <div class="col-span-2 sm:col-span-1 text-end">
                                <flux:button size="sm" variant="ghost" icon="x-mark" wire:click="removeLine({{ $i }})" :aria-label="__('Remove')" />
                            </div>
                        </div>
                    @endforeach
                    <flux:error name="lines" />
                    <div class="flex items-center justify-between">
                        <flux:button size="sm" icon="plus" wire:click="addLine">{{ __('Add line') }}</flux:button>
                        <span class="font-medium">{{ __('Total: :amount', ['amount' => Money::format($formTotal)]) }}</span>
                    </div>
                </div>

                <div class="grid gap-3 sm:grid-cols-3">
                    <flux:select wire:model="form.method" :label="__('Will be paid by')">
                        @foreach ($methods as $m)
                            <flux:select.option :value="$m->value">{{ $m->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <div class="sm:col-span-2"><flux:input wire:model="form.notes" :label="__('Notes')" :placeholder="__('optional')" /></div>
                </div>
                @foreach (['payee_id', 'supplier_bill_no', 'purchased_on', 'method', 'notes'] as $f)
                    <flux:error :name="'form.'.$f" />
                @endforeach
                <flux:text>{{ __('Saving receives the stock now and writes a draft voucher; the accountant approves and pays it.') }}</flux:text>
                <flux:button type="submit" variant="primary" class="self-start">{{ __('Save purchase') }}</flux:button>
            </form>
        </flux:modal>
    @endif
</div>
