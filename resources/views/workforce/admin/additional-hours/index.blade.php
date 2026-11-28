@extends('layouts.app')

@section('title', 'Horas adicionales')

@section('content')
@php
    use App\Workforce\AdditionalHourCaseStatus;
    use App\Workforce\LaborPeriodStatus;

    $periodStatusClass = match ($period->status) {
        LaborPeriodStatus::CLOSED => 'bg-slate-800 text-white dark:bg-slate-200 dark:text-slate-900',
        LaborPeriodStatus::READY_TO_CLOSE => 'bg-emerald-50 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-200',
        LaborPeriodStatus::PENDING_REVIEW => 'bg-amber-50 text-amber-900 dark:bg-amber-900/40 dark:text-amber-100',
        LaborPeriodStatus::REOPENED => 'bg-sky-50 text-sky-900 dark:bg-sky-900/40 dark:text-sky-100',
        default => 'bg-slate-100 text-slate-700 dark:bg-slate-700 dark:text-slate-200',
    };

    $fmtHours = function (?int $seconds): string {
        if ($seconds === null) {
            return '—';
        }
        $sign = $seconds < 0 ? '-' : '';
        $abs = abs($seconds);
        $h = intdiv($abs, 3600);
        $m = intdiv($abs % 3600, 60);

        return sprintf('%s%d:%02d', $sign, $h, $m);
    };
@endphp
<div class="space-y-4">
    <header class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        <nav class="mb-1 text-xs text-slate-500 dark:text-slate-400">
            <span>RR.HH.</span><span class="mx-1">/</span>
            <span>Horas y compensaciones</span><span class="mx-1">/</span>
            <span class="text-slate-700 dark:text-slate-300">Horas adicionales</span>
        </nav>
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h1 class="text-lg font-semibold text-slate-900 dark:text-slate-100">Horas adicionales</h1>
                <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
                    Diferencias detectadas pendientes de revisión humana. No generan bolsa ni pagos.
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <span class="inline-flex rounded-full px-3 py-1 text-xs font-semibold {{ $periodStatusClass }}">
                    {{ $period->statusLabel() }}
                </span>
                <span class="text-xs text-slate-500 dark:text-slate-400">{{ $period->period_key }}</span>
            </div>
        </div>

        <form method="GET" action="{{ route('workforce.additional-hours.index') }}" class="mt-4 flex flex-wrap items-end gap-3">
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

        @if($canReview && ! $period->isClosed())
            <form method="POST" action="{{ route('workforce.additional-hours.detect') }}" class="mt-3">
                @csrf
                <input type="hidden" name="month" value="{{ $monthInput }}">
                @if($storeId)<input type="hidden" name="store_id" value="{{ $storeId }}">@endif
                <input type="hidden" name="ensure_daily" value="1">
                <button class="rounded-xl bg-slate-900 dark:bg-slate-100 px-4 py-2 text-sm font-semibold text-white dark:text-slate-900 hover:opacity-90">
                    Actualizar detecciones
                </button>
            </form>
        @endif
    </header>

    @if(session('status'))
        <div class="rounded-xl bg-emerald-50 dark:bg-emerald-900/30 px-4 py-3 text-sm text-emerald-800 dark:text-emerald-200 ring-1 ring-emerald-100 dark:ring-emerald-800">
            {{ session('status') }}
        </div>
    @endif
    @if($errors->any())
        <div class="rounded-xl bg-rose-50 dark:bg-rose-900/30 px-4 py-3 text-sm text-rose-800 dark:text-rose-200 ring-1 ring-rose-100 dark:ring-rose-800">
            <ul class="list-disc pl-4 space-y-1">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <section class="rounded-2xl bg-white dark:bg-slate-800 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 overflow-hidden">
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 dark:bg-slate-900/40 text-left text-xs uppercase tracking-wide text-slate-500 dark:text-slate-400">
                    <tr>
                        <th class="px-4 py-3 font-medium">Empleado</th>
                        <th class="px-4 py-3 font-medium">Establecimientos</th>
                        <th class="px-4 py-3 font-medium">Diferencia</th>
                        <th class="px-4 py-3 font-medium">Pendiente</th>
                        <th class="px-4 py-3 font-medium">Autorizado</th>
                        <th class="px-4 py-3 font-medium">Estado</th>
                        <th class="px-4 py-3 font-medium"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
                    @forelse($cases as $case)
                        @php
                            $statusClass = match ($case->status) {
                                AdditionalHourCaseStatus::AUTHORIZED => 'bg-emerald-50 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-200',
                                AdditionalHourCaseStatus::PARTIALLY_AUTHORIZED => 'bg-sky-50 text-sky-800 dark:bg-sky-900/40 dark:text-sky-200',
                                AdditionalHourCaseStatus::REJECTED => 'bg-rose-50 text-rose-800 dark:bg-rose-900/40 dark:text-rose-200',
                                AdditionalHourCaseStatus::OUTDATED, AdditionalHourCaseStatus::PENDING_REVIEW, AdditionalHourCaseStatus::IN_REVIEW => 'bg-amber-50 text-amber-900 dark:bg-amber-900/40 dark:text-amber-100',
                                default => 'bg-slate-100 text-slate-700 dark:bg-slate-700 dark:text-slate-200',
                            };
                            $storeLabels = collect($case->store_ids ?? [])
                                ->map(fn ($id) => $storeNames[$id] ?? ('#'.$id))
                                ->filter()
                                ->implode(', ');
                            $hasStores = $storeLabels !== '';
                            $pending = max(0, (int) $case->candidate_seconds - (int) $case->authorized_seconds);
                            $isFinal = in_array($case->status, [
                                AdditionalHourCaseStatus::AUTHORIZED,
                                AdditionalHourCaseStatus::PARTIALLY_AUTHORIZED,
                                AdditionalHourCaseStatus::REJECTED,
                            ], true);
                            if (! in_array($case->status, [AdditionalHourCaseStatus::PENDING_REVIEW, AdditionalHourCaseStatus::IN_REVIEW], true)) {
                                // En parcial, la columna Pendiente muestra el residual no autorizado.
                                $pending = $case->status === AdditionalHourCaseStatus::PARTIALLY_AUTHORIZED
                                    ? max(0, (int) $case->candidate_seconds - (int) $case->authorized_seconds)
                                    : ($isFinal ? 0 : (int) $case->candidate_seconds);
                            }
                            $reviewReasons = collect($case->currentProposal?->review_reasons ?? [])->filter()->values();
                        @endphp
                        <tr class="text-slate-800 dark:text-slate-100">
                            <td class="px-4 py-3 font-medium">{{ $case->employee?->full_name ?? 'Empleado' }}</td>
                            <td class="px-4 py-3 text-slate-600 dark:text-slate-300">
                                @if($hasStores)
                                    {{ $storeLabels }}
                                @else
                                    <span class="text-slate-400 dark:text-slate-500">Sin jornadas atribuibles</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 tabular-nums">{{ $fmtHours($case->diff_seconds) }}</td>
                            <td class="px-4 py-3 tabular-nums">{{ $fmtHours($case->candidate_seconds) }}</td>
                            <td class="px-4 py-3 tabular-nums">{{ $fmtHours($case->authorized_seconds) }}</td>
                            <td class="px-4 py-3">
                                <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold {{ $statusClass }}">
                                    {{ $case->statusLabel() }}
                                </span>
                                @if($reviewReasons->isNotEmpty() && (int) $case->candidate_seconds === 0)
                                    <p class="mt-1 max-w-[16rem] text-xs text-amber-700 dark:text-amber-300">
                                        {{ $reviewReasons->first() }}
                                    </p>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-right">
                                <a href="{{ route('workforce.additional-hours.show', $case) }}" class="text-[#25AD9F] font-medium hover:underline">Detalle</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-4 py-8 text-center text-slate-500 dark:text-slate-400">
                                No hay detecciones para este mes. Actualice detecciones tras calcular el balance mensual.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>
@endsection
