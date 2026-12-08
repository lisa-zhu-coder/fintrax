@extends('portal.layout')

@section('title', 'Solicitudes por aprobar · Fintrax Workforce')

@section('content')
<div class="profile">
    <a class="back" href="{{ route('portal.perfil') }}">Mi perfil</a>
    <h1>Solicitudes por aprobar</h1>
    <nav class="approval-filters" aria-label="Estado">
        @foreach(['pending' => 'Pendientes', 'approved' => 'Aprobadas', 'rejected' => 'Rechazadas'] as $value => $label)
            <a href="{{ route('portal.approvals.index', ['estado' => $value]) }}" class="{{ $status === $value ? 'is-on' : '' }}">{{ $label }}</a>
        @endforeach
    </nav>
    @if($rows->isEmpty())
        <p class="note">No hay solicitudes en este filtro.</p>
    @else
        <nav class="requests" aria-label="Solicitudes por aprobar">
            @foreach($rows as $row)
                <a href="{{ route('portal.approvals.show', $row['id']) }}">
                    <span class="menu-copy">
                        <strong>{{ $row['employee'] }}</strong>
                        <small>{{ $row['label'] }} · {{ $row['date'] }}</small>
                    </span>
                    <span class="request-status is-{{ $row['status'] }}">{{ $row['status_label'] }}</span>
                    <svg class="menu-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
                </a>
            @endforeach
        </nav>
    @endif
</div>
@endsection
