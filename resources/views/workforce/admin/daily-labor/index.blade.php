@extends('layouts.app')

@section('title', 'Control horario · Cálculo diario')

@section('content')
@php
    use App\Models\WorkforceDailyLaborResult;
    use App\Support\Workforce\TimeControlNav;
    use App\Workforce\DailyLaborResultStatus;
    $tabContext = [
        'store_id' => $store->id,
        'employee_id' => $employeeId,
        'week' => $weekStart->toDateString(),
        'status' => $statusFilter,
    ];
@endphp
<div class="space-y-4">
    <header class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 space-y-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <nav class="mb-1 text-xs text-slate-500 dark:text-slate-400">
                    <span>RR.HH.</span><span class="mx-1">/</span>
                    <a href="{{ route('workforce.time-control') }}" class="hover:text-brand-600">Control horario</a>
                    <span class="mx-1">/</span>
                    <span class="text-slate-700 dark:text-slate-300">Cálculo diario</span>
                </nav>
                <h1 class="text-lg font-semibold text-slate-900 dark:text-slate-100">Cálculo diario</h1>
                <p class="text-sm text-slate-500 dark:text-slate-400">
                    Planificado · Fichado · Computable. Diferencias informativas; no generan extras ni deudas.
                </p>
                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">
                    Semana {{ $weekStart->format('d/m/Y') }} – {{ $weekEnd->format('d/m/Y') }}
                </p>
            </div>
            @if($canRecalculate)
            <form method="POST" action="{{ route('workforce.daily-labor.recalculate-week') }}" onsubmit="return confirm('¿Recalcular toda la semana visible?');">
                @csrf
                <input type="hidden" name="store_id" value="{{ $store->id }}">
                <input type="hidden" name="week" value="{{ $weekStart->toDateString() }}">
                @if($employeeId)<input type="hidden" name="employee_id" value="{{ $employeeId }}">@endif
                <button type="submit" class="rounded-xl bg-[#25AD9F] px-4 py-2 text-sm font-semibold text-white hover:opacity-90 shadow-sm">
                    Recalcular semana
                </button>
            </form>
            @endif
        </div>
        @include('workforce.admin.time-control._tabs', [
            'activeTab' => TimeControlNav::TAB_JORNADA,
            'tabContext' => $tabContext,
        ])
    </header>

    @if(session('status'))
        <div class="rounded-xl bg-emerald-50 dark:bg-emerald-900/30 px-4 py-3 text-sm text-emerald-800 dark:text-emerald-200 ring-1 ring-emerald-100 dark:ring-emerald-800">
            {{ session('status') }}
        </div>
    @endif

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
        <label class="text-xs font-semibold text-slate-700 dark:text-slate-300">Estado
            <select name="status" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
                <option value="">Todos</option>
                @foreach($statuses as $st)
                    <option value="{{ $st }}" @selected($statusFilter === $st)>{{ DailyLaborResultStatus::label($st) }}</option>
                @endforeach
            </select>
        </label>
        <label class="text-xs font-semibold text-slate-700 dark:text-slate-300">Semana
            <input type="date" name="week" value="{{ $weekStart->toDateString() }}" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
        </label>
        <div class="flex items-end gap-2">
            <button class="rounded-xl bg-slate-900 dark:bg-slate-100 px-4 py-2 text-sm font-semibold text-white dark:text-slate-900">Filtrar</button>
            <a href="{{ route('workforce.daily-labor.index', ['store_id' => $store->id, 'week' => $prevWeek]) }}" class="rounded-xl px-3 py-2 text-sm text-slate-600 dark:text-slate-300 ring-1 ring-slate-200 dark:ring-slate-600">←</a>
            <a href="{{ route('workforce.daily-labor.index', ['store_id' => $store->id, 'week' => $nextWeek]) }}" class="rounded-xl px-3 py-2 text-sm text-slate-600 dark:text-slate-300 ring-1 ring-slate-200 dark:ring-slate-600">→</a>
        </div>
    </form>

    <div class="rounded-2xl bg-white dark:bg-slate-800 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 overflow-hidden">
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 dark:bg-slate-900/40 text-left text-xs uppercase tracking-wide text-slate-500 dark:text-slate-400">
                    <tr>
                        <th class="px-4 py-3 font-semibold">Fecha</th>
                        <th class="px-4 py-3 font-semibold">Empleado</th>
                        <th class="px-4 py-3 font-semibold text-right">Planificado</th>
                        <th class="px-4 py-3 font-semibold text-right">Fichado</th>
                        <th class="px-4 py-3 font-semibold text-right">Computable</th>
                        <th class="px-4 py-3 font-semibold text-right">Descansos</th>
                        <th class="px-4 py-3 font-semibold text-right">Diff. horario</th>
                        <th class="px-4 py-3 font-semibold">Estado</th>
                        <th class="px-4 py-3 font-semibold"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
                    @forelse($results as $row)
                        @php
                            $statusClass = match ($row->status) {
                                DailyLaborResultStatus::READY => 'bg-emerald-50 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-200',
                                DailyLaborResultStatus::PROVISIONAL => 'bg-amber-50 text-amber-800 dark:bg-amber-900/40 dark:text-amber-200',
                                default => 'bg-rose-50 text-rose-800 dark:bg-rose-900/40 dark:text-rose-200',
                            };
                        @endphp
                        <tr class="hover:bg-slate-50/80 dark:hover:bg-slate-900/30">
                            <td class="px-4 py-3 text-slate-700 dark:text-slate-200">{{ $row->work_date->format('d/m/Y') }}</td>
                            <td class="px-4 py-3 font-medium text-slate-900 dark:text-slate-100">{{ $row->employee?->full_name }}</td>
                            <td class="px-4 py-3 text-right tabular-nums text-slate-700 dark:text-slate-200">{{ WorkforceDailyLaborResult::formatSeconds($row->planned_work_seconds) }}</td>
                            <td class="px-4 py-3 text-right tabular-nums text-slate-700 dark:text-slate-200">{{ WorkforceDailyLaborResult::formatSeconds($row->elapsed_seconds) }}</td>
                            <td class="px-4 py-3 text-right tabular-nums font-semibold text-slate-900 dark:text-slate-100">{{ WorkforceDailyLaborResult::formatSeconds($row->computable_seconds) }}</td>
                            <td class="px-4 py-3 text-right tabular-nums text-slate-700 dark:text-slate-200">{{ WorkforceDailyLaborResult::formatSeconds($row->break_registered_seconds) }}</td>
                            <td class="px-4 py-3 text-right tabular-nums text-slate-700 dark:text-slate-200">{{ WorkforceDailyLaborResult::formatSeconds($row->diff_computable_vs_planned_seconds) }}</td>
                            <td class="px-4 py-3">
                                <span class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-semibold {{ $statusClass }}">{{ $row->statusLabel() }}</span>
                            </td>
                            <td class="px-4 py-3 text-right">
                                <a href="{{ route('workforce.daily-labor.show', $row) }}" class="text-brand-600 hover:underline text-xs font-semibold">Ver</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="px-4 py-10 text-center text-sm text-slate-500 dark:text-slate-400">
                                No hay resultados calculados para esta semana.
                                @if($canRecalculate)
                                    Usa «Recalcular semana» para generarlos.
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
