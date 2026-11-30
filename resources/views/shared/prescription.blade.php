@extends('shared.layout')

@section('title', __('Prescription'))

@section('content')
    <div style="display: flex; justify-content: space-between; gap: 8px; flex-wrap: wrap">
        <div>
            <div style="font-size: 17px; font-weight: 700">{{ $rx->patient->full_name }}</div>
            <div class="muted">{{ $rx->doctor->staff->full_name }}</div>
        </div>
        <div class="muted" style="text-align: right">
            {{ $rx->prescription_no }}<br>
            {{ $rx->issued_at?->format('d M Y') }}
        </div>
    </div>

    <div style="font-size: 26px; font-weight: 700; font-family: Georgia, serif; margin-top: 12px">℞</div>
    <ol>
        @foreach ($rx->items as $item)
            <li>
                <strong>{{ $item->medicineLabel() }}</strong>
                @if ($item->quantity)
                    <span class="muted"> — {{ $item->quantity }}</span>
                @endif
                <div>{{ $item->directions() }}</div>
            </li>
        @endforeach
    </ol>

    @if ($rx->advice)
        <div class="box">
            <div class="muted">{{ __('Advice') }}</div>
            <div style="white-space: pre-line">{{ $rx->advice }}</div>
        </div>
    @endif

    @if ($rx->follow_up_on)
        <div class="box"><strong>{{ __('Next visit') }}:</strong> {{ $rx->follow_up_on->format('l, d M Y') }}</div>
    @endif

    <div class="actions">
        <button type="button" onclick="window.print()">{{ __('Print / Save as PDF') }}</button>
    </div>
    <p class="muted" style="margin-top: 24px">
        {{ __('This link works until :date. Please do not forward it.', ['date' => $expiresAt?->format('d M Y')]) }}
    </p>
@endsection
