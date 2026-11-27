@extends('layouts.app')

@section('title', 'Control horario · Empleados')

@section('content')
@php
    use App\Support\Workforce\TimeControlNav;
    use App\Workforce\ValidationStatus;
    $periodMode = $periodMode ?? 'week';
    $monthInput = $monthInput ?? $weekStart->format('Y-m');
    $tabContext = [
        'store_id' => $store->id,
        'employee_id' => $employeeId,
        'week' => $weekStart->toDateString(),
        'period' => $periodMode === 'month' ? 'month' : null,
        'month' => $periodMode === 'month' ? $monthInput : null,
    ];
    $rowsByDate = collect($payload['rows'] ?? [])->groupBy('work_date');
    $weekRows = collect($payload['days'] ?? [])
        ->flatMap(fn ($day) => ($rowsByDate->get($day['date'], collect()))->map(fn ($row) => array_merge($row, ['_day_label' => $day['label'] ?? $day['date']])))
        ->values();
    if ($weekRows->isEmpty() && $rowsByDate->isNotEmpty()) {
        $weekRows = $rowsByDate->flatten(1)->values();
    }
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
    data-active-day=""
>
    <div class="rounded-xl bg-white dark:bg-slate-800 ring-1 ring-slate-200/80 dark:ring-slate-700 overflow-visible relative z-20">
        <div class="flex flex-wrap items-center gap-2 px-3 py-2 border-b border-slate-100 dark:border-slate-700">
            @if($periodMode === 'month')
                <div class="flex items-center gap-1.5 text-sm">
                    <a href="{{ route('workforce.time-control.employees', array_filter(['store_id' => $store->id, 'employee_id' => $employeeId, 'period' => 'month', 'month' => $prevMonth, 'q' => $search ?: null])) }}" class="tc-icon-btn" title="Mes anterior" aria-label="Mes anterior">‹</a>
                    <span class="font-semibold capitalize text-slate-800 dark:text-slate-100 min-w-[8rem] text-center">{{ ($monthStart ?? $weekStart)->locale('es')->isoFormat('MMMM YYYY') }}</span>
                    <a href="{{ route('workforce.time-control.employees', array_filter(['store_id' => $store->id, 'employee_id' => $employeeId, 'period' => 'month', 'month' => $nextMonth, 'q' => $search ?: null])) }}" class="tc-icon-btn" title="Mes siguiente" aria-label="Mes siguiente">›</a>
                </div>
            @else
                @include('workforce.admin.time-control._week_picker', [
                    'weekStart' => $weekStart,
                    'weekEnd' => $weekEnd,
                    'weekNumber' => $weekNumber,
                    'baseUrl' => route('workforce.time-control.employees'),
                    'keepParams' => array_filter([
                        'store_id' => $store->id,
                        'employee_id' => $employeeId,
                        'q' => $search ?: null,
                    ]),
                ])
            @endif
            <div class="flex-1 flex justify-center min-w-[14rem]">
                @include('workforce.admin.time-control._tabs', ['activeTab' => TimeControlNav::TAB_EMPLEADOS, 'tabContext' => $tabContext, 'centered' => true])
            </div>
            <div class="flex items-center gap-1.5 ml-auto">
                <form method="GET" class="flex items-center gap-1.5">
                    <select name="store_id" class="tc-mini-input" onchange="this.form.submit()" title="Establecimiento" aria-label="Establecimiento">
                        @foreach($stores as $s)
                            <option value="{{ $s->id }}" @selected((int)$store->id === (int)$s->id)>{{ $s->name }}</option>
                        @endforeach
                    </select>
                    <input type="hidden" name="week" value="{{ $weekStart->toDateString() }}">
                    <input type="hidden" name="employee_id" value="{{ $employeeId }}">
                    @if($periodMode === 'month')
                        <input type="hidden" name="period" value="month">
                        <input type="hidden" name="month" value="{{ $monthInput }}">
                    @endif
                    @if($search)<input type="hidden" name="q" value="{{ $search }}">@endif
                </form>
                @if($employeeId)
                    @if($periodMode === 'month')
                        <a href="{{ route('workforce.time-control.employees', array_filter(['store_id' => $store->id, 'employee_id' => $employeeId, 'week' => $weekStart->toDateString(), 'q' => $search ?: null])) }}" class="rounded-lg px-2.5 py-1.5 text-[11px] font-semibold ring-1 ring-slate-200 dark:ring-slate-600 text-slate-600 dark:text-slate-300">Semana</a>
                    @else
                        <a href="{{ route('workforce.time-control.employees', array_filter(['store_id' => $store->id, 'employee_id' => $employeeId, 'period' => 'month', 'month' => $monthInput, 'q' => $search ?: null])) }}" class="rounded-lg px-2.5 py-1.5 text-[11px] font-semibold ring-1 ring-slate-200 dark:ring-slate-600 text-slate-600 dark:text-slate-300" title="Revisar todo el mes">Revisar mes</a>
                    @endif
                @endif
                @if($canExport ?? false)
                    <button type="button" data-open-export class="tc-icon-btn" title="Descargar fichajes" aria-label="Descargar fichajes">
                        <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor"><path d="M10 3a1 1 0 011 1v7.586l2.293-2.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4A1 1 0 116.707 9.293L9 11.586V4a1 1 0 011-1z"/><path d="M4 15a1 1 0 011-1h10a1 1 0 110 2H5a1 1 0 01-1-1z"/></svg>
                    </button>
                @endif
                @if($canReconcile && $employeeId)
                    <span class="text-[11px] text-slate-500 tabular-nums hidden" data-bulk-selected-count>0 seleccionadas</span>
                    <button type="button" id="btn-bulk-reconcile" class="rounded-lg bg-[#25AD9F] px-3 py-1.5 text-xs font-bold text-white disabled:opacity-40" disabled>Confirmar seleccionadas</button>
                @endif
            </div>
        </div>
    </div>

    @include('workforce.admin.time-control._month_status', ['monthStatus' => $monthStatus ?? null])

    <div class="flex flex-col gap-2 lg:flex-row lg:items-start">
        <aside class="lg:w-56 shrink-0 rounded-xl bg-white dark:bg-slate-800 ring-1 ring-slate-200/80 dark:ring-slate-700 overflow-hidden" aria-label="Empleados">
            <form method="GET" class="p-2 border-b border-slate-100 dark:border-slate-700">
                <input type="hidden" name="store_id" value="{{ $store->id }}">
                <input type="hidden" name="week" value="{{ $weekStart->toDateString() }}">
                <input type="search" name="q" value="{{ $search }}" placeholder="Buscar empleado..." class="w-full rounded-lg border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-2.5 py-1.5 text-sm" aria-label="Buscar empleado">
            </form>
            <ul class="max-h-[36rem] overflow-y-auto" role="listbox" aria-label="Lista de empleados">
                @forelse($employeeSummaries as $emp)
                    @php $isSel = (int) $employeeId === (int) $emp['id']; @endphp
                    <li role="option" aria-selected="{{ $isSel ? 'true' : 'false' }}">
                        <a href="{{ route('workforce.time-control.employees', array_filter([
                                'store_id' => $store->id,
                                'week' => $weekStart->toDateString(),
                                'employee_id' => $emp['id'],
                                'q' => $search ?: null,
                                'period' => $periodMode === 'month' ? 'month' : null,
                                'month' => $periodMode === 'month' ? $monthInput : null,
                            ])) }}"
                           class="tc-emp-link {{ $isSel ? 'is-selected' : '' }}"
                           @if($isSel) aria-current="true" @endif>
                            <span class="tc-emp-name truncate">{{ $emp['name'] }}</span>
                            @if($isSel && !empty($weekConfirmed))
                                <span class="tc-day-check is-done" aria-hidden="true">✓</span>
                            @else
                                <span class="tc-day-check {{ ($emp['confirmed'] ?? 0) > 0 ? '' : 'is-empty' }}" aria-hidden="true">○</span>
                            @endif
                        </a>
                    </li>
                @empty
                    <li class="px-3 py-6 text-center text-xs text-slate-500">Sin empleados</li>
                @endforelse
            </ul>
        </aside>

        <div class="min-w-0 flex-1 space-y-2">
            @if(! $selectedEmployee)
                <div class="rounded-xl bg-white dark:bg-slate-800 px-4 py-8 text-center text-slate-500 ring-1 ring-slate-200/80 dark:ring-slate-700">
                    Selecciona un empleado.
                </div>
            @else
                <div class="rounded-xl bg-white dark:bg-slate-800 px-3 py-2 ring-1 ring-slate-200/80 dark:ring-slate-700">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h2 class="text-base font-bold text-slate-900 dark:text-slate-100">{{ $selectedEmployee->full_name }}</h2>
                            <p class="text-xs text-slate-500">
                                @if($periodMode === 'month')
                                    Mes {{ ($monthStart ?? $weekStart)->format('d/m/Y') }} – {{ ($monthEnd ?? $weekEnd)->format('d/m/Y') }}
                                @else
                                    Semana {{ $weekStart->format('d/m/Y') }} – {{ $weekEnd->format('d/m/Y') }}
                                @endif
                            </p>
                        </div>
                        <div class="flex flex-wrap gap-1.5 text-[11px]">
                            <span class="rounded-md bg-[#224D5F] px-2.5 py-1 font-bold text-white">{{ $confirmedCount }}/{{ $reviewableCount }} confirmadas</span>
                            <span class="rounded-md bg-white dark:bg-slate-700 px-2.5 py-1 font-semibold ring-1 ring-slate-200 dark:ring-slate-600">Retrasos {{ $lateCount }}</span>
                            <span class="rounded-md px-2.5 py-1 font-semibold {{ $weekConfirmed ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300' : 'bg-sky-50 text-sky-800 dark:bg-sky-900/30 dark:text-sky-200' }}">
                                {{ $weekConfirmed
                                    ? ($periodMode === 'month' ? 'Mes confirmado' : 'Semana confirmada')
                                    : ($periodMode === 'month' ? 'Mes pendiente' : 'Semana pendiente') }}
                            </span>
                        </div>
                    </div>
                </div>

                @if($weekRows->isEmpty())
                    <div class="rounded-xl bg-white dark:bg-slate-800 px-4 py-6 text-center text-sm text-slate-500 ring-1 ring-slate-200/80 dark:ring-slate-700">
                        {{ $periodMode === 'month' ? 'Sin jornadas operativas este mes.' : 'Sin turnos ni fichajes esta semana.' }}
                    </div>
                @else
                    <div class="rounded-xl bg-white dark:bg-slate-800 ring-1 ring-slate-200/80 dark:ring-slate-700 overflow-hidden">
                        <div class="overflow-x-auto wv-scroll">
                            <table class="wv-table w-full" data-layout="horizontal-intervals">
                                <colgroup>
                                    <col class="wv-col-check">
                                    <col class="wv-col-day">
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
                                    <tr class="wv-head text-left border-b border-slate-200/80 dark:border-slate-700">
                                        <th class="wv-sticky-check wv-col-check"><input type="checkbox" class="day-select-all" data-date="week" aria-label="Seleccionar todos"></th>
                                        <th class="wv-sticky-emp wv-col-day text-slate-500">Día</th>
                                        <th class="wv-sep-start text-center font-bold" colspan="2">Planificado</th>
                                        <th class="wv-sep-start text-center font-bold" colspan="2">Fichado</th>
                                        <th class="wv-sep-start text-center font-bold wv-group-valid" colspan="2">Validado</th>
                                        <th class="wv-sep-start wv-col-dur text-slate-500">Duración</th>
                                        <th class="wv-sep-start wv-col-comp text-center text-slate-500">Computable</th>
                                        <th class="wv-col-det text-center text-slate-500">Detalles</th>
                                        <th class="wv-col-act text-slate-500">Acciones</th>
                                    </tr>
                                    <tr class="wv-subhead text-left border-b border-slate-200/80 dark:border-slate-700">
                                        <th class="wv-sticky-check"></th>
                                        <th class="wv-sticky-emp"></th>
                                        <th class="wv-sep-start wv-col-time">Horario</th>
                                        <th class="wv-col-break">Descanso</th>
                                        <th class="wv-sep-start wv-col-time">Horario</th>
                                        <th class="wv-col-break">Descanso</th>
                                        <th class="wv-sep-start wv-col-valid-time">Horario</th>
                                        <th class="wv-col-valid-break">Descanso</th>
                                        <th class="wv-sep-start"></th>
                                        <th class="wv-sep-start"></th>
                                        <th></th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($weekRows as $row)
                                        @php
                                            $proposalIntervals = $row['proposal']['intervals'] ?? [['start' => null, 'end' => null]];
                                            if ($proposalIntervals === []) { $proposalIntervals = [['start' => null, 'end' => null]]; }
                                            $rowIncidents = $row['incidents'] ?? [];
                                            $canManualConfirm = (bool) ($row['can_manual_confirm'] ?? false);
                                            $bulkBucket = (string) ($row['bulk_bucket'] ?? 'blocked');
                                            $bulkSelectable = (bool) ($row['bulk_selectable'] ?? false);
                                            $hasBlockingIncident = in_array($row['status'], ['with_incident', 'correction_pending'], true)
                                                && ! $canManualConfirm;
                                            $noteText = trim((string) ($row['notes'] ?? ''));
                                            $proposalBreakMins = collect($row['proposal']['breaks'] ?? [])->sum(fn ($b) => (int) ($b['minutes'] ?? $b['planned_break_minutes'] ?? 0));
                                            if ($proposalBreakMins === 0) {
                                                preg_match('/(\d+)\s*min/i', (string) ($row['proposal']['breaks_label'] ?? ''), $bm);
                                                $proposalBreakMins = isset($bm[1]) ? (int) $bm[1] : 0;
                                            }
                                            $daily = $row['daily_labor'] ?? null;
                                            $correctionUrl = ! empty($row['workday_id']) && $canCorrect
                                                ? route('workforce.corrections.create', [
                                                    'workday' => $row['workday_id'],
                                                    'return_to' => 'validation',
                                                    'return_store_id' => $store->id,
                                                    'return_week' => $weekStart->toDateString(),
                                                    'return_employee_id' => $row['employee_id'],
                                                    'return_workday_id' => $row['workday_id'],
                                                ]) : null;
                                            $isFirstOfDay = $loop->first || (($weekRows[$loop->index - 1]['work_date'] ?? null) !== $row['work_date']);
                                            $punchBreakTitle = collect($row['punched']['breaks'] ?? [])->map(function ($br) {
                                                return trim(($br['start_label'] ?? '').(($br['end_label'] ?? null) ? '–'.$br['end_label'] : ''));
                                            })->filter()->implode(' · ');
                                        @endphp
                                        <tr class="validation-row wv-row {{ $isFirstOfDay ? 'wv-day-first' : '' }}"
                                            data-key="{{ $row['key'] }}"
                                            data-workday-id="{{ $row['workday_id'] }}"
                                            data-dirty="0"
                                            data-blocks-confirm="{{ $hasBlockingIncident ? '1' : '0' }}"
                                            data-row='@json($row)'>
                                            <td class="wv-sticky-check">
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
                                            <td class="wv-sticky-emp">
                                                <div class="text-[13.5px] font-bold tabular-nums">{{ \Carbon\CarbonImmutable::parse($row['work_date'])->locale('es')->isoFormat('ddd D/MM') }}</div>
                                                <span class="text-[10px] font-semibold text-slate-500">{{ $row['status_label'] }}</span>
                                                @if(!empty($row['manual_confirmation_label']))
                                                    <span class="ml-1 text-[9px] text-slate-400" title="{{ $row['manual_confirmation_label'] }}">Manual</span>
                                                @endif
                                            </td>
                                            <td class="wv-sep-start">
                                                <div class="wv-stack">
                                                    @forelse($row['planned']['intervals'] as $idx => $interval)
                                                        <div class="wv-pair">
                                                            <button type="button" class="time-chip chip-plan chip-in" data-role="start" data-interval-index="{{ $idx }}" data-value="{{ $interval['starts_at'] }}" data-source="planned">{{ $interval['start_label'] ?? '—' }}</button>
                                                            <span class="wv-dash">–</span>
                                                            <button type="button" class="time-chip chip-plan chip-out" data-role="end" data-interval-index="{{ $idx }}" data-value="{{ $interval['ends_at'] }}" data-source="planned">{{ $interval['end_label'] ?? '—' }}</button>
                                                        </div>
                                                    @empty
                                                        <span class="wv-empty">Sin plan</span>
                                                    @endforelse
                                                </div>
                                            </td>
                                            <td><span class="time-chip chip-break static" title="Descanso planificado">{{ $row['planned']['breaks_label'] }}</span></td>
                                            <td class="wv-sep-start">
                                                <div class="wv-stack">
                                                    @forelse(($row['punched']['intervals'] ?? []) as $idx => $interval)
                                                        <div class="wv-pair">
                                                            <button type="button" class="time-chip chip-punch chip-in" data-role="start" data-interval-index="{{ $idx }}" data-value="{{ $interval['starts_at'] }}" data-source="punched">{{ $interval['start_label'] ?? '—' }}</button>
                                                            <span class="wv-dash">–</span>
                                                            @if(!empty($interval['ends_at']))
                                                                <button type="button" class="time-chip chip-punch chip-out" data-role="end" data-interval-index="{{ $idx }}" data-value="{{ $interval['ends_at'] }}" data-source="punched">{{ $interval['end_label'] ?? '—' }}</button>
                                                            @else
                                                                <span class="wv-empty">…</span>
                                                            @endif
                                                        </div>
                                                    @empty
                                                        <span class="wv-empty">Sin ficha</span>
                                                    @endforelse
                                                </div>
                                            </td>
                                            <td>
                                                <span class="time-chip chip-break static" title="{{ $punchBreakTitle !== '' ? 'Desglose: '.$punchBreakTitle : 'Sin pausas registradas' }}">
                                                    {{ $row['punched']['breaks_label'] ?? '—' }}
                                                </span>
                                            </td>
                                            <td class="wv-sep-start wv-col-valid-time">
                                                <div class="validated-editor wv-stack" data-proposal-editor>
                                                    @foreach($proposalIntervals as $idx => $pInt)
                                                        <div class="wv-pair" data-proposal-index="{{ $idx }}">
                                                            <input type="time" class="proposal-start wv-input-valid" data-index="{{ $idx }}" @disabled(! $canPropose)>
                                                            <span class="wv-dash">–</span>
                                                            <input type="time" class="proposal-end wv-input-valid" data-index="{{ $idx }}" @disabled(! $canPropose)>
                                                        </div>
                                                    @endforeach
                                                </div>
                                            </td>
                                            <td class="wv-col-valid-break">
                                                <label class="wv-break-edit">
                                                    <input type="number" class="proposal-break-mins wv-input-break" min="0" max="480" step="5" value="{{ $proposalBreakMins > 0 ? $proposalBreakMins : '' }}" @disabled(! $canPropose) aria-label="Descanso validado">
                                                    <span class="wv-break-unit">min</span>
                                                </label>
                                            </td>
                                            <td class="wv-sep-start text-sm tabular-nums font-semibold">{{ $row['duration_label'] }}</td>
                                            <td class="wv-sep-start text-center text-sm">
                                                @if($daily)
                                                    <div class="font-semibold">{{ $daily['computable_label'] }}</div>
                                                    <div class="text-[10px] text-slate-500">{{ $daily['status_label'] }}</div>
                                                @else
                                                    —
                                                @endif
                                            </td>
                                            <td class="text-center">
                                                @if($rowIncidents !== [])
                                                    <button type="button" class="wv-icon-btn wv-inc-btn wv-inc-warn" data-open-incidents data-incidents='@json(array_values($rowIncidents))' title="Incidencias">!</button>
                                                @endif
                                                @if($correctionUrl)<span class="sr-only" data-correction-url>{{ $correctionUrl }}</span>@endif
                                                <input type="hidden" class="row-notes" value="{{ $noteText }}">
                                            </td>
                                            <td class="whitespace-nowrap">
                                                @if($canReconcile && ($row['validation_id'] || $canManualConfirm || $canPropose))
                                                    <button type="button" class="btn-reconcile wv-btn-primary" data-id="{{ $row['validation_id'] }}" data-lock="{{ $row['lock_version'] }}" data-manual="{{ $canManualConfirm ? '1' : '0' }}" @disabled($hasBlockingIncident) title="{{ $canManualConfirm ? 'Confirmar sin fichajes (requiere motivo)' : 'Confirmar jornada' }}">Confirmar</button>
                                                @elseif($canPropose)
                                                    <button type="button" class="btn-save-proposal wv-btn-secondary">Guardar</button>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif
            @endif
        </div>
    </div>

    @if($canExport ?? false)
        @include('workforce.admin.time-control._export_modal', [
            'exportEmployees' => $employees,
            'exportStoreId' => $store->id,
            'exportFrom' => $weekStart->toDateString(),
            'exportTo' => $weekEnd->toDateString(),
        ])
    @endif

    @include('workforce.admin.time-control._bulk_confirm_modal')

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
</div>

@include('workforce.admin.validations._table_styles')
@push('scripts')
<script src="{{ asset('workforce/js/workday-validation.js') }}?v={{ @filemtime(public_path('workforce/js/workday-validation.js')) ?: 1 }}" defer></script>
@endpush
@endsection
