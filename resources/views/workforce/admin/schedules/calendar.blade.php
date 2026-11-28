@extends('layouts.app')

@section('title', 'Horarios y turnos')

@section('content')
@php
    $fmtMin = fn (int $m) => sprintf('%d:%02d', intdiv($m, 60), $m % 60);
    $dayNames = ['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'];
    $rolesJson = $roles->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'color' => $r->color])->values();
    $absenceTypesJson = $absenceTypes->map(fn ($t) => [
        'id' => $t->id,
        'code' => $t->code,
        'name' => $t->name,
        'default_coverage_mode' => $t->default_coverage_mode ?? 'day',
    ])->values();
    $defaultAbsenceTypeId = optional($absenceTypes->first(fn ($t) => ($t->code ?? '') === 'weekly_rest'))->id
        ?? optional($absenceTypes->first(fn ($t) => str_contains(mb_strtolower((string) $t->name), 'descanso semanal')))->id;
@endphp
@php
    $planStatus = $planStatus ?? ['status' => 'draft', 'label' => 'Borrador · Sin publicar'];
    $statusBadge = \App\Workforce\SchedulePlanUiStatus::badgeClasses($planStatus['status'] ?? 'draft');
@endphp
<div class="space-y-3" id="schedule-app"
     data-plan-version-id="{{ $draft->id }}"
     data-user-id="{{ auth()->id() }}"
     data-store-id="{{ $store->id }}"
     data-store-name="{{ $store->name }}"
     data-week-start="{{ $weekStart->toDateString() }}"
     data-can-edit="{{ $canEdit ? '1' : '0' }}"
     data-can-delete="{{ ($canDelete ?? false) ? '1' : '0' }}"
     data-can-publish="{{ ($canPublish ?? false) ? '1' : '0' }}"
     data-paste-url="{{ route('workforce.schedules.paste') }}"
     data-transfer-week-url="{{ route('workforce.schedules.transfer-employee-week') }}"
     data-undo-transfer-week-url="{{ route('workforce.schedules.undo-employee-week-transfer') }}"
     data-bulk-role-url="{{ route('workforce.schedules.bulk-role') }}"
     data-shift-store-url="{{ route('workforce.schedules.shifts.store', [], false) }}"
     data-slot-preview-url="{{ route('workforce.schedules.slot-preview') }}"
     data-absence-store-url="{{ route('workforce.schedules.absences.store', [], false) }}"
     data-publish-preview-url="{{ route('workforce.schedules.publish-preview') }}"
     data-publish-review-url="{{ route('workforce.schedules.publish-review') }}"
     data-publish-batch-url="{{ route('workforce.schedules.publish-batch') }}"
     data-delete-batch-url="{{ route('workforce.schedules.delete-batch') }}"
     data-restore-deleted-batch-url="{{ route('workforce.schedules.restore-deleted-batch') }}"
     data-redelete-restored-batch-url="{{ route('workforce.schedules.redelete-restored-batch') }}"
     data-plan-status="{{ $planStatus['status'] ?? '' }}"
     data-view-mode="{{ $viewMode }}"
     data-csrf="{{ csrf_token() }}"
     data-roles='@json($rolesJson)'
     data-absence-types='@json($absenceTypesJson)'
     data-employees='@json($employees->map(fn ($e) => ["id" => $e->id, "name" => $e->full_name])->values())'>

    <header class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <nav class="mb-1 text-xs text-slate-500 dark:text-slate-400">
                    <span>RR.HH.</span><span class="mx-1">/</span><span>Horarios y turnos</span>
                </nav>
                <h1 class="text-lg font-semibold text-slate-900 dark:text-slate-100">
                    @if($viewMode === 'day') Planificación diaria
                    @elseif($viewMode === 'month') Planificación mensual
                    @else Planificación semanal
                    @endif
                </h1>
                <div class="mt-1 flex flex-wrap items-center gap-2">
                    <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-[11px] font-semibold {{ $statusBadge }}">
                        {{ $planStatus['label'] ?? '—' }}
                    </span>
                    <span class="relative z-30 inline-flex" id="schedule-jump">
                        <button type="button"
                                id="schedule-jump-button"
                                class="text-sm text-slate-500 underline-offset-2 hover:underline dark:text-slate-400"
                                aria-haspopup="dialog"
                                aria-expanded="false"
                                aria-controls="schedule-jump-calendar">
                            @if($viewMode === 'day')
                                {{ $anchor->format('d/m/Y') }}
                            @elseif($viewMode === 'month')
                                {{ $monthStart->translatedFormat('F Y') }}
                            @else
                                {{ $weekStart->format('d/m/Y') }} – {{ $weekEnd->format('d/m/Y') }}
                            @endif
                        </button>
                        <div id="schedule-jump-calendar"
                             class="absolute left-0 top-full z-30 mt-2 hidden w-64 rounded-2xl bg-white p-2 shadow-xl ring-1 ring-slate-200 dark:bg-slate-800 dark:ring-slate-600"
                             role="dialog"
                             aria-label="Elegir fecha"
                             data-mode="{{ $viewMode }}"
                             data-anchor="{{ $anchor->toDateString() }}"
                             data-store-id="{{ $store->id }}"
                             data-base-week="{{ route('workforce.schedules.index') }}"
                             data-base-day="{{ route('workforce.schedules.day') }}"
                             data-base-month="{{ route('workforce.schedules.month') }}"></div>
                    </span>
                </div>
                @if(($planStatus['status'] ?? '') === 'unpublished_changes')
                    <p class="mt-1 text-[11px] text-amber-700 dark:text-amber-300">Esta semana tiene cambios guardados pendientes de publicación.</p>
                @endif
            </div>
            <div class="flex flex-wrap gap-2">
                <a href="{{ route('workforce.schedules.day', ['store_id' => $store->id, 'date' => $anchor->toDateString()]) }}" class="rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-1.5 text-xs font-semibold {{ $viewMode === 'day' ? 'bg-brand-50 text-brand-700 dark:bg-brand-900/40 dark:text-brand-300' : 'text-slate-700 dark:text-slate-200' }}">Día</a>
                <a href="{{ route('workforce.schedules.index', ['store_id' => $store->id, 'week' => $weekStart->toDateString()]) }}" class="rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-1.5 text-xs font-semibold {{ $viewMode === 'week' ? 'bg-brand-50 text-brand-700 dark:bg-brand-900/40 dark:text-brand-300' : 'text-slate-700 dark:text-slate-200' }}">Semana</a>
                <a href="{{ route('workforce.schedules.month', ['store_id' => $store->id, 'date' => $anchor->toDateString()]) }}" class="rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-1.5 text-xs font-semibold {{ $viewMode === 'month' ? 'bg-brand-50 text-brand-700 dark:bg-brand-900/40 dark:text-brand-300' : 'text-slate-700 dark:text-slate-200' }}">Mes</a>
            </div>
        </div>

        <form method="GET" action="{{ $viewMode === 'day' ? route('workforce.schedules.day') : ($viewMode === 'month' ? route('workforce.schedules.month') : route('workforce.schedules.index')) }}" class="mt-3 flex flex-wrap items-end gap-2">
            <label class="text-xs font-semibold text-slate-600 dark:text-slate-300">Establecimiento
                <select name="store_id" class="mt-1 block rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm" onchange="this.form.submit()">
                    @foreach($stores as $s)
                        <option value="{{ $s->id }}" @selected($s->id === $store->id)>{{ $s->name }}</option>
                    @endforeach
                </select>
            </label>
            @if($viewMode === 'day')
                <input type="hidden" name="date" value="{{ $anchor->toDateString() }}">
                <a href="{{ route('workforce.schedules.day', ['store_id' => $store->id, 'date' => $prevDay]) }}" class="rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-2 text-sm font-semibold">←</a>
                <a href="{{ route('workforce.schedules.day', ['store_id' => $store->id, 'date' => $nextDay]) }}" class="rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-2 text-sm font-semibold">→</a>
            @elseif($viewMode === 'month')
                <input type="hidden" name="date" value="{{ $monthStart->toDateString() }}">
                <a href="{{ route('workforce.schedules.month', ['store_id' => $store->id, 'date' => $prevMonth]) }}" class="rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-2 text-sm font-semibold">←</a>
                <a href="{{ route('workforce.schedules.month', ['store_id' => $store->id, 'date' => $nextMonth]) }}" class="rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-2 text-sm font-semibold">→</a>
            @else
                <input type="hidden" name="week" value="{{ $weekStart->toDateString() }}">
                <a href="{{ route('workforce.schedules.index', ['store_id' => $store->id, 'week' => $prevWeek]) }}" class="rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-2 text-sm font-semibold">←</a>
                <a href="{{ route('workforce.schedules.index', ['store_id' => $store->id, 'week' => $nextWeek]) }}" class="rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-2 text-sm font-semibold">→</a>
            @endif
            @if($canManageScheduleRoles ?? false)
                <a href="{{ route('workforce.schedule-roles.index') }}" class="rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-2 text-sm font-semibold text-slate-700 dark:text-slate-200">Configurar puestos</a>
            @endif
            @if($canEdit)
                <a href="{{ route('workforce.schedule-templates.index') }}" class="rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-2 text-sm font-semibold text-slate-700 dark:text-slate-200">Plantillas</a>
            @endif
        </form>
    </header>

    @if(session('status'))
        <div class="rounded-xl bg-emerald-50 dark:bg-emerald-900/30 px-4 py-3 text-sm text-emerald-800 dark:text-emerald-200">{{ session('status') }}</div>
    @endif
    @if($errors->any())
        <div class="rounded-xl bg-rose-50 dark:bg-rose-900/30 px-4 py-3 text-sm text-rose-800 dark:text-rose-200">
            <ul class="list-disc pl-5">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
        </div>
    @endif

    @if($canEdit || ($canPublish ?? false))
    <div class="flex flex-wrap items-center gap-2 rounded-2xl bg-white dark:bg-slate-800 p-3 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        @if($canEdit)
        <button type="button" id="btn-open-editor" class="rounded-xl bg-brand-600 px-3 py-2 text-sm font-semibold text-white">+ Añadir</button>
        <button type="button" id="btn-copy-week" class="rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-2 text-sm font-semibold">Copiar semana</button>
        <button type="button" id="btn-bulk-role" class="rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-2 text-sm font-semibold">Puesto masivo</button>
        @endif
        @if($canPublish ?? false)
        <button type="button" id="btn-publish-schedules" class="rounded-xl bg-[#224D5F] px-3 py-2 text-sm font-semibold text-white">Publicar horarios</button>
        @endif
        <span id="schedule-save-status" class="self-center text-[11px] font-medium text-slate-500 dark:text-slate-400" aria-live="polite"></span>
        <span id="schedule-selection-count" class="hidden self-center rounded-full bg-slate-100 dark:bg-slate-700 px-2 py-0.5 text-[11px] font-semibold text-slate-600 dark:text-slate-200" aria-live="polite"></span>
        @if($canEdit)
        <details class="relative self-center">
            <summary class="list-none cursor-pointer rounded-lg border border-slate-200 dark:border-slate-600 px-2 py-1.5 text-[11px] font-semibold text-slate-500 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-700" title="Atajos de teclado" aria-label="Atajos de teclado">⌘</summary>
            <div class="absolute right-0 z-40 mt-1 w-80 rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-800 p-3 text-[11px] text-slate-600 dark:text-slate-300 shadow-lg">
                <p class="font-semibold text-slate-800 dark:text-slate-100">Atajos del calendario</p>
                <ul class="mt-2 space-y-1.5">
                    <li><span class="font-semibold text-slate-800 dark:text-slate-100">Flechas</span> — moverse de una celda a otra</li>
                    <li><span class="font-semibold text-slate-800 dark:text-slate-100">Mayús + flechas</span> — ampliar la selección</li>
                    <li><span class="font-semibold text-slate-800 dark:text-slate-100">Intro</span> — crear o editar la celda seleccionada</li>
                    <li><span class="font-semibold text-slate-800 dark:text-slate-100">Esc</span> — cerrar el menú o el editor</li>
                    <li><span class="font-semibold text-slate-800 dark:text-slate-100">⌘ o Ctrl + C</span> — copiar los turnos seleccionados</li>
                    <li><span class="font-semibold text-slate-800 dark:text-slate-100">⌘ o Ctrl + V</span> — pegar los turnos copiados</li>
                    <li><span class="font-semibold text-slate-800 dark:text-slate-100">⌘ o Ctrl + Z</span> — deshacer el último cambio</li>
                    <li><span class="font-semibold text-slate-800 dark:text-slate-100">⌘ o Ctrl + Mayús + Z</span> — rehacer el cambio deshecho</li>
                    <li><span class="font-semibold text-slate-800 dark:text-slate-100">⌘ o Ctrl + Y</span> — rehacer el cambio deshecho</li>
                    <li><span class="font-semibold text-slate-800 dark:text-slate-100">⌘ o Ctrl + A</span> — seleccionar todas las celdas</li>
                    <li><span class="font-semibold text-slate-800 dark:text-slate-100">Supr o Retroceso</span> — eliminar los turnos seleccionados</li>
                    <li><span class="font-semibold text-slate-800 dark:text-slate-100">Mayús + F10</span> — abrir el menú de la celda</li>
                </ul>
            </div>
        </details>
        @endif
    </div>
    @endif

    @if($viewMode === 'month')
    <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 space-y-4">
        @if(!empty($monthWeekStatuses))
            <div class="flex flex-wrap gap-2">
                @foreach($monthWeekStatuses as $ws => $st)
                    <a href="{{ route('workforce.schedules.index', ['store_id' => $store->id, 'week' => $ws]) }}"
                       class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-[11px] font-semibold ring-1 ring-slate-200 dark:ring-slate-600 hover:ring-brand-400 {{ \App\Workforce\SchedulePlanUiStatus::badgeClasses($st['status']) }}">
                        {{ \Carbon\CarbonImmutable::parse($ws)->format('d/m') }} · {{ $st['label'] }}
                    </a>
                @endforeach
            </div>
        @endif
        <div class="grid grid-cols-7 gap-2 text-center text-[11px] font-semibold uppercase tracking-wide text-slate-500 mb-2">
            @foreach($dayNames as $n)<div>{{ $n }}</div>@endforeach
        </div>
        <div class="grid grid-cols-7 gap-2">
            @foreach($monthCells as $cell)
                <a href="{{ route('workforce.schedules.day', ['store_id' => $store->id, 'date' => $cell['date']->toDateString()]) }}"
                   class="min-h-[80px] rounded-xl border px-2 py-2 text-left transition hover:border-brand-400
                   {{ $cell['in_month'] ? 'border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-800' : 'border-transparent bg-slate-50/60 dark:bg-slate-900/40 opacity-50' }}
                   {{ $cell['is_today'] ? 'ring-2 ring-brand-500' : '' }}">
                    <div class="text-xs font-semibold tabular-nums {{ $cell['in_month'] ? 'text-slate-800 dark:text-slate-100' : 'text-slate-400' }}">{{ $cell['date']->format('j') }}</div>
                    @if($cell['shift_count'] > 0)
                        <div class="mt-1 text-[10px] font-semibold text-brand-700 dark:text-brand-300">{{ $cell['shift_count'] }} turnos</div>
                    @endif
                    @if($cell['absence_count'] > 0)
                        <div class="text-[10px] font-semibold text-slate-600 dark:text-slate-300">{{ $cell['absence_count'] }} aus.</div>
                    @endif
                </a>
            @endforeach
        </div>
    </div>
    @else
    <div class="overflow-auto rounded-2xl bg-white dark:bg-slate-800 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 max-h-[78vh]" id="schedule-grid-scroll">
        <table class="min-w-[1200px] w-full border-collapse text-sm" id="schedule-grid" role="grid" aria-label="Calendario de planificación semanal">
            <thead class="sticky top-0 z-20 bg-slate-100/95 dark:bg-slate-900/95 backdrop-blur">
                <tr>
                    <th class="sticky left-0 z-30 bg-slate-100 dark:bg-slate-900 px-2 py-3 text-left text-[11px] font-bold uppercase tracking-wide text-slate-500 w-56 border-b border-slate-200 dark:border-slate-700">Empleado</th>
                    @foreach($days as $i => $day)
                        <th class="px-2 py-3 text-center border-b border-slate-200 dark:border-slate-700 min-w-[140px] {{ $day->isToday() ? 'bg-brand-50/80 dark:bg-brand-900/20' : '' }}">
                            <div class="text-[11px] font-bold uppercase tracking-wide text-slate-500">
                                @if($viewMode === 'day') {{ $day->translatedFormat('l') }} @else {{ $dayNames[$i] }} @endif
                            </div>
                            <div class="mt-0.5 text-sm font-semibold tabular-nums text-slate-800 dark:text-slate-100">{{ $day->format('d/m') }}</div>
                        </th>
                    @endforeach
                    <th class="px-3 py-3 text-right text-[11px] font-bold uppercase tracking-wide text-slate-500 border-b border-slate-200 dark:border-slate-700 w-24">Horas planificadas</th>
                </tr>
            </thead>
            <tbody>
                <tr class="border-b border-slate-100 dark:border-slate-700 bg-amber-50/40 dark:bg-amber-950/10" data-employee-id="" data-employee-name="Sin asignar">
                    <td class="sticky left-0 z-10 bg-amber-50 dark:bg-slate-900 px-3 py-3 font-semibold text-amber-900 dark:text-amber-200">Sin asignar</td>
                    @foreach($days as $day)
                        @php $date = $day->toDateString(); @endphp
                        <td class="align-top px-1.5 py-2 border-l border-slate-100 dark:border-slate-700 schedule-cell min-h-[88px] hover:bg-brand-50/40 dark:hover:bg-brand-900/10 cursor-pointer"
                            data-date="{{ $date }}" data-employee-id="" data-employee-name="Sin asignar" tabindex="0">
                            @foreach($draft->shifts->whereNull('employee_id') as $shift)
                                @foreach($shift->slots as $slot)
                                    @if(\Carbon\CarbonImmutable::parse($slot->getRawOriginal('starts_at'), 'Europe/Madrid')->toDateString() === $date)
                                        @include('workforce.admin.schedules._shift_block', ['shift' => $shift, 'slot' => $slot])
                                    @endif
                                @endforeach
                            @endforeach
                        </td>
                    @endforeach
                    <td class="px-3 py-3 text-right tabular-nums font-semibold text-amber-700 dark:text-amber-300">{{ $fmtMin($unassignedMinutes) }}</td>
                </tr>

                @foreach($employees as $employee)
                    @php
                        $sum = $summaries[$employee->id] ?? null;
                        $comp = ($compensationProposals ?? collect())->get($employee->id);
                    @endphp
                    <tr class="schedule-employee-row border-b border-slate-100 dark:border-slate-700 group" data-employee-id="{{ $employee->id }}" data-employee-name="{{ $employee->full_name }}">
                        <td class="sticky left-0 z-10 bg-white dark:bg-slate-800 px-2 py-3 group-hover:bg-slate-50 dark:group-hover:bg-slate-800/80">
                            <div class="flex items-start gap-1.5">
                                @if($canEdit && $viewMode === 'week')
                                    <button type="button"
                                            class="schedule-row-handle mt-0.5 flex h-7 w-5 shrink-0 cursor-grab items-center justify-center rounded text-slate-300 opacity-0 transition group-hover:opacity-100 hover:bg-slate-100 hover:text-slate-500 active:cursor-grabbing dark:text-slate-600 dark:hover:bg-slate-700 dark:hover:text-slate-300"
                                            draggable="true"
                                            data-employee-id="{{ $employee->id }}"
                                            data-employee-name="{{ $employee->full_name }}"
                                            title="Arrastrar planificación semanal"
                                            aria-label="Arrastrar planificación semanal de {{ $employee->full_name }}">
                                        <svg class="h-4 w-4" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true">
                                            <path d="M5 3.5a1 1 0 1 1-2 0 1 1 0 0 1 2 0Zm4 0a1 1 0 1 1-2 0 1 1 0 0 1 2 0ZM5 8a1 1 0 1 1-2 0 1 1 0 0 1 2 0Zm4 0a1 1 0 1 1-2 0 1 1 0 0 1 2 0Zm-4 4.5a1 1 0 1 1-2 0 1 1 0 0 1 2 0Zm4 0a1 1 0 1 1-2 0 1 1 0 0 1 2 0Z"/>
                                        </svg>
                                    </button>
                                @endif
                                <div class="min-w-0 flex-1">
                                    <div class="font-medium text-slate-900 dark:text-slate-100 truncate" title="{{ $employee->full_name }}">{{ $employee->full_name }}</div>
                                    <div class="text-[11px] text-slate-500">Contrato {{ $contractLabels[$employee->id] ?? number_format((float) ($employee->hours ?? 0), 0) }} h</div>
                                    @if($comp && !empty($comp['message']))
                                        <div class="mt-1 text-[10px] leading-snug {{ ($comp['status'] ?? '') === 'ready' ? 'text-[#1F8F84]' : (($comp['status'] ?? '') === 'needs_review' ? 'text-amber-700 dark:text-amber-300' : 'text-slate-500') }}"
                                             title="{{ implode(' · ', $comp['ambiguity_reasons'] ?? []) }}">
                                            {{ $comp['message'] }}
                                        </div>
                                    @elseif(($sum['uncovered_minutes'] ?? 0) > 0 && ($comp['bank_available_seconds'] ?? 0) === 0)
                                        <div class="mt-1 text-[10px] text-slate-400">Déficit planificado sin saldo en bolsa</div>
                                    @endif
                                </div>
                            </div>
                        </td>
                        @foreach($days as $day)
                            @php $date = $day->toDateString(); @endphp
                            <td class="align-top px-1.5 py-2 border-l border-slate-100 dark:border-slate-700 schedule-cell min-h-[88px] hover:bg-brand-50/40 dark:hover:bg-brand-900/10 cursor-pointer {{ $day->isToday() ? 'bg-brand-50/20 dark:bg-brand-900/5' : '' }}"
                                data-date="{{ $date }}" data-employee-id="{{ $employee->id }}" data-employee-name="{{ $employee->full_name }}" tabindex="0">
                                @foreach($draft->shifts->where('employee_id', $employee->id) as $shift)
                                    @foreach($shift->slots as $slot)
                                        @if(\Carbon\CarbonImmutable::parse($slot->getRawOriginal('starts_at'), 'Europe/Madrid')->toDateString() === $date)
                                            @include('workforce.admin.schedules._shift_block', ['shift' => $shift, 'slot' => $slot])
                                        @endif
                                    @endforeach
                                @endforeach
                                @foreach($draft->absences->where('employee_id', $employee->id) as $absence)
                                    @php
                                        $absStart = \Carbon\CarbonImmutable::parse($absence->getRawOriginal('starts_on'), 'Europe/Madrid')->toDateString();
                                        $absEnd = \Carbon\CarbonImmutable::parse($absence->getRawOriginal('ends_on'), 'Europe/Madrid')->toDateString();
                                    @endphp
                                    @if($date >= $absStart && $date <= $absEnd)
                                        @include('workforce.admin.schedules._absence_block', ['absence' => $absence])
                                    @endif
                                @endforeach
                            </td>
                        @endforeach
                        <td class="px-3 py-3 text-right">
                            <div class="tabular-nums font-semibold text-slate-800 dark:text-slate-100">{{ $fmtMin($sum['planned_work_minutes'] ?? 0) }}</div>
                            @if(($sum['planned_delta_minutes'] ?? 0) > 0)
                                <div class="text-[10px] tabular-nums text-slate-500 dark:text-slate-400" title="Diferencia prevista respecto al contrato. No está acreditada como hora trabajada.">
                                    +{{ $fmtMin((int) $sum['planned_delta_minutes']) }} h previstas
                                </div>
                                <div class="text-[10px] text-slate-400">No acreditadas</div>
                            @endif
                            @if($comp && ($comp['proposed_seconds'] ?? 0) > 0)
                                <div class="text-[10px] tabular-nums {{ ($comp['status'] ?? '') === 'ready' ? 'text-[#1F8F84]' : 'text-amber-700 dark:text-amber-300' }}">
                                    Bolsa {{ number_format(($comp['proposed_seconds'] ?? 0) / 3600, 1) }} h
                                </div>
                            @endif
                            @if(($sum['unjustified_absence_count'] ?? 0) > 0)
                                <div class="text-[10px] text-rose-600 dark:text-rose-400">
                                    {{ $sum['unjustified_absence_count'] === 1 ? '1 falta injustificada' : $sum['unjustified_absence_count'].' faltas injustificadas' }}
                                </div>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @endif

    @if($canEdit || ($canPublish ?? false))
    {{-- Drawer editor contextual --}}
    <div id="schedule-drawer-backdrop" class="fixed inset-0 z-40 bg-slate-900/40 hidden" aria-hidden="true"></div>
    @php
        $drawerWeekDays = [1 => 'Lun', 2 => 'Mar', 3 => 'Mié', 4 => 'Jue', 5 => 'Vie', 6 => 'Sáb', 7 => 'Dom'];
        $drawerField = 'mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm';
        $weekdayToggle = 'flex h-9 items-center justify-center rounded-full border border-slate-200 dark:border-slate-600 text-[11px] font-semibold text-slate-600 dark:text-slate-300 transition peer-focus-visible:ring-2 peer-focus-visible:ring-brand-500 peer-focus-visible:ring-offset-1 dark:peer-focus-visible:ring-offset-slate-800 peer-checked:border-brand-600 peer-checked:bg-brand-600 peer-checked:text-white dark:peer-checked:border-brand-500 dark:peer-checked:bg-brand-500 peer-disabled:cursor-not-allowed peer-disabled:opacity-40';
    @endphp
    <aside id="schedule-drawer" class="fixed inset-y-0 right-0 z-50 flex w-full max-w-md translate-x-full transform flex-col bg-white dark:bg-slate-800 shadow-2xl transition-transform duration-200" aria-hidden="true">
        <div class="flex shrink-0 items-start justify-between gap-3 border-b border-slate-200 dark:border-slate-700 px-4 py-3">
            <div class="min-w-0">
                <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-500" id="drawer-store">{{ $store->name }}</p>
                <h2 class="text-base font-semibold text-slate-900 dark:text-slate-100" id="drawer-title">Nuevo</h2>
                <p class="truncate text-sm text-slate-500 dark:text-slate-400" id="drawer-context">—</p>
            </div>
            <button type="button" id="drawer-close" class="rounded-lg border border-slate-200 dark:border-slate-600 px-2 py-1 text-sm" aria-label="Cerrar">✕</button>
        </div>

        <div class="flex shrink-0 gap-1 border-b border-slate-200 dark:border-slate-700 px-2 pt-2">
            <button type="button" class="drawer-tab flex-1 rounded-t-xl px-3 py-2 text-sm font-semibold" data-tab="shift">Turno</button>
            <button type="button" class="drawer-tab flex-1 rounded-t-xl px-3 py-2 text-sm font-semibold" data-tab="absence">Ausencia</button>
        </div>

        <div class="flex min-h-0 flex-1 flex-col overflow-y-auto overscroll-contain px-4 py-3">
            <div id="drawer-errors" class="mb-3 hidden shrink-0 rounded-xl bg-rose-50 dark:bg-rose-900/30 px-3 py-2 text-sm text-rose-800 dark:text-rose-200"></div>

            <form id="form-shift" class="flex min-h-0 flex-1 flex-col gap-3">
                @csrf
                <input type="hidden" name="plan_version_id" value="{{ $draft->id }}">
                <input type="hidden" name="shift_id" id="shift_id" value="">
                <input type="hidden" name="date" id="shift_date" value="">

                <p id="shift-multi-hint" class="hidden shrink-0 rounded-xl bg-slate-50 dark:bg-slate-900/50 px-3 py-2 text-[11px] text-slate-600 dark:text-slate-300"></p>

                <label id="shift-employee-wrap" class="block shrink-0 text-xs font-semibold text-slate-700 dark:text-slate-200">Empleado
                    <select name="employee_id" id="shift_employee_id" class="{{ $drawerField }}">
                        <option value="">Sin asignar</option>
                        @foreach($employees as $e)
                            <option value="{{ $e->id }}">{{ $e->full_name }}</option>
                        @endforeach
                    </select>
                </label>

                <label id="shift-date-wrap" class="block shrink-0 text-xs font-semibold text-slate-700 dark:text-slate-200">Fecha
                    <input type="date" id="shift_date_display" class="{{ $drawerField }}">
                </label>

                <div class="flex shrink-0 items-end gap-2">
                    <label class="block min-w-0 flex-1 text-xs font-semibold text-slate-700 dark:text-slate-200">Puesto
                        <select name="schedule_role_id" id="shift_role_id" class="{{ $drawerField }}">
                            <option value="">— Neutro —</option>
                            @foreach($roles as $role)
                                <option value="{{ $role->id }}" data-color="{{ $role->color }}" data-default-break="{{ (int) $role->default_break_minutes }}">{{ $role->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    <span id="role-color-preview"
                          class="mb-0.5 inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-slate-200 dark:border-slate-600 bg-slate-300 dark:bg-slate-600 text-[10px] font-bold text-white shadow-sm"
                          title="Vista previa del color del puesto en el calendario"
                          aria-label="Vista previa del color del puesto"
                          role="img">N</span>
                </div>

                <div class="grid shrink-0 grid-cols-2 gap-2">
                    <label class="text-xs font-semibold text-slate-700 dark:text-slate-200">Inicio
                        <input type="time" name="start_time" id="shift_start" value="09:00" required class="{{ $drawerField }}">
                    </label>
                    <label class="text-xs font-semibold text-slate-700 dark:text-slate-200">Fin
                        <input type="time" name="end_time" id="shift_end" value="17:00" required class="{{ $drawerField }}">
                    </label>
                </div>
                <input type="hidden" name="start_offset" id="shift_start_offset" value="">
                <input type="hidden" name="end_offset" id="shift_end_offset" value="">
                <input type="hidden" name="start_offset_2" id="shift_start_offset_2" value="">
                <input type="hidden" name="end_offset_2" id="shift_end_offset_2" value="">
                <p id="shift-night-hint" class="hidden shrink-0 text-[11px] text-slate-500 dark:text-slate-400"></p>
                <p id="shift-duration-warnings" class="hidden shrink-0 rounded-xl bg-amber-50 dark:bg-amber-950/40 px-3 py-2 text-[11px] font-medium text-amber-900 dark:text-amber-100"></p>
                <div id="shift-dst-box" class="hidden shrink-0 space-y-2 rounded-xl border border-sky-200 dark:border-sky-800 bg-sky-50 dark:bg-sky-950/30 px-3 py-3">
                    <p id="shift-dst-intro" class="text-[11px] font-semibold text-sky-950 dark:text-sky-100"></p>
                    <div id="shift-dst-fringe-1" class="space-y-1.5">
                        <p class="text-[10px] font-bold uppercase tracking-wide text-sky-800 dark:text-sky-200">Franja 1</p>
                        <div id="shift-dst-start-choices" class="hidden space-y-1.5"></div>
                        <div id="shift-dst-end-choices" class="hidden space-y-1.5"></div>
                    </div>
                    <div id="shift-dst-fringe-2" class="hidden space-y-1.5 border-t border-sky-200/60 dark:border-sky-700 pt-2">
                        <p class="text-[10px] font-bold uppercase tracking-wide text-sky-800 dark:text-sky-200">Franja 2</p>
                        <div id="shift-dst-start-choices-2" class="hidden space-y-1.5"></div>
                        <div id="shift-dst-end-choices-2" class="hidden space-y-1.5"></div>
                    </div>
                    <p id="shift-dst-duration" class="hidden text-[11px] font-medium text-sky-900 dark:text-sky-100"></p>
                </div>
                <div id="shift-dst-invalid-box" class="hidden shrink-0 rounded-xl border border-rose-200 dark:border-rose-800 bg-rose-50 dark:bg-rose-950/30 px-3 py-3 text-[11px] font-medium text-rose-900 dark:text-rose-100"></div>
                <label id="shift-end-next-wrap" class="hidden shrink-0 items-center gap-2 text-xs font-semibold text-slate-700 dark:text-slate-200">
                    <input type="checkbox" name="end_next_day" id="shift_end_next_day" value="1" class="rounded border-slate-300">
                    Confirmar salida al día siguiente (+1 día)
                </label>

                <details class="shrink-0 rounded-xl border border-slate-200 dark:border-slate-600 p-3">
                    <summary class="cursor-pointer text-xs font-semibold text-slate-700 dark:text-slate-200">Franja 2 (turno partido)</summary>
                    <div class="mt-2 grid grid-cols-2 gap-2">
                        <label class="text-xs font-semibold text-slate-700 dark:text-slate-200">Inicio
                            <input type="time" name="start_time_2" id="shift_start_2" class="{{ $drawerField }}">
                        </label>
                        <label class="text-xs font-semibold text-slate-700 dark:text-slate-200">Fin
                            <input type="time" name="end_time_2" id="shift_end_2" class="{{ $drawerField }}">
                        </label>
                    </div>
                </details>

                <label class="block shrink-0 text-xs font-semibold text-slate-700 dark:text-slate-200">Descanso previsto (min)
                    <input type="number" name="planned_break_minutes" id="shift_break" value="0" min="0" class="{{ $drawerField }}">
                </label>

                <p class="shrink-0 text-xs text-slate-500 dark:text-slate-400">Duración prevista: <span id="shift-duration" class="font-semibold text-slate-800 dark:text-slate-100">8:00</span></p>

                <fieldset id="shift-repeat-wrap" class="shrink-0">
                    <div class="flex items-center justify-between gap-2">
                        <legend class="text-xs font-semibold text-slate-700 dark:text-slate-200">Repetir en la semana</legend>
                        <button type="button" id="shift-repeat-select-all" class="text-[11px] font-semibold text-brand-700 hover:underline dark:text-brand-300">Seleccionar todos</button>
                    </div>
                    <div class="mt-2 grid grid-cols-7 gap-1.5" id="shift-repeat" role="group" aria-label="Días de repetición del turno">
                        @foreach($drawerWeekDays as $dow => $label)
                            <label class="relative block cursor-pointer">
                                <input type="checkbox" name="repeat_weekdays[]" value="{{ $dow }}" class="peer sr-only shift-repeat-day">
                                <span class="{{ $weekdayToggle }}">{{ $label }}</span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>

                <label class="flex min-h-[7rem] flex-1 flex-col text-xs font-semibold text-slate-700 dark:text-slate-200">Notas
                    <textarea name="notes" id="shift_notes" rows="3" class="{{ $drawerField }} min-h-[6rem] flex-1 resize-none"></textarea>
                </label>
            </form>

            <form id="form-absence" class="hidden min-h-0 flex-1 flex-col gap-3">
                @csrf
                <input type="hidden" name="plan_version_id" value="{{ $draft->id }}">
                <input type="hidden" name="absence_id" id="absence_id" value="">
                <input type="hidden" name="date" id="absence_date" value="">

                <p id="absence-multi-hint" class="hidden shrink-0 rounded-xl bg-slate-50 dark:bg-slate-900/50 px-3 py-2 text-[11px] text-slate-600 dark:text-slate-300"></p>

                <label id="absence-employee-wrap" class="block shrink-0 text-xs font-semibold text-slate-700 dark:text-slate-200">Empleado
                    <select name="employee_id" id="absence_employee_id" required class="{{ $drawerField }}">
                        <option value="">Seleccionar…</option>
                        @foreach($employees as $e)
                            <option value="{{ $e->id }}">{{ $e->full_name }}</option>
                        @endforeach
                    </select>
                </label>

                <label id="absence-date-wrap" class="block shrink-0 text-xs font-semibold text-slate-700 dark:text-slate-200">Fecha
                    <input type="date" id="absence_date_display" class="{{ $drawerField }}">
                </label>

                <label class="block shrink-0 text-xs font-semibold text-slate-700 dark:text-slate-200">Tipo (siempre gris en calendario)
                    <select name="absence_type_id" id="absence_type_id" required class="{{ $drawerField }}">
                        @foreach($absenceTypes as $t)
                            <option value="{{ $t->id }}"
                                    data-code="{{ $t->code }}"
                                    data-mode="{{ $t->default_coverage_mode ?? 'day' }}"
                                    @selected($defaultAbsenceTypeId && (int) $t->id === (int) $defaultAbsenceTypeId)>{{ $t->name }}</option>
                        @endforeach
                    </select>
                </label>

                <label class="block shrink-0 text-xs font-semibold text-slate-700 dark:text-slate-200">Modalidad
                    <select name="coverage_mode" id="absence_mode" class="{{ $drawerField }}">
                        <option value="day">Todo el día</option>
                        <option value="half">Medio día</option>
                        <option value="custom">Personalizar horas</option>
                    </select>
                </label>

                <label class="block shrink-0 text-xs font-semibold text-slate-700 dark:text-slate-200 hidden" id="absence-hours-wrap">Horas
                    <input type="number" name="custom_hours" id="absence_hours" min="0.5" step="0.5" value="8" class="{{ $drawerField }}">
                </label>

                <fieldset id="absence-repeat-wrap" class="shrink-0">
                    <div class="flex items-center justify-between gap-2">
                        <legend class="text-xs font-semibold text-slate-700 dark:text-slate-200">Repetir en la semana</legend>
                        <button type="button" id="absence-repeat-select-all" class="text-[11px] font-semibold text-brand-700 hover:underline dark:text-brand-300">Seleccionar todos</button>
                    </div>
                    <div class="mt-2 grid grid-cols-7 gap-1.5" role="group" aria-label="Días de repetición de la ausencia">
                        @foreach($drawerWeekDays as $dow => $label)
                            <label class="relative block cursor-pointer">
                                <input type="checkbox" name="repeat_weekdays[]" value="{{ $dow }}" class="peer sr-only absence-repeat-day">
                                <span class="{{ $weekdayToggle }}">{{ $label }}</span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>

                <label class="flex min-h-[7rem] flex-1 flex-col text-xs font-semibold text-slate-700 dark:text-slate-200">Notas
                    <textarea name="notes" id="absence_notes" rows="3" class="{{ $drawerField }} min-h-[6rem] flex-1 resize-none"></textarea>
                </label>
            </form>
        </div>

        <div class="flex shrink-0 flex-wrap justify-end gap-2 border-t border-slate-200 dark:border-slate-700 bg-slate-50 px-4 py-3 dark:bg-slate-900/40">
            <button type="button" id="drawer-cancel" class="rounded-xl border border-slate-200 dark:border-slate-600 px-4 py-2 text-sm font-semibold">Cancelar</button>
            <button type="button" id="drawer-save" class="rounded-xl bg-brand-600 px-4 py-2 text-sm font-semibold text-white">Guardar</button>
        </div>
    </aside>

    <dialog id="modal-copy-week" class="rounded-2xl p-0 w-full max-w-lg backdrop:bg-slate-900/40">
        <form method="POST" action="{{ route('workforce.schedules.copy-week') }}" class="bg-white dark:bg-slate-800 p-4 space-y-3">
            @csrf
            <h2 class="text-sm font-semibold">Copiar semana</h2>
            <input type="hidden" name="store_id" value="{{ $store->id }}">
            <input type="hidden" name="source_week" value="{{ $weekStart->toDateString() }}">
            <label class="block text-xs font-semibold">Semana destino
                <input type="date" name="target_week" required class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
            </label>
            <label class="flex items-center gap-2 text-xs">
                <input type="checkbox" name="replace_draft" value="1"> Sustituir turnos del borrador destino
            </label>
            <div class="flex gap-2 justify-end">
                <button type="button" onclick="document.getElementById('modal-copy-week').close()" class="rounded-xl border px-3 py-2 text-sm">Cancelar</button>
                <button class="rounded-xl bg-brand-600 px-3 py-2 text-sm font-semibold text-white">Copiar</button>
            </div>
        </form>
    </dialog>

    <dialog id="modal-row-transfer" class="rounded-2xl p-0 w-full max-w-md backdrop:bg-slate-900/40">
        <div class="bg-white dark:bg-slate-800 p-4 space-y-3">
            <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Transferir planificación semanal</h2>
            <p id="row-transfer-summary" class="text-sm text-slate-600 dark:text-slate-300"></p>
            <div id="row-transfer-replace" class="hidden rounded-xl border border-amber-300 dark:border-amber-700 bg-amber-50 dark:bg-amber-950/40 px-3 py-2 text-xs font-semibold text-amber-900 dark:text-amber-100"></div>
            <div id="row-transfer-warnings" class="hidden rounded-xl bg-amber-50 dark:bg-amber-950/40 px-3 py-2 text-xs text-amber-800 dark:text-amber-200 space-y-1"></div>
            <div id="row-transfer-conflicts" class="hidden rounded-xl bg-rose-50 dark:bg-rose-950/40 px-3 py-2 text-xs text-rose-700 dark:text-rose-200 space-y-1"></div>
            <p class="text-[11px] text-slate-500 dark:text-slate-400">Las ausencias no se copian ni se intercambian. Solo se transfieren turnos del borrador.</p>
            <div class="flex flex-col gap-2 sm:flex-row sm:justify-end">
                <button type="button" id="row-transfer-cancel" class="rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-2 text-sm font-semibold">Cancelar</button>
                <button type="button" id="row-transfer-swap" class="rounded-xl border border-brand-300 dark:border-brand-700 bg-brand-50 dark:bg-brand-900/30 px-3 py-2 text-sm font-semibold text-brand-800 dark:text-brand-200">Intercambiar horarios</button>
                <button type="button" id="row-transfer-copy" class="rounded-xl bg-brand-600 px-3 py-2 text-sm font-semibold text-white">Copiar horarios</button>
            </div>
        </div>
    </dialog>

    <dialog id="modal-row-pick-employee" class="rounded-2xl p-0 w-full max-w-md backdrop:bg-slate-900/40">
        <div class="bg-white dark:bg-slate-800 p-4 space-y-3">
            <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Elegir empleado destino</h2>
            <p id="row-pick-from-label" class="text-xs text-slate-500 dark:text-slate-400"></p>
            <label class="block text-xs font-semibold text-slate-700 dark:text-slate-200">Buscar
                <input type="search" id="row-pick-search" autocomplete="off" placeholder="Nombre del empleado…"
                       class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
            </label>
            <div id="row-pick-list" class="max-h-64 overflow-auto rounded-xl border border-slate-200 dark:border-slate-600 divide-y divide-slate-100 dark:divide-slate-700"></div>
            <div class="flex justify-end">
                <button type="button" id="row-pick-cancel" class="rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-2 text-sm font-semibold">Cancelar</button>
            </div>
        </div>
    </dialog>

    <div id="row-transfer-context" class="hidden fixed z-[90] min-w-[12rem] rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-800 py-1 shadow-lg text-sm">
        <button type="button" data-action="transfer-to" class="block w-full px-3 py-2 text-left hover:bg-slate-50 dark:hover:bg-slate-700">Transferir a…</button>
    </div>

    <div id="cell-context-menu" class="hidden fixed z-[95] min-w-[11.5rem] rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-800 py-1 shadow-lg text-sm select-none" role="menu" aria-label="Acciones de celda" hidden>
        <button type="button" role="menuitem" data-action="create-edit" class="flex w-full items-center gap-2 px-3 py-2 text-left text-slate-800 dark:text-slate-100 hover:bg-slate-50 dark:hover:bg-slate-700 disabled:opacity-40 disabled:pointer-events-none">
            <span class="inline-flex h-4 w-4 items-center justify-center text-[11px] text-slate-400" aria-hidden="true">✎</span>
            <span data-label>Crear turno</span>
        </button>
        <button type="button" role="menuitem" data-action="copy" class="flex w-full items-center gap-2 px-3 py-2 text-left text-slate-800 dark:text-slate-100 hover:bg-slate-50 dark:hover:bg-slate-700 disabled:opacity-40 disabled:pointer-events-none">
            <span class="inline-flex h-4 w-4 items-center justify-center text-[11px] text-slate-400" aria-hidden="true">⧉</span>
            <span>Copiar</span>
        </button>
        <button type="button" role="menuitem" data-action="paste" class="flex w-full items-center gap-2 px-3 py-2 text-left text-slate-800 dark:text-slate-100 hover:bg-slate-50 dark:hover:bg-slate-700 disabled:opacity-40 disabled:pointer-events-none">
            <span class="inline-flex h-4 w-4 items-center justify-center text-[11px] text-slate-400" aria-hidden="true">☰</span>
            <span>Pegar</span>
        </button>
        <div class="my-1 border-t border-slate-100 dark:border-slate-700" role="separator"></div>
        <button type="button" role="menuitem" data-action="delete-shifts" class="flex w-full items-center gap-2 px-3 py-2 text-left text-rose-600 dark:text-rose-300 hover:bg-rose-50 dark:hover:bg-rose-950/40 disabled:opacity-40 disabled:pointer-events-none">
            <span class="inline-flex h-4 w-4 items-center justify-center text-[11px]" aria-hidden="true">×</span>
            <span>Eliminar turno</span>
        </button>
        <button type="button" role="menuitem" data-action="delete-absences" class="hidden w-full items-center gap-2 px-3 py-2 text-left text-rose-600 dark:text-rose-300 hover:bg-rose-50 dark:hover:bg-rose-950/40 disabled:opacity-40 disabled:pointer-events-none">
            <span class="inline-flex h-4 w-4 items-center justify-center text-[11px]" aria-hidden="true">×</span>
            <span>Eliminar ausencia</span>
        </button>
    </div>

    @if($canPublish ?? false)
    <dialog id="modal-publish-schedules" class="rounded-2xl p-0 w-full max-w-2xl backdrop:bg-slate-900/40">
        <div class="bg-white dark:bg-slate-800 flex flex-col max-h-[85vh]">
            <div class="px-4 py-3 border-b border-slate-200 dark:border-slate-700">
                <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Publicar horarios</h2>
                <p id="publish-store-label" class="text-xs text-slate-500 dark:text-slate-400 mt-0.5">{{ $store->name }}</p>
            </div>
            <div id="publish-step-select" class="px-4 py-3 space-y-3 overflow-auto flex-1">
                <div class="flex items-center justify-between gap-2">
                    <button type="button" id="publish-prev-month" class="rounded-lg border border-slate-200 dark:border-slate-600 px-2 py-1 text-xs font-semibold">←</button>
                    <span id="publish-month-label" class="text-xs font-semibold text-slate-700 dark:text-slate-200"></span>
                    <button type="button" id="publish-next-month" class="rounded-lg border border-slate-200 dark:border-slate-600 px-2 py-1 text-xs font-semibold">→</button>
                </div>
                <div class="flex flex-wrap gap-2 text-[11px]">
                    <button type="button" id="publish-select-all" class="font-semibold text-[#1F8F84] hover:underline">Seleccionar todas las publicables</button>
                    <span class="text-slate-300">·</span>
                    <button type="button" id="publish-deselect-all" class="font-semibold text-slate-500 hover:underline">Deseleccionar todas</button>
                    <span id="publish-selected-count" class="ml-auto font-semibold text-slate-600 dark:text-slate-300">0 seleccionadas</span>
                </div>
                <div id="publish-weeks-list" class="space-y-1.5"></div>
            </div>
            <div id="publish-step-review" class="hidden px-4 py-3 space-y-3 overflow-auto flex-1 text-sm">
                <div id="publish-review-summary" class="space-y-2 text-slate-700 dark:text-slate-200"></div>
                <div id="publish-review-compensations" class="hidden space-y-2"></div>
                <div id="publish-review-errors" class="hidden rounded-xl bg-rose-50 dark:bg-rose-950/40 px-3 py-2 text-xs text-rose-700 dark:text-rose-200 space-y-1"></div>
            </div>
            <div class="px-4 py-3 border-t border-slate-200 dark:border-slate-700 flex flex-wrap justify-end gap-2">
                <button type="button" id="publish-cancel" class="rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-2 text-sm font-semibold">Cancelar</button>
                <button type="button" id="publish-back" class="hidden rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-2 text-sm font-semibold">Atrás</button>
                <button type="button" id="publish-review-btn" class="rounded-xl bg-slate-800 dark:bg-slate-600 px-3 py-2 text-sm font-semibold text-white">Revisar publicación</button>
                <button type="button" id="publish-confirm-btn" class="hidden rounded-xl bg-[#224D5F] px-3 py-2 text-sm font-semibold text-white">Confirmar publicación</button>
            </div>
        </div>
    </dialog>
    @endif
    @endif
</div>

@if($canEdit || ($canPublish ?? false))
<style>
  .schedule-employee-row.row-drag-source td { background-color: rgba(37, 173, 159, 0.10) !important; }
  .schedule-employee-row.row-drag-target td { outline: 2px solid rgba(34, 77, 95, 0.45); outline-offset: -2px; background-color: rgba(34, 77, 95, 0.08) !important; }
  .schedule-row-ghost {
    position: fixed; z-index: 100; pointer-events: none; opacity: 0.92;
    padding: 0.5rem 0.75rem; border-radius: 0.75rem;
    background: #fff; color: #0f172a; font-size: 0.75rem; font-weight: 600;
    box-shadow: 0 10px 30px rgba(15, 23, 42, 0.18);
    border: 1px solid rgba(148, 163, 184, 0.5);
  }
  .dark .schedule-row-ghost { background: #1e293b; color: #f1f5f9; border-color: rgba(71, 85, 105, 0.8); }
</style>
<style>
  .schedule-cell.selected {
    background-color: rgba(37, 173, 159, 0.10);
  }
  .dark .schedule-cell.selected {
    background-color: rgba(37, 173, 159, 0.16);
  }
  .schedule-cell.schedule-cell-active {
    outline: 2px solid #1F8F84;
    outline-offset: -2px;
    box-shadow: inset 0 0 0 1px rgba(31, 143, 132, 0.35);
    z-index: 1;
    position: relative;
  }
  .dark .schedule-cell.schedule-cell-active {
    outline-color: #34d3c4;
  }
</style>
<script src="{{ asset('workforce/js/schedule-keyboard-core.js') }}?v=1"></script>
<script src="{{ asset('workforce/js/schedule-editor.js') }}?v=25" defer></script>
@endif
<script>
(function () {
    const root = document.getElementById('schedule-jump');
    const button = document.getElementById('schedule-jump-button');
    const panel = document.getElementById('schedule-jump-calendar');
    if (!root || !button || !panel) {
        return;
    }

    const mode = panel.dataset.mode;
    const months = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    const weekdays = ['L', 'M', 'X', 'J', 'V', 'S', 'D'];
    const anchor = parseIso(panel.dataset.anchor);
    let visible = new Date(anchor.getFullYear(), anchor.getMonth(), 1);

    function parseIso(value) {
        const [year, month, day] = value.split('-').map(Number);
        return new Date(year, month - 1, day);
    }

    function toIso(date) {
        const month = String(date.getMonth() + 1).padStart(2, '0');
        const day = String(date.getDate()).padStart(2, '0');
        return date.getFullYear() + '-' + month + '-' + day;
    }

    function render() {
        const year = visible.getFullYear();
        const month = visible.getMonth();
        const first = new Date(year, month, 1);
        const pad = (first.getDay() + 6) % 7;
        const days = new Date(year, month + 1, 0).getDate();
        const selectedMonday = new Date(anchor);
        selectedMonday.setDate(anchor.getDate() - ((anchor.getDay() + 6) % 7));
        const selectedSunday = new Date(selectedMonday);
        selectedSunday.setDate(selectedMonday.getDate() + 6);

        let html = '<div class="mb-1 flex items-center justify-between px-1">'
            + '<button type="button" data-nav="-1" class="rounded-lg px-2 py-1 text-sm font-semibold text-slate-500 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-700" aria-label="Mes anterior">‹</button>'
            + '<div class="text-sm font-semibold capitalize text-slate-800 dark:text-slate-100">' + months[month] + ' ' + year + '</div>'
            + '<button type="button" data-nav="1" class="rounded-lg px-2 py-1 text-sm font-semibold text-slate-500 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-700" aria-label="Mes siguiente">›</button>'
            + '</div><div class="grid grid-cols-7 px-1 text-center text-[10px] font-semibold text-slate-400">';
        weekdays.forEach(function (label) {
            html += '<span class="py-1">' + label + '</span>';
        });
        html += '</div><div class="grid grid-cols-7 gap-0.5 p-1">';
        for (let blank = 0; blank < pad; blank++) {
            html += '<span></span>';
        }
        for (let day = 1; day <= days; day++) {
            const date = new Date(year, month, day);
            const value = toIso(date);
            const selected = value === toIso(anchor);
            const inWeek = mode === 'week' && date >= selectedMonday && date <= selectedSunday;
            const tone = selected
                ? 'bg-[#25AD9F] text-white'
                : (inWeek
                    ? 'bg-[#25AD9F]/15 text-slate-800 dark:text-slate-100'
                    : 'text-slate-700 hover:bg-slate-100 dark:text-slate-200 dark:hover:bg-slate-700');
            html += '<button type="button" data-date="' + value + '" class="h-8 rounded-lg text-xs font-semibold ' + tone + '">' + day + '</button>';
        }
        html += '</div>';
        panel.innerHTML = html;
    }

    function openPanel() {
        render();
        panel.classList.remove('hidden');
        button.setAttribute('aria-expanded', 'true');
    }

    function closePanel() {
        panel.classList.add('hidden');
        button.setAttribute('aria-expanded', 'false');
    }

    button.addEventListener('click', function (event) {
        event.preventDefault();
        event.stopPropagation();
        if (panel.classList.contains('hidden')) {
            openPanel();
        } else {
            closePanel();
        }
    });

    panel.addEventListener('click', function (event) {
        const nav = event.target.closest('[data-nav]');
        if (nav) {
            visible.setMonth(visible.getMonth() + Number(nav.dataset.nav));
            render();
            return;
        }
        const day = event.target.closest('[data-date]');
        if (!day) {
            return;
        }
        const params = new URLSearchParams();
        params.set('store_id', panel.dataset.storeId);
        let base = panel.dataset.baseWeek;
        if (mode === 'day') {
            base = panel.dataset.baseDay;
            params.set('date', day.dataset.date);
        } else if (mode === 'month') {
            base = panel.dataset.baseMonth;
            params.set('date', day.dataset.date);
        } else {
            params.set('week', day.dataset.date);
        }
        window.location.assign(base + '?' + params.toString());
    });

    document.addEventListener('click', function (event) {
        if (!root.contains(event.target)) {
            closePanel();
        }
    });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            closePanel();
        }
    });
})();
</script>
@endsection
