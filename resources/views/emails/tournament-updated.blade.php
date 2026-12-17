@extends('emails.layout')

@section('content')
    <div class="greeting">Hi {{ $first_name }},</div>

    <p><strong>{{ $tournament_name }}</strong> was updated by the organiser.</p>

    @if (!empty($changes))
        <p>What changed: {{ implode(', ', $changes) }}.</p>
    @endif

    <div class="button-container">
        <a href="{{ $tournament_url }}" class="button">View Tournament</a>
    </div>
@endsection