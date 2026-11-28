@extends('layouts.app')

@section('title', 'Cálculo diario · Detalle')

@section('content')
@php
    use App\Models\WorkforceDailyLaborResult;
    use App\Support\Workforce\TimeControlNav;
    use App\Workforce\DailyLaborResultStatus;
    $statusClass = match ($result->status) {
        DailyLaborResultStatus::READY => 'bg-emerald-50 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-200',
        DailyLaborResultStatus::PROVISIONAL => 'bg-amber-50 text-amber-800 dark:bg-amber-900/40 dark:text-amber-200',
        DailyLaborResultStatus::OUTDATED => 'bg-slate-100 text-slate-600 dark:bg-slate-700 dark:text-slate-300',
        default => 'bg-rose-50 text-rose-800 dark:bg-rose-900/40 dark:text-rose-200',
    };
    $tabContext = [
        'store_id' => $result->store_id,
        'employee_id' => $result->employee_id,
        'week' => $result->work_date->toDateString(),
    ];
@endphp
<div class="space-y-4">
    <header class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 space-y-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <nav class="mb-1 text-xs text-slate-500 dark:text-slate-400">
                    <span>RR.HH.</span><span class="mx-1">/</span>
                    <a href="{{ route('workforce.daily-labor.index', ['store_id' => $result->store_id, 'week' => $result->work_date->toDateString()]) }}" class="hover:text-brand-600">Cálculo diario</a>
                    <span class="mx-1">/</span>
                    <span class="text-slate-700 dark:text-slate-300">Detalle</span>
                </nav>
                <h1 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ $result->employee?->full_name }}</h1>
                <p class="text-sm text-slate-500 dark:text-slate-400">
                    {{ $result->work_date->format('d/m/Y') }}
                    · {{ $result->store?->name }}
                    · <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-semibold {{ $statusClass }}">{{ $result->statusLabel() }}</span>
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                <a href="{{ route('workforce.daily-labor.index', ['store_id' => $result->store_id, 'week' => $result->work_date->toDateString(), 'employee_id' => $result->employee_id]) }}"
                   class="rounded-xl px-4 py-2 text-sm font-semibold text-slate-700 dark:text-slate-200 ring-1 ring-slate-200 dark:ring-slate-600">Volver</a>
                @if($canRecalculate && $result->is_current && $result->status !== DailyLaborResultStatus::LOCKED)
                <form method="POST" action="{{ route('workforce.daily-labor.recalculate', $result) }}">
                    @csrf
                    <button class="rounded-xl bg-[#25AD9F] px-4 py-2 text-sm font-semibold text-white hover:opacity-90">Recalcular</button>
                </form>
                @endif
            </div>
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

    <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <section class="lg:col-span-2 space-y-4">
            <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
                <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100 mb-3">Tiempos del día</h2>
                <dl class="grid grid-cols-2 gap-3 sm:grid-cols-3 text-sm">
                    <div class="rounded-xl bg-slate-50 dark:bg-slate-900/40 p-3">
                        <dt class="text-xs text-slate-500 dark:text-slate-400">Planificado</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-slate-900 dark:text-slate-100">{{ WorkforceDailyLaborResult::formatSeconds($result->planned_work_seconds) }}</dd>
                    </div>
                    <div class="rounded-xl bg-slate-50 dark:bg-slate-900/40 p-3">
                        <dt class="text-xs text-slate-500 dark:text-slate-400">Fichado (transcurrido)</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-slate-900 dark:text-slate-100">{{ WorkforceDailyLaborResult::formatSeconds($result->elapsed_seconds) }}</dd>
                    </div>
                    <div class="rounded-xl bg-slate-50 dark:bg-slate-900/40 p-3">
                        <dt class="text-xs text-slate-500 dark:text-slate-400">Intervalos de trabajo</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-slate-900 dark:text-slate-100">{{ WorkforceDailyLaborResult::formatSeconds($result->work_interval_seconds) }}</dd>
                    </div>
                    <div class="rounded-xl bg-teal-50 dark:bg-teal-900/30 p-3 ring-1 ring-teal-100 dark:ring-teal-800">
                        <dt class="text-xs text-teal-700 dark:text-teal-300">Tiempo computable</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-teal-900 dark:text-teal-100">{{ WorkforceDailyLaborResult::formatSeconds($result->computable_seconds) }}</dd>
                    </div>
                    <div class="rounded-xl bg-slate-50 dark:bg-slate-900/40 p-3">
                        <dt class="text-xs text-slate-500 dark:text-slate-400">Descansos registrados</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-slate-900 dark:text-slate-100">{{ WorkforceDailyLaborResult::formatSeconds($result->break_registered_seconds) }}</dd>
                    </div>
                    <div class="rounded-xl bg-slate-50 dark:bg-slate-900/40 p-3">
                        <dt class="text-xs text-slate-500 dark:text-slate-400">Diff. vs horario</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-slate-900 dark:text-slate-100">{{ WorkforceDailyLaborResult::formatSeconds($result->diff_computable_vs_planned_seconds) }}</dd>
                    </div>
                </dl>
            </div>

            <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
                <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100 mb-3">Descansos</h2>
                <dl class="grid grid-cols-1 gap-2 sm:grid-cols-3 text-sm">
                    <div>
                        <dt class="text-xs text-slate-500">No computables</dt>
                        <dd class="font-semibold tabular-nums">{{ WorkforceDailyLaborResult::formatSeconds($result->break_non_computable_seconds) }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-slate-500">Computables</dt>
                        <dd class="font-semibold tabular-nums">{{ WorkforceDailyLaborResult::formatSeconds($result->break_computable_seconds) }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-slate-500">Sin clasificar</dt>
                        <dd class="font-semibold tabular-nums">{{ WorkforceDailyLaborResult::formatSeconds($result->break_unclassified_seconds) }}</dd>
                    </div>
                </dl>
                <p class="mt-3 text-xs text-slate-500 dark:text-slate-400">
                    No se descuenta automáticamente una pausa planificada que no esté acreditada como no computable.
                </p>
            </div>

            <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
                <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100 mb-3">Contrato</h2>
                <dl class="grid grid-cols-1 gap-2 sm:grid-cols-2 text-sm">
                    <div>
                        <dt class="text-xs text-slate-500">Jornada semanal vigente</dt>
                        <dd class="font-semibold tabular-nums">
                            @if($result->contractual_weekly_seconds !== null)
                                {{ WorkforceDailyLaborResult::formatSeconds($result->contractual_weekly_seconds) }} / sem
                            @else
                                —
                            @endif
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-slate-500">Cuota diaria contractual</dt>
                        <dd class="font-semibold tabular-nums">
                            @if($result->contractual_daily_deferred)
                                Diferida al período
                            @else
                                {{ WorkforceDailyLaborResult::formatSeconds($result->contractual_daily_seconds) }}
                            @endif
                        </dd>
                    </div>
                </dl>
            </div>
        </section>

        <aside class="space-y-4">
            <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
                <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100 mb-2">Estado del cálculo</h2>
                @if(!empty($result->review_reasons))
                    <ul class="space-y-2 text-sm text-slate-700 dark:text-slate-300">
                        @foreach($result->review_reasons as $reason)
                            <li class="flex gap-2">
                                <span class="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full bg-amber-500"></span>
                                <span>{{ $reason }}</span>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <p class="text-sm text-slate-500">Sin incidencias de revisión.</p>
                @endif
                <dl class="mt-4 space-y-1 text-xs text-slate-500 dark:text-slate-400">
                    <div class="flex justify-between gap-2"><dt>Validación reconciliada</dt><dd>{{ $result->validation_reconciled ? 'Sí' : 'No' }}</dd></div>
                    <div class="flex justify-between gap-2"><dt>Fichajes consolidados</dt><dd>{{ $result->hours_consolidated ? 'Sí' : 'No' }}</dd></div>
                    <div class="flex justify-between gap-2"><dt>Política aplicada</dt><dd>{{ $result->labor_policy_applied ? 'Sí' : 'Por defecto' }}</dd></div>
                    <div class="flex justify-between gap-2"><dt>Calculado</dt><dd>{{ optional($result->calculated_at)->timezone('Europe/Madrid')->format('d/m/Y H:i') }}</dd></div>
                </dl>
            </div>

            <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
                <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100 mb-2">Historial de cálculos</h2>
                <ul class="space-y-2 text-sm">
                    @foreach($history as $h)
                        <li class="flex items-center justify-between gap-2">
                            <a href="{{ route('workforce.daily-labor.show', $h) }}" class="hover:underline {{ $h->is_current ? 'font-semibold text-slate-900 dark:text-slate-100' : 'text-slate-500' }}">
                                v{{ $h->calculation_version }} · {{ DailyLaborResultStatus::label($h->status) }}
                            </a>
                            <span class="tabular-nums text-xs text-slate-500">{{ WorkforceDailyLaborResult::formatSeconds($h->computable_seconds) }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        </aside>
    </div>
</div>
@endsection
