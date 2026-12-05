@extends('print.layout')
@use('App\Support\Money')
@use('App\Enums\PaymentMethod')
@use('App\Enums\ReceiptStatus')

@section('title', __('Day-end summary').' '.$day->toDateString())
@section('doc-title', __('Day-end summary'))
@section('doc-number')
    <div style="font-size: 16px; font-weight: 700">{{ $day->format('D, d M Y') }}</div>
    <div class="muted">
        @if ($closing?->isClosed())
            {{ __('Closed by :name at :time', ['name' => $closing->closer?->name, 'time' => $closing->closed_at?->format('H:i')]) }}
        @else
            {{ __('NOT CLOSED') }}
        @endif
    </div>
@endsection

@section('content')
    @unless ($closing?->isClosed())
        <div class="void">{{ __('This day is not closed — the amounts below may still change.') }}</div>
    @endunless

    <table>
        <thead><tr><th>{{ __('Method') }}</th><th class="num">{{ __('Recorded') }}</th><th class="num">{{ __('Counted') }}</th><th class="num">{{ __('Difference') }}</th></tr></thead>
        <tbody>
            @foreach (PaymentMethod::cases() as $m)
                @php
                    $expected = $summary['expected'][$m->value];
                    $counted = $closing?->isClosed() ? ($closing->counted[$m->value] ?? '0.00') : null;
                    $diff = $counted !== null ? Money::fromPaisa(Money::toPaisa($counted) - Money::toPaisa($expected)) : null;
                @endphp
                <tr>
                    <td>{{ $m->label() }}</td>
                    <td class="num">{{ Money::format($expected) }}</td>
                    <td class="num">{{ $counted !== null ? Money::format($counted) : '—' }}</td>
                    <td class="num">{{ $diff === null || $diff === '0.00' ? '—' : Money::format($diff) }}</td>
                </tr>
            @endforeach
            <tr>
                <th>{{ __('Total') }}</th>
                <th class="num">{{ Money::format($summary['expected_total']) }}</th>
                <th class="num">{{ $closing?->isClosed() ? Money::format($closing->counted_total) : '—' }}</th>
                <th class="num">{{ $closing?->isClosed() && $closing->difference !== '0.00' ? Money::format($closing->difference) : '—' }}</th>
            </tr>
        </tbody>
    </table>

    @if (Money::toPaisa($summary['opening_cash']) > 0 || Money::toPaisa($summary['cash_out']) > 0)
        <p>{{ __(Money::toPaisa($summary['opening_cash']) > 0 ? 'Cash: :opening in the drawer at the start + :in received − :out paid out on vouchers = :left expected in the drawer.' : 'Cash: :in received − :out paid out on vouchers = :left expected in the drawer.', [
            'opening' => Money::format($summary['opening_cash']), 'in' => Money::format($summary['received']['cash']),
            'out' => Money::format($summary['cash_out']), 'left' => Money::format($summary['expected']['cash']),
        ]) }}</p>
    @endif
    @if ($closing?->isClosed())
        <p>{{ __(':left left in the drawer for the next day · :away taken away.', [
            'left' => Money::format($closing->cash_left),
            'away' => Money::format(Money::fromPaisa(Money::toPaisa((string) ($closing->counted['cash'] ?? '0')) - Money::toPaisa((string) $closing->cash_left))),
        ]) }}</p>
    @endif
    @if ($closing?->notes)
        <p><strong>{{ __('Note') }}:</strong> {{ $closing->notes }}</p>
    @endif
    @if ($closing?->reopen_reason)
        <p class="muted">{{ __('Reopened earlier: :reason', ['reason' => $closing->reopen_reason]) }}</p>
    @endif

    <table>
        <thead><tr><th>{{ __('Receipt') }}</th><th>{{ __('Patient') }}</th><th>{{ __('Paid by') }}</th><th>{{ __('Received by') }}</th><th class="num">{{ __('Amount') }}</th></tr></thead>
        <tbody>
            @forelse ($summary['receipts'] as $r)
                <tr @if ($r->status === ReceiptStatus::Void) style="color: #999; text-decoration: line-through" @endif>
                    <td>{{ $r->voucher_no }}</td>
                    <td>{{ $r->patient->full_name }}</td>
                    <td>{{ $r->methods->map(fn ($x) => $x->method->label())->implode(' + ') }}</td>
                    <td>{{ $r->receiver?->name }}</td>
                    <td class="num">{{ Money::format($r->amount) }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="muted">{{ __('No money was recorded on this day.') }}</td></tr>
            @endforelse
        </tbody>
    </table>

    @if ($summary['vouchers']->isNotEmpty())
        <table>
            <thead><tr><th>{{ __('Paid out') }}</th><th>{{ __('To') }}</th><th>{{ __('For') }}</th><th>{{ __('Paid by') }}</th><th class="num">{{ __('Amount') }}</th></tr></thead>
            <tbody>
                @foreach ($summary['vouchers'] as $pv)
                    <tr>
                        <td>{{ $pv->voucher_no }}</td>
                        <td>{{ $pv->payee_name }}</td>
                        <td>{{ $pv->category->fullName() }}</td>
                        <td>{{ $pv->method->label() }}</td>
                        <td class="num">−{{ Money::format($pv->amount) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <p class="muted">{{ __('Cash: :in received − :out paid out = :left expected.', ['in' => Money::format($summary['received']['cash']), 'out' => Money::format($summary['cash_out']), 'left' => Money::format($summary['expected']['cash'])]) }}</p>
    @endif

    <div class="sign"><div>{{ __('Cashier') }}</div><div>{{ __('Manager') }}</div></div>
@endsection
