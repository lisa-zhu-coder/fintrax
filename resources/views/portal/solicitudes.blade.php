@extends('portal.layout')

@section('title', 'Mis solicitudes · Fintrax Workforce')

@section('content')
<div class="profile">
    <a class="back" href="{{ route('portal.perfil') }}">Mi perfil</a>
    <h1>Mis solicitudes</h1>
    @if($rows->isEmpty())
        <p class="note">Todavía no tienes solicitudes.</p>
    @else
        <nav class="requests" aria-label="Solicitudes">
            @foreach($rows as $row)
                <a href="{{ route('portal.changes.show', $row['id']) }}">
                    <span class="menu-copy">
                        <strong>{{ $row['label'] }}</strong>
                        <small>{{ $row['date'] }}</small>
                    </span>
                    <span class="request-status is-{{ $row['status'] }}">{{ $row['status_label'] }}</span>
                    <svg class="menu-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
                </a>
            @endforeach
        </nav>
    @endif
</div>
@endsection
