@extends('layouts.app')

@section('title', 'Control horario · Registros')

@section('content')
@php
    use App\Support\Workforce\TimeControlNav;
    $tabContext = [
        'store_id' => $filters['store_id'] ?? null,
        'employee_id' => $filters['employee_id'] ?? null,
        'date_from' => $filters['date_from'] ?? null,
        'date_to' => $filters['date_to'] ?? null,
        'status' => $filters['status'] ?? null,
    ];
@endphp
<div class="space-y-6">
    <header class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <nav class="mb-1 text-xs text-slate-500 dark:text-slate-400">
                    <span>RR.HH.</span>
                    <span class="mx-1">/</span>
                    <a href="{{ route('workforce.time-control') }}" class="hover:text-brand-600">Control horario</a>
                    <span class="mx-1">/</span>
                    <span class="text-slate-700 dark:text-slate-300">Registros</span>
                </nav>
                <h1 class="text-lg font-semibold text-slate-900 dark:text-slate-100">Control horario</h1>
                <p class="text-sm text-slate-500 dark:text-slate-400">Consulta de jornadas y eventos de fichaje. Los registros originales no se modifican desde aquí.</p>
            </div>
            <div class="flex flex-wrap gap-2">
                <a href="{{ route('workforce.corrections.index', array_filter(['store_id' => $filters['store_id'] ?? null, 'status' => 'pending'])) }}" class="inline-flex items-center gap-2 rounded-xl border border-orange-200 dark:border-orange-800 bg-orange-50 dark:bg-orange-900/20 px-4 py-2 text-sm font-semibold text-orange-800 dark:text-orange-200 hover:bg-orange-100 dark:hover:bg-orange-900/40">
                    Correcciones pendientes
                    @if(($pendingCorrectionsCount ?? 0) > 0)
                        <span class="rounded-full bg-orange-600 px-2 py-0.5 text-xs text-white">{{ $pendingCorrectionsCount }}</span>
                    @endif
                </a>
            </div>
        </div>
        @include('workforce.admin.time-control._tabs', [
            'activeTab' => TimeControlNav::TAB_RECORDS,
            'tabContext' => $tabContext,
            'pendingIncidentsBadge' => $pendingCorrectionsCount ?? null,
        ])
    </header>

    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
        <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700" title="{{ $indicators['periods']['working_now'] }}">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">Trabajando ahora</p>
            <p class="mt-2 text-3xl font-bold tabular-nums text-sky-700 dark:text-sky-300">{{ $indicators['working_now'] }}</p>
            <p class="mt-1 text-[11px] text-slate-500 dark:text-slate-400">{{ $indicators['periods']['working_now'] }}</p>
        </div>
        <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700" title="{{ $indicators['periods']['on_break'] }}">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">En descanso</p>
            <p class="mt-2 text-3xl font-bold tabular-nums text-amber-700 dark:text-amber-300">{{ $indicators['on_break'] }}</p>
            <p class="mt-1 text-[11px] text-slate-500 dark:text-slate-400">{{ $indicators['periods']['on_break'] }}</p>
        </div>
        <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700" title="{{ $indicators['periods']['completed_today'] }}">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">Jornadas completadas</p>
            <p class="mt-2 text-3xl font-bold tabular-nums text-emerald-700 dark:text-emerald-300">{{ $indicators['completed_today'] }}</p>
            <p class="mt-1 text-[11px] text-slate-500 dark:text-slate-400">{{ $indicators['periods']['completed_today'] }}</p>
        </div>
        <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700" title="{{ $indicators['periods']['pending_incidents'] }}">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">Incidencias pendientes</p>
            <p class="mt-2 text-3xl font-bold tabular-nums text-orange-700 dark:text-orange-300">{{ $indicators['pending_incidents'] }}</p>
            <p class="mt-1 text-[11px] text-slate-500 dark:text-slate-400">{{ $indicators['periods']['pending_incidents'] }}</p>
        </div>
    </div>

    <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        <form method="GET" action="{{ route('workforce.workdays.index') }}" class="grid grid-cols-1 gap-3 md:grid-cols-3 lg:grid-cols-6">
            <label class="block">
                <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Establecimiento</span>
                <select name="store_id" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm text-slate-900 dark:text-slate-100">
                    <option value="">Todos</option>
                    @foreach($stores as $store)
                        <option value="{{ $store->id }}" @selected((string)($filters['store_id'] ?? '') === (string)$store->id)>{{ $store->name }}</option>
                    @endforeach
                </select>
            </label>
            <label class="block">
                <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Empleado</span>
                <select name="employee_id" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm text-slate-900 dark:text-slate-100">
                    <option value="">Todos</option>
                    @foreach($employees as $employee)
                        <option value="{{ $employee->id }}" @selected((string)($filters['employee_id'] ?? '') === (string)$employee->id)>{{ $employee->full_name }}</option>
                    @endforeach
                </select>
            </label>
            <label class="block">
                <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Desde</span>
                <input type="date" name="date_from" value="{{ $filters['date_from'] ?? '' }}" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm text-slate-900 dark:text-slate-100"/>
            </label>
            <label class="block">
                <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Hasta</span>
                <input type="date" name="date_to" value="{{ $filters['date_to'] ?? '' }}" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm text-slate-900 dark:text-slate-100"/>
            </label>
            <label class="block">
                <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Estado</span>
                <select name="status" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm text-slate-900 dark:text-slate-100">
                    <option value="">Todos</option>
                    <option value="working" @selected(($filters['status'] ?? '') === 'working')>En curso</option>
                    <option value="on_break" @selected(($filters['status'] ?? '') === 'on_break')>En descanso</option>
                    <option value="closed" @selected(($filters['status'] ?? '') === 'closed')>Cerrada</option>
                    <option value="incomplete" @selected(($filters['status'] ?? '') === 'incomplete')>Incompletas / abiertas</option>
                </select>
            </label>
            <label class="block">
                <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Revisión</span>
                <select name="review" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm text-slate-900 dark:text-slate-100">
                    <option value="">Todas</option>
                    <option value="pending" @selected(($filters['review'] ?? '') === 'pending')>Pendientes de revisión</option>
                </select>
            </label>
            <div class="md:col-span-3 lg:col-span-6 flex flex-wrap gap-2">
                <button type="submit" class="rounded-xl bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">Filtrar</button>
                <a href="{{ route('workforce.workdays.index') }}" class="rounded-xl border border-slate-200 dark:border-slate-600 px-4 py-2 text-sm font-semibold text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700">Limpiar</a>
            </div>
        </form>
    </div>

    <div class="overflow-x-auto rounded-2xl bg-white dark:bg-slate-800 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        <table class="min-w-full text-sm">
            <thead class="bg-slate-50 dark:bg-slate-900/40 text-left text-xs uppercase tracking-wide text-slate-500">
                <tr>
                    <th class="px-4 py-3">Empleado</th>
                    <th class="px-4 py-3">Establecimiento</th>
                    <th class="px-4 py-3">Fecha</th>
                    <th class="px-4 py-3">Entrada</th>
                    <th class="px-4 py-3">Descansos</th>
                    <th class="px-4 py-3">Salida</th>
                    <th class="px-4 py-3">Horas</th>
                    <th class="px-4 py-3">Estado</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
                @forelse($rows as $row)
                    @php
                        $workday = $row['workday'];
                        $summary = $row['summary'];
                        $tz = $workday->timezone ?: 'Europe/Madrid';
                    @endphp
                    <tr class="text-slate-800 dark:text-slate-200">
                        <td class="px-4 py-3 font-medium">{{ $workday->employee?->full_name ?? '—' }}</td>
                        <td class="px-4 py-3">{{ $workday->store?->name ?? '—' }}</td>
                        <td class="px-4 py-3">{{ $workday->opened_at?->timezone($tz)->format('d/m/Y') }}</td>
                        <td class="px-4 py-3 tabular-nums">{{ $summary['clock_in']?->timezone($tz)->format('H:i') ?? '—' }}</td>
                        <td class="px-4 py-3">
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span @class([
                                    'text-slate-600 dark:text-slate-300',
                                    'text-amber-700 dark:text-amber-300 font-medium' => $summary['has_open_break'],
                                ])>{{ $summary['breaks_label'] }}</span>
                                @if($summary['has_open_break'])
                                    <span class="rounded-full bg-amber-50 px-2 py-0.5 text-xs font-semibold text-amber-700 dark:bg-amber-900/30 dark:text-amber-300" title="Inicio de descanso sin regreso">Incidencia</span>
                                @endif
                            </div>
                        </td>
                        <td class="px-4 py-3 tabular-nums">{{ $summary['clock_out']?->timezone($tz)->format('H:i') ?? '—' }}</td>
                        <td class="px-4 py-3">
                            <div class="flex flex-col gap-0.5">
                                <span @class([
                                    'font-semibold tabular-nums',
                                    'text-amber-700 dark:text-amber-300' => $summary['is_provisional'] || ! ($row['hours_consolidated'] ?? false),
                                    'text-emerald-700 dark:text-emerald-300' => ($row['hours_consolidated'] ?? false),
                                    'text-slate-900 dark:text-slate-100' => ! $summary['is_provisional'] && ! ($row['hours_consolidated'] ?? false),
                                ])>{{ $summary['worked_hours_label'] }}</span>
                                @if($row['hours_consolidated'] ?? false)
                                    <span class="text-[11px] font-medium text-emerald-600 dark:text-emerald-400" title="Secuencia efectiva sin incidencias. No es política laboral definitiva (Fase 4.4).">secuencia corregida</span>
                                @elseif($summary['is_provisional'])
                                    <span class="text-[11px] font-medium text-amber-600 dark:text-amber-400" title="No definitiva; no usar para horas extras automáticas">provisional</span>
                                @endif
                                @if(($row['pending_corrections'] ?? 0) > 0)
                                    <span class="text-[11px] font-medium text-orange-600 dark:text-orange-400">{{ $row['pending_corrections'] }} corrección(es)</span>
                                @endif
                            </div>
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span @class([
                                    'rounded-full px-2 py-0.5 text-xs font-semibold',
                                    'bg-emerald-50 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300' => $workday->status === 'closed' && ! $summary['is_incomplete'],
                                    'bg-amber-50 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300' => $summary['is_incomplete'] || $workday->status === 'on_break',
                                    'bg-sky-50 text-sky-700 dark:bg-sky-900/30 dark:text-sky-300' => $workday->status === 'working' && ! $summary['is_incomplete'],
                                ])>{{ $summary['status_label'] }}</span>
                                @if($summary['has_pending_review'])
                                    <span class="rounded-full bg-orange-50 px-2 py-0.5 text-xs font-semibold text-orange-700 dark:bg-orange-900/30 dark:text-orange-300" title="Hay eventos pendientes de revisión">Revisión</span>
                                @endif
                                @if($summary['has_anomaly'])
                                    <span class="rounded-full bg-rose-50 px-2 py-0.5 text-xs font-semibold text-rose-700 dark:bg-rose-900/30 dark:text-rose-300" title="Anomalía de reloj">Anomalía</span>
                                @endif
                            </div>
                        </td>
                        <td class="px-4 py-3 text-right">
                            <div class="inline-flex flex-col items-end gap-1">
                                <a href="{{ route('workforce.workdays.show', $workday) }}" class="inline-flex items-center gap-1.5 text-sm font-semibold text-brand-700 dark:text-brand-400 hover:underline">
                                    <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8Z"/><circle cx="12" cy="12" r="3"/></svg>
                                    <span>Detalle</span>
                                </a>
                                @if($workday->corrections->isNotEmpty())
                                    <a href="{{ route('workforce.corrections.index', [
                                        'store_id' => $workday->store_id,
                                        'employee_id' => $workday->employee_id,
                                        'date_from' => $workday->opened_at?->timezone($tz)->toDateString(),
                                        'date_to' => $workday->opened_at?->timezone($tz)->toDateString(),
                                    ]) }}" class="text-[11px] font-semibold text-orange-700 dark:text-orange-300 hover:underline">
                                        {{ $workday->corrections->count() }} corrección(es)
                                    </a>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="9" class="px-4 py-8 text-center text-slate-500 dark:text-slate-400">No hay jornadas con estos filtros.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if($workdays->hasPages())
        <div class="rounded-2xl bg-white dark:bg-slate-800 p-3 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
            {{ $workdays->links() }}
        </div>
    @endif

    <p class="text-xs text-slate-500 dark:text-slate-400">
        «Secuencia corregida» significa sin incidencias abiertas en la capa efectiva; no es el cálculo definitivo de trabajo efectivo (política de descansos: Fase 4.4). Las horas provisionales no se usan para horas extras ni nóminas. Los eventos originales nunca se sobrescriben.
    </p>
</div>
@endsection
