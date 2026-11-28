@extends('portal.layout')

@section('title', 'Horarios · Fintrax Workforce')

@section('content')
    <h1>Horarios</h1>
    <p class="who">{{ $employee->full_name }}</p>
    <nav class="tabs" aria-label="Tipo de horario">
        <a href="{{ route('portal.horarios', ['vista' => 'mios']) }}" @if($vista === 'mios') aria-current="page" @endif>Mis turnos</a>
        <a href="{{ route('portal.horarios', ['vista' => 'equipo']) }}" @if($vista === 'equipo') aria-current="page" @endif>Turnos del equipo</a>
    </nav>

    @if($vista === 'mios')
        <p class="meta">Semana del {{ $weekStart->isoFormat('D MMM') }} al {{ $weekStart->addDays(6)->isoFormat('D MMM') }}</p>
        @if($stores->isEmpty())
            <p class="meta">Sin establecimiento asignado ahora mismo.</p>
        @else
            <p class="meta">{{ $stores->pluck('name')->join(' · ') }}</p>
        @endif
    @else
        <p class="meta">{{ $today->isoFormat('dddd D MMMM') }}</p>
        @if($stores->count() > 1)
            <div class="store-switch" aria-label="Establecimiento">
                @foreach($stores as $store)
                    <a href="{{ route('portal.horarios', ['vista' => 'equipo', 'establecimiento' => $store->id]) }}" @if($selectedStore && (int) $selectedStore->id === (int) $store->id) aria-current="true" @endif>{{ $store->name }}</a>
                @endforeach
            </div>
        @elseif($selectedStore)
            <p class="meta">{{ $selectedStore->name }}</p>
        @else
            <p class="meta">Sin establecimiento asignado ahora mismo.</p>
        @endif
    @endif

    <div class="week" aria-hidden="true">
        @foreach($days as $day)
            <span @class(['is-today' => $day->isSameDay($today)])>
                {{ $day->isoFormat('dd') }}
                <b>{{ $day->isoFormat('D') }}</b>
            </span>
        @endforeach
    </div>

    <section class="empty">
        @if($vista === 'mios')
            <strong>Tus turnos, cuando estén publicados</strong>
            <p>Esta vista mostrará solo tus horarios publicados. Todavía no carga turnos.</p>
        @else
            <strong>El equipo del día</strong>
            <p>Aquí verás los turnos publicados de tu establecimiento. Las ausencias de compañeras se mostrarán como Ausente, y el descanso semanal como Descanso.</p>
        @endif
    </section>
@endsection
