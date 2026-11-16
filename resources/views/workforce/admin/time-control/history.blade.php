@extends('layouts.app')

@section('title', 'Control horario · Historial')

@section('content')
@php
    use App\Support\Workforce\TimeControlNav;
    $tabContext = [
        'store_id' => $store->id,
        'employee_id' => $employeeId,
        'week' => $weekStart->toDateString(),
        'date_from' => $dateFrom,
        'date_to' => $dateTo,
        'status' => $statusFilter,
        'type' => $typeFilter !== 'all' ? $typeFilter : null,
    ];
    $prevWeek = $weekStart->subWeek()->toDateString();
    $nextWeek = $weekStart->addWeek()->toDateString();
@endphp
<div class="tc-compact space-y-2">
    <div class="rounded-xl bg-white dark:bg-slate-800 ring-1 ring-slate-200/80 dark:ring-slate-700 overflow-visible relative z-20">
        <div class="flex flex-wrap items-center gap-2 px-3 py-2 border-b border-slate-100 dark:border-slate-700">
            @include('workforce.admin.time-control._week_picker', [
                'weekStart' => $weekStart,
                'weekEnd' => \Carbon\CarbonImmutable::parse($dateTo, 'Europe/Madrid'),
                'weekNumber' => $weekNumber,
                'baseUrl' => route('workforce.time-control.history'),
                'weekParam' => 'week',
                'keepParams' => array_filter([
                    'store_id' => $store->id,
                    'employee_id' => $employeeId,
                    'type' => $typeFilter !== 'all' ? $typeFilter : null,
                ]),
            ])
            <div class="flex-1 flex justify-center min-w-[14rem]">
                @include('workforce.admin.time-control._tabs', ['activeTab' => TimeControlNav::TAB_HISTORIAL, 'tabContext' => $tabContext, 'centered' => true])
            </div>
            <div class="ml-auto">
                @if($canExport ?? false)
                    <button type="button" data-open-export class="tc-icon-btn" title="Descargar fichajes" aria-label="Descargar fichajes">
                        <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor"><path d="M10 3a1 1 0 011 1v7.586l2.293-2.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4A1 1 0 116.707 9.293L9 11.586V4a1 1 0 011-1z"/><path d="M4 15a1 1 0 011-1h10a1 1 0 110 2H5a1 1 0 01-1-1z"/></svg>
                    </button>
                @endif
            </div>
        </div>
        <form method="GET" class="flex flex-wrap items-center gap-2 px-3 py-1.5 text-xs" id="tc-history-filters">
            <select name="store_id" class="tc-mini-input" onchange="this.form.submit()" aria-label="Establecimiento">
                @foreach($stores as $s)
                    <option value="{{ $s->id }}" @selected((int)$store->id === (int)$s->id)>{{ $s->name }}</option>
                @endforeach
            </select>
            <select name="employee_id" class="tc-mini-input" onchange="this.form.submit()" aria-label="Empleado">
                <option value="">Todos</option>
                @foreach($employees as $e)
                    <option value="{{ $e->id }}" @selected((string)$employeeId === (string)$e->id)>{{ $e->full_name }}</option>
                @endforeach
            </select>
            <select name="type" class="tc-mini-input" onchange="this.form.submit()" aria-label="Tipo">
                <option value="all" @selected($typeFilter === 'all')>Todos</option>
                <option value="validation" @selected($typeFilter === 'validation')>Validaciones</option>
                <option value="correction" @selected($typeFilter === 'correction')>Correcciones</option>
            </select>
            {{-- Rango = semana del calendario superior (evita duplicar Desde/Hasta) --}}
            <input type="hidden" name="week" value="{{ $weekStart->toDateString() }}">
            <input type="hidden" name="date_from" value="{{ $dateFrom }}">
            <input type="hidden" name="date_to" value="{{ $dateTo }}">
            <span class="text-[11px] text-slate-500 tabular-nums">{{ \Carbon\CarbonImmutable::parse($dateFrom)->format('d/m/Y') }} – {{ \Carbon\CarbonImmutable::parse($dateTo)->format('d/m/Y') }}</span>
        </form>
    </div>

    <div class="rounded-xl bg-white dark:bg-slate-800 ring-1 ring-slate-200/80 dark:ring-slate-700 overflow-visible relative z-20">
        <div class="px-3 py-2 border-b border-slate-100 dark:border-slate-700">
            <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Turnos y fichajes corregidos / validados</h2>
            <p class="text-[11px] text-slate-500">Cambios y confirmaciones. Los eventos originales no se sobrescriben.</p>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left text-[10px] uppercase tracking-wide text-slate-500 border-b border-slate-200 dark:border-slate-700">
                        <th class="px-3 py-2">Empleado</th>
                        <th class="px-3 py-2">Fecha</th>
                        <th class="px-3 py-2">Planificado</th>
                        <th class="px-3 py-2">Fichado</th>
                        <th class="px-3 py-2">Validado</th>
                        <th class="px-3 py-2">Descanso</th>
                        <th class="px-3 py-2">Validado por</th>
                        <th class="px-3 py-2">Acción</th>
                        <th class="px-3 py-2">Estado</th>
                        <th class="px-3 py-2">Motivo</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($entries as $entry)
                        <tr class="border-b border-slate-50 dark:border-slate-700/70 hover:bg-slate-50/80 dark:hover:bg-slate-700/30">
                            <td class="px-3 py-1.5 font-semibold">
                                <a href="{{ $entry['url'] }}" class="hover:text-[#25AD9F]">{{ $entry['employee_name'] }}</a>
                            </td>
                            <td class="px-3 py-1.5 tabular-nums text-xs">{{ $entry['work_date'] ? \Carbon\CarbonImmutable::parse($entry['work_date'])->format('d/m/Y') : '—' }}</td>
                            <td class="px-3 py-1.5 tabular-nums text-xs text-blue-700 dark:text-blue-300">{{ $entry['planned_label'] }}</td>
                            <td class="px-3 py-1.5 tabular-nums text-xs text-violet-700 dark:text-violet-300">{{ $entry['punched_label'] }}</td>
                            <td class="px-3 py-1.5 tabular-nums text-xs text-teal-700 dark:text-teal-300 font-semibold">{{ $entry['validated_label'] }}</td>
                            <td class="px-3 py-1.5 text-xs text-amber-700">{{ $entry['breaks_label'] }}</td>
                            <td class="px-3 py-1.5 text-xs">{{ $entry['actor'] ?? '—' }}</td>
                            <td class="px-3 py-1.5 text-xs tabular-nums text-slate-500">{{ $entry['acted_at'] ?? '—' }}</td>
                            <td class="px-3 py-1.5 text-xs font-semibold">{{ $entry['status_label'] }}</td>
                            <td class="px-3 py-1.5 text-xs text-slate-500 max-w-[12rem] truncate" title="{{ $entry['reason'] }}">{{ $entry['reason'] ?: '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="10" class="px-4 py-8 text-center text-slate-500 text-sm">Sin entradas históricas en el periodo.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if($canExport ?? false)
        @include('workforce.admin.time-control._export_modal', [
            'exportEmployees' => $employees,
            'exportStoreId' => $store->id,
            'exportFrom' => $dateFrom,
            'exportTo' => $dateTo,
        ])
    @endif
</div>
@include('workforce.admin.validations._table_styles')
@endsection
