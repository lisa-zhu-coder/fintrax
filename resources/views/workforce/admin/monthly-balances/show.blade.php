@extends('layouts.app')

@section('title', 'Balance mensual · Detalle')

@section('content')
@php
    use App\Models\WorkforceMonthlyLaborBalance;
    use App\Workforce\MonthlyLaborBalanceStatus;
    $statusClass = match ($balance->status) {
        MonthlyLaborBalanceStatus::READY_TO_CLOSE => 'bg-emerald-50 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-200',
        MonthlyLaborBalanceStatus::NEEDS_REVIEW => 'bg-amber-50 text-amber-900 dark:bg-amber-900/40 dark:text-amber-100',
        MonthlyLaborBalanceStatus::CLOSED => 'bg-slate-200 text-slate-800 dark:bg-slate-600 dark:text-slate-100',
        MonthlyLaborBalanceStatus::OUTDATED => 'bg-rose-50 text-rose-800 dark:bg-rose-900/40 dark:text-rose-200',
        default => 'bg-slate-100 text-slate-700 dark:bg-slate-700 dark:text-slate-200',
    };
@endphp
<div class="space-y-4">
    <header class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        <nav class="mb-1 text-xs text-slate-500 dark:text-slate-400">
            <span>RR.HH.</span><span class="mx-1">/</span>
            <span>Horas y compensaciones</span><span class="mx-1">/</span>
            <a href="{{ route('workforce.monthly-balances.index', ['month' => $balance->period_key]) }}" class="hover:text-brand-600">Balance mensual</a>
            <span class="mx-1">/</span>
            <span class="text-slate-700 dark:text-slate-300">Detalle</span>
        </nav>
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h1 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ $balance->employee?->full_name }}</h1>
                <p class="text-sm text-slate-500 dark:text-slate-400">
                    Período {{ $balance->period_key }}
                    · <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-semibold {{ $statusClass }}">{{ $balance->statusLabel() }}</span>
                    · v{{ $balance->calculation_version }}
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                <a href="{{ route('workforce.monthly-balances.index', ['month' => $balance->period_key]) }}"
                   class="rounded-xl px-4 py-2 text-sm font-semibold text-slate-700 dark:text-slate-200 ring-1 ring-slate-200 dark:ring-slate-600">Volver</a>
                @if($canRecalculate)
                <form method="POST" action="{{ route('workforce.monthly-balances.recalculate', $balance) }}">
                    @csrf
                    <input type="hidden" name="ensure_daily" value="1">
                    <button class="rounded-xl bg-[#25AD9F] px-4 py-2 text-sm font-semibold text-white hover:opacity-90">Recalcular</button>
                </form>
                @endif
            </div>
        </div>
    </header>

    @if(session('status'))
        <div class="rounded-xl bg-emerald-50 dark:bg-emerald-900/30 px-4 py-3 text-sm text-emerald-800 dark:text-emerald-200 ring-1 ring-emerald-100 dark:ring-emerald-800">
            {{ session('status') }}
        </div>
    @endif

    @php $compensatedBank = (int) data_get($balance->inputs_snapshot, 'compensated_bank_seconds', 0); @endphp
    <div class="grid grid-cols-2 gap-3 lg:grid-cols-5">
        <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
            <p class="text-xs text-slate-500 dark:text-slate-400">Obligación contractual</p>
            <p class="mt-1 text-xl font-semibold tabular-nums text-slate-900 dark:text-slate-100">
                @if($balance->contractual_resolved)
                    {{ WorkforceMonthlyLaborBalance::formatSeconds($balance->contractual_seconds) }}
                @else
                    <span class="text-sm text-amber-700 dark:text-amber-300">Pendiente de revisión</span>
                @endif
            </p>
        </div>
        <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
            <p class="text-xs text-slate-500 dark:text-slate-400">Horas computables</p>
            <p class="mt-1 text-xl font-semibold tabular-nums text-slate-900 dark:text-slate-100">{{ WorkforceMonthlyLaborBalance::formatSeconds($balance->computable_seconds) }}</p>
        </div>
        <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
            <p class="text-xs text-slate-500 dark:text-slate-400">Cobertura ausencias</p>
            <p class="mt-1 text-xl font-semibold tabular-nums text-slate-900 dark:text-slate-100">{{ WorkforceMonthlyLaborBalance::formatSeconds($balance->absence_coverage_seconds) }}</p>
        </div>
        <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
            <p class="text-xs text-slate-500 dark:text-slate-400">Compensadas (bolsa)</p>
            <p class="mt-1 text-xl font-semibold tabular-nums text-slate-900 dark:text-slate-100">{{ WorkforceMonthlyLaborBalance::formatSeconds($compensatedBank) }}</p>
        </div>
        <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-teal-100 dark:ring-teal-800 bg-teal-50/50 dark:bg-teal-900/20">
            <p class="text-xs text-teal-700 dark:text-teal-300">Diferencia contractual (informativa)</p>
            <p class="mt-1 text-xl font-semibold tabular-nums text-teal-900 dark:text-teal-100">{{ WorkforceMonthlyLaborBalance::formatSeconds($balance->diff_computable_vs_contractual_seconds) }}</p>
        </div>
    </div>

    <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <section class="lg:col-span-2 space-y-4">
            <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
                <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100 mb-3">Desglose semanal</h2>
                <div class="overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead class="text-xs uppercase text-slate-500 dark:text-slate-400">
                            <tr>
                                <th class="py-2 pr-3 text-left">Semana</th>
                                <th class="py-2 px-2 text-right">Contractual</th>
                                <th class="py-2 px-2 text-right">Planificado</th>
                                <th class="py-2 px-2 text-right">Computable</th>
                                <th class="py-2 pl-2 text-right">Ausencias</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
                            @foreach(($balance->weekly_breakdown ?? []) as $week)
                                <tr>
                                    <td class="py-2 pr-3 text-slate-700 dark:text-slate-300">
                                        {{ \Carbon\CarbonImmutable::parse($week['in_period_start'])->format('d/m') }}
                                        –
                                        {{ \Carbon\CarbonImmutable::parse($week['in_period_end'])->format('d/m') }}
                                    </td>
                                    <td class="py-2 px-2 text-right tabular-nums">{{ WorkforceMonthlyLaborBalance::formatSeconds($week['contractual_seconds'] ?? 0) }}</td>
                                    <td class="py-2 px-2 text-right tabular-nums">{{ WorkforceMonthlyLaborBalance::formatSeconds($week['planned_seconds'] ?? 0) }}</td>
                                    <td class="py-2 px-2 text-right tabular-nums">{{ WorkforceMonthlyLaborBalance::formatSeconds($week['computable_seconds'] ?? 0) }}</td>
                                    <td class="py-2 pl-2 text-right tabular-nums">{{ WorkforceMonthlyLaborBalance::formatSeconds($week['absence_coverage_seconds'] ?? 0) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
                <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100 mb-3">Desglose diario</h2>
                <div class="max-h-96 overflow-y-auto">
                    <table class="min-w-full text-sm">
                        <thead class="sticky top-0 bg-white dark:bg-slate-800 text-xs uppercase text-slate-500 dark:text-slate-400">
                            <tr>
                                <th class="py-2 pr-3 text-left">Día</th>
                                <th class="py-2 px-2 text-right">Contractual</th>
                                <th class="py-2 px-2 text-right">Planificado</th>
                                <th class="py-2 px-2 text-right">Registrado</th>
                                <th class="py-2 px-2 text-right">Computable</th>
                                <th class="py-2 pl-2 text-right">Ausencias</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
                            @foreach(($balance->weekly_breakdown ?? []) as $week)
                                @foreach(($week['days'] ?? []) as $day)
                                    <tr>
                                        <td class="py-1.5 pr-3 text-slate-700 dark:text-slate-300">{{ \Carbon\CarbonImmutable::parse($day['date'])->format('D d/m') }}</td>
                                        <td class="py-1.5 px-2 text-right tabular-nums">{{ WorkforceMonthlyLaborBalance::formatSeconds($day['contractual_seconds'] ?? 0) }}</td>
                                        <td class="py-1.5 px-2 text-right tabular-nums">{{ WorkforceMonthlyLaborBalance::formatSeconds($day['planned_seconds'] ?? 0) }}</td>
                                        <td class="py-1.5 px-2 text-right tabular-nums">{{ WorkforceMonthlyLaborBalance::formatSeconds($day['registered_seconds'] ?? 0) }}</td>
                                        <td class="py-1.5 px-2 text-right tabular-nums">{{ WorkforceMonthlyLaborBalance::formatSeconds($day['computable_seconds'] ?? 0) }}</td>
                                        <td class="py-1.5 pl-2 text-right tabular-nums">{{ WorkforceMonthlyLaborBalance::formatSeconds($day['absence_coverage_seconds'] ?? 0) }}</td>
                                    </tr>
                                @endforeach
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </section>

        <aside class="space-y-4">
            <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
                <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100 mb-3">Otras métricas</h2>
                <dl class="space-y-2 text-sm">
                    <div class="flex justify-between gap-2"><dt class="text-slate-500 dark:text-slate-400">Planificadas</dt><dd class="tabular-nums">{{ WorkforceMonthlyLaborBalance::formatSeconds($balance->planned_seconds) }}</dd></div>
                    <div class="flex justify-between gap-2"><dt class="text-slate-500 dark:text-slate-400">Registradas (fichaje)</dt><dd class="tabular-nums">{{ WorkforceMonthlyLaborBalance::formatSeconds($balance->registered_seconds) }}</dd></div>
                    <div class="flex justify-between gap-2"><dt class="text-slate-500 dark:text-slate-400">Validadas</dt><dd class="tabular-nums">{{ WorkforceMonthlyLaborBalance::formatSeconds($balance->validated_seconds) }}</dd></div>
                    <div class="flex justify-between gap-2"><dt class="text-slate-500 dark:text-slate-400">Ausencias incluidas</dt><dd class="tabular-nums">{{ WorkforceMonthlyLaborBalance::formatSeconds($balance->absence_included_seconds) }}</dd></div>
                    <div class="flex justify-between gap-2"><dt class="text-slate-500 dark:text-slate-400">Ausencias no incluidas</dt><dd class="tabular-nums">{{ WorkforceMonthlyLaborBalance::formatSeconds($balance->absence_excluded_seconds) }}</dd></div>
                    <div class="flex justify-between gap-2"><dt class="text-slate-500 dark:text-slate-400">Ausencias neutras</dt><dd class="tabular-nums">{{ WorkforceMonthlyLaborBalance::formatSeconds($balance->absence_neutral_seconds) }}</dd></div>
                    <div class="flex justify-between gap-2"><dt class="text-slate-500 dark:text-slate-400">Vs planificación</dt><dd class="tabular-nums">{{ WorkforceMonthlyLaborBalance::formatSeconds($balance->diff_computable_vs_planned_seconds) }}</dd></div>
                    <div class="flex justify-between gap-2"><dt class="text-slate-500 dark:text-slate-400">Jornadas listas / pend. / amb.</dt>
                        <dd class="tabular-nums">{{ $balance->ready_days }} / {{ $balance->pending_days }} / {{ $balance->ambiguous_days }}</dd>
                    </div>
                </dl>
            </div>

            @if(!empty($balance->store_breakdown))
            <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
                <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100 mb-3">Por establecimiento</h2>
                <ul class="space-y-3 text-sm">
                    @foreach($balance->store_breakdown as $sb)
                        <li class="rounded-xl bg-slate-50 dark:bg-slate-900/40 p-3">
                            <p class="font-medium text-slate-900 dark:text-slate-100">{{ $stores[$sb['store_id']]->name ?? ('Tienda #'.$sb['store_id']) }}</p>
                            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">
                                Computable {{ WorkforceMonthlyLaborBalance::formatSeconds($sb['computable_seconds'] ?? 0) }}
                                · Plan {{ WorkforceMonthlyLaborBalance::formatSeconds($sb['planned_seconds'] ?? 0) }}
                                · Ausencias {{ WorkforceMonthlyLaborBalance::formatSeconds($sb['absence_coverage_seconds'] ?? 0) }}
                            </p>
                        </li>
                    @endforeach
                </ul>
                <p class="mt-2 text-xs text-slate-500 dark:text-slate-400">La obligación contractual es única por empresa empleadora.</p>
            </div>
            @endif

            @if(!empty($balance->review_reasons))
            <div class="rounded-2xl bg-amber-50 dark:bg-amber-900/20 p-4 ring-1 ring-amber-100 dark:ring-amber-800">
                <h2 class="text-sm font-semibold text-amber-900 dark:text-amber-100 mb-2">Motivos de revisión</h2>
                <ul class="list-disc pl-4 text-sm text-amber-900 dark:text-amber-100 space-y-1">
                    @foreach($balance->review_reasons as $reason)
                        <li>{{ $reason }}</li>
                    @endforeach
                </ul>
            </div>
            @endif

            <div class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
                <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100 mb-2">Versiones</h2>
                <ul class="space-y-1.5 text-xs text-slate-600 dark:text-slate-300">
                    @foreach($history as $h)
                        <li class="flex justify-between gap-2">
                            <span>v{{ $h->calculation_version }} · {{ $h->statusLabel() }}</span>
                            <span class="tabular-nums">{{ optional($h->calculated_at)->timezone('Europe/Madrid')->format('d/m H:i') }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        </aside>
    </div>
</div>
@endsection
