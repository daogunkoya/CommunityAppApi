@extends('emails.layout')

@section('content')
    <div class="greeting">Hi {{ $first_name }},</div>

    <p><strong>{{ $tournament_name }}</strong> has been cancelled.</p>

    @if (!empty($reason))
        <p>Reason: {{ $reason }}</p>
    @endif

    <p>You do not need to attend, and registration for this tournament is closed.</p>

    <div class="button-container">
        <a href="{{ $tournament_url }}" class="button">View Tournament</a>
    </div>
@endsection
