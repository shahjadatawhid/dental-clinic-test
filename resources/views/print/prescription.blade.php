@extends('print.layout')

@section('title', $rx->prescription_no)
@section('doc-title', __('Prescription'))
@section('doc-number')
    <div style="font-size: 16px; font-weight: 700">{{ $rx->prescription_no }}</div>
    <div class="muted">{{ $rx->issued_at?->format('d M Y') }}</div>
    @if ($rx->replaces)
        <div class="muted">{{ __('Replaces :no', ['no' => $rx->replaces->prescription_no]) }}</div>
    @endif
@endsection

@section('content')
    @php
        $doctor = $rx->doctor;
        $patient = $rx->patient;
        $age = $patient->age($rx->issued_at);
        $gender = match ($patient->gender) { 'male' => __('Male'), 'female' => __('Female'), 'other' => __('Other'), default => null };
    @endphp

    <div class="meta" style="grid-template-columns: 2fr 1fr">
        <div>
            <div style="font-size: 15px; font-weight: 700">{{ $doctor->staff->full_name }}</div>
            @if ($doctor->qualifications)
                <div class="muted">{{ $doctor->qualifications }}</div>
            @endif
            @if ($doctor->specialty)
                <div class="muted">{{ $doctor->specialty }}</div>
            @endif
            @if ($doctor->registration_no)
                <div class="muted">{{ __('Reg. no.') }} {{ $doctor->registration_no }}</div>
            @endif
        </div>
        <div style="text-align: right" class="muted">
            {{ __('Date') }}: {{ $rx->issued_at?->format('d M Y') }}
        </div>
    </div>

    <div style="border-top: 1px solid #ddd; border-bottom: 1px solid #ddd; padding: 8px 0; margin: 8px 0; display: flex; flex-wrap: wrap; gap: 4px 24px">
        <div><span class="muted">{{ __('Patient') }}:</span> <strong>{{ $patient->full_name }}</strong></div>
        <div><span class="muted">{{ __('ID') }}:</span> {{ $patient->patient_code }}</div>
        @if ($age !== null)
            <div><span class="muted">{{ __('Age') }}:</span> {{ __(':n years', ['n' => $age]) }}</div>
        @endif
        @if ($gender)
            <div><span class="muted">{{ __('Sex') }}:</span> {{ $gender }}</div>
        @endif
    </div>

    <div style="font-size: 28px; font-weight: 700; font-family: Georgia, serif; margin: 8px 0">℞</div>
    <ol style="margin: 0; padding-left: 22px; font-size: 14px">
        @foreach ($rx->items as $item)
            <li style="margin-bottom: 10px">
                <strong>{{ $item->medicineLabel() }}</strong>
                @if ($item->quantity)
                    <span class="muted"> — {{ $item->quantity }}</span>
                @endif
                <div>{{ $item->directions() }}</div>
            </li>
        @endforeach
    </ol>

    @if ($rx->advice)
        <div style="margin-top: 16px">
            <div class="muted" style="font-size: 12px; text-transform: uppercase">{{ __('Advice') }}</div>
            <div style="white-space: pre-line">{{ $rx->advice }}</div>
        </div>
    @endif

    @if ($rx->follow_up_on)
        <p style="margin-top: 12px"><strong>{{ __('Next visit') }}:</strong> {{ $rx->follow_up_on->format('l, d M Y') }}</p>
    @endif

    <div class="sign" style="justify-content: flex-end">
        <div>
            @if ($signature)
                <img src="{{ $signature }}" alt="" style="max-height: 50px; display: block; margin: -56px auto 4px">
            @endif
            {{ $doctor->staff->full_name }}
        </div>
    </div>
@endsection
