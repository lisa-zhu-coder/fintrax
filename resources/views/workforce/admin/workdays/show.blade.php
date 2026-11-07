@extends('layouts.app')

@section('title', 'Detalle de jornada')

@section('content')
@php
    $tz = $workday->timezone ?: 'Europe/Madrid';
    $typeLabels = [
        'clock_in' => 'Entrada',
        'break_start' => 'Inicio descanso',
        'break_end' => 'Regreso de descanso',
        'clock_out' => 'Salida',
    ];
    $typeClasses = [
        'clock_in' => 'bg-sky-50 text-sky-700 dark:bg-sky-900/30 dark:text-sky-300',
        'break_start' => 'bg-amber-50 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300',
        'break_end' => 'bg-violet-50 text-violet-700 dark:bg-violet-900/30 dark:text-violet-300',
        'clock_out' => 'bg-emerald-50 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300',
    ];
@endphp
<div class="space-y-6">
    <header class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        <nav class="mb-1 text-xs text-slate-500 dark:text-slate-400">
            <a href="{{ route('workforce.time-control') }}" class="hover:text-brand-600">Control horario</a>
            <span class="mx-1">/</span>
            <a href="{{ route('workforce.workdays.index', ['store_id' => $workday->store_id]) }}" class="hover:text-brand-600">Registros</a>
            <span class="mx-1">/</span>
            <span class="text-slate-700 dark:text-slate-300">Detalle</span>
        </nav>
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h1 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ $workday->employee?->full_name ?? 'Empleado' }}</h1>
                <p class="text-sm text-slate-500 dark:text-slate-400">
                    {{ $workday->store?->name }} · {{ $workday->opened_at?->timezone($tz)->format('d/m/Y') }}
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <span @class([
                    'rounded-full px-3 py-1 text-xs font-semibold',
                    'bg-emerald-50 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300' => $workday->status === 'closed' && ! $summary['is_incomplete'],
                    'bg-amber-50 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300' => $summary['is_incomplete'],
                    'bg-sky-50 text-sky-700 dark:bg-sky-900/30 dark:text-sky-300' => $workday->status === 'working' && ! $summary['is_incomplete'],
                ])>{{ $summary['status_label'] }}</span>
                @if($resolved['hours_consolidated'] ?? false)
                    <span class="rounded-full bg-emerald-50 px-3 py-1 text-xs font-semibold text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300" title="Sin incidencias abiertas. Política laboral definitiva: Fase 4.4">Secuencia corregida</span>
                @endif
                @if($summary['has_pending_review'])
                    <span class="rounded-full bg-orange-50 px-3 py-1 text-xs font-semibold text-orange-700 dark:bg-orange-900/30 dark:text-orange-300">Pendiente de revisión</span>
                @endif
                @if($summary['has_open_break'])
                    <span class="rounded-full bg-amber-50 px-3 py-1 text-xs font-semibold text-amber-700 dark:bg-amber-900/30 dark:text-amber-300">Descanso sin finalizar</span>
                @endif
                @if($canCorrect ?? false)
                    <a href="{{ route('workforce.corrections.create', $workday) }}" class="rounded-xl bg-brand-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-brand-700">Solicitar corrección</a>
                @endif
            </div>
        </div>
    </header>

    @if(session('status'))
        <div class="rounded-xl bg-emerald-50 dark:bg-emerald-900/30 px-4 py-3 text-sm text-emerald-800 dark:text-emerald-200 ring-1 ring-emerald-100 dark:ring-emerald-800">{{ session('status') }}</div>
    @endif

    <div class="grid grid-cols-1 gap-4 md:grid-cols-4">
        <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">Entrada</p>
            <p class="mt-1 text-xl font-bold tabular-nums text-slate-900 dark:text-slate-100">{{ $summary['clock_in']?->timezone($tz)->format('H:i') ?? '—' }}</p>
        </div>
        <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">Descansos</p>
            <p @class([
                'mt-1 text-sm font-semibold',
                'text-amber-700 dark:text-amber-300' => $summary['has_open_break'],
                'text-slate-900 dark:text-slate-100' => ! $summary['has_open_break'],
            ])>{{ $summary['breaks_label'] }}</p>
            @if($summary['has_open_break'])
                <p class="mt-1 text-[11px] font-medium text-amber-600 dark:text-amber-400">Incidencia · sin corrección automática</p>
            @endif
        </div>
        <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">Salida</p>
            <p class="mt-1 text-xl font-bold tabular-nums text-slate-900 dark:text-slate-100">{{ $summary['clock_out']?->timezone($tz)->format('H:i') ?? '—' }}</p>
        </div>
        <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">
                @if($summary['is_provisional'])
                    Horas provisionales
                @else
                    Horas trabajadas
                @endif
            </p>
            <p @class([
                'mt-1 text-xl font-bold tabular-nums',
                'text-amber-700 dark:text-amber-300' => $summary['is_provisional'],
                'text-brand-700 dark:text-brand-400' => ! $summary['is_provisional'],
            ])>{{ $summary['worked_hours_label'] }}</p>
            <p class="mt-1 text-[11px] text-slate-500 dark:text-slate-400">
                @if($summary['is_provisional'])
                    Cálculo no definitivo · no usar para horas extras automáticas
                @else
                    Cálculo provisional (descansos completados restados)
                @endif
            </p>
        </div>
    </div>

    @if(count($resolved['pending_incidents'] ?? $summary['incidents']) > 0)
        <div class="rounded-2xl bg-amber-50/80 dark:bg-amber-950/30 p-4 shadow-soft ring-1 ring-amber-100 dark:ring-amber-900/40">
            <h2 class="text-sm font-semibold text-amber-900 dark:text-amber-200">Incidencias detectadas</h2>
            <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-amber-800 dark:text-amber-200/90">
                @foreach(($resolved['pending_incidents'] ?? $summary['incidents']) as $incident)
                    <li>{{ $incident }}</li>
                @endforeach
            </ul>
            <p class="mt-2 text-[11px] text-amber-700/80 dark:text-amber-300/70">Los eventos originales se conservan. Usa «Solicitar corrección» para proponer cambios auditados.</p>
        </div>
    @endif

    <div class="overflow-x-auto rounded-2xl bg-white dark:bg-slate-800 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        <div class="border-b border-slate-100 dark:border-slate-700 px-4 py-3 flex flex-wrap items-center justify-between gap-2">
            <div>
                <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Secuencia efectiva</h2>
                <p class="text-xs text-slate-500 dark:text-slate-400">Originales + correcciones aprobadas (sin mutar el historial).</p>
            </div>
            @if($resolved['hours_consolidated'] ?? false)
                <span class="text-xs font-semibold text-emerald-700 dark:text-emerald-300">Secuencia corregida · no definitiva (4.4)</span>
            @else
                <span class="text-xs font-semibold text-amber-700 dark:text-amber-300">Horas provisionales</span>
            @endif
        </div>
        <table class="min-w-full text-sm">
            <thead class="bg-slate-50 dark:bg-slate-900/40 text-left text-xs uppercase tracking-wide text-slate-500">
                <tr>
                    <th class="px-4 py-3">Hora</th>
                    <th class="px-4 py-3">Tipo</th>
                    <th class="px-4 py-3">Origen</th>
                    <th class="px-4 py-3">Estado</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
                @foreach($resolved['effective_events'] as $ev)
                    <tr @class(['text-slate-800 dark:text-slate-200', 'opacity-40 line-through' => $ev['voided']])>
                        <td class="px-4 py-3 tabular-nums">{{ $ev['at']->timezone($tz)->format('d/m/Y H:i:s') }}</td>
                        <td class="px-4 py-3">
                            <span @class(['rounded-full px-2 py-0.5 text-xs font-semibold', $typeClasses[$ev['type']] ?? 'bg-slate-100 text-slate-600'])>
                                {{ $typeLabels[$ev['type']] ?? $ev['type'] }}
                            </span>
                        </td>
                        <td class="px-4 py-3 text-slate-500">
                            @if($ev['is_virtual'])
                                Corrección #{{ $ev['correction_id'] }}
                            @elseif(($ev['source'] ?? '') === 'amend')
                                Corregido (evento #{{ $ev['punch_event_id'] }})
                            @else
                                Evento #{{ $ev['punch_event_id'] }}
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            @if($ev['voided'])
                                <span class="text-xs font-semibold text-rose-600">anulado / no cuenta</span>
                            @else
                                {{ $ev['sync_status'] }}
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    @if($workday->corrections->isNotEmpty())
        <div class="overflow-x-auto rounded-2xl bg-white dark:bg-slate-800 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
            <div class="border-b border-slate-100 dark:border-slate-700 px-4 py-3">
                <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Historial de correcciones</h2>
            </div>
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 dark:bg-slate-900/40 text-left text-xs uppercase tracking-wide text-slate-500">
                    <tr>
                        <th class="px-4 py-3">Fecha</th>
                        <th class="px-4 py-3">Tipo</th>
                        <th class="px-4 py-3">Estado</th>
                        <th class="px-4 py-3">Solicitante</th>
                        <th class="px-4 py-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
                    @foreach($workday->corrections as $corr)
                        <tr class="text-slate-800 dark:text-slate-200">
                            <td class="px-4 py-3 tabular-nums">{{ $corr->created_at?->timezone($tz)->format('d/m/Y H:i') }}</td>
                            <td class="px-4 py-3">{{ $corr->actionLabel() }}</td>
                            <td class="px-4 py-3">{{ $corr->statusLabel() }}</td>
                            <td class="px-4 py-3">{{ $corr->requester?->name ?? '—' }}</td>
                            <td class="px-4 py-3 text-right">
                                <a href="{{ route('workforce.corrections.show', $corr) }}" class="text-sm font-semibold text-brand-700 dark:text-brand-400 hover:underline">Ver</a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <div class="overflow-x-auto rounded-2xl bg-white dark:bg-slate-800 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        <div class="border-b border-slate-100 dark:border-slate-700 px-4 py-3">
            <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Historial de eventos (solo lectura)</h2>
            <p class="text-xs text-slate-500 dark:text-slate-400">Orden cronológico. Se conservan todos los eventos originales, incluidos rechazados o pendientes de revisión.</p>
        </div>
        <table class="min-w-full text-sm">
            <thead class="bg-slate-50 dark:bg-slate-900/40 text-left text-xs uppercase tracking-wide text-slate-500">
                <tr>
                    <th class="px-4 py-3">Hora origen</th>
                    <th class="px-4 py-3">Tipo</th>
                    <th class="px-4 py-3">Origen</th>
                    <th class="px-4 py-3">Sync</th>
                    <th class="px-4 py-3">Detalle</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
                @forelse($workday->punchEvents as $event)
                    <tr class="text-slate-800 dark:text-slate-200">
                        <td class="px-4 py-3 tabular-nums">{{ $event->origin_recorded_at?->timezone($tz)->format('d/m/Y H:i:s') }}</td>
                        <td class="px-4 py-3">
                            <span @class([
                                'rounded-full px-2 py-0.5 text-xs font-semibold',
                                $typeClasses[$event->type] ?? 'bg-slate-100 text-slate-600 dark:bg-slate-700 dark:text-slate-300',
                            ])>{{ $typeLabels[$event->type] ?? $event->type }}</span>
                        </td>
                        <td class="px-4 py-3">{{ $event->source }}</td>
                        <td class="px-4 py-3">
                            <span @class([
                                'rounded-full px-2 py-0.5 text-xs font-semibold',
                                'bg-emerald-50 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300' => $event->sync_status === 'accepted',
                                'bg-orange-50 text-orange-700 dark:bg-orange-900/30 dark:text-orange-300' => $event->sync_status === 'pending_review',
                                'bg-rose-50 text-rose-700 dark:bg-rose-900/30 dark:text-rose-300' => $event->sync_status === 'rejected',
                                'bg-slate-100 text-slate-600 dark:bg-slate-700 dark:text-slate-300' => ! in_array($event->sync_status, ['accepted','pending_review','rejected'], true),
                            ])>{{ $event->sync_status }}</span>
                            @if($event->clock_anomaly)
                                <span class="ml-1 rounded-full bg-rose-50 px-2 py-0.5 text-xs font-semibold text-rose-700 dark:bg-rose-900/30 dark:text-rose-300">anomalía</span>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-slate-500 dark:text-slate-400">
                            @if($event->rejection_message)
                                {{ $event->rejection_message }}
                            @elseif($event->clock_skew_seconds)
                                Desfase {{ $event->clock_skew_seconds }}s
                            @else
                                —
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="px-4 py-8 text-center text-slate-500">Sin eventos asociados.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="flex flex-wrap gap-2">
        <a href="{{ route('workforce.workdays.index') }}" class="rounded-xl border border-slate-200 dark:border-slate-600 px-4 py-2 text-sm font-semibold text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700">Volver al listado</a>
    </div>
</div>
@endsection
