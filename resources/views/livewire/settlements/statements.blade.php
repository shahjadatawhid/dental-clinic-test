<?php

use App\Actions\Settlements\Statements;
use App\Enums\SettlementStatus;
use App\Models\Doctor;
use App\Models\Settlement;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/* Settlement statements (M10-04): make drafts for a doctor or everyone for a period, and
   find past statements. */
new #[Title('Settlement statements')] class extends Component {
    use WithPagination;

    #[Url]
    public string $status = '';

    #[Url]
    public string $doctor = '';

    public string $for = 'all';

    public string $from = '';

    public string $to = '';

    public string $notice = '';

    /** @var list<string> */
    public array $skipped = [];

    public function mount(): void
    {
        Gate::authorize('settlements.view');
        [$from, $to] = Statements::lastPeriod();
        $this->from = $from->toDateString();
        $this->to = $to->toDateString();
    }

    public function updating(string $property): void
    {
        if (in_array($property, ['status', 'doctor'], true)) {
            $this->resetPage();
        }
    }

    public function generate(Statements $statements): void
    {
        $this->resetErrorBag();
        $this->skipped = [];
        $from = Carbon::parse($this->from);
        $to = Carbon::parse($this->to);
        try {
            if ($this->for === 'all') {
                $result = $statements->generateAll($from, $to);
                $this->skipped = $result['skipped'];
                $this->notice = trans_choice('{0}No statement was made.|{1}One statement made as a draft.|[2,*]:count statements made as drafts.', count($result['made']));
            } else {
                $settlement = $statements->generate(Doctor::query()->findOrFail((int) $this->for), $from, $to);
                $this->redirectRoute('settlements.statement', $settlement, navigate: true);
            }
        } catch (ValidationException $e) {
            $this->addError('period', collect($e->errors())->flatten()->first());
        }
    }

    public function with(): array
    {
        return [
            'statements' => Settlement::query()->with('doctor.staff:id,full_name')
                ->when(SettlementStatus::tryFrom($this->status), fn ($q, $s) => $q->where('status', $s->value))
                ->when(ctype_digit($this->doctor), fn ($q) => $q->where('doctor_id', (int) $this->doctor))
                ->orderByDesc('period_end')->orderByDesc('id')->paginate(25),
            'doctors' => Doctor::query()->with('staff:id,full_name')->get()->sortBy(fn (Doctor $d) => $d->name),
            'statuses' => SettlementStatus::cases(),
            'canMake' => Gate::allows('settlements.create'),
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('Settlement statements') }}</flux:heading>
        <flux:subheading>{{ __('What each doctor is owed for a period, worked out from their plan. Drafts can be checked, adjusted and worked out again.') }}</flux:subheading>
    </div>

    @if ($canMake)
        <flux:card class="flex flex-col gap-3">
            <flux:heading>{{ __('Make statements') }}</flux:heading>
            <form wire:submit="generate" class="grid gap-3 sm:grid-cols-4 sm:items-end">
                <flux:select wire:model="for" :label="__('For')">
                    <flux:select.option value="all">{{ __('Every doctor with a plan') }}</flux:select.option>
                    @foreach ($doctors as $d)
                        <flux:select.option :value="$d->id">{{ $d->name }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:input type="date" wire:model="from" :label="__('From')" />
                <flux:input type="date" wire:model="to" :label="__('To')" />
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled">{{ __('Make drafts') }}</flux:button>
            </form>
            @error('period') <flux:text class="text-sm text-red-600">{{ $message }}</flux:text> @enderror
            @if ($notice !== '')
                <flux:callout variant="success" icon="check-circle" :heading="$notice">
                    @if ($skipped !== [])
                        <flux:callout.text>
                            @foreach ($skipped as $s)
                                <div>{{ $s }}</div>
                            @endforeach
                        </flux:callout.text>
                    @endif
                </flux:callout>
            @endif
        </flux:card>
    @endif

    <div class="grid gap-3 sm:grid-cols-3">
        <flux:select wire:model.live="doctor" :label="__('Doctor')">
            <flux:select.option value="">{{ __('All doctors') }}</flux:select.option>
            @foreach ($doctors as $d)
                <flux:select.option :value="$d->id">{{ $d->name }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:select wire:model.live="status" :label="__('Status')">
            <flux:select.option value="">{{ __('Any') }}</flux:select.option>
            @foreach ($statuses as $s)
                <flux:select.option :value="$s->value">{{ $s->label() }}</flux:select.option>
            @endforeach
        </flux:select>
    </div>

    <flux:table :paginate="$statements">
        <flux:table.columns>
            <flux:table.column>{{ __('No.') }}</flux:table.column>
            <flux:table.column>{{ __('Doctor') }}</flux:table.column>
            <flux:table.column>{{ __('Period') }}</flux:table.column>
            <flux:table.column align="end">{{ __('Income') }}</flux:table.column>
            <flux:table.column align="end">{{ __('Payable') }}</flux:table.column>
            <flux:table.column>{{ __('Status') }}</flux:table.column>
        </flux:table.columns>
        <flux:table.rows>
            @forelse ($statements as $s)
                <flux:table.row :key="'s'.$s->id">
                    <flux:table.cell><flux:link :href="route('settlements.statement', $s)" wire:navigate>{{ $s->settlement_no }}</flux:link></flux:table.cell>
                    <flux:table.cell variant="strong">{{ $s->doctor->name }}</flux:table.cell>
                    <flux:table.cell>{{ $s->periodLabel() }}</flux:table.cell>
                    <flux:table.cell align="end">{{ Money::format($s->income) }}</flux:table.cell>
                    <flux:table.cell align="end" class="font-medium">{{ Money::format($s->payable) }}</flux:table.cell>
                    <flux:table.cell><flux:badge size="sm" :color="$s->status->color()">{{ $s->status->label() }}</flux:badge></flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="6" class="text-center text-zinc-500">{{ __('No statements yet.') }}</flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</div>
