@extends('layouts.app')

@section('title', 'Control horario · Pendientes')

@section('content')
@php
    use App\Support\Workforce\TimeControlNav;
    $tabContext = [
        'store_id' => $store->id,
        'employee_id' => $employeeId,
        'week' => $weekStart->toDateString(),
        'type' => $typeFilter,
    ];
    $typeLabels = $types ?? [];
@endphp
<div class="space-y-4">
    <header class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 space-y-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <nav class="mb-1 text-xs text-slate-500 dark:text-slate-400">
                    <span>RR.HH.</span><span class="mx-1">/</span>
                    <a href="{{ route('workforce.time-control') }}" class="hover:text-brand-600">Control horario</a>
                    <span class="mx-1">/</span>
                    <span class="text-slate-700 dark:text-slate-300">Pendientes de revisión</span>
                </nav>
                <h1 class="text-lg font-semibold text-slate-900 dark:text-slate-100">Control horario</h1>
                <p class="text-sm text-slate-500 dark:text-slate-400">
                    Correcciones, jornadas incompletas, anomalías y cálculos que requieren intervención.
                </p>
                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">
                    Semana {{ $weekStart->format('d/m/Y') }} – {{ \Carbon\CarbonImmutable::parse($weekEnd)->format('d/m/Y') }}
                    · <span class="font-semibold text-amber-700 dark:text-amber-300">{{ $payload['total'] }} pendientes</span>
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                <a href="{{ route('workforce.time-control.history', ['store_id' => $store->id, 'week' => $weekStart->toDateString(), 'employee_id' => $employeeId]) }}"
                   class="rounded-xl px-4 py-2 text-sm font-semibold text-slate-700 dark:text-slate-200 ring-1 ring-slate-200 dark:ring-slate-600">
                    Ir a Historial
                </a>
                <a href="{{ route('workforce.validations.index', ['store_id' => $store->id, 'week' => $weekStart->toDateString(), 'employee_id' => $employeeId]) }}"
                   class="rounded-xl px-4 py-2 text-sm font-semibold text-slate-700 dark:text-slate-200 ring-1 ring-slate-200 dark:ring-slate-600">
                    Ir a Jornada
                </a>
                @if($canViewRecords ?? false)
                <a href="{{ route('workforce.workdays.index', ['store_id' => $store->id, 'date_from' => $weekStart->toDateString(), 'employee_id' => $employeeId]) }}"
                   class="rounded-xl px-4 py-2 text-sm font-semibold text-slate-700 dark:text-slate-200 ring-1 ring-slate-200 dark:ring-slate-600">
                    Registros (semana)
                </a>
                @endif
            </div>
        </div>
        @include('workforce.admin.time-control._tabs', [
            'activeTab' => TimeControlNav::TAB_HISTORIAL,
            'tabContext' => $tabContext,
        ])
    </header>

    <form method="GET" class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 grid grid-cols-1 gap-3 md:grid-cols-5">
        <label class="text-xs font-semibold text-slate-700 dark:text-slate-300">Establecimiento
            <select name="store_id" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm" onchange="this.form.submit()">
                @foreach($stores as $s)
                    <option value="{{ $s->id }}" @selected((int)$store->id === (int)$s->id)>{{ $s->name }}</option>
                @endforeach
            </select>
        </label>
        <label class="text-xs font-semibold text-slate-700 dark:text-slate-300">Empleado
            <select name="employee_id" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
                <option value="">Todos</option>
                @foreach($employees as $emp)
                    <option value="{{ $emp->id }}" @selected((int)$employeeId === (int)$emp->id)>{{ $emp->full_name }}</option>
                @endforeach
            </select>
        </label>
        <label class="text-xs font-semibold text-slate-700 dark:text-slate-300">Tipo
            <select name="type" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
                <option value="">Todos</option>
                @foreach($typeLabels as $key => $label)
                    <option value="{{ $key }}" @selected($typeFilter === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label class="text-xs font-semibold text-slate-700 dark:text-slate-300">Semana
            <input type="date" name="week" value="{{ $weekStart->toDateString() }}" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
        </label>
        <div class="flex items-end gap-2">
            <button class="rounded-xl bg-slate-900 dark:bg-slate-100 px-4 py-2 text-sm font-semibold text-white dark:text-slate-900">Filtrar</button>
            <a href="{{ route('workforce.time-control.pending', ['store_id' => $store->id, 'week' => $prevWeek]) }}" class="rounded-xl px-3 py-2 text-sm text-slate-600 dark:text-slate-300 ring-1 ring-slate-200 dark:ring-slate-600">←</a>
            <a href="{{ route('workforce.time-control.pending', ['store_id' => $store->id, 'week' => $nextWeek]) }}" class="rounded-xl px-3 py-2 text-sm text-slate-600 dark:text-slate-300 ring-1 ring-slate-200 dark:ring-slate-600">→</a>
        </div>
    </form>

    <div class="rounded-2xl bg-white dark:bg-slate-800 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 overflow-hidden">
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 dark:bg-slate-900/40 text-left text-xs uppercase tracking-wide text-slate-500 dark:text-slate-400">
                    <tr>
                        <th class="px-4 py-3 font-semibold">Fecha</th>
                        <th class="px-4 py-3 font-semibold">Empleado</th>
                        <th class="px-4 py-3 font-semibold">Motivos</th>
                        <th class="px-4 py-3 font-semibold">Estado</th>
                        <th class="px-4 py-3 font-semibold"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
                    @forelse($payload['items'] as $row)
                        <tr class="hover:bg-slate-50/80 dark:hover:bg-slate-900/30">
                            <td class="px-4 py-3 tabular-nums text-slate-700 dark:text-slate-200">
                                {{ $row['work_date'] ? \Carbon\CarbonImmutable::parse($row['work_date'])->format('d/m/Y') : '—' }}
                            </td>
                            <td class="px-4 py-3 font-medium text-slate-900 dark:text-slate-100">{{ $row['employee_name'] }}</td>
                            <td class="px-4 py-3">
                                <ul class="space-y-1.5">
                                    @foreach($row['reasons'] as $reason)
                                        <li class="flex items-start gap-2">
                                            @if(($reason['severity'] ?? '') === 'danger')
                                                <span class="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-rose-500" title="Bloqueante"></span>
                                            @else
                                                <span class="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-amber-500" title="Revisión"></span>
                                            @endif
                                            <div class="min-w-0">
                                                <a href="{{ $reason['href'] }}" class="font-semibold text-slate-800 dark:text-slate-100 hover:underline">{{ $reason['title'] }}</a>
                                                @if(!empty($reason['detail']))
                                                    <div class="text-xs text-slate-500 dark:text-slate-400">{{ $reason['detail'] }}</div>
                                                @endif
                                            </div>
                                        </li>
                                    @endforeach
                                </ul>
                            </td>
                            <td class="px-4 py-3">
                                <span @class([
                                    'inline-flex rounded-full px-2.5 py-0.5 text-xs font-semibold',
                                    'bg-rose-50 text-rose-800 dark:bg-rose-900/40 dark:text-rose-200' => $row['severity'] === 'danger',
                                    'bg-amber-50 text-amber-800 dark:bg-amber-900/40 dark:text-amber-200' => $row['severity'] !== 'danger',
                                ])>
                                    {{ $row['reason_count'] }} motivo{{ $row['reason_count'] === 1 ? '' : 's' }}
                                </span>
                            </td>
                            <td class="px-4 py-3 text-right whitespace-nowrap">
                                <a href="{{ $row['primary_href'] }}" class="text-brand-600 hover:underline text-xs font-semibold">Resolver</a>
                                <span class="text-slate-300 dark:text-slate-600 mx-1">·</span>
                                <a href="{{ $row['jornadas_href'] }}" class="text-slate-600 dark:text-slate-300 hover:underline text-xs font-semibold">Jornada</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-4 py-10 text-center text-sm text-slate-500 dark:text-slate-400">
                                No hay pendientes de revisión en este período.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
