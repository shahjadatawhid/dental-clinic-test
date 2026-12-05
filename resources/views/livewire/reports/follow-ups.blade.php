<?php

use App\Models\Doctor;
use App\Services\FollowUpsReport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/*
 * Follow-ups due and missed visits (M13-04): who to call back. Front desk and manager
 * (reports.daily); booking opens the usual booking form for the patient.
 */
new #[Title('Follow-ups')] class extends Component {
    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public string $status = 'open'; // open (missed + due) | missed | due | booked | came | all

    #[Url]
    public ?int $doctor = null;

    public function mount(): void
    {
        Gate::authorize('reports.daily');
        $this->from = $this->valid($this->from) ?? today()->subDays(30)->toDateString();
        $this->to = $this->valid($this->to) ?? today()->addDays(7)->toDateString();
    }

    private function valid(string $value): ?string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) ? $value : null;
    }

    public function book(int $patientId, ?int $doctorId = null): void
    {
        Gate::authorize('appointments.create');
        $this->dispatch('open-booking', patientId: $patientId, doctorId: $doctorId)->to('appointments.book');
    }

    #[On('appointment-saved')]
    public function refreshAfterBooking(): void
    {
        // re-render: the patient now shows as booked
    }

    public function with(FollowUpsReport $report): array
    {
        $from = Carbon::parse($this->valid($this->from) ?? today()->toDateString());
        $to = Carbon::parse($this->valid($this->to) ?? today()->toDateString());
        $problem = match (true) {
            $to->lt($from) => __('The end date is before the start date.'),
            $from->diffInDays($to) > FollowUpsReport::MAX_DAYS => __('Choose at most a year.'),
            default => null,
        };

        $followUps = $problem ? [] : $report->followUps($from, $to, $this->doctor);
        $counts = collect(FollowUpsReport::STATUSES)->mapWithKeys(fn ($s) => [$s => collect($followUps)->where('status', $s)->count()])->all();
        $shown = collect($followUps)->filter(fn ($r) => match ($this->status) {
            'open' => in_array($r['status'], ['missed', 'due'], true),
            'all' => true,
            default => $r['status'] === $this->status,
        })->values();

        return [
            'problem' => $problem,
            'followUps' => $shown,
            'counts' => $counts,
            'noShows' => $problem ? collect() : $report->noShows($from, $to, $this->doctor),
            'doctors' => Doctor::query()->with('staff:id,full_name')->get()->sortBy(fn ($d) => $d->staff->full_name ?? ''),
            'canBook' => Gate::allows('appointments.create'),
            'canOpenPatient' => Gate::allows('patients.view'),
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('Follow-ups') }}</flux:heading>
        <flux:subheading>{{ __('Patients the doctor asked to come back, and patients who missed an appointment — to call and book.') }}</flux:subheading>
    </div>

    <div class="grid gap-3 sm:grid-cols-4">
        <flux:input type="date" wire:model.live="from" :label="__('Follow-up from')" />
        <flux:input type="date" wire:model.live="to" :label="__('to')" />
        <flux:select wire:model.live="doctor" :label="__('Doctor')">
            <flux:select.option value="">{{ __('All doctors') }}</flux:select.option>
            @foreach ($doctors as $d)
                <flux:select.option :value="$d->id">{{ $d->staff->full_name }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:select wire:model.live="status" :label="__('Show')">
            <flux:select.option value="open">{{ __('To call (missed + due) — :n', ['n' => $counts['missed'] + $counts['due']]) }}</flux:select.option>
            <flux:select.option value="missed">{{ __('Missed — :n', ['n' => $counts['missed']]) }}</flux:select.option>
            <flux:select.option value="due">{{ __('Due — :n', ['n' => $counts['due']]) }}</flux:select.option>
            <flux:select.option value="booked">{{ __('Booked — :n', ['n' => $counts['booked']]) }}</flux:select.option>
            <flux:select.option value="came">{{ __('Came — :n', ['n' => $counts['came']]) }}</flux:select.option>
            <flux:select.option value="all">{{ __('All') }}</flux:select.option>
        </flux:select>
    </div>

    @if ($problem)
        <flux:callout variant="warning" icon="exclamation-triangle" :heading="$problem" />
    @else
        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Follow-up') }}</flux:table.column>
                <flux:table.column>{{ __('Patient') }}</flux:table.column>
                <flux:table.column>{{ __('Phone') }}</flux:table.column>
                <flux:table.column>{{ __('Doctor') }}</flux:table.column>
                <flux:table.column>{{ __('Status') }}</flux:table.column>
                <flux:table.column />
            </flux:table.columns>
            <flux:table.rows>
                @forelse ($followUps as $row)
                    @php $rx = $row['prescription']; @endphp
                    <flux:table.row :key="'fu'.$rx->id">
                        <flux:table.cell>
                            {{ $rx->follow_up_on->format('D j M') }}
                            <div class="text-xs text-zinc-500">{{ __('from visit :date', ['date' => $rx->visit->visit_date->format('j M')]) }}</div>
                        </flux:table.cell>
                        <flux:table.cell variant="strong">
                            @if ($canOpenPatient)
                                <flux:link :href="route('patients.show', $rx->patient)" wire:navigate>{{ $rx->patient->full_name }}</flux:link>
                            @else
                                {{ $rx->patient->full_name }}
                            @endif
                            <div class="font-mono text-xs text-zinc-500">{{ $rx->patient->patient_code }}</div>
                        </flux:table.cell>
                        <flux:table.cell class="font-mono text-sm">{{ $rx->patient->phone }}</flux:table.cell>
                        <flux:table.cell>{{ $rx->doctor->staff->full_name ?? '' }}</flux:table.cell>
                        <flux:table.cell>
                            @switch($row['status'])
                                @case('missed')
                                    <flux:badge size="sm" color="red">{{ __('Missed') }}</flux:badge>
                                    <div class="text-xs text-zinc-500">{{ trans_choice(':count day late|:count days late', (int) $rx->follow_up_on->diffInDays(today()), ['count' => (int) $rx->follow_up_on->diffInDays(today())]) }}</div>
                                    @break
                                @case('due')
                                    <flux:badge size="sm" color="amber">{{ $rx->follow_up_on->isToday() ? __('Due today') : __('Due') }}</flux:badge>
                                    @break
                                @case('booked')
                                    <flux:badge size="sm" color="sky">{{ __('Booked') }}</flux:badge>
                                    <div class="text-xs text-zinc-500">{{ $row['next']->starts_at->format('D j M, H:i') }}</div>
                                    @break
                                @default
                                    <flux:badge size="sm" color="green">{{ __('Came') }}</flux:badge>
                                    <div class="text-xs text-zinc-500">{{ $row['came_on']?->format('j M') }}</div>
                            @endswitch
                        </flux:table.cell>
                        <flux:table.cell align="end">
                            @if ($canBook && in_array($row['status'], ['missed', 'due'], true))
                                <flux:button size="xs" icon="calendar" wire:click="book({{ $rx->patient_id }}, {{ $rx->doctor_id }})">{{ __('Book') }}</flux:button>
                            @endif
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="6" class="text-center text-zinc-500">{{ __('No follow-ups in these dates.') }}</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>

        <div class="flex flex-col gap-3">
            <flux:heading size="lg">{{ __('Missed appointments, not rebooked') }}</flux:heading>
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Missed') }}</flux:table.column>
                    <flux:table.column>{{ __('Patient') }}</flux:table.column>
                    <flux:table.column>{{ __('Phone') }}</flux:table.column>
                    <flux:table.column>{{ __('Doctor') }}</flux:table.column>
                    <flux:table.column>{{ __('Type') }}</flux:table.column>
                    <flux:table.column />
                </flux:table.columns>
                <flux:table.rows>
                    @forelse ($noShows as $a)
                        <flux:table.row :key="'ns'.$a->id">
                            <flux:table.cell>{{ $a->starts_at->format('D j M, H:i') }}</flux:table.cell>
                            <flux:table.cell variant="strong">
                                @if ($canOpenPatient)
                                    <flux:link :href="route('patients.show', $a->patient)" wire:navigate>{{ $a->patient->full_name }}</flux:link>
                                @else
                                    {{ $a->patient->full_name }}
                                @endif
                                <div class="font-mono text-xs text-zinc-500">{{ $a->patient->patient_code }}</div>
                            </flux:table.cell>
                            <flux:table.cell class="font-mono text-sm">{{ $a->patient->phone }}</flux:table.cell>
                            <flux:table.cell>{{ $a->doctor->staff->full_name ?? '' }}</flux:table.cell>
                            <flux:table.cell>{{ $a->type->name }}</flux:table.cell>
                            <flux:table.cell align="end">
                                @if ($canBook)
                                    <flux:button size="xs" icon="calendar" wire:click="book({{ $a->patient_id }}, {{ $a->doctor_id }})">{{ __('Book') }}</flux:button>
                                @endif
                            </flux:table.cell>
                        </flux:table.row>
                    @empty
                        <flux:table.row>
                            <flux:table.cell colspan="6" class="text-center text-zinc-500">{{ __('Nobody to rebook.') }}</flux:table.cell>
                        </flux:table.row>
                    @endforelse
                </flux:table.rows>
            </flux:table>
        </div>
    @endif

    @if ($canBook)
        <livewire:appointments.book />
    @endif
</div>
