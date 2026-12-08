@extends('portal.layout')

@section('title', 'Jornada · Fintrax Workforce')

@section('content')
    <header class="screen-head">
        <a class="step" href="{{ route('portal.horas', ['mes' => substr($item['date'], 0, 7)]) }}" aria-label="Volver a Mis horas">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M15 6l-6 6 6 6"/></svg>
        </a>
        <h1>Jornada</h1>
    </header>
    <p class="month-label">{{ $item['date_label'] }}</p>
    @include('portal._hour', ['item' => $item, 'linked' => false])
    <p class="metric-note">
        @if($item['duration_kind'] === 'computable')
            La duración es el tiempo computable ya calculado.
            @if($item['definitive']) Es una jornada conciliada. @else Todavía es provisional. @endif
        @else
            Esta jornada todavía no tiene un cálculo laboral. La duración no se muestra para no inventarla.
        @endif
        Los descansos que no computan no se suman a esa duración.
    </p>
@endsection
