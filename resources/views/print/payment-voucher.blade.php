@extends('print.layout')
@use('App\Support\Money')

@section('title', $pv->voucher_no)
@section('doc-title', __('Payment voucher'))
@section('doc-number')
    <div style="font-size: 16px; font-weight: 700">{{ $pv->voucher_no }}</div>
    <div class="muted">{{ $pv->voucher_date->format('d M Y') }}</div>
    @if ($pv->legacy_voucher_no)
        <div class="muted">{{ __('Old V. No.') }} {{ $pv->legacy_voucher_no }}</div>
    @endif
@endsection

@section('content')
    @if ($pv->status === \App\Enums\PaymentVoucherStatus::Void)
        <div class="void">{{ __('VOID') }} — {{ $pv->void_reason }}</div>
    @elseif ($pv->status === \App\Enums\PaymentVoucherStatus::Draft)
        <div class="void" style="border-color: #b45309; color: #b45309">{{ __('DRAFT — not approved') }}</div>
    @endif

    <div class="meta">
        <div><span class="muted">{{ __('Paid to') }}:</span> <strong>{{ $pv->payee_name }}</strong></div>
        <div><span class="muted">{{ __('Category') }}:</span> {{ $pv->category->fullName() }}</div>
        @if ($pv->payee?->phone)
            <div><span class="muted">{{ __('Phone') }}:</span> {{ $pv->payee->phone }}</div>
        @endif
        <div><span class="muted">{{ __('Paid by') }}:</span> {{ $pv->method->label() }}{{ $pv->reference ? ' · '.$pv->reference : '' }}</div>
    </div>

    <table>
        <thead><tr><th>{{ __('Description') }}</th><th class="num">{{ __('Amount') }}</th></tr></thead>
        <tbody>
            <tr><td>{{ $pv->description }}</td><td class="num">{{ Money::format($pv->amount) }}</td></tr>
        </tbody>
    </table>
    <table class="totals">
        <tr class="grand"><td>{{ __('Total') }}</td><td class="num">{{ Money::format($pv->amount) }}</td></tr>
    </table>
    <p><span class="muted">{{ __('In words') }}:</span> {{ Money::inWords($pv->amount) }}</p>

    <div class="sign">
        <div>{{ __('Prepared by') }}<br><span class="muted">{{ $pv->creator?->name }}</span></div>
        <div>{{ __('Approved by') }}<br><span class="muted">{{ $pv->approver?->name }}</span></div>
        <div>{{ __('Received by') }}<br><span class="muted">{{ $pv->payee_name }}</span></div>
    </div>
@endsection
