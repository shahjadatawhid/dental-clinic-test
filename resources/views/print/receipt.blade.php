@extends('print.layout')
@use('App\Support\Money')

@section('title', $receipt->voucher_no)
@section('doc-title', __('Money receipt'))
@section('doc-number')
    <div style="font-size: 16px; font-weight: 700">{{ $receipt->voucher_no }}</div>
    <div class="muted">{{ $receipt->receipt_date->format('d M Y') }}</div>
    @if ($receipt->legacy_voucher_no)
        <div class="muted">{{ __('Old V. No.') }} {{ $receipt->legacy_voucher_no }}</div>
    @endif
@endsection

@section('content')
    @if ($receipt->status === \App\Enums\ReceiptStatus::Void)
        <div class="void">{{ __('VOID') }} — {{ $receipt->void_reason }}</div>
    @endif

    <div class="meta">
        <div><span class="muted">{{ __('Received from') }}:</span> <strong>{{ $receipt->patient->full_name }}</strong></div>
        <div><span class="muted">{{ __('Patient ID') }}:</span> {{ $receipt->patient->patient_code }}</div>
    </div>

    <p style="font-size: 15px">
        {{ __('Amount') }}: <strong>{{ Money::format($receipt->amount) }}</strong><br>
        <span class="muted">{{ Money::inWords($receipt->amount) }}</span>
    </p>

    <table>
        <thead><tr><th>{{ __('Paid by') }}</th><th>{{ __('Reference') }}</th><th class="num">{{ __('Amount') }}</th></tr></thead>
        <tbody>
            @foreach ($receipt->methods as $m)
                <tr><td>{{ $m->method->label() }}</td><td>{{ $m->reference ?? '' }}</td><td class="num">{{ Money::format($m->amount) }}</td></tr>
            @endforeach
        </tbody>
    </table>

    @if ($receipt->allocations->isNotEmpty())
        <table>
            <thead><tr><th>{{ __('Against bill') }}</th><th class="num">{{ __('Amount') }}</th></tr></thead>
            <tbody>
                @foreach ($receipt->allocations as $a)
                    <tr><td>{{ $a->invoice->invoice_no }}</td><td class="num">{{ Money::format($a->amount) }}</td></tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <table class="totals">
        <tr><td>{{ __('Still due') }}</td><td class="num">{{ Money::format($balance['due']) }}</td></tr>
        @if (Money::toPaisa($balance['credit']) > 0)
            <tr><td>{{ __('Advance held') }}</td><td class="num">{{ Money::format($balance['credit']) }}</td></tr>
        @endif
    </table>

    <div class="sign"><div>{{ __('Received by') }}: {{ $receipt->receiver?->name }}</div><div>{{ __('For the clinic') }}</div></div>
@endsection
