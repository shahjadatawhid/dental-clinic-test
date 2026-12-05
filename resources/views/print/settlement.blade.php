@extends('print.layout')
@use('App\Support\Money')
@use('App\Enums\SettlementStatus')

@section('title', $s->settlement_no)
@section('doc-title', __('Settlement statement'))
@section('doc-number')
    <div style="font-size: 16px; font-weight: 700">{{ $s->settlement_no }}</div>
    <div class="muted">{{ $s->periodLabel() }}</div>
@endsection

@section('content')
    @if ($s->status === SettlementStatus::Void)
        <div class="void">{{ __('VOID') }} — {{ $s->void_reason }}</div>
    @elseif ($s->status === SettlementStatus::Draft)
        <div class="void" style="border-color: #b45309; color: #b45309">{{ __('DRAFT — not approved') }}</div>
    @endif

    <div class="meta">
        <div><span class="muted">{{ __('Doctor') }}:</span> <strong>{{ $s->doctor->name }}</strong></div>
        <div><span class="muted">{{ __('Period') }}:</span> {{ $s->period_start->format('d M Y') }} – {{ $s->period_end->format('d M Y') }}</div>
        @if ($s->approved_at)
            <div><span class="muted">{{ __('Approved') }}:</span> {{ $s->approved_at->format('d M Y') }}</div>
        @endif
        @if ($s->voucher && $s->status === SettlementStatus::Paid)
            <div><span class="muted">{{ __('Paid') }}:</span> {{ $s->voucher->voucher_no }}, {{ $s->voucher->voucher_date->format('d M Y') }}</div>
        @endif
    </div>

    @foreach ([
        'income' => [__('Income'), $lines['income'] ?? collect()],
        'shared' => [__('Costs taken off before sharing'), ($lines['deduction'] ?? collect())->where('bearer', 'shared')],
        'share' => [__('Doctor\'s share'), $lines['share'] ?? collect()],
        'doctor' => [__('Costs the doctor bears'), ($lines['deduction'] ?? collect())->where('bearer', 'doctor')],
        'adjustment' => [__('Adjustments'), $lines['adjustment'] ?? collect()],
    ] as $key => [$title, $rows])
        @if ($rows->isNotEmpty())
            <table>
                <thead><tr><th style="width: 70px">{{ __('Date') }}</th><th>{{ $title }}</th><th class="num">{{ __('Amount') }}</th></tr></thead>
                <tbody>
                    @foreach ($rows as $l)
                        <tr><td>{{ $l->occurred_on->format('d M') }}</td><td>{{ $l->description }}</td><td class="num">{{ Money::format($l->amount) }}</td></tr>
                    @endforeach
                    <tr><td></td><td style="text-align: right"><strong>{{ __('Total') }}</strong></td>
                        <td class="num"><strong>{{ Money::format(Money::fromPaisa($rows->sum(fn ($l) => Money::toPaisa((string) $l->amount)))) }}</strong></td></tr>
                </tbody>
            </table>
        @endif
    @endforeach

    <table class="totals">
        <tr><td>{{ __('Income') }}</td><td class="num">{{ Money::format($s->income) }}</td></tr>
        <tr><td>{{ __('Doctor\'s share') }}</td><td class="num">{{ Money::format($s->share) }}</td></tr>
        @if ((float) $s->deductions_doctor !== 0.0)
            <tr><td>{{ __('Doctor\'s own costs') }}</td><td class="num">{{ Money::format($s->deductions_doctor) }}</td></tr>
        @endif
        @if ((float) $s->adjustments !== 0.0)
            <tr><td>{{ __('Adjustments') }}</td><td class="num">{{ Money::format($s->adjustments) }}</td></tr>
        @endif
        <tr class="grand"><td>{{ __('Payable') }}</td><td class="num">{{ Money::format($s->payable) }}</td></tr>
    </table>
    @if ((float) $s->payable > 0)
        <p><span class="muted">{{ __('In words') }}:</span> {{ Money::inWords($s->payable) }}</p>
    @endif

    <div class="sign">
        <div>{{ __('Prepared by') }}</div>
        <div>{{ __('Approved by') }}</div>
        <div>{{ __('Received by (doctor)') }}</div>
    </div>
@endsection
