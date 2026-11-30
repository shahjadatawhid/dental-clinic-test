<?php

use App\Actions\Expenses\ExpenseSetup;
use App\Enums\PayeeType;
use App\Models\ExpenseCategory;
use App\Models\Payee;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/*
 * Expense categories and payees (M08-01): the lists payment vouchers are filed under and
 * paid to. Nothing is deleted; things no longer used are switched off.
 */
new #[Title('Expense setup')] class extends Component {
    #[Url]
    public string $tab = 'categories'; // categories | payees

    #[Url]
    public string $search = '';

    #[Url]
    public string $payeeType = '';

    public ?int $editingId = null;

    public array $category = [];

    public array $payee = [];

    public string $notice = '';

    public function mount(): void
    {
        Gate::authorize('expenses.view');
    }

    public function newCategory(?int $parentId = null): void
    {
        abort_unless(ExpenseSetup::mayManageCategories(auth()->user()), 403);
        $this->editingId = null;
        $this->category = ['name' => '', 'parent_id' => $parentId ? (string) $parentId : '', 'is_active' => true, 'sort_order' => ''];
        $this->resetErrorBag();
        $this->modal('category')->show();
    }

    public function editCategory(int $id): void
    {
        abort_unless(ExpenseSetup::mayManageCategories(auth()->user()), 403);
        $c = ExpenseCategory::findOrFail($id);
        $this->editingId = $c->id;
        $this->category = ['name' => $c->name, 'parent_id' => (string) $c->parent_id, 'is_active' => $c->is_active, 'sort_order' => (string) $c->sort_order];
        $this->resetErrorBag();
        $this->modal('category')->show();
    }

    public function saveCategory(ExpenseSetup $setup): void
    {
        $this->resetErrorBag();
        try {
            $c = $setup->saveCategory($this->editingId ? ExpenseCategory::findOrFail($this->editingId) : null, $this->category);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $f => $m) {
                $this->addError("category.{$f}", $m[0]);
            }

            return;
        }
        $this->modal('category')->close();
        $this->notice = __(':name saved.', ['name' => $c->name]);
    }

    public function newPayee(): void
    {
        Gate::authorize('expenses.create');
        $this->editingId = null;
        $this->payee = ['name' => '', 'type' => $this->payeeType ?: 'supplier', 'phone' => '', 'notes' => '', 'is_active' => true];
        $this->resetErrorBag();
        $this->modal('payee')->show();
    }

    public function editPayee(int $id): void
    {
        Gate::authorize('expenses.create');
        $p = Payee::findOrFail($id);
        $this->editingId = $p->id;
        $this->payee = ['name' => $p->name, 'type' => $p->type->value, 'phone' => (string) $p->phone, 'notes' => (string) $p->notes, 'is_active' => $p->is_active];
        $this->resetErrorBag();
        $this->modal('payee')->show();
    }

    public function savePayee(ExpenseSetup $setup): void
    {
        $this->resetErrorBag();
        try {
            $p = $setup->savePayee($this->editingId ? Payee::findOrFail($this->editingId) : null, $this->payee);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $f => $m) {
                $this->addError("payee.{$f}", $m[0]);
            }

            return;
        }
        $this->modal('payee')->close();
        $this->notice = __(':name saved.', ['name' => $p->name]);
    }

    public function with(): array
    {
        $term = trim($this->search);

        return [
            'categories' => ExpenseCategory::query()->whereNull('parent_id')->with('children')->orderBy('sort_order')->orderBy('name')->get(),
            'mainCategories' => ExpenseCategory::query()->whereNull('parent_id')->orderBy('sort_order')->orderBy('name')->get(['id', 'name']),
            'payees' => Payee::query()
                ->when($term !== '', fn ($q) => $q->where('name', 'like', '%'.$term.'%'))
                ->when(PayeeType::tryFrom($this->payeeType), fn ($q, $t) => $q->where('type', $t))
                ->orderBy('name')->get(),
            'types' => PayeeType::cases(),
            'canCategories' => ExpenseSetup::mayManageCategories(auth()->user()),
            'canPayees' => Gate::allows('expenses.create'),
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('Expense setup') }}</flux:heading>
        <flux:subheading>{{ __('What money is spent on, and who it is paid to. Switch off what is no longer used — old vouchers keep it.') }}</flux:subheading>
    </div>

    <flux:navbar>
        <flux:navbar.item wire:click="$set('tab', 'categories')" :current="$tab === 'categories'" class="cursor-pointer">{{ __('Categories') }}</flux:navbar.item>
        <flux:navbar.item wire:click="$set('tab', 'payees')" :current="$tab === 'payees'" class="cursor-pointer">{{ __('Payees') }}</flux:navbar.item>
    </flux:navbar>

    @if ($notice !== '')
        <flux:callout variant="success" icon="check-circle" :heading="$notice" />
    @endif

    @if ($tab === 'categories')
        @if ($canCategories)
            <flux:button variant="primary" icon="plus" class="self-start" wire:click="newCategory">{{ __('Add category') }}</flux:button>
        @endif
        <div class="flex flex-col divide-y divide-zinc-100 rounded-lg border border-zinc-200 dark:divide-zinc-800 dark:border-zinc-700">
            @foreach ($categories as $c)
                <div class="flex flex-col gap-1 px-4 py-2" wire:key="cat-{{ $c->id }}">
                    <div class="flex items-center justify-between gap-2">
                        <span @class(['font-medium', 'text-zinc-400 line-through' => ! $c->is_active])>
                            {{ $c->name }}
                            @if ($c->code)
                                <flux:badge size="sm" color="zinc">{{ __('used by the system') }}</flux:badge>
                            @endif
                        </span>
                        @if ($canCategories)
                            <span class="flex gap-1">
                                <flux:button size="xs" variant="ghost" icon="plus" wire:click="newCategory({{ $c->id }})">{{ __('Sub-category') }}</flux:button>
                                <flux:button size="xs" variant="ghost" icon="pencil-square" wire:click="editCategory({{ $c->id }})" :aria-label="__('Edit')" />
                            </span>
                        @endif
                    </div>
                    @foreach ($c->children as $child)
                        <div class="flex items-center justify-between gap-2 ps-6 text-sm" wire:key="cat-{{ $child->id }}">
                            <span @class(['text-zinc-400 line-through' => ! $child->is_active])>› {{ $child->name }}</span>
                            @if ($canCategories)
                                <flux:button size="xs" variant="ghost" icon="pencil-square" wire:click="editCategory({{ $child->id }})" :aria-label="__('Edit')" />
                            @endif
                        </div>
                    @endforeach
                </div>
            @endforeach
        </div>
    @else
        <div class="flex flex-wrap items-end gap-3">
            <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Name')" class="max-w-64" />
            <flux:select wire:model.live="payeeType" class="max-w-48">
                <flux:select.option value="">{{ __('All types') }}</flux:select.option>
                @foreach ($types as $t)
                    <flux:select.option :value="$t->value">{{ $t->label() }}</flux:select.option>
                @endforeach
            </flux:select>
            @if ($canPayees)
                <flux:button variant="primary" icon="plus" wire:click="newPayee">{{ __('Add payee') }}</flux:button>
            @endif
        </div>
        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Name') }}</flux:table.column>
                <flux:table.column>{{ __('Type') }}</flux:table.column>
                <flux:table.column>{{ __('Phone') }}</flux:table.column>
                <flux:table.column>{{ __('Notes') }}</flux:table.column>
                <flux:table.column />
            </flux:table.columns>
            <flux:table.rows>
                @forelse ($payees as $p)
                    <flux:table.row :key="'pay'.$p->id">
                        <flux:table.cell variant="strong">
                            {{ $p->name }}
                            @unless ($p->is_active)
                                <flux:badge size="sm" color="zinc">{{ __('Not in use') }}</flux:badge>
                            @endunless
                        </flux:table.cell>
                        <flux:table.cell>{{ $p->type->label() }}</flux:table.cell>
                        <flux:table.cell class="font-mono text-sm">{{ $p->phone }}</flux:table.cell>
                        <flux:table.cell class="text-sm text-zinc-500">{{ $p->notes }}</flux:table.cell>
                        <flux:table.cell align="end">
                            @if ($canPayees)
                                <flux:button size="xs" variant="ghost" icon="pencil-square" wire:click="editPayee({{ $p->id }})" :aria-label="__('Edit')" />
                            @endif
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="5" class="text-center text-zinc-500">{{ __('No payees yet.') }}</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    @endif

    @if ($canCategories)
        <flux:modal name="category" class="w-full max-w-md">
            <form wire:submit="saveCategory" class="flex flex-col gap-4">
                <flux:heading size="lg">{{ $editingId ? __('Edit category') : __('Add category') }}</flux:heading>
                <flux:input wire:model="category.name" :label="__('Name')" />
                <flux:select wire:model="category.parent_id" :label="__('Under')">
                    <flux:select.option value="">{{ __('— main category —') }}</flux:select.option>
                    @foreach ($mainCategories as $m)
                        @if ($m->id !== $editingId)
                            <flux:select.option :value="$m->id">{{ $m->name }}</flux:select.option>
                        @endif
                    @endforeach
                </flux:select>
                <flux:input wire:model="category.sort_order" :label="__('Order')" inputmode="numeric" :placeholder="__('optional')" />
                <flux:checkbox wire:model="category.is_active" :label="__('In use')" />
                @foreach (['name', 'parent_id', 'sort_order', 'is_active'] as $f)
                    <flux:error :name="'category.'.$f" />
                @endforeach
                <flux:button type="submit" variant="primary" class="self-start">{{ __('Save') }}</flux:button>
            </form>
        </flux:modal>
    @endif

    @if ($canPayees)
        <flux:modal name="payee" class="w-full max-w-md">
            <form wire:submit="savePayee" class="flex flex-col gap-4">
                <flux:heading size="lg">{{ $editingId ? __('Edit payee') : __('Add payee') }}</flux:heading>
                <flux:input wire:model="payee.name" :label="__('Name')" />
                <flux:select wire:model="payee.type" :label="__('Type')">
                    @foreach ($types as $t)
                        <flux:select.option :value="$t->value">{{ $t->label() }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:input wire:model="payee.phone" :label="__('Phone')" :placeholder="__('optional')" />
                <flux:input wire:model="payee.notes" :label="__('Notes')" :placeholder="__('e.g. bKash merchant no., account details')" />
                <flux:checkbox wire:model="payee.is_active" :label="__('In use')" />
                @foreach (['name', 'type', 'phone', 'notes'] as $f)
                    <flux:error :name="'payee.'.$f" />
                @endforeach
                <flux:button type="submit" variant="primary" class="self-start">{{ __('Save') }}</flux:button>
            </form>
        </flux:modal>
    @endif
</div>
