@extends('layouts.app')

@section('title', 'Control horario · Validación')

@section('content')
@php
    use App\Support\Workforce\TimeControlNav;
    $rowsByDate = collect($payload['rows'])->groupBy('work_date');
    $tabContext = [
        'store_id' => $store->id,
        'employee_id' => $employeeId,
        'week' => $weekStart->toDateString(),
        'status' => $statusFilter,
    ];
    $canCorrect = $canCorrect ?? false;
@endphp
<div
    id="validation-app"
    class="space-y-6"
    data-csrf="{{ $csrf }}"
    data-store-id="{{ $store->id }}"
    data-week="{{ $weekStart->toDateString() }}"
    data-can-propose="{{ $canPropose ? '1' : '0' }}"
    data-can-reconcile="{{ $canReconcile ? '1' : '0' }}"
    data-can-correct="{{ $canCorrect ? '1' : '0' }}"
    data-propose-url="{{ route('workforce.validations.propose') }}"
    data-confirm-url="{{ route('workforce.validations.confirm') }}"
    data-bulk-preview-url="{{ route('workforce.validations.bulk-preview') }}"
    data-bulk-reconcile-url="{{ route('workforce.validations.reconcile-bulk') }}"
>
    <header class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 space-y-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <nav class="mb-1 text-xs text-slate-500 dark:text-slate-400">
                    <span>RR.HH.</span><span class="mx-1">/</span>
                    <a href="{{ route('workforce.time-control') }}" class="hover:text-brand-600">Control horario</a>
                    <span class="mx-1">/</span>
                    <span class="text-slate-700 dark:text-slate-300">Validación</span>
                </nav>
                <h1 class="text-lg font-semibold text-slate-900 dark:text-slate-100">Control horario</h1>
                <p class="text-sm text-slate-500 dark:text-slate-400">
                    Compara planificado, fichado y validado. El clic copia una propuesta; no altera fichajes originales.
                </p>
                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">
                    Semana {{ $weekStart->format('d/m/Y') }} – {{ $weekEnd->format('d/m/Y') }}
                    · Pendientes: <span class="font-semibold text-[#224D5F] dark:text-brand-300">{{ $payload['pending_total'] }}</span>
                    @if($payload['plan_version'])
                        · Plan v{{ $payload['plan_version']['version'] }} ({{ $payload['plan_version']['status'] }})
                    @else
                        · Sin plan publicado
                    @endif
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                @if($canReconcile)
                <button type="button" id="btn-bulk-reconcile" class="rounded-xl bg-[#25AD9F] px-4 py-2 text-sm font-semibold text-white hover:opacity-90">
                    Confirmar jornadas autorizadas
                </button>
                @endif
            </div>
        </div>
        @include('workforce.admin.time-control._tabs', [
            'activeTab' => TimeControlNav::TAB_VALIDATION,
            'tabContext' => $tabContext,
            'pendingIncidentsBadge' => $pendingCorrectionsCount ?? null,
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
        <label class="text-xs font-semibold text-slate-700 dark:text-slate-300">Semana
            <input type="date" name="week" value="{{ $weekStart->toDateString() }}" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
        </label>
        <label class="text-xs font-semibold text-slate-700 dark:text-slate-300">Empleado
            <select name="employee_id" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
                <option value="">Todos</option>
                @foreach($employees as $e)
                    <option value="{{ $e->id }}" @selected((string)$employeeId === (string)$e->id)>{{ $e->full_name }}</option>
                @endforeach
            </select>
        </label>
        <label class="text-xs font-semibold text-slate-700 dark:text-slate-300">Estado
            <select name="status" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
                <option value="">Todos</option>
                @foreach($statuses as $st)
                    <option value="{{ $st }}" @selected($statusFilter === $st)>{{ \App\Workforce\ValidationStatus::label($st) }}</option>
                @endforeach
            </select>
        </label>
        <div class="flex items-end gap-2">
            <a href="{{ route('workforce.validations.index', ['store_id' => $store->id, 'week' => $prevWeek]) }}" class="rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-2 text-sm font-semibold">←</a>
            <button class="flex-1 rounded-xl bg-[#224D5F] px-3 py-2 text-sm font-semibold text-white">Filtrar</button>
            <a href="{{ route('workforce.validations.index', ['store_id' => $store->id, 'week' => $nextWeek]) }}" class="rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-2 text-sm font-semibold">→</a>
        </div>
    </form>

    <p class="text-xs text-slate-500 dark:text-slate-400">
        Las horas conciliadas no son cálculo laboral definitivo (Fase 4.4). Los fichajes originales son inmutables; los cambios pasan por correcciones 4.2.
    </p>

    @foreach($payload['days'] as $day)
        @php $dayRows = $rowsByDate->get($day['date'], collect()); @endphp
        <section class="rounded-2xl bg-white dark:bg-slate-800 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 overflow-hidden">
            <div class="flex items-center justify-between border-b border-slate-100 dark:border-slate-700 px-4 py-3 bg-slate-50/80 dark:bg-slate-900/40">
                <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100 uppercase tracking-wide">{{ $day['label'] }}</h2>
                <span class="text-xs text-slate-500">Pendientes: {{ $day['pending_count'] ?? $dayRows->where('status', '!=', 'reconciled')->count() }}</span>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-[1200px] w-full text-sm">
                    <thead>
                        <tr class="text-left text-[11px] uppercase tracking-wide text-slate-500 border-b border-slate-100 dark:border-slate-700">
                            <th class="px-3 py-2 w-10"><input type="checkbox" class="day-select-all" data-date="{{ $day['date'] }}"></th>
                            <th class="px-3 py-2">Empleado</th>
                            <th class="px-3 py-2">Planificado</th>
                            <th class="px-3 py-2">Desc. plan.</th>
                            <th class="px-3 py-2">Fichado</th>
                            <th class="px-3 py-2">Desc. fich.</th>
                            <th class="px-3 py-2">Validado</th>
                            <th class="px-3 py-2">Desc. val.</th>
                            <th class="px-3 py-2">Duración</th>
                            <th class="px-3 py-2">Incidencias</th>
                            <th class="px-3 py-2">Notas</th>
                            <th class="px-3 py-2">Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($dayRows as $row)
                            <tr @class([
                                    'border-b border-slate-50 dark:border-slate-700/80 align-top validation-row',
                                    'bg-brand-50/60 dark:bg-brand-900/20 ring-1 ring-inset ring-brand-200 dark:ring-brand-800' => ($focusWorkdayId ?? null) && (int) ($row['workday_id'] ?? 0) === (int) $focusWorkdayId,
                                ])
                                data-key="{{ $row['key'] }}"
                                data-workday-id="{{ $row['workday_id'] }}"
                                data-row='@json($row)'>
                                <td class="px-3 py-3">
                                    <input type="checkbox" class="row-check" value="{{ $row['validation_id'] }}" data-can-bulk="{{ $row['can_bulk'] ? '1' : '0' }}" @disabled(! $row['validation_id'] || ! $row['can_bulk'])>
                                </td>
                                <td class="px-3 py-3">
                                    <div class="font-semibold text-slate-900 dark:text-slate-100">{{ $row['employee_name'] }}</div>
                                    <div class="mt-1 text-[11px] text-slate-500">{{ $row['status_label'] }} · {{ $row['match_status_label'] }}</div>
                                </td>
                                <td class="px-3 py-3">
                                    <div class="space-y-1 planned-times">
                                        @forelse($row['planned']['intervals'] as $interval)
                                            @php
                                                $a = \Carbon\CarbonImmutable::parse($interval['starts_at'])->format('H:i');
                                                $b = \Carbon\CarbonImmutable::parse($interval['ends_at'])->format('H:i');
                                            @endphp
                                            <button type="button" class="time-chip planned" data-role="start" data-value="{{ $interval['starts_at'] }}" data-source="planned">{{ $a }}</button>
                                            <span class="text-slate-400">–</span>
                                            <button type="button" class="time-chip planned" data-role="end" data-value="{{ $interval['ends_at'] }}" data-source="planned">{{ $b }}</button>
                                            <br>
                                        @empty
                                            <span class="text-slate-400">—</span>
                                        @endforelse
                                        @foreach($row['planned']['absences'] as $abs)
                                            <div class="text-[11px] text-slate-500">{{ $abs['type_name'] ?? 'Ausencia' }}</div>
                                        @endforeach
                                    </div>
                                </td>
                                <td class="px-3 py-3 text-slate-600 dark:text-slate-300">{{ $row['planned']['breaks_label'] }}</td>
                                <td class="px-3 py-3">
                                    <div class="space-y-1 punched-times">
                                        @if($row['punched']['clock_in'])
                                            <button type="button" class="time-chip punched" data-role="start" data-value="{{ $row['punched']['clock_in'] }}" data-source="punched">{{\Carbon\CarbonImmutable::parse($row['punched']['clock_in'])->format('H:i')}}</button>
                                            <span class="text-slate-400">–</span>
                                            @if($row['punched']['clock_out'])
                                                <button type="button" class="time-chip punched" data-role="end" data-value="{{ $row['punched']['clock_out'] }}" data-source="punched">{{\Carbon\CarbonImmutable::parse($row['punched']['clock_out'])->format('H:i')}}</button>
                                            @else
                                                <span class="text-slate-400">…</span>
                                            @endif
                                        @else
                                            <span class="text-slate-400">—</span>
                                        @endif
                                    </div>
                                </td>
                                <td class="px-3 py-3 text-slate-600 dark:text-slate-300">{{ $row['punched']['breaks_label'] }}</td>
                                <td class="px-3 py-3">
                                    <div class="validated-times text-slate-800 dark:text-slate-100 font-medium" data-proposal-label>
                                        {{ $row['proposal']['label'] }}
                                    </div>
                                </td>
                                <td class="px-3 py-3 validated-breaks text-slate-600 dark:text-slate-300">{{ $row['proposal']['breaks_label'] }}</td>
                                <td class="px-3 py-3 tabular-nums">{{ $row['duration_label'] }}</td>
                                <td class="px-3 py-3">
                                    @forelse($row['incidents'] as $inc)
                                        <div class="text-[11px] text-orange-700 dark:text-orange-300">{{ $inc }}</div>
                                    @empty
                                        <span class="text-slate-400">—</span>
                                    @endforelse
                                </td>
                                <td class="px-3 py-3">
                                    <input type="text" class="row-notes w-36 rounded-lg border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-2 py-1 text-xs" value="{{ $row['notes'] }}" @disabled(! $canPropose)>
                                </td>
                                <td class="px-3 py-3 space-y-1 min-w-[160px]">
                                    @if($canPropose)
                                        <button type="button" class="btn-save-proposal w-full rounded-lg border border-slate-200 dark:border-slate-600 px-2 py-1 text-xs font-semibold">Guardar propuesta</button>
                                        <button type="button" class="btn-confirm-correction w-full rounded-lg border border-orange-300 text-orange-800 dark:text-orange-200 px-2 py-1 text-xs font-semibold">Confirmar c/ corrección</button>
                                    @endif
                                    @if($canCorrect && ! empty($row['workday_id']))
                                        <a
                                            href="{{ route('workforce.corrections.create', [
                                                'workday' => $row['workday_id'],
                                                'return_to' => 'validation',
                                                'return_store_id' => $store->id,
                                                'return_week' => $weekStart->toDateString(),
                                                'return_employee_id' => $row['employee_id'],
                                                'return_workday_id' => $row['workday_id'],
                                            ]) }}"
                                            class="block w-full rounded-lg border border-[#224D5F]/30 px-2 py-1 text-center text-xs font-semibold text-[#224D5F] dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700"
                                        >Incidencia / corrección</a>
                                    @elseif(auth()->user()->hasPermission('hr.workforce_punches.view') && ! empty($row['workday_id']))
                                        <a
                                            href="{{ route('workforce.corrections.index', [
                                                'store_id' => $store->id,
                                                'employee_id' => $row['employee_id'],
                                                'date_from' => $row['work_date'],
                                                'date_to' => $row['work_date'],
                                            ]) }}"
                                            class="block w-full rounded-lg border border-slate-200 dark:border-slate-600 px-2 py-1 text-center text-xs font-semibold hover:bg-slate-50 dark:hover:bg-slate-700"
                                        >Ver incidencias</a>
                                    @endif
                                    @if($canReconcile && $row['validation_id'])
                                        <button type="button" class="btn-reconcile w-full rounded-lg bg-[#25AD9F] px-2 py-1 text-xs font-semibold text-white" data-id="{{ $row['validation_id'] }}" data-lock="{{ $row['lock_version'] }}">Conciliar</button>
                                    @endif
                                    @if($canReopen && $row['status'] === 'reconciled' && $row['validation_id'])
                                        <button type="button" class="btn-reopen w-full rounded-lg border border-slate-300 px-2 py-1 text-xs font-semibold" data-id="{{ $row['validation_id'] }}">Reabrir</button>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="12" class="px-4 py-6 text-center text-slate-500">Sin jornadas ni turnos este día.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    @endforeach
</div>

<style>
    .time-chip {
        display: inline-flex;
        align-items: center;
        border-radius: 9999px;
        padding: 0.15rem 0.55rem;
        font-size: 12px;
        font-weight: 600;
        border: 1px solid transparent;
        cursor: pointer;
    }
    .time-chip.planned {
        background: rgba(37, 173, 159, 0.12);
        color: #0f766e;
        border-color: rgba(37, 173, 159, 0.35);
    }
    .time-chip.punched {
        background: rgba(34, 77, 95, 0.1);
        color: #224D5F;
        border-color: rgba(34, 77, 95, 0.25);
    }
    .dark .time-chip.planned { background: rgba(37,173,159,0.2); color: #5eead4; }
    .dark .time-chip.punched { background: rgba(148,163,184,0.15); color: #cbd5e1; }
    .source-planned { color: #0f766e; }
    .source-punched { color: #224D5F; }
    .source-manual { color: #b45309; }
</style>

@if($canPropose || $canReconcile || $canReopen)
<script src="{{ asset('workforce/js/workday-validation.js') }}?v=1" defer></script>
@endif
@endsection
