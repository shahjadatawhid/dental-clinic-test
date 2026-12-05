@extends('print.layout')
@use('App\Support\Money')

@section('title', $invoice->invoice_no)
@section('doc-title', __('Bill'))
@section('doc-number')
    <div style="font-size: 16px; font-weight: 700">{{ $invoice->invoice_no }}</div>
    <div class="muted">{{ $invoice->invoice_date->format('d M Y') }}</div>
@endsection

@section('content')
    @if ($invoice->status === \App\Enums\InvoiceStatus::Void)
        <div class="void">{{ __('VOID') }} — {{ $invoice->void_reason }}</div>
    @endif

    <div class="meta">
        <div><span class="muted">{{ __('Patient') }}:</span> <strong>{{ $invoice->patient->full_name }}</strong></div>
        <div><span class="muted">{{ __('Patient ID') }}:</span> {{ $invoice->patient->patient_code }}</div>
        <div><span class="muted">{{ __('Phone') }}:</span> {{ $invoice->patient->phone ?? '—' }}</div>
        @if ($invoice->doctor)
            <div><span class="muted">{{ __('Doctor') }}:</span> {{ $invoice->doctor->staff->full_name }}</div>
        @endif
    </div>

    <table>
        <thead>
            <tr><th>#</th><th>{{ __('Description') }}</th><th>{{ __('Tooth') }}</th><th class="num">{{ __('Qty') }}</th><th class="num">{{ __('Rate') }}</th><th class="num">{{ __('Amount') }}</th></tr>
        </thead>
        <tbody>
            @foreach ($invoice->activeItems as $i => $item)
                <tr>
                    <td>{{ $i + 1 }}</td>
                    <td>{{ $item->description }}</td>
                    <td>{{ $item->tooth_number ?? '' }}</td>
                    <td class="num">{{ $item->qty }}</td>
                    <td class="num">{{ Money::format($item->unit_price) }}</td>
                    <td class="num">{{ Money::format($item->line_total) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="totals">
        <tr><td>{{ __('Subtotal') }}</td><td class="num">{{ Money::format($invoice->subtotal) }}</td></tr>
        @if ($invoice->discount_total !== '0.00')
            <tr><td>{{ __('Discount') }}</td><td class="num">−{{ Money::format($invoice->discount_total) }}</td></tr>
        @endif
        <tr class="grand"><td>{{ __('Total') }}</td><td class="num">{{ Money::format($invoice->total) }}</td></tr>
        <tr><td>{{ __('Paid') }}</td><td class="num">{{ Money::format($invoice->paid_total) }}</td></tr>
        <tr class="grand"><td>{{ __('Due') }}</td><td class="num">{{ Money::format($invoice->balance) }}</td></tr>
    </table>
    <p class="muted">{{ __('In words') }}: {{ Money::inWords($invoice->total) }}</p>

    <div class="sign"><div>{{ __('Patient / guardian') }}</div><div>{{ __('For the clinic') }}</div></div>
@endsection
