@extends('shared.layout')

@section('title', __('Link unavailable'))

@section('content')
    <div class="notice">
        @if ($problem === 'expired')
            <h2>{{ __('This link has expired') }}</h2>
            <p>{{ __('Prescription links work for a limited time. Please ask the clinic for a new link.') }}</p>
        @elseif ($problem === 'revoked')
            <h2>{{ __('This link is no longer active') }}</h2>
            <p>{{ __('The clinic has switched this link off. Please ask the clinic for a new link.') }}</p>
        @elseif ($problem === 'withdrawn')
            <h2>{{ __('This prescription is no longer valid') }}</h2>
            <p>{{ __('The doctor has changed or cancelled it. Please contact the clinic for the current prescription.') }}</p>
        @else
            <h2>{{ __('Link not found') }}</h2>
            <p>{{ __('Please check the link, or ask the clinic to send it again.') }}</p>
        @endif
    </div>
@endsection
