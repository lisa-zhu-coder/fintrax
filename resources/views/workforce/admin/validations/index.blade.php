@extends('layouts.app')

@section('title', 'Control horario · Validación')

@section('content')
@php
    use App\Support\Workforce\TimeControlNav;
    use App\Workforce\ValidationStatus;
    $rowsByDate = collect($payload['rows'])->groupBy('work_date');
    $tabContext = [
        'store_id' => $store->id,
        'employee_id' => $employeeId,
        'week' => $weekStart->toDateString(),
        'status' => $statusFilter,
    ];
    $canCorrect = $canCorrect ?? false;
    $activeDay = request('day') ?: collect($payload['days'])->firstWhere('pending_count', '>', 0)['date']
        ?? ($payload['days'][0]['date'] ?? $weekStart->toDateString());
    $confirmedCount = collect($payload['rows'])->where('status', ValidationStatus::RECONCILED)->count();
@endphp
<div
    id="validation-app"
    class="space-y-4"
    data-csrf="{{ $csrf }}"
    data-store-id="{{ $store->id }}"
    data-week="{{ $weekStart->toDateString() }}"
    data-timezone="Europe/Madrid"
    data-can-propose="{{ $canPropose ? '1' : '0' }}"
    data-can-reconcile="{{ $canReconcile ? '1' : '0' }}"
    data-can-correct="{{ $canCorrect ? '1' : '0' }}"
    data-propose-url="{{ route('workforce.validations.propose') }}"
    data-confirm-url="{{ route('workforce.validations.confirm') }}"
    data-bulk-preview-url="{{ route('workforce.validations.bulk-preview') }}"
    data-bulk-reconcile-url="{{ route('workforce.validations.reconcile-bulk') }}"
    data-active-day="{{ $activeDay }}"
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
                    Planificado · Fichado · Validado. Pulsa una hora para proponer; no altera fichajes originales.
                </p>
                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">
                    Semana {{ $weekStart->format('d/m/Y') }} – {{ $weekEnd->format('d/m/Y') }}
                    · <span class="font-semibold text-amber-700 dark:text-amber-300">{{ $payload['pending_total'] }} pendientes</span>
                    · <span class="font-semibold text-emerald-700 dark:text-emerald-300">{{ $confirmedCount }} confirmadas</span>
                    @if($payload['plan_version'])
                        · Plan v{{ $payload['plan_version']['version'] }}
                    @else
                        · Sin plan publicado
                    @endif
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                @if($canReconcile)
                <button type="button" id="btn-bulk-reconcile" class="rounded-xl bg-[#25AD9F] px-4 py-2 text-sm font-semibold text-white hover:opacity-90 shadow-sm">
                    Confirmar jornadas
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
                    <option value="{{ $st }}" @selected($statusFilter === $st)>{{ ValidationStatus::label($st) }}</option>
                @endforeach
            </select>
        </label>
        <div class="flex items-end gap-2">
            <a href="{{ route('workforce.validations.index', ['store_id' => $store->id, 'week' => $prevWeek]) }}" class="rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-2 text-sm font-semibold">←</a>
            <button class="flex-1 rounded-xl bg-[#224D5F] px-3 py-2 text-sm font-semibold text-white">Filtrar</button>
            <a href="{{ route('workforce.validations.index', ['store_id' => $store->id, 'week' => $nextWeek]) }}" class="rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-2 text-sm font-semibold">→</a>
        </div>
        <input type="hidden" name="day" id="filter-day" value="{{ $activeDay }}">
    </form>

    {{-- Navegación por días --}}
    <nav class="flex gap-2 overflow-x-auto pb-1" aria-label="Días de la semana" id="day-nav">
        @foreach($payload['days'] as $day)
            @php
                $dayRows = $rowsByDate->get($day['date'], collect());
                $dayPending = (int) ($day['pending_count'] ?? $dayRows->where('status', '!=', ValidationStatus::RECONCILED)->count());
                $dayDone = $dayRows->where('status', ValidationStatus::RECONCILED)->count();
                $dayIncidents = $dayRows->filter(fn ($r) => ($r['incidents'] ?? []) !== [])->count();
                $isActive = $activeDay === $day['date'];
            @endphp
            <button
                type="button"
                class="day-chip shrink-0 rounded-2xl px-3 py-2 text-left ring-1 transition min-w-[7.5rem]
                    {{ $isActive
                        ? 'bg-[#25AD9F]/15 ring-[#25AD9F] text-[#224D5F] dark:text-brand-200'
                        : 'bg-white dark:bg-slate-800 ring-slate-200 dark:ring-slate-700 text-slate-700 dark:text-slate-200 hover:ring-[#25AD9F]/50' }}"
                data-day="{{ $day['date'] }}"
                data-pending="{{ $dayPending }}"
            >
                <div class="text-xs font-bold uppercase tracking-wide">{{ $day['label'] }}</div>
                <div class="mt-1 flex flex-wrap gap-1 text-[10px] font-semibold">
                    @if($dayPending > 0)
                        <span class="rounded-full bg-amber-100 dark:bg-amber-900/40 text-amber-800 dark:text-amber-200 px-1.5">{{ $dayPending }} pend.</span>
                    @endif
                    @if($dayDone > 0)
                        <span class="rounded-full bg-emerald-100 dark:bg-emerald-900/40 text-emerald-800 dark:text-emerald-200 px-1.5">{{ $dayDone }} ok</span>
                    @endif
                    @if($dayIncidents > 0)
                        <span class="rounded-full bg-rose-100 dark:bg-rose-900/40 text-rose-800 dark:text-rose-200 px-1.5">{{ $dayIncidents }} inc.</span>
                    @endif
                    @if($dayPending === 0 && $dayDone === 0)
                        <span class="text-slate-400">Sin datos</span>
                    @endif
                </div>
            </button>
        @endforeach
    </nav>

    <p class="text-xs text-slate-500 dark:text-slate-400">
        Horas en Europe/Madrid. Los fichajes se almacenan en UTC. Una diferencia planificado/fichado no es automáticamente un error.
    </p>

    @foreach($payload['days'] as $day)
        @php $dayRows = $rowsByDate->get($day['date'], collect()); @endphp
        <section
            class="day-panel rounded-2xl bg-white dark:bg-slate-800 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 overflow-hidden {{ $activeDay === $day['date'] ? '' : 'hidden' }}"
            data-day-panel="{{ $day['date'] }}"
        >
            <div class="flex items-center justify-between border-b border-slate-100 dark:border-slate-700 px-4 py-3 bg-slate-50/80 dark:bg-slate-900/40">
                <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100 uppercase tracking-wide">{{ $day['label'] }}</h2>
                <span class="text-xs text-slate-500">Pendientes: {{ $day['pending_count'] ?? $dayRows->where('status', '!=', ValidationStatus::RECONCILED)->count() }}</span>
            </div>
            <div class="overflow-x-auto wv-scroll">
                <table class="wv-table w-full text-sm" data-layout="horizontal-intervals">
                    <thead>
                        <tr class="wv-head text-left text-[10px] uppercase tracking-wide border-b border-slate-200/80 dark:border-slate-700">
                            <th class="wv-sticky-check px-1.5 py-1.5 w-7"><input type="checkbox" class="day-select-all" data-date="{{ $day['date'] }}" aria-label="Seleccionar día"></th>
                            <th class="wv-sticky-emp px-2 py-1.5 min-w-[9.5rem] text-slate-500 dark:text-slate-400">Empleado</th>
                            <th class="px-2 py-1.5 wv-group-plan wv-sep-start text-center font-bold tracking-wider" colspan="2">Planificado</th>
                            <th class="px-2 py-1.5 wv-group-punch wv-sep-start text-center font-bold tracking-wider" colspan="2">Fichado</th>
                            <th class="px-2 py-1.5 wv-group-valid wv-sep-start text-center font-bold tracking-wider" colspan="2">Validado</th>
                            <th class="px-2 py-1.5 wv-sep-start text-slate-500 dark:text-slate-400">Duración</th>
                            <th class="px-2 py-1.5 text-center min-w-[4.5rem] text-slate-500 dark:text-slate-400">Detalles</th>
                            <th class="px-2 py-1.5 text-slate-500 dark:text-slate-400">Acciones</th>
                        </tr>
                        <tr class="wv-subhead text-left text-[9px] uppercase tracking-wide text-slate-500 dark:text-slate-400 border-b border-slate-200/80 dark:border-slate-700">
                            <th class="wv-sticky-check"></th>
                            <th class="wv-sticky-emp"></th>
                            <th class="px-2 py-1 wv-group-plan wv-sep-start whitespace-nowrap">Horario</th>
                            <th class="px-2 py-1 wv-group-plan">Descanso</th>
                            <th class="px-2 py-1 wv-group-punch wv-sep-start whitespace-nowrap">Horario</th>
                            <th class="px-2 py-1 wv-group-punch">Descanso</th>
                            <th class="px-2 py-1 wv-group-valid wv-sep-start whitespace-nowrap">Horario</th>
                            <th class="px-2 py-1 wv-group-valid">Descanso</th>
                            <th class="wv-sep-start"></th>
                            <th class="text-center px-2 py-1">Inc. · Notas</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($dayRows as $row)
                            @php
                                $proposalIntervals = $row['proposal']['intervals'] ?? [];
                                $punchIntervalCount = count($row['punched']['intervals'] ?? []);
                                $plannedIntervalCount = count($row['planned']['intervals'] ?? []);
                                $slotCount = max($plannedIntervalCount, $punchIntervalCount, 1);
                                if ($proposalIntervals === [] && $slotCount > 1) {
                                    $proposalIntervals = array_fill(0, $slotCount, ['start' => null, 'end' => null]);
                                }
                                if ($proposalIntervals === []) {
                                    $proposalIntervals = [['start' => null, 'end' => null]];
                                }
                                $rowIncidents = $row['incidents'] ?? [];
                                $incidentDanger = static function (string $inc): bool {
                                    $l = mb_strtolower($inc);

                                    return str_contains($l, 'solap')
                                        || str_contains($l, 'ambigua')
                                        || str_contains($l, 'corrección pendiente')
                                        || str_contains($l, 'incompleto');
                                };
                                $hasBlockingIncident = in_array($row['status'], ['with_incident', 'correction_pending'], true)
                                    || collect($rowIncidents)->contains(fn ($i) => $incidentDanger((string) $i));
                                $noteText = trim((string) ($row['notes'] ?? ''));
                                $correctionUrl = ! empty($row['workday_id']) && $canCorrect
                                    ? route('workforce.corrections.create', [
                                        'workday' => $row['workday_id'],
                                        'return_to' => 'validation',
                                        'return_store_id' => $store->id,
                                        'return_week' => $weekStart->toDateString(),
                                        'return_employee_id' => $row['employee_id'],
                                        'return_workday_id' => $row['workday_id'],
                                    ])
                                    : null;
                                $proposalBreakMins = collect($row['proposal']['breaks'] ?? [])->sum(function ($b) {
                                    if (isset($b['minutes'])) {
                                        return (int) $b['minutes'];
                                    }
                                    if (isset($b['planned_break_minutes'])) {
                                        return (int) $b['planned_break_minutes'];
                                    }

                                    return 0;
                                });
                                if ($proposalBreakMins === 0) {
                                    preg_match('/(\d+)\s*min/i', (string) ($row['proposal']['breaks_label'] ?? ''), $bm);
                                    $proposalBreakMins = isset($bm[1]) ? (int) $bm[1] : 0;
                                }
                            @endphp
                            <tr @class([
                                    'border-b border-slate-50 dark:border-slate-700/70 validation-row wv-row',
                                    'bg-brand-50/50 dark:bg-brand-900/15 ring-1 ring-inset ring-brand-200 dark:ring-brand-800' => ($focusWorkdayId ?? null) && (int) ($row['workday_id'] ?? 0) === (int) $focusWorkdayId,
                                ])
                                data-key="{{ $row['key'] }}"
                                data-workday-id="{{ $row['workday_id'] }}"
                                data-dirty="0"
                                data-blocks-confirm="{{ $hasBlockingIncident ? '1' : '0' }}"
                                data-row='@json($row)'>
                                <td class="wv-sticky-check px-1.5 py-1 align-middle">
                                    <input type="checkbox" class="row-check" value="{{ $row['validation_id'] }}" data-can-bulk="{{ $row['can_bulk'] ? '1' : '0' }}" @disabled(! $row['validation_id'] || ! $row['can_bulk'])>
                                </td>
                                <td class="wv-sticky-emp px-2 py-1 align-middle min-w-[9.5rem]">
                                    <div class="flex items-center gap-1.5 min-w-0">
                                        <span class="truncate font-semibold text-slate-900 dark:text-slate-100 text-[13px]" title="{{ $row['employee_name'] }}">{{ $row['employee_name'] }}</span>
                                        <span @class([
                                            'shrink-0 inline-flex rounded-full px-1.5 py-0.5 text-[9px] font-semibold leading-none',
                                            'bg-slate-100 text-slate-600 dark:bg-slate-700 dark:text-slate-300' => $row['status'] === 'pending',
                                            'bg-emerald-50 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300' => in_array($row['status'], ['no_discrepancy', 'reconciled'], true),
                                            'bg-amber-50 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300' => in_array($row['status'], ['with_differences', 'correction_pending', 'reopened'], true),
                                            'bg-rose-50 text-rose-700 dark:bg-rose-900/30 dark:text-rose-300' => $row['status'] === 'with_incident',
                                        ]) title="{{ $row['match_status_label'] }}">{{ $row['status_label'] }}</span>
                                    </div>
                                </td>
                                <td class="px-1.5 py-1 wv-group-plan wv-sep-start align-middle">
                                    <div class="wv-stack" data-layout="horizontal-intervals">
                                        @forelse($row['planned']['intervals'] as $idx => $interval)
                                            <div class="wv-pair" data-interval-index="{{ $idx }}">
                                                <button type="button" class="time-chip chip-plan" data-role="start" data-interval-index="{{ $idx }}" data-value="{{ $interval['starts_at'] }}" data-source="planned" title="Entrada planificada">{{ $interval['start_label'] ?? '—' }}</button>
                                                <span class="wv-dash" aria-hidden="true">–</span>
                                                <button type="button" class="time-chip chip-plan" data-role="end" data-interval-index="{{ $idx }}" data-value="{{ $interval['ends_at'] }}" data-source="planned" title="Salida planificada">{{ $interval['end_label'] ?? '—' }}</button>
                                                @if(!empty($interval['crosses_midnight']))
                                                    <span class="wv-plus1">+1d</span>
                                                @endif
                                            </div>
                                        @empty
                                            <span class="wv-empty">Sin plan</span>
                                        @endforelse
                                        @foreach($row['planned']['absences'] as $abs)
                                            <div class="text-[10px] text-slate-500 leading-tight">{{ $abs['type_name'] ?? 'Ausencia' }}</div>
                                        @endforeach
                                    </div>
                                </td>
                                <td class="px-1.5 py-1 wv-group-plan align-middle">
                                    <span class="time-chip chip-break static">{{ $row['planned']['breaks_label'] }}</span>
                                </td>
                                <td class="px-1.5 py-1 wv-group-punch wv-sep-start align-middle">
                                    <div class="wv-stack" data-layout="horizontal-intervals">
                                        @forelse(($row['punched']['intervals'] ?? []) as $idx => $interval)
                                            <div class="wv-pair" data-interval-index="{{ $idx }}">
                                                <button type="button" class="time-chip chip-punch" data-role="start" data-interval-index="{{ $idx }}" data-value="{{ $interval['starts_at'] }}" data-source="punched" title="Entrada fichada intervalo {{ $idx + 1 }}">{{ $interval['start_label'] ?? '—' }}</button>
                                                <span class="wv-dash" aria-hidden="true">–</span>
                                                @if(!empty($interval['ends_at']))
                                                    <button type="button" class="time-chip chip-punch" data-role="end" data-interval-index="{{ $idx }}" data-value="{{ $interval['ends_at'] }}" data-source="punched" title="Salida fichada intervalo {{ $idx + 1 }}">{{ $interval['end_label'] ?? '—' }}</button>
                                                @else
                                                    <span class="wv-empty" title="Intervalo incompleto">…</span>
                                                @endif
                                                @if(!empty($interval['crosses_midnight']))
                                                    <span class="wv-plus1">+1d</span>
                                                @endif
                                                @if(!empty($interval['incomplete']))
                                                    <span class="wv-inc-mini" title="Intervalo incompleto">!</span>
                                                @endif
                                            </div>
                                        @empty
                                            <span class="wv-empty">Sin ficha</span>
                                        @endforelse
                                    </div>
                                </td>
                                <td class="px-1.5 py-1 wv-group-punch align-middle">
                                    @if(!empty($row['punched']['breaks']))
                                        <div class="wv-stack">
                                            @foreach($row['punched']['breaks'] as $bIdx => $br)
                                                <div class="wv-pair">
                                                    @if($br['start'])
                                                        <button type="button" class="time-chip chip-break" data-role="break-start" data-interval-index="{{ $bIdx }}" data-value="{{ $br['start'] }}" data-source="punched" title="Inicio descanso">{{ $br['start_label'] }}</button>
                                                    @endif
                                                    @if($br['end'])
                                                        <span class="wv-dash">–</span>
                                                        <button type="button" class="time-chip chip-break" data-role="break-end" data-interval-index="{{ $bIdx }}" data-value="{{ $br['end'] }}" data-source="punched" title="Fin descanso">{{ $br['end_label'] }}</button>
                                                    @elseif($br['start'])
                                                        <span class="wv-dash">–</span>
                                                        <span class="wv-empty">…</span>
                                                    @endif
                                                </div>
                                            @endforeach
                                            @if(($row['punched']['break_hours_label'] ?? '—') !== '—' && count($row['punched']['breaks']) > 0)
                                                <div class="wv-break-total" title="Duración total de pausas (no computa como trabajo)">{{ $row['punched']['break_hours_label'] }}</div>
                                            @endif
                                        </div>
                                    @else
                                        <span class="wv-empty">{{ $row['punched']['breaks_label'] }}</span>
                                    @endif
                                </td>
                                <td class="px-1.5 py-1 wv-group-valid wv-sep-start align-middle">
                                    <div class="validated-editor wv-stack" data-proposal-editor>
                                        @foreach($proposalIntervals as $idx => $pInt)
                                            <div class="wv-pair" data-proposal-index="{{ $idx }}">
                                                <input type="time" class="proposal-start wv-input-valid" data-index="{{ $idx }}" @disabled(! $canPropose) title="Entrada validada" aria-label="Entrada validada {{ $idx + 1 }}">
                                                <span class="wv-dash" aria-hidden="true">–</span>
                                                <input type="time" class="proposal-end wv-input-valid" data-index="{{ $idx }}" @disabled(! $canPropose) title="Salida validada" aria-label="Salida validada {{ $idx + 1 }}">
                                            </div>
                                        @endforeach
                                        <div class="sr-only" data-proposal-label>{{ $row['proposal']['label'] }}</div>
                                        @if(!empty($row['proposal']['rule_label']))
                                            <div class="wv-rule" title="Regla de propuesta (no altera el fichaje real)">
                                                {{ $row['proposal']['auto_filled'] ? 'Auto · ' : '' }}{{ \Illuminate\Support\Str::limit($row['proposal']['rule_label'], 42) }}
                                            </div>
                                        @endif
                                    </div>
                                </td>
                                <td class="px-1.5 py-1 wv-group-valid align-middle">
                                    <label class="wv-break-edit">
                                        <input
                                            type="number"
                                            class="proposal-break-mins wv-input-break"
                                            min="0"
                                            max="480"
                                            step="5"
                                            value="{{ $proposalBreakMins > 0 ? $proposalBreakMins : '' }}"
                                            placeholder="—"
                                            @disabled(! $canPropose)
                                            aria-label="Descanso validado (minutos)"
                                            title="Descanso validado (minutos)"
                                        >
                                        <span class="wv-break-unit">min</span>
                                    </label>
                                </td>
                                <td class="px-1.5 py-1 wv-sep-start align-middle tabular-nums text-xs whitespace-nowrap @if(!empty($row['duration_incoherent'])) text-amber-700 dark:text-amber-300 font-semibold @else text-slate-700 dark:text-slate-200 @endif"
                                    title="Trabajado (intervalos registrados){{ ($row['punched']['elapsed_hours_label'] ?? null) ? ' · Transcurrido '.$row['punched']['elapsed_hours_label'] : '' }}{{ ($row['punched']['break_hours_label'] ?? null) && ($row['punched']['break_hours_label'] !== '—') ? ' · Pausas '.$row['punched']['break_hours_label'] : '' }} · computable pendiente Fase 4.4">
                                    <div>{{ $row['duration_label'] }}</div>
                                    @if(($row['punched']['elapsed_hours_label'] ?? '—') !== '—' && ($row['punched']['elapsed_hours_label'] ?? null) !== ($row['punched']['worked_hours_label'] ?? null) && count($row['punched']['intervals'] ?? []) > 1)
                                        <div class="wv-dur-sub">transc. {{ $row['punched']['elapsed_hours_label'] }}</div>
                                    @endif
                                </td>
                                <td class="px-1.5 py-1 align-middle">
                                    <div class="wv-details" data-details>
                                        <input type="hidden" class="row-notes" value="{{ $noteText }}" data-notes-value>
                                        @if($rowIncidents !== [])
                                            @php
                                                $dangerCount = collect($rowIncidents)->filter(fn ($i) => $incidentDanger((string) $i))->count();
                                                $incSeverity = ($hasBlockingIncident || $dangerCount > 0) ? 'danger' : 'warn';
                                            @endphp
                                            <button
                                                type="button"
                                                class="wv-icon-btn wv-inc-btn wv-inc-{{ $incSeverity }}"
                                                data-open-incidents
                                                data-severity="{{ $incSeverity }}"
                                                data-blocks="{{ $hasBlockingIncident ? '1' : '0' }}"
                                                data-incidents='@json(array_values($rowIncidents))'
                                                aria-label="{{ count($rowIncidents) }} incidencia{{ count($rowIncidents) === 1 ? '' : 's' }}{{ $hasBlockingIncident ? ' (bloquean confirmación)' : '' }}"
                                                title="Ver incidencias"
                                            >
                                                <svg class="wv-icon" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l6.518 11.594c.75 1.335-.213 2.982-1.742 2.982H3.48c-1.53 0-2.492-1.647-1.743-2.982L8.257 3.1zM11 14a1 1 0 10-2 0 1 1 0 002 0zm-1-2a1 1 0 01-1-1V8a1 1 0 112 0v3a1 1 0 01-1 1z" clip-rule="evenodd"/></svg>
                                                @if(count($rowIncidents) > 1)
                                                    <span class="wv-icon-badge" aria-hidden="true">{{ count($rowIncidents) }}</span>
                                                @endif
                                            </button>
                                        @endif
                                        @if($noteText !== '')
                                            <button
                                                type="button"
                                                class="wv-icon-btn wv-note-btn"
                                                data-open-notes
                                                aria-label="Ver nota"
                                                title="Ver nota"
                                            >
                                                <svg class="wv-icon" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M4 3a2 2 0 00-2 2v10a2 2 0 002 2h8.586a2 2 0 001.414-.586l2.414-2.414A2 2 0 0017 12.586V5a2 2 0 00-2-2H4zm8 12.586V13a1 1 0 011-1h2.586L12 15.586z"/></svg>
                                            </button>
                                        @elseif($canPropose)
                                            <button
                                                type="button"
                                                class="wv-icon-btn wv-note-add"
                                                data-open-notes
                                                data-notes-empty="1"
                                                aria-label="Añadir nota"
                                                title="Añadir nota"
                                            >
                                                <svg class="wv-icon" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M10 3a1 1 0 011 1v5h5a1 1 0 110 2h-5v5a1 1 0 11-2 0v-5H4a1 1 0 110-2h5V4a1 1 0 011-1z" clip-rule="evenodd"/></svg>
                                            </button>
                                        @endif
                                        @if($correctionUrl)
                                            <span class="sr-only" data-correction-url>{{ $correctionUrl }}</span>
                                        @endif
                                    </div>
                                </td>
                                <td class="px-1.5 py-1 align-middle whitespace-nowrap">
                                    <div class="inline-flex items-center gap-1">
                                        @if($canReconcile && $row['validation_id'])
                                            <button
                                                type="button"
                                                class="btn-reconcile wv-btn-primary"
                                                data-id="{{ $row['validation_id'] }}"
                                                data-lock="{{ $row['lock_version'] }}"
                                                @disabled($hasBlockingIncident)
                                                title="{{ $hasBlockingIncident ? 'Hay incidencias que bloquean la confirmación' : 'Confirmar jornada' }}"
                                            >Confirmar</button>
                                        @elseif($canPropose)
                                            <button type="button" class="btn-save-proposal wv-btn-secondary">Guardar</button>
                                        @endif
                                        <details class="relative">
                                            <summary class="wv-btn-ghost" title="Más acciones" aria-label="Más acciones">···</summary>
                                            <div class="absolute right-0 z-30 mt-1 w-48 rounded-xl bg-white dark:bg-slate-800 py-1 shadow-lg ring-1 ring-slate-200 dark:ring-slate-600">
                                                @if($canPropose)
                                                    <button type="button" class="btn-save-proposal block w-full px-3 py-2 text-left text-xs hover:bg-slate-50 dark:hover:bg-slate-700">Guardar propuesta</button>
                                                    <button type="button" class="btn-confirm-correction block w-full px-3 py-2 text-left text-xs hover:bg-slate-50 dark:hover:bg-slate-700">Confirmar c/ corrección</button>
                                                @endif
                                                @if($correctionUrl)
                                                    <a href="{{ $correctionUrl }}" class="block w-full px-3 py-2 text-left text-xs hover:bg-slate-50 dark:hover:bg-slate-700">Solicitar corrección</a>
                                                @endif
                                                @if(! empty($row['workday_id']))
                                                    <a href="{{ route('workforce.workdays.show', $row['workday_id']) }}" class="block w-full px-3 py-2 text-left text-xs hover:bg-slate-50 dark:hover:bg-slate-700">Ver detalle</a>
                                                    <a href="{{ route('workforce.corrections.index', ['store_id' => $store->id, 'employee_id' => $row['employee_id'], 'date_from' => $row['work_date'], 'date_to' => $row['work_date']]) }}" class="block w-full px-3 py-2 text-left text-xs hover:bg-slate-50 dark:hover:bg-slate-700">Ver historial</a>
                                                @endif
                                                @if($canReopen && $row['status'] === 'reconciled' && $row['validation_id'])
                                                    <button type="button" class="btn-reopen block w-full px-3 py-2 text-left text-xs hover:bg-slate-50 dark:hover:bg-slate-700" data-id="{{ $row['validation_id'] }}">Reabrir</button>
                                                @endif
                                            </div>
                                        </details>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="11" class="px-4 py-8 text-center text-slate-500">Sin jornadas ni turnos este día.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    @endforeach

    {{-- Popover flotante (hover / tap) --}}
    <div id="wv-popover" class="wv-popover hidden" role="tooltip" hidden>
        <div class="wv-popover-inner">
            <div class="wv-popover-title" data-pop-title></div>
            <div class="wv-popover-body" data-pop-body></div>
            <button type="button" class="wv-popover-more hidden" data-pop-more>Ver completo</button>
        </div>
    </div>

    {{-- Modal incidencias --}}
    <dialog id="wv-incidents-modal" class="wv-dialog" aria-labelledby="wv-incidents-title">
        <form method="dialog" class="wv-dialog-card">
            <header class="wv-dialog-head">
                <div>
                    <h3 id="wv-incidents-title" class="wv-dialog-title">Incidencias</h3>
                    <p class="wv-dialog-sub" data-inc-meta></p>
                </div>
                <button type="submit" class="wv-dialog-close" aria-label="Cerrar">×</button>
            </header>
            <div class="wv-dialog-body" data-inc-list></div>
            <footer class="wv-dialog-foot">
                <a href="#" class="wv-dialog-link hidden" data-inc-correct>Solicitar corrección</a>
                <button type="submit" class="wv-btn-ghost">Cerrar</button>
            </footer>
        </form>
    </dialog>

    {{-- Modal notas --}}
    <dialog id="wv-notes-modal" class="wv-dialog" aria-labelledby="wv-notes-title">
        <form id="wv-notes-form" class="wv-dialog-card" novalidate>
            <header class="wv-dialog-head">
                <div>
                    <h3 id="wv-notes-title" class="wv-dialog-title">Nota</h3>
                    <p class="wv-dialog-sub" data-notes-meta></p>
                </div>
                <button type="button" class="wv-dialog-close" data-notes-cancel aria-label="Cerrar">×</button>
            </header>
            <div class="wv-dialog-body space-y-3">
                <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300">
                    Nota
                    <textarea
                        id="wv-notes-textarea"
                        name="notes"
                        rows="4"
                        maxlength="2000"
                        class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm text-slate-800 dark:text-slate-100"
                        placeholder="Escribe una nota sobre esta jornada…"
                    ></textarea>
                </label>
                <p class="text-[10px] text-slate-400" data-notes-hint>Se guarda con la jornada. Las modificaciones quedan auditadas.</p>
            </div>
            <footer class="wv-dialog-foot">
                <button type="button" class="wv-btn-ghost" data-notes-cancel>Cancelar</button>
                <button type="submit" class="wv-btn-primary" data-notes-save>Guardar</button>
            </footer>
        </form>
    </dialog>
</div>

<style>
    .wv-table { min-width: 1040px; border-collapse: separate; border-spacing: 0; }
    .wv-row { height: 1px; }
    .wv-sticky-check,
    .wv-sticky-emp {
        position: sticky;
        z-index: 12;
        background: #fff;
    }
    .dark .wv-sticky-check,
    .dark .wv-sticky-emp { background: #1e293b; }
    .wv-sticky-check { left: 0; }
    .wv-sticky-emp { left: 1.75rem; box-shadow: 4px 0 8px -6px rgba(15, 23, 42, 0.35); }

    /* Grupos: Planificado azul · Fichado violeta · Validado turquesa Fintrax */
    .wv-group-plan { background: #EFF6FF; color: #1e3a8a; }
    .wv-group-punch { background: #F3F0FF; color: #5b21b6; }
    .wv-group-valid { background: #EAF8F4; color: #0F8F82; }
    .dark .wv-group-plan { background: rgba(37, 99, 235, 0.14); color: #93c5fd; }
    .dark .wv-group-punch { background: rgba(124, 58, 237, 0.16); color: #c4b5fd; }
    .dark .wv-group-valid { background: rgba(15, 143, 130, 0.16); color: #5eead4; }

    /* Separadores verticales continuos entre grupos */
    .wv-sep-start {
        border-left: 2px solid #cbd5e1 !important;
    }
    .wv-group-plan.wv-sep-start { border-left-color: #93c5fd !important; }
    .wv-group-punch.wv-sep-start { border-left-color: #c4b5fd !important; }
    .wv-group-valid.wv-sep-start { border-left-color: #5eead4 !important; }
    .dark .wv-sep-start { border-left-color: #475569 !important; }
    .dark .wv-group-plan.wv-sep-start { border-left-color: #3b82f6 !important; }
    .dark .wv-group-punch.wv-sep-start { border-left-color: #8b5cf6 !important; }
    .dark .wv-group-valid.wv-sep-start { border-left-color: #14b8a6 !important; }

    thead .wv-sticky-check,
    thead .wv-sticky-emp { z-index: 14; background: #fff; }
    .dark thead .wv-sticky-check,
    .dark thead .wv-sticky-emp { background: #1e293b; }
    thead .wv-group-plan { color: #2563EB; }
    thead .wv-group-punch { color: #7C3AED; }
    thead .wv-group-valid { color: #0F8F82; }
    .dark thead .wv-group-plan { color: #93c5fd; }
    .dark thead .wv-group-punch { color: #c4b5fd; }
    .dark thead .wv-group-valid { color: #5eead4; }

    .wv-stack { display: flex; flex-direction: column; gap: 0.15rem; }
    .wv-pair {
        display: inline-flex;
        flex-wrap: nowrap;
        align-items: center;
        gap: 0.25rem;
        white-space: nowrap;
    }
    .wv-dash { color: #94a3b8; font-weight: 600; font-size: 11px; }
    .wv-plus1 { font-size: 9px; font-weight: 700; color: #7c3aed; }
    .dark .wv-plus1 { color: #c4b5fd; }
    .wv-empty { color: #94a3b8; font-size: 11px; white-space: nowrap; }
    .wv-rule { font-size: 9px; line-height: 1.2; color: #0F8F82; max-width: 11rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .dark .wv-rule { color: #5eead4; }

    .time-chip {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 3.1rem;
        border-radius: 0.4rem;
        padding: 0.12rem 0.35rem;
        font-size: 11px;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
        border: 1px solid transparent;
        cursor: pointer;
        line-height: 1.15;
        white-space: nowrap;
    }
    .time-chip.static { cursor: default; font-weight: 600; min-width: 0; }
    .time-chip.chip-plan {
        background: #DBEAFE;
        color: #2563EB;
        border-color: #93c5fd;
    }
    .time-chip.chip-punch {
        background: #EDE9FE;
        color: #7C3AED;
        border-color: #c4b5fd;
    }
    .time-chip.chip-break {
        background: #ffedd5;
        color: #9a3412;
        border-color: #fdba74;
    }
    .time-chip.is-selected { outline: 2px solid #0F8F82; outline-offset: 1px; }
    .dark .time-chip.chip-plan {
        background: rgba(37, 99, 235, 0.28);
        color: #bfdbfe;
        border-color: rgba(96, 165, 250, 0.5);
    }
    .dark .time-chip.chip-punch {
        background: rgba(124, 58, 237, 0.28);
        color: #ddd6fe;
        border-color: rgba(167, 139, 250, 0.5);
    }
    .dark .time-chip.chip-break {
        background: rgba(249, 115, 22, 0.22);
        color: #fed7aa;
        border-color: rgba(251, 146, 60, 0.4);
    }

    .wv-input-valid {
        width: 5.25rem;
        border-radius: 0.4rem;
        border: 1px solid #5eead4;
        background: #CFF3E9;
        padding: 0.1rem 0.28rem;
        font-size: 11px;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
        line-height: 1.2;
        color: #0F8F82;
    }
    .dark .wv-input-valid {
        background: rgba(15, 143, 130, 0.22);
        border-color: rgba(45, 212, 191, 0.55);
        color: #99f6e4;
    }
    .wv-break-edit {
        display: inline-flex;
        align-items: center;
        gap: 0.2rem;
    }
    .wv-input-break {
        width: 3.1rem;
        border-radius: 0.4rem;
        border: 1px solid #fdba74;
        background: #fff7ed;
        padding: 0.1rem 0.25rem;
        font-size: 11px;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
        color: #9a3412;
        text-align: center;
    }
    .dark .wv-input-break {
        background: rgba(249, 115, 22, 0.18);
        border-color: rgba(251, 146, 60, 0.45);
        color: #fed7aa;
    }
    .wv-break-unit { font-size: 9px; font-weight: 700; color: #9a3412; }
    .dark .wv-break-unit { color: #fdba74; }
    .wv-break-total { font-size: 9px; font-weight: 700; color: #9a3412; line-height: 1.2; }
    .dark .wv-break-total { color: #fdba74; }
    .wv-dur-sub { font-size: 9px; color: #64748b; font-weight: 600; }
    .dark .wv-dur-sub { color: #94a3b8; }
    .wv-inc-mini { font-size: 10px; font-weight: 800; color: #b91c1c; }

    .wv-details {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 0.35rem;
        min-width: 3.5rem;
    }
    .wv-icon-btn {
        position: relative;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 1.7rem;
        height: 1.7rem;
        border-radius: 9999px;
        border: 1px solid transparent;
        background: #f8fafc;
        color: #64748b;
        cursor: pointer;
        transition: background .12s ease, color .12s ease, border-color .12s ease;
    }
    .wv-icon-btn:hover,
    .wv-icon-btn:focus-visible {
        outline: none;
        background: #f1f5f9;
        border-color: #cbd5e1;
    }
    .dark .wv-icon-btn { background: #334155; color: #cbd5e1; }
    .dark .wv-icon-btn:hover,
    .dark .wv-icon-btn:focus-visible { background: #475569; border-color: #64748b; }
    .wv-icon { width: 0.95rem; height: 0.95rem; }
    .wv-icon-badge {
        position: absolute;
        top: -0.3rem;
        right: -0.35rem;
        min-width: 0.95rem;
        height: 0.95rem;
        padding: 0 0.2rem;
        border-radius: 9999px;
        background: #224D5F;
        color: #fff;
        font-size: 9px;
        font-weight: 800;
        line-height: 0.95rem;
        text-align: center;
    }
    .wv-inc-warn { color: #c2410c; background: #ffedd5; border-color: #fdba74; }
    .wv-inc-warn:hover { background: #fed7aa; }
    .dark .wv-inc-warn { color: #fdba74; background: rgba(249,115,22,0.22); border-color: rgba(251,146,60,0.45); }
    .wv-inc-danger { color: #b91c1c; background: #fee2e2; border-color: #fca5a5; }
    .wv-inc-danger:hover { background: #fecaca; }
    .dark .wv-inc-danger { color: #fca5a5; background: rgba(244,63,94,0.22); border-color: rgba(251,113,133,0.45); }
    .wv-inc-danger .wv-icon-badge { background: #b91c1c; }
    .wv-note-btn { color: #224D5F; background: #e0f2f1; border-color: #99f6e4; }
    .dark .wv-note-btn { color: #99f6e4; background: rgba(37,173,159,0.2); border-color: rgba(45,212,191,0.4); }
    .wv-note-add { color: #64748b; border-style: dashed; border-color: #cbd5e1; background: transparent; }
    .dark .wv-note-add { border-color: #64748b; color: #94a3b8; }

    .wv-popover {
        position: fixed;
        z-index: 80;
        max-width: 16rem;
        pointer-events: auto;
    }
    .wv-popover-inner {
        border-radius: 0.75rem;
        background: #fff;
        color: #0f172a;
        padding: 0.55rem 0.7rem;
        box-shadow: 0 10px 28px -12px rgba(15, 23, 42, 0.45);
        border: 1px solid #e2e8f0;
        font-size: 11px;
        line-height: 1.35;
    }
    .dark .wv-popover-inner {
        background: #1e293b;
        color: #e2e8f0;
        border-color: #475569;
    }
    .wv-popover-title { font-weight: 700; font-size: 10px; text-transform: uppercase; letter-spacing: .04em; color: #64748b; margin-bottom: 0.25rem; }
    .dark .wv-popover-title { color: #94a3b8; }
    .wv-popover-body { white-space: pre-wrap; word-break: break-word; }
    .wv-popover-more {
        margin-top: 0.4rem;
        font-size: 10px;
        font-weight: 700;
        color: #25AD9F;
        background: transparent;
        border: 0;
        cursor: pointer;
        padding: 0;
    }
    .wv-popover-item { padding: 0.15rem 0; }
    .wv-popover-item + .wv-popover-item { border-top: 1px solid #f1f5f9; }
    .dark .wv-popover-item + .wv-popover-item { border-top-color: #334155; }
    .wv-popover-danger { color: #b91c1c; font-weight: 600; }
    .dark .wv-popover-danger { color: #fca5a5; }
    .wv-popover-warn { color: #c2410c; }
    .dark .wv-popover-warn { color: #fdba74; }
    .wv-popover-block { display: inline-block; margin-left: 0.25rem; font-size: 9px; font-weight: 800; text-transform: uppercase; color: #b91c1c; }

    .wv-dialog {
        border: 0;
        padding: 0;
        background: transparent;
        max-width: 26rem;
        width: calc(100vw - 2rem);
    }
    .wv-dialog::backdrop { background: rgba(15, 23, 42, 0.45); }
    .wv-dialog-card {
        border-radius: 1rem;
        background: #fff;
        box-shadow: 0 20px 40px -20px rgba(15,23,42,.5);
        overflow: hidden;
        border: 1px solid #e2e8f0;
    }
    .dark .wv-dialog-card { background: #1e293b; border-color: #334155; }
    .wv-dialog-head {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 0.75rem;
        padding: 0.9rem 1rem 0.55rem;
        border-bottom: 1px solid #f1f5f9;
    }
    .dark .wv-dialog-head { border-bottom-color: #334155; }
    .wv-dialog-title { font-size: 0.95rem; font-weight: 700; color: #0f172a; }
    .dark .wv-dialog-title { color: #f8fafc; }
    .wv-dialog-sub { margin-top: 0.15rem; font-size: 11px; color: #64748b; }
    .dark .wv-dialog-sub { color: #94a3b8; }
    .wv-dialog-close {
        border: 0;
        background: transparent;
        font-size: 1.25rem;
        line-height: 1;
        color: #64748b;
        cursor: pointer;
        padding: 0.1rem 0.35rem;
    }
    .wv-dialog-body { padding: 0.85rem 1rem; font-size: 13px; color: #334155; }
    .dark .wv-dialog-body { color: #cbd5e1; }
    .wv-dialog-foot {
        display: flex;
        align-items: center;
        justify-content: flex-end;
        gap: 0.5rem;
        padding: 0.65rem 1rem 0.9rem;
        border-top: 1px solid #f1f5f9;
    }
    .dark .wv-dialog-foot { border-top-color: #334155; }
    .wv-dialog-link {
        margin-right: auto;
        font-size: 12px;
        font-weight: 700;
        color: #25AD9F;
        text-decoration: none;
    }
    .wv-dialog-link:hover { text-decoration: underline; }
    .wv-inc-row {
        display: flex;
        gap: 0.5rem;
        align-items: flex-start;
        padding: 0.45rem 0;
        border-bottom: 1px solid #f1f5f9;
        font-size: 12px;
    }
    .dark .wv-inc-row { border-bottom-color: #334155; }
    .wv-inc-row:last-child { border-bottom: 0; }
    .wv-inc-dot {
        margin-top: 0.3rem;
        width: 0.45rem;
        height: 0.45rem;
        border-radius: 9999px;
        flex-shrink: 0;
        background: #f97316;
    }
    .wv-inc-dot.is-danger { background: #ef4444; }
    .wv-inc-block-tag {
        display: inline-block;
        margin-top: 0.2rem;
        font-size: 9px;
        font-weight: 800;
        text-transform: uppercase;
        letter-spacing: .03em;
        color: #b91c1c;
        background: #fee2e2;
        border-radius: 9999px;
        padding: 0.1rem 0.4rem;
    }
    .dark .wv-inc-block-tag { background: rgba(244,63,94,0.25); color: #fda4af; }

    .wv-btn-primary {
        border-radius: 0.45rem;
        background: #25AD9F;
        padding: 0.28rem 0.55rem;
        font-size: 11px;
        font-weight: 700;
        color: #fff;
        border: 0;
        cursor: pointer;
    }
    .wv-btn-primary:disabled {
        opacity: 0.45;
        cursor: not-allowed;
    }
    .wv-btn-secondary {
        border-radius: 0.45rem;
        background: #224D5F;
        padding: 0.28rem 0.55rem;
        font-size: 11px;
        font-weight: 700;
        color: #fff;
        border: 0;
        cursor: pointer;
    }
    .wv-btn-ghost {
        list-style: none;
        cursor: pointer;
        border-radius: 0.45rem;
        border: 1px solid #e2e8f0;
        padding: 0.28rem 0.45rem;
        font-size: 11px;
        font-weight: 700;
        color: #475569;
        background: transparent;
    }
    .dark .wv-btn-ghost { border-color: #475569; color: #cbd5e1; }
    .source-planned { color: #0f766e; font-weight: 600; }
    .source-punched { color: #224D5F; font-weight: 600; }
    .source-manual { color: #b45309; font-weight: 600; }
    details > summary::-webkit-details-marker { display: none; }
    .sr-only {
        position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px;
        overflow: hidden; clip: rect(0,0,0,0); white-space: nowrap; border: 0;
    }
</style>

<script src="{{ asset('workforce/js/workday-validation.js') }}?v=8" defer></script>
@endsection
