@extends('layouts.app')

@section('title', 'Balance mensual')

@section('content')
@php
    use App\Models\WorkforceMonthlyLaborBalance;
    use App\Workforce\LaborPeriodStatus;
    use App\Workforce\MonthlyLaborBalanceStatus;

    $periodStatusClass = match ($period->status) {
        LaborPeriodStatus::CLOSED => 'bg-slate-800 text-white dark:bg-slate-200 dark:text-slate-900',
        LaborPeriodStatus::READY_TO_CLOSE => 'bg-emerald-50 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-200',
        LaborPeriodStatus::PENDING_REVIEW => 'bg-amber-50 text-amber-900 dark:bg-amber-900/40 dark:text-amber-100',
        LaborPeriodStatus::REOPENED => 'bg-sky-50 text-sky-900 dark:bg-sky-900/40 dark:text-sky-100',
        default => 'bg-slate-100 text-slate-700 dark:bg-slate-700 dark:text-slate-200',
    };
@endphp
<div class="space-y-4">
    <header class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        <nav class="mb-1 text-xs text-slate-500 dark:text-slate-400">
            <span>RR.HH.</span><span class="mx-1">/</span>
            <span>Horas y compensaciones</span><span class="mx-1">/</span>
            <span class="text-slate-700 dark:text-slate-300">Balance mensual</span>
        </nav>
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h1 class="text-lg font-semibold text-slate-900 dark:text-slate-100">Balance mensual</h1>
                <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
                    Consolidación informativa por período. Las diferencias no son horas extras ni deudas.
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <span class="inline-flex rounded-full px-3 py-1 text-xs font-semibold {{ $periodStatusClass }}">
                    {{ $period->statusLabel() }}
                </span>
                <span class="text-xs text-slate-500 dark:text-slate-400">{{ $period->period_key }}</span>
            </div>
        </div>

        <form method="GET" action="{{ route('workforce.monthly-balances.index') }}" class="mt-4 flex flex-wrap items-end gap-3">
            <div>
                <label class="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1">Mes</label>
                <input type="month" name="month" value="{{ $monthInput }}"
                       class="rounded-xl border-0 bg-slate-50 dark:bg-slate-900/50 px-3 py-2 text-sm text-slate-900 dark:text-slate-100 ring-1 ring-slate-200 dark:ring-slate-600">
            </div>
            <div>
                <label class="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1">Establecimiento</label>
                <select name="store_id" class="rounded-xl border-0 bg-slate-50 dark:bg-slate-900/50 px-3 py-2 text-sm text-slate-900 dark:text-slate-100 ring-1 ring-slate-200 dark:ring-slate-600">
                    <option value="">Todos</option>
                    @foreach($stores as $store)
                        <option value="{{ $store->id }}" @selected((int) $storeId === (int) $store->id)>{{ $store->name }}</option>
                    @endforeach
                </select>
            </div>
            <button class="rounded-xl bg-[#25AD9F] px-4 py-2 text-sm font-semibold text-white hover:opacity-90">Ver</button>
        </form>
    </header>

    @if(session('status'))
        <div class="rounded-xl bg-emerald-50 dark:bg-emerald-900/30 px-4 py-3 text-sm text-emerald-800 dark:text-emerald-200 ring-1 ring-emerald-100 dark:ring-emerald-800">
            {{ session('status') }}
        </div>
    @endif
    @php
        $incidents = $blockingIncidents ?? ['employees' => [], 'general' => [], 'title' => ''];
        $hasIncidents = !empty($incidents['employees']) || !empty($incidents['general']);
        $closeAttemptFailed = $errors->has('period');
        $otherErrors = collect($errors->keys())
            ->reject(fn ($key) => $key === 'period')
            ->flatMap(fn ($key) => $errors->get($key))
            ->filter()
            ->values();
    @endphp
    @if($otherErrors->isNotEmpty())
        <div class="rounded-xl bg-rose-50 dark:bg-rose-900/30 px-4 py-3 text-sm text-rose-800 dark:text-rose-200 ring-1 ring-rose-100 dark:ring-rose-800">
            <ul class="list-disc pl-4 space-y-1">
                @foreach($otherErrors as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if($hasIncidents && $period->status !== LaborPeriodStatus::CLOSED)
        <div @class([
            'rounded-xl px-4 py-3 text-sm ring-1',
            'bg-rose-50 dark:bg-rose-900/30 text-rose-900 dark:text-rose-100 ring-rose-100 dark:ring-rose-800' => $closeAttemptFailed,
            'bg-amber-50 dark:bg-amber-900/20 text-amber-900 dark:text-amber-100 ring-amber-100 dark:ring-amber-800' => ! $closeAttemptFailed,
        ])>
            <p class="font-semibold mb-2">{{ $incidents['title'] ?? 'Incidencias del período' }}</p>
            <div class="space-y-3">
                @foreach($incidents['employees'] as $emp)
                    <div>
                        <p class="font-medium">
                            @if(!empty($emp['url']))
                                <a href="{{ $emp['url'] }}" class="hover:underline">{{ $emp['name'] }}</a>
                            @else
                                {{ $emp['name'] }}
                            @endif
                        </p>
                        <ul class="list-disc pl-4 mt-0.5 space-y-0.5">
                            @foreach($emp['issues'] as $issue)
                                <li>{{ $issue }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
                @foreach($incidents['general'] ?? [] as $general)
                    <p>{{ $general }}</p>
                @endforeach
            </div>
        </div>
    @endif

    <div class="flex flex-wrap gap-2">
        @if($canRecalculate && $period->status !== LaborPeriodStatus::CLOSED)
            <form method="POST" action="{{ route('workforce.monthly-balances.recalculate-all') }}">
                @csrf
                <input type="hidden" name="month" value="{{ $monthInput }}">
                @if($storeId)<input type="hidden" name="store_id" value="{{ $storeId }}">@endif
                <input type="hidden" name="ensure_daily" value="1">
                <button class="rounded-xl bg-[#25AD9F] px-4 py-2 text-sm font-semibold text-white hover:opacity-90">
                    Calcular / recalcular mes
                </button>
            </form>
        @endif
        @if($canClose && $period->status !== LaborPeriodStatus::CLOSED)
            <form method="POST" action="{{ route('workforce.monthly-balances.close', $period) }}"
                  onsubmit="return confirm('¿Cerrar el período {{ $period->period_key }}? No autoriza horas extras.');">
                @csrf
                <button class="rounded-xl px-4 py-2 text-sm font-semibold text-slate-700 dark:text-slate-200 ring-1 ring-slate-200 dark:ring-slate-600">
                    Cerrar período
                </button>
            </form>
        @endif
        @if($canReopen && $period->status === LaborPeriodStatus::CLOSED)
            <form method="POST" action="{{ route('workforce.monthly-balances.reopen', $period) }}" class="flex flex-wrap items-end gap-2">
                @csrf
                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1">Motivo de reapertura</label>
                    <input type="text" name="reopen_reason" required minlength="5"
                           class="rounded-xl border-0 bg-slate-50 dark:bg-slate-900/50 px-3 py-2 text-sm ring-1 ring-slate-200 dark:ring-slate-600 min-w-[16rem]"
                           placeholder="Motivo obligatorio">
                </div>
                <button class="rounded-xl bg-amber-600 px-4 py-2 text-sm font-semibold text-white hover:opacity-90">
                    Reabrir período
                </button>
            </form>
        @endif
    </div>

    <section class="rounded-2xl bg-white dark:bg-slate-800 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 overflow-hidden">
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 dark:bg-slate-900/40 text-left text-xs uppercase tracking-wide text-slate-500 dark:text-slate-400">
                    <tr>
                        <th class="px-4 py-3 font-semibold">Empleado</th>
                        <th class="px-4 py-3 font-semibold text-right">Contratadas</th>
                        <th class="px-4 py-3 font-semibold text-right">Computables</th>
                        <th class="px-4 py-3 font-semibold text-right">Cobertura ausencias</th>
                        <th class="px-4 py-3 font-semibold text-right">Diferencia contractual</th>
                        <th class="px-4 py-3 font-semibold">Estado</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
                    @forelse($rows as $row)
                        @php
                            $st = match ($row->status) {
                                MonthlyLaborBalanceStatus::READY_TO_CLOSE => 'bg-emerald-50 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-200',
                                MonthlyLaborBalanceStatus::NEEDS_REVIEW => 'bg-amber-50 text-amber-900 dark:bg-amber-900/40 dark:text-amber-100',
                                MonthlyLaborBalanceStatus::CLOSED => 'bg-slate-200 text-slate-800 dark:bg-slate-600 dark:text-slate-100',
                                MonthlyLaborBalanceStatus::OUTDATED => 'bg-rose-50 text-rose-800 dark:bg-rose-900/40 dark:text-rose-200',
                                default => 'bg-slate-100 text-slate-700 dark:bg-slate-700 dark:text-slate-200',
                            };
                            $diff = $row->diff_computable_vs_contractual_seconds;
                            $diffClass = $diff === null ? '' : ($diff > 0 ? 'text-emerald-700 dark:text-emerald-300' : ($diff < 0 ? 'text-rose-700 dark:text-rose-300' : ''));
                        @endphp
                        <tr class="hover:bg-slate-50/80 dark:hover:bg-slate-900/30">
                            <td class="px-4 py-3">
                                <a href="{{ route('workforce.monthly-balances.show', $row) }}" class="font-medium text-slate-900 dark:text-slate-100 hover:text-brand-600">
                                    {{ $row->employee?->full_name ?? 'Empleado #'.$row->employee_id }}
                                </a>
                                @if(!empty($row->store_ids))
                                    <div class="text-xs text-slate-500 dark:text-slate-400 mt-0.5">
                                        @foreach($row->store_ids as $sid)
                                            {{ $storeNames[$sid] ?? ('Tienda #'.$sid) }}@if(!$loop->last), @endif
                                        @endforeach
                                    </div>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-right tabular-nums text-slate-800 dark:text-slate-200">
                                @if($row->contractual_resolved)
                                    {{ WorkforceMonthlyLaborBalance::formatSeconds($row->contractual_seconds) }}
                                @else
                                    <span class="text-amber-700 dark:text-amber-300">Pendiente de revisión</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-right tabular-nums text-slate-800 dark:text-slate-200">
                                {{ WorkforceMonthlyLaborBalance::formatSeconds($row->computable_seconds) }}
                            </td>
                            <td class="px-4 py-3 text-right tabular-nums text-slate-800 dark:text-slate-200">
                                {{ WorkforceMonthlyLaborBalance::formatSeconds($row->absence_coverage_seconds) }}
                            </td>
                            <td class="px-4 py-3 text-right tabular-nums font-medium {{ $diffClass }}">
                                {{ WorkforceMonthlyLaborBalance::formatSeconds($diff) }}
                            </td>
                            <td class="px-4 py-3">
                                <span class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-semibold {{ $st }}">{{ $row->statusLabel() }}</span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-4 py-8 text-center text-slate-500 dark:text-slate-400">
                                No hay balances para este mes. Use «Calcular / recalcular mes».
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($missingEmployees->isNotEmpty() && $canRecalculate && $period->status !== LaborPeriodStatus::CLOSED)
            <div class="border-t border-slate-100 dark:border-slate-700 px-4 py-3 text-xs text-slate-500 dark:text-slate-400">
                {{ $missingEmployees->count() }} empleado(s) sin balance en este filtro. El recálculo del mes los incluirá.
            </div>
        @endif
    </section>
</div>
@endsection
