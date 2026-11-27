@extends('layouts.app')

@section('title', 'Control horario · Jornada')

@section('content')
@php
    use App\Support\Workforce\TimeControlNav;
    use App\Workforce\ValidationStatus;
    $rowsByDate = collect($payload['rows'])->groupBy('work_date');
    $viewMode = $viewMode ?? 'programados';
    $tabContext = [
        'store_id' => $store->id,
        'employee_id' => $employeeId,
        'week' => $weekStart->toDateString(),
        'status' => $statusFilter,
        'day' => request('day'),
        'view' => $viewMode,
    ];
    $canCorrect = $canCorrect ?? false;
    $activeDay = request('day') ?: collect($payload['days'])->firstWhere('pending_count', '>', 0)['date']
        ?? ($payload['days'][0]['date'] ?? $weekStart->toDateString());
    $confirmedCount = collect($payload['rows'])->where('status', ValidationStatus::RECONCILED)->count();
    $reviewableCount = collect($payload['rows'])->filter(fn ($r) =>
        ($r['planned']['intervals'] ?? []) !== [] || ($r['punched']['intervals'] ?? []) !== []
    )->count();
    $weekNumber = $weekNumber ?? (int) $weekStart->isoWeek();
    $absencesByDate = collect($absencesRows ?? [])->groupBy('work_date');
@endphp
<div
    id="validation-app"
    class="tc-compact space-y-2"
    data-csrf="{{ $csrf }}"
    data-store-id="{{ $store->id }}"
    data-week="{{ $weekStart->toDateString() }}"
    data-timezone="Europe/Madrid"
    data-can-propose="{{ $canPropose ? '1' : '0' }}"
    data-can-reconcile="{{ $canReconcile ? '1' : '0' }}"
    data-can-correct="{{ $canCorrect ? '1' : '0' }}"
    data-propose-url="{{ route('workforce.validations.propose') }}"
    data-confirm-url="{{ route('workforce.validations.confirm') }}"
    data-confirm-manual-url="{{ route('workforce.validations.confirm-manual') }}"
    data-bulk-preview-url="{{ route('workforce.validations.bulk-preview') }}"
    data-bulk-review-url="{{ route('workforce.validations.bulk-review') }}"
    data-bulk-confirm-url="{{ route('workforce.validations.bulk-confirm') }}"
    data-bulk-reconcile-url="{{ route('workforce.validations.reconcile-bulk') }}"
    data-active-day="{{ $activeDay }}"
>
    <div class="rounded-xl bg-white dark:bg-slate-800 ring-1 ring-slate-200/80 dark:ring-slate-700 overflow-visible relative z-20">
        <div class="flex flex-wrap items-center gap-2 px-3 py-2 border-b border-slate-100 dark:border-slate-700">
            @include('workforce.admin.time-control._week_picker', [
                'weekStart' => $weekStart,
                'weekEnd' => $weekEnd,
                'weekNumber' => $weekNumber,
                'baseUrl' => route('workforce.validations.index'),
                'keepParams' => array_filter([
                    'store_id' => $store->id,
                    'view' => $viewMode,
                    'status' => $statusFilter,
                    'day' => $activeDay,
                ]),
            ])
            <div class="flex-1 flex justify-center min-w-[14rem]">
                @include('workforce.admin.time-control._tabs', ['activeTab' => TimeControlNav::TAB_JORNADA, 'tabContext' => $tabContext, 'centered' => true])
            </div>
            <div class="flex items-center gap-1.5 ml-auto">
                <form method="GET" class="flex items-center gap-1.5" id="tc-jornada-filters">
                    <select name="store_id" class="tc-mini-input" onchange="this.form.submit()" title="Establecimiento" aria-label="Establecimiento">
                        @foreach($stores as $s)
                            <option value="{{ $s->id }}" @selected((int)$store->id === (int)$s->id)>{{ $s->name }}</option>
                        @endforeach
                    </select>
                    <select name="status" class="tc-mini-input" onchange="this.form.submit()" title="Estado" aria-label="Estado">
                        <option value="">Estado</option>
                        @foreach($statuses as $st)
                            <option value="{{ $st }}" @selected($statusFilter === $st)>{{ ValidationStatus::label($st) }}</option>
                        @endforeach
                    </select>
                    <input type="hidden" name="week" value="{{ $weekStart->toDateString() }}">
                    <input type="hidden" name="view" value="{{ $viewMode }}">
                    <input type="hidden" name="day" id="filter-day" value="{{ $activeDay }}">
                </form>
                @if($canExport ?? false)
                    <button type="button" data-open-export class="tc-icon-btn" title="Descargar fichajes" aria-label="Descargar fichajes">
                        <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor"><path d="M10 3a1 1 0 011 1v7.586l2.293-2.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4A1 1 0 116.707 9.293L9 11.586V4a1 1 0 011-1z"/><path d="M4 15a1 1 0 011-1h10a1 1 0 110 2H5a1 1 0 01-1-1z"/></svg>
                    </button>
                @endif
                @if($canReconcile)
                    <span class="text-[11px] text-slate-500 tabular-nums hidden" data-bulk-selected-count>0 seleccionadas</span>
                    <button type="button" id="btn-bulk-reconcile" class="rounded-lg bg-[#25AD9F] px-3 py-1.5 text-xs font-bold text-white hover:opacity-90 disabled:opacity-40" disabled>Confirmar seleccionadas</button>
                @endif
            </div>
        </div>
    </div>

    <div class="flex flex-col gap-2 lg:flex-row lg:items-stretch">
        <nav class="lg:w-[9.5rem] shrink-0 flex lg:flex-col gap-0.5 overflow-x-auto lg:overflow-visible" aria-label="Días de la semana" id="day-nav">
            @foreach($payload['days'] as $day)
                @php
                    $dayRows = $rowsByDate->get($day['date'], collect());
                    $dayPending = (int) ($day['pending_count'] ?? $dayRows->where('status', '!=', ValidationStatus::RECONCILED)->count());
                    $dayDone = $dayRows->where('status', ValidationStatus::RECONCILED)->count();
                    $dayReviewable = $dayRows->filter(fn ($r) => ($r['planned']['intervals'] ?? []) !== [] || ($r['punched']['intervals'] ?? []) !== [])->count();
                    $isActive = $activeDay === $day['date'];
                    $dayLabel = \Carbon\CarbonImmutable::parse($day['date'])->locale('es')->isoFormat('dddd D MMM');
                    $allOk = $dayReviewable > 0 && $dayDone === $dayReviewable;
                @endphp
                <button
                    type="button"
                    class="day-chip shrink-0 flex items-center justify-between gap-2 rounded-lg px-2.5 py-2 text-left text-xs transition w-full min-w-[8.5rem]
                        {{ $isActive
                            ? 'bg-[#25AD9F]/12 text-[#224D5F] dark:text-brand-200 font-semibold ring-1 ring-[#25AD9F]'
                            : 'text-slate-700 dark:text-slate-200 hover:bg-slate-100 dark:hover:bg-slate-800' }}"
                    data-day="{{ $day['date'] }}"
                    data-pending="{{ $dayPending }}"
                >
                    <span class="capitalize truncate">{{ $dayLabel }}</span>
                    @if($allOk)
                        <span class="tc-day-check is-done" title="Día confirmado">✓</span>
                    @elseif($dayReviewable > 0)
                        <span class="tc-day-check" title="{{ $dayPending }} pendientes">○</span>
                    @else
                        <span class="tc-day-check is-empty">○</span>
                    @endif
                </button>
            @endforeach
        </nav>

        <div class="min-w-0 flex-1 space-y-2">
            <div class="flex flex-wrap items-center gap-3 px-1">
                <div class="flex gap-3 text-sm" role="tablist">
                    <a href="{{ route('workforce.validations.index', array_filter(['store_id' => $store->id, 'week' => $weekStart->toDateString(), 'day' => $activeDay, 'status' => $statusFilter, 'view' => 'programados'])) }}"
                       @class(['font-semibold', 'text-[#25AD9F] border-b-2 border-[#25AD9F] pb-0.5' => $viewMode === 'programados', 'text-slate-500 hover:text-slate-800 dark:hover:text-slate-200' => $viewMode !== 'programados'])>
                        Programados ({{ $programadosCount ?? 0 }})
                    </a>
                    <a href="{{ route('workforce.validations.index', array_filter(['store_id' => $store->id, 'week' => $weekStart->toDateString(), 'day' => $activeDay, 'status' => $statusFilter, 'view' => 'ausencias'])) }}"
                       @class(['font-semibold', 'text-[#25AD9F] border-b-2 border-[#25AD9F] pb-0.5' => $viewMode === 'ausencias', 'text-slate-500 hover:text-slate-800 dark:hover:text-slate-200' => $viewMode !== 'ausencias'])>
                        Ausencias programadas ({{ $ausenciasCount ?? 0 }})
                    </a>
                </div>
                <p class="text-[11px] text-sky-800 dark:text-sky-200 bg-sky-50 dark:bg-sky-900/30 rounded-md px-2 py-1">
                    Pendiente de validación: <strong>{{ $confirmedCount }}/{{ max($reviewableCount, 0) }}</strong> jornadas confirmadas.
                    Pulsa una hora para cuadrar Validado; no altera fichajes.
                </p>
            </div>
    @if($viewMode === 'ausencias')
        @foreach($payload['days'] as $day)
            @php $dayAbs = $absencesByDate->get($day['date'], collect()); @endphp
            <section
                class="day-panel rounded-xl bg-white dark:bg-slate-800 ring-1 ring-slate-200/80 dark:ring-slate-700 overflow-hidden {{ $activeDay === $day['date'] ? '' : 'hidden' }}"
                data-day-panel="{{ $day['date'] }}"
            >
                <div class="border-b border-slate-100 dark:border-slate-700 px-3 py-1.5">
                    <h2 class="text-xs font-bold text-slate-800 dark:text-slate-100 capitalize">Ausencias · {{ $day['label'] }}</h2>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="text-left text-[10px] uppercase tracking-wide text-slate-500 border-b border-slate-200 dark:border-slate-700">
                                <th class="px-3 py-2">Empleado</th>
                                <th class="px-3 py-2">Tipo</th>
                                <th class="px-3 py-2">Periodo</th>
                                <th class="px-3 py-2">Duración cobertura</th>
                                <th class="px-3 py-2">Estado</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($dayAbs as $abs)
                                <tr class="border-b border-slate-50 dark:border-slate-700/70">
                                    <td class="px-3 py-2 font-semibold text-slate-800 dark:text-slate-100">{{ $abs['employee_name'] }}</td>
                                    <td class="px-3 py-2 text-slate-600 dark:text-slate-300">{{ $abs['type_name'] }}</td>
                                    <td class="px-3 py-2 tabular-nums text-slate-600 dark:text-slate-300">{{ $abs['period'] }}</td>
                                    <td class="px-3 py-2">
                                        <span class="text-slate-700 dark:text-slate-200">{{ $abs['duration_label'] }}</span>
                                        <span @class([
                                            'ml-1 inline-flex rounded-full px-1.5 py-0.5 text-[9px] font-semibold',
                                            'bg-emerald-50 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300' => $abs['coverage'] === 'included',
                                            'bg-slate-100 text-slate-600 dark:bg-slate-700 dark:text-slate-300' => $abs['coverage'] === 'neutral',
                                            'bg-amber-50 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300' => $abs['coverage'] === 'excluded',
                                        ])>{{ $abs['coverage_label'] }}</span>
                                    </td>
                                    <td class="px-3 py-2 text-slate-500">{{ $abs['status_label'] }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="px-4 py-8 text-center text-slate-500">Sin ausencias programadas este día.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        @endforeach
    @else
    @foreach($payload['days'] as $day)
        @php
            $dayRows = $rowsByDate->get($day['date'], collect())->filter(function ($r) {
                // Programados: solo jornadas con turno o fichaje (libres/ausencias van a la otra pestaña).
                return ($r['planned']['intervals'] ?? []) !== []
                    || ($r['punched']['intervals'] ?? []) !== [];
            })->values();
        @endphp
        <section
            class="day-panel rounded-xl bg-white dark:bg-slate-800 ring-1 ring-slate-200/80 dark:ring-slate-700 overflow-hidden {{ $activeDay === $day['date'] ? '' : 'hidden' }}"
            data-day-panel="{{ $day['date'] }}"
        >
            <div class="flex items-center justify-between border-b border-slate-100 dark:border-slate-700 px-3 py-1.5">
                <h2 class="text-xs font-bold text-slate-800 dark:text-slate-100 uppercase tracking-wide">{{ $day['label'] }}</h2>
                <span class="text-[11px] text-slate-500">Pendientes: {{ $day['pending_count'] ?? $dayRows->where('status', '!=', ValidationStatus::RECONCILED)->count() }}</span>
            </div>
            <div class="overflow-x-auto wv-scroll">
                <table class="wv-table w-full" data-layout="horizontal-intervals">
                    <colgroup>
                        <col class="wv-col-check">
                        <col class="wv-col-emp">
                        <col class="wv-col-time">
                        <col class="wv-col-break">
                        <col class="wv-col-time">
                        <col class="wv-col-break">
                        <col class="wv-col-valid-time">
                        <col class="wv-col-valid-break">
                        <col class="wv-col-dur">
                        <col class="wv-col-comp">
                        <col class="wv-col-det">
                        <col class="wv-col-act">
                    </colgroup>
                    <thead>
                        <tr class="wv-head text-left uppercase tracking-wide border-b border-slate-200/80 dark:border-slate-700">
                            <th class="wv-sticky-check wv-col-check"><input type="checkbox" class="day-select-all" data-date="{{ $day['date'] }}" aria-label="Seleccionar día"></th>
                            <th class="wv-sticky-emp wv-col-emp text-slate-500 dark:text-slate-400">Empleado</th>
                            <th class="wv-group-plan wv-sep-start text-center font-bold tracking-wider" colspan="2">Planificado</th>
                            <th class="wv-group-punch wv-sep-start text-center font-bold tracking-wider" colspan="2">Fichado</th>
                            <th class="wv-group-valid wv-sep-start text-center font-bold tracking-wider" colspan="2">Validado</th>
                            <th class="wv-sep-start wv-col-dur text-slate-500 dark:text-slate-400">Duración</th>
                            <th class="wv-sep-start wv-col-comp text-center text-slate-500 dark:text-slate-400" title="Tiempo computable del motor diario (informativo)">Computable</th>
                            <th class="wv-col-det text-center text-slate-500 dark:text-slate-400">Detalles</th>
                            <th class="wv-col-act text-slate-500 dark:text-slate-400">Acciones</th>
                        </tr>
                        <tr class="wv-subhead text-left uppercase tracking-wide text-slate-500 dark:text-slate-400 border-b border-slate-200/80 dark:border-slate-700">
                            <th class="wv-sticky-check"></th>
                            <th class="wv-sticky-emp"></th>
                            <th class="wv-group-plan wv-sep-start wv-col-time whitespace-nowrap">Horario</th>
                            <th class="wv-group-plan wv-col-break">Descanso</th>
                            <th class="wv-group-punch wv-sep-start wv-col-time whitespace-nowrap">Horario</th>
                            <th class="wv-group-punch wv-col-break">Descanso</th>
                            <th class="wv-group-valid wv-sep-start wv-col-valid-time whitespace-nowrap">Horario</th>
                            <th class="wv-group-valid wv-col-valid-break">Descanso</th>
                            <th class="wv-sep-start"></th>
                            <th class="wv-sep-start text-center">Diff. horario</th>
                            <th class="text-center">Inc. · Notas</th>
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
                                $canManualConfirm = (bool) ($row['can_manual_confirm'] ?? false);
                                $bulkBucket = (string) ($row['bulk_bucket'] ?? 'blocked');
                                $bulkSelectable = (bool) ($row['bulk_selectable'] ?? false);
                                $hasBlockingIncident = (
                                        in_array($row['status'], ['with_incident', 'correction_pending'], true)
                                        || collect($rowIncidents)->contains(fn ($i) => $incidentDanger((string) $i))
                                    ) && ! $canManualConfirm;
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
                                    <input
                                        type="checkbox"
                                        class="row-check"
                                        value="{{ $row['key'] }}"
                                        data-employee-id="{{ $row['employee_id'] }}"
                                        data-work-date="{{ $row['work_date'] }}"
                                        data-validation-id="{{ $row['validation_id'] ?? '' }}"
                                        data-lock-version="{{ $row['lock_version'] ?? 1 }}"
                                        data-bucket="{{ $bulkBucket }}"
                                        data-can-bulk="{{ $row['can_bulk'] ? '1' : '0' }}"
                                        data-can-manual="{{ $canManualConfirm ? '1' : '0' }}"
                                        @disabled(! $bulkSelectable)
                                    >
                                </td>
                                <td class="wv-sticky-emp wv-col-emp align-middle">
                                    <div class="flex items-center gap-1.5 min-w-0">
                                        <span class="wv-emp-name truncate" title="{{ $row['employee_name'] }}">{{ $row['employee_name'] }}</span>
                                        <span @class([
                                            'shrink-0 inline-flex rounded-full px-1.5 py-0.5 text-[9px] font-semibold leading-none',
                                            'bg-slate-100 text-slate-600 dark:bg-slate-700 dark:text-slate-300' => $row['status'] === 'pending',
                                            'bg-emerald-50 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300' => in_array($row['status'], ['no_discrepancy', 'reconciled'], true),
                                            'bg-amber-50 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300' => in_array($row['status'], ['with_differences', 'correction_pending', 'reopened'], true),
                                            'bg-rose-50 text-rose-700 dark:bg-rose-900/30 dark:text-rose-300' => $row['status'] === 'with_incident',
                                        ]) title="{{ $row['match_status_label'] }}">{{ $row['status_label'] }}</span>
                                        @if(!empty($row['manual_confirmation_label']))
                                            <span class="shrink-0 inline-flex rounded px-1 py-0.5 text-[9px] font-medium text-slate-500 dark:text-slate-400 ring-1 ring-slate-200 dark:ring-slate-600" title="{{ $row['manual_confirmation_label'] }}">Manual</span>
                                        @endif
                                    </div>
                                </td>
                                <td class="px-1.5 py-1 wv-group-plan wv-sep-start align-middle">
                                    <div class="wv-stack" data-layout="horizontal-intervals">
                                        @forelse($row['planned']['intervals'] as $idx => $interval)
                                            <div class="wv-pair" data-interval-index="{{ $idx }}">
                                                <button type="button" class="time-chip chip-plan chip-in" data-role="start" data-interval-index="{{ $idx }}" data-value="{{ $interval['starts_at'] }}" data-source="planned" title="Entrada planificada">{{ $interval['start_label'] ?? '—' }}</button>
                                                <span class="wv-dash" aria-hidden="true">–</span>
                                                <button type="button" class="time-chip chip-plan chip-out" data-role="end" data-interval-index="{{ $idx }}" data-value="{{ $interval['ends_at'] }}" data-source="planned" title="Salida planificada">{{ $interval['end_label'] ?? '—' }}</button>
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
                                                <button type="button" class="time-chip chip-punch chip-in" data-role="start" data-interval-index="{{ $idx }}" data-value="{{ $interval['starts_at'] }}" data-source="punched" title="Entrada fichada intervalo {{ $idx + 1 }}">{{ $interval['start_label'] ?? '—' }}</button>
                                                <span class="wv-dash" aria-hidden="true">–</span>
                                                @if(!empty($interval['ends_at']))
                                                    <button type="button" class="time-chip chip-punch chip-out" data-role="end" data-interval-index="{{ $idx }}" data-value="{{ $interval['ends_at'] }}" data-source="punched" title="Salida fichada intervalo {{ $idx + 1 }}">{{ $interval['end_label'] ?? '—' }}</button>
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
                                    @php
                                        $punchBreakDetail = collect($row['punched']['breaks'] ?? [])->map(function ($br) {
                                            return trim(($br['start_label'] ?? '').(($br['end_label'] ?? null) ? '–'.$br['end_label'] : ($br['start'] ? '–…' : '')));
                                        })->filter()->implode(' · ');
                                    @endphp
                                    <span class="time-chip chip-break static" title="{{ $punchBreakDetail !== '' ? 'Desglose: '.$punchBreakDetail : 'Sin pausas registradas' }}">
                                        {{ $row['punched']['breaks_label'] ?? '—' }}
                                    </span>
                                </td>
                                <td class="wv-group-valid wv-sep-start wv-col-valid-time">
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
                                <td class="wv-group-valid wv-col-valid-break">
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
                                    title="Trabajado (intervalos registrados){{ ($row['punched']['elapsed_hours_label'] ?? null) ? ' · Transcurrido '.$row['punched']['elapsed_hours_label'] : '' }}{{ ($row['punched']['break_hours_label'] ?? null) && ($row['punched']['break_hours_label'] !== '—') ? ' · Pausas '.$row['punched']['break_hours_label'] : '' }} · distinto del tiempo computable">
                                    <div>{{ $row['duration_label'] }}</div>
                                    @if(($row['punched']['elapsed_hours_label'] ?? '—') !== '—' && ($row['punched']['elapsed_hours_label'] ?? null) !== ($row['punched']['worked_hours_label'] ?? null) && count($row['punched']['intervals'] ?? []) > 1)
                                        <div class="wv-dur-sub">transc. {{ $row['punched']['elapsed_hours_label'] }}</div>
                                    @endif
                                </td>
                                @php $daily = $row['daily_labor'] ?? null; @endphp
                                <td class="px-1.5 py-1 wv-sep-start align-middle text-center whitespace-nowrap">
                                    @if($daily)
                                        <div class="tabular-nums text-xs font-semibold text-slate-900 dark:text-slate-100" title="Tiempo computable (no es Validado)">{{ $daily['computable_label'] }}</div>
                                        <div class="tabular-nums text-[10px] text-slate-500 dark:text-slate-400" title="Diferencia informativa vs horario">{{ $daily['diff_vs_planned_label'] }}</div>
                                        @if(!empty($daily['is_definitive']))
                                            <span class="inline-flex mt-0.5 rounded-full bg-emerald-50 dark:bg-emerald-900/30 px-1.5 py-0.5 text-[9px] font-semibold text-emerald-700 dark:text-emerald-300">Listo</span>
                                        @else
                                            <span class="inline-flex mt-0.5 rounded-full bg-amber-50 dark:bg-amber-900/30 px-1.5 py-0.5 text-[9px] font-semibold text-amber-700 dark:text-amber-300" title="{{ implode(' · ', $daily['review_reasons'] ?? []) }}">{{ $daily['status_label'] }}</span>
                                        @endif
                                    @else
                                        <span class="text-[10px] text-slate-400">—</span>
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
                                        @if($canReconcile && ($row['validation_id'] || $canManualConfirm || $canPropose))
                                            <button
                                                type="button"
                                                class="btn-reconcile wv-btn-primary"
                                                data-id="{{ $row['validation_id'] }}"
                                                data-lock="{{ $row['lock_version'] }}"
                                                data-manual="{{ $canManualConfirm ? '1' : '0' }}"
                                                @disabled($hasBlockingIncident)
                                                title="{{ $hasBlockingIncident ? 'Hay incidencias que bloquean la confirmación' : ($canManualConfirm ? 'Confirmar sin fichajes (requiere motivo)' : 'Confirmar jornada') }}"
                                            >Confirmar</button>
                                        @elseif($canPropose)
                                            <button type="button" class="btn-save-proposal wv-btn-secondary">Guardar</button>
                                        @endif
                                        <details class="relative">
                                            <summary class="wv-btn-ghost" title="Más acciones" aria-label="Más acciones">···</summary>
                                            <div class="absolute right-0 z-30 mt-1 w-48 rounded-xl bg-white dark:bg-slate-800 py-1 shadow-lg ring-1 ring-slate-200 dark:ring-slate-600">
                                                @if($canPropose)
                                                    <button type="button" class="btn-fill-planned block w-full px-3 py-2 text-left text-xs hover:bg-slate-50 dark:hover:bg-slate-700">Usar horas planificadas</button>
                                                    <button type="button" class="btn-save-proposal block w-full px-3 py-2 text-left text-xs hover:bg-slate-50 dark:hover:bg-slate-700">Guardar propuesta</button>
                                                    @if(!empty($row['workday_id']))
                                                        <button type="button" class="btn-confirm-correction block w-full px-3 py-2 text-left text-xs hover:bg-slate-50 dark:hover:bg-slate-700">Confirmar c/ corrección</button>
                                                    @endif
                                                @endif
                                                @if($correctionUrl)
                                                    <a href="{{ $correctionUrl }}" class="block w-full px-3 py-2 text-left text-xs hover:bg-slate-50 dark:hover:bg-slate-700">Solicitar corrección</a>
                                                @endif
                                                @if(! empty($row['workday_id']))
                                                    <a href="{{ route('workforce.workdays.show', $row['workday_id']) }}" class="block w-full px-3 py-2 text-left text-xs hover:bg-slate-50 dark:hover:bg-slate-700">Fichajes originales</a>
                                                    <a href="{{ route('workforce.corrections.index', ['store_id' => $store->id, 'employee_id' => $row['employee_id'], 'date_from' => $row['work_date'], 'date_to' => $row['work_date']]) }}" class="block w-full px-3 py-2 text-left text-xs hover:bg-slate-50 dark:hover:bg-slate-700">Historial correcciones</a>
                                                @endif
                                                @if(! empty($daily['show_url']))
                                                    <a href="{{ $daily['show_url'] }}" class="block w-full px-3 py-2 text-left text-xs hover:bg-slate-50 dark:hover:bg-slate-700">Detalle cálculo diario</a>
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
                                <td colspan="12" class="px-4 py-8 text-center text-slate-500">Sin jornadas ni turnos este día.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    @endforeach
    @endif
        </div>{{-- /main column --}}
    </div>{{-- /flex layout --}}

    @if($canExport ?? false)
        @include('workforce.admin.time-control._export_modal', [
            'exportEmployees' => $employees,
            'exportStoreId' => $store->id,
            'exportFrom' => $weekStart->toDateString(),
            'exportTo' => $weekEnd->toDateString(),
        ])
    @endif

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

    @include('workforce.admin.time-control._bulk_confirm_modal')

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

@include('workforce.admin.validations._table_styles')


<script src="{{ asset('workforce/js/workday-validation.js') }}?v=9" defer></script>
@endsection
