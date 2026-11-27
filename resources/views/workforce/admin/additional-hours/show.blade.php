@extends('layouts.app')

@section('title', 'Horas adicionales · detalle')

@section('content')
@php
    use App\Workforce\AdditionalHourCaseStatus;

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

    $proposal = $case->currentProposal;
    $statusClass = match ($case->status) {
        AdditionalHourCaseStatus::AUTHORIZED => 'bg-emerald-50 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-200',
        AdditionalHourCaseStatus::PARTIALLY_AUTHORIZED => 'bg-sky-50 text-sky-800 dark:bg-sky-900/40 dark:text-sky-200',
        AdditionalHourCaseStatus::REJECTED => 'bg-rose-50 text-rose-800 dark:bg-rose-900/40 dark:text-rose-200',
        AdditionalHourCaseStatus::OUTDATED, AdditionalHourCaseStatus::PENDING_REVIEW, AdditionalHourCaseStatus::IN_REVIEW => 'bg-amber-50 text-amber-900 dark:bg-amber-900/40 dark:text-amber-100',
        default => 'bg-slate-100 text-slate-700 dark:bg-slate-700 dark:text-slate-200',
    };
    $candidateMinutes = round(((int) ($proposal?->candidate_seconds ?? $case->candidate_seconds)) / 60, 2);
    $residualSeconds = max(0, (int) ($proposal?->candidate_seconds ?? $case->candidate_seconds) - (int) $case->authorized_seconds);
    $reviewReasons = collect($proposal?->review_reasons ?? [])->filter()->values();
@endphp
<div class="space-y-4">
    <header class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        <nav class="mb-1 text-xs text-slate-500 dark:text-slate-400">
            <a href="{{ route('workforce.additional-hours.index', ['month' => $case->period_key]) }}" class="hover:underline">Horas adicionales</a>
            <span class="mx-1">/</span>
            <span class="text-slate-700 dark:text-slate-300">{{ $case->employee?->full_name }}</span>
        </nav>
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h1 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ $case->employee?->full_name }}</h1>
                <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
                    Período {{ $case->period_key }} · clasificación {{ $proposal?->classificationLabel() ?? 'Pendiente de clasificación' }}
                </p>
            </div>
            <span class="inline-flex rounded-full px-3 py-1 text-xs font-semibold {{ $statusClass }}">
                {{ $case->statusLabel() }}
            </span>
        </div>

        <div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <div class="rounded-xl bg-slate-50 dark:bg-slate-900/40 px-3 py-3">
                <div class="text-xs text-slate-500 dark:text-slate-400">Contractual</div>
                <div class="mt-1 text-lg font-semibold tabular-nums text-slate-900 dark:text-slate-100">{{ $fmtHours($proposal?->contractual_seconds) }}</div>
            </div>
            <div class="rounded-xl bg-slate-50 dark:bg-slate-900/40 px-3 py-3">
                <div class="text-xs text-slate-500 dark:text-slate-400">Computable</div>
                <div class="mt-1 text-lg font-semibold tabular-nums text-slate-900 dark:text-slate-100">{{ $fmtHours($proposal?->computable_seconds) }}</div>
            </div>
            <div class="rounded-xl bg-slate-50 dark:bg-slate-900/40 px-3 py-3">
                <div class="text-xs text-slate-500 dark:text-slate-400">Cobertura ausencias</div>
                <div class="mt-1 text-lg font-semibold tabular-nums text-slate-900 dark:text-slate-100">{{ $fmtHours($proposal?->absence_coverage_seconds) }}</div>
            </div>
            <div class="rounded-xl bg-slate-50 dark:bg-slate-900/40 px-3 py-3">
                <div class="text-xs text-slate-500 dark:text-slate-400">Candidato / autorizado</div>
                <div class="mt-1 text-lg font-semibold tabular-nums text-slate-900 dark:text-slate-100">
                    {{ $fmtHours($case->candidate_seconds) }} / {{ $fmtHours($case->authorized_seconds) }}
                </div>
            </div>
        </div>
        @if($case->status === AdditionalHourCaseStatus::PARTIALLY_AUTHORIZED)
            <p class="mt-3 text-sm text-slate-600 dark:text-slate-300">
                Residual no autorizado:
                <span class="font-semibold tabular-nums">{{ $fmtHours($residualSeconds) }}</span>
                (candidatos menos autorizados).
            </p>
        @endif
        @if($case->diff_seconds !== null)
            <p class="mt-2 text-sm text-slate-500 dark:text-slate-400">
                Diferencia contractual informativa:
                <span class="font-medium tabular-nums text-slate-700 dark:text-slate-200">{{ $fmtHours($case->diff_seconds) }}</span>
            </p>
        @endif

        @if($canReview || $canAuthorize)
            <div class="mt-4 flex flex-wrap gap-2">
                @if($canReview && $case->status === AdditionalHourCaseStatus::PENDING_REVIEW)
                    <form method="POST" action="{{ route('workforce.additional-hours.start-review', $case) }}" class="inline">
                        @csrf
                        <input type="hidden" name="lock_version" value="{{ $case->lock_version }}">
                        <input type="hidden" name="reason" value="Inicio de revisión operativa">
                        <input type="hidden" name="idempotency_key" value="review-{{ $case->id }}-{{ $case->lock_version }}">
                        <button class="rounded-xl bg-slate-900 dark:bg-slate-100 px-4 py-2 text-sm font-semibold text-white dark:text-slate-900">Revisar</button>
                    </form>
                @endif
                @if($canAuthorize)
                    <button type="button" id="openDecideModal"
                            class="rounded-xl bg-[#25AD9F] px-4 py-2 text-sm font-semibold text-white hover:opacity-90">
                        Autorizar / rechazar
                    </button>
                @endif
            </div>
        @elseif($periodClosed)
            <p class="mt-4 text-sm text-slate-500 dark:text-slate-400">Período cerrado: las decisiones quedan congeladas.</p>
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

    <section class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Establecimientos</h2>
        <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
            @forelse($stores as $store)
                <span class="mr-2">{{ $store->name }}</span>
            @empty
                Sin jornadas atribuibles en este período. Revise el balance mensual o el control horario.
            @endforelse
        </p>
        <div class="mt-3 flex flex-wrap gap-3 text-sm">
            @if($balance)
                <a href="{{ route('workforce.monthly-balances.show', $balance) }}" class="text-[#25AD9F] hover:underline">
                    Abrir balance mensual
                </a>
            @endif
            @if(($case->store_ids[0] ?? null) && $case->period_key)
                <a href="{{ route('workforce.time-control', ['store_id' => $case->store_ids[0], 'date' => $case->period_key.'-01', 'employee_id' => $case->employee_id]) }}"
                   class="text-[#25AD9F] hover:underline">
                    Abrir control horario
                </a>
            @endif
        </div>
        @if($reviewReasons->isNotEmpty())
            <div class="mt-3 rounded-xl bg-amber-50 dark:bg-amber-900/20 px-3 py-2 ring-1 ring-amber-100 dark:ring-amber-800">
                <p class="text-xs font-semibold text-amber-900 dark:text-amber-100">Motivos: balance no listo para autorizar</p>
                <ul class="mt-1 list-disc pl-5 text-sm text-amber-800 dark:text-amber-200 space-y-1">
                    @foreach($reviewReasons as $reason)
                        <li>{{ $reason }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
    </section>

    <section class="rounded-2xl bg-white dark:bg-slate-800 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 overflow-hidden">
        <div class="px-4 py-3 border-b border-slate-100 dark:border-slate-700">
            <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Jornadas relacionadas</h2>
            <p class="text-xs text-slate-500 dark:text-slate-400">Evidencia explicativa. La autorización es del total mensual.</p>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 dark:bg-slate-900/40 text-left text-xs uppercase tracking-wide text-slate-500 dark:text-slate-400">
                    <tr>
                        <th class="px-4 py-3 font-medium">Fecha</th>
                        <th class="px-4 py-3 font-medium">Tienda</th>
                        <th class="px-4 py-3 font-medium">Computable</th>
                        <th class="px-4 py-3 font-medium">Estado jornada</th>
                        <th class="px-4 py-3 font-medium">Control horario</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
                    @forelse(($proposal?->sources ?? []) as $source)
                        <tr class="text-slate-800 dark:text-slate-100">
                            <td class="px-4 py-3">{{ optional($source->work_date)->format('d/m/Y') }}</td>
                            <td class="px-4 py-3">{{ $stores[$source->store_id]->name ?? ('#'.$source->store_id) }}</td>
                            <td class="px-4 py-3 tabular-nums">{{ $fmtHours($source->computable_seconds) }}</td>
                            <td class="px-4 py-3">{{ $source->daily_status ?? '—' }}</td>
                            <td class="px-4 py-3">
                                @if($source->store_id && $source->work_date)
                                    <a class="text-[#25AD9F] hover:underline"
                                       href="{{ route('workforce.time-control', ['store_id' => $source->store_id, 'date' => $source->work_date->toDateString(), 'employee_id' => $case->employee_id]) }}">
                                        Abrir
                                    </a>
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-4 py-6 text-center text-slate-500 dark:text-slate-400">
                                Sin jornadas atribuibles. No hay evidencias diarias consolidadas para este caso.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="rounded-2xl bg-white dark:bg-slate-800 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 overflow-hidden">
        <div class="px-4 py-3 border-b border-slate-100 dark:border-slate-700">
            <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Historial de decisiones</h2>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 dark:bg-slate-900/40 text-left text-xs uppercase tracking-wide text-slate-500 dark:text-slate-400">
                    <tr>
                        <th class="px-4 py-3 font-medium">Fecha</th>
                        <th class="px-4 py-3 font-medium">Responsable</th>
                        <th class="px-4 py-3 font-medium">Decisión</th>
                        <th class="px-4 py-3 font-medium">Minutos</th>
                        <th class="px-4 py-3 font-medium">Motivo</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
                    @forelse($case->decisions as $decision)
                        <tr class="text-slate-800 dark:text-slate-100">
                            <td class="px-4 py-3">{{ optional($decision->decided_at)->timezone('Europe/Madrid')->format('d/m/Y H:i') }}</td>
                            <td class="px-4 py-3">{{ $decision->decidedByUser?->name ?? '—' }}</td>
                            <td class="px-4 py-3">{{ $decision->decisionLabel() }}</td>
                            <td class="px-4 py-3 tabular-nums">{{ $fmtHours($decision->authorized_seconds) }}</td>
                            <td class="px-4 py-3">{{ $decision->reason }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-4 py-6 text-center text-slate-500 dark:text-slate-400">Todavía no hay decisiones.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>

@if($canAuthorize)
<dialog id="decideModal" class="w-full max-w-md rounded-2xl bg-white dark:bg-slate-800 p-0 text-slate-900 dark:text-slate-100 shadow-xl ring-1 ring-slate-200 dark:ring-slate-700 backdrop:bg-slate-900/40">
    <form method="POST" action="{{ route('workforce.additional-hours.decide', $case) }}" class="p-5 space-y-4">
        @csrf
        <input type="hidden" name="lock_version" value="{{ $case->lock_version }}">
        <input type="hidden" name="idempotency_key" id="decideIdempotency" value="">
        <div>
            <h3 class="text-base font-semibold">Registrar decisión</h3>
            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
                Candidatos: {{ $candidateMinutes }} min. No genera bolsa ni liquidación.
            </p>
        </div>
        <div>
            <label class="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1">Decisión</label>
            <select name="decision_type" id="decisionType"
                    class="w-full rounded-xl border-0 bg-slate-50 dark:bg-slate-900/50 px-3 py-2 text-sm ring-1 ring-slate-200 dark:ring-slate-600">
                <option value="authorize">Autorizar completo</option>
                <option value="authorize_partial">Autorizar parcialmente</option>
                <option value="reject">Rechazar</option>
            </select>
        </div>
        <div id="minutesField">
            <label class="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1">Minutos autorizados</label>
            <input type="number" step="0.01" min="0" name="authorized_minutes" id="authorizedMinutes"
                   value="{{ $candidateMinutes }}"
                   class="w-full rounded-xl border-0 bg-slate-50 dark:bg-slate-900/50 px-3 py-2 text-sm ring-1 ring-slate-200 dark:ring-slate-600">
        </div>
        <div>
            <label class="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1">Motivo</label>
            <textarea name="reason" required rows="3"
                      class="w-full rounded-xl border-0 bg-slate-50 dark:bg-slate-900/50 px-3 py-2 text-sm ring-1 ring-slate-200 dark:ring-slate-600"
                      placeholder="Explique la decisión">{{ old('reason') }}</textarea>
        </div>
        <div class="flex justify-end gap-2 pt-1">
            <button type="button" id="closeDecideModal"
                    class="rounded-xl px-4 py-2 text-sm font-medium text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-700">
                Cancelar
            </button>
            <button class="rounded-xl bg-[#25AD9F] px-4 py-2 text-sm font-semibold text-white">Guardar</button>
        </div>
    </form>
</dialog>
<script>
(() => {
    const modal = document.getElementById('decideModal');
    const openBtn = document.getElementById('openDecideModal');
    const closeBtn = document.getElementById('closeDecideModal');
    const type = document.getElementById('decisionType');
    const minutesField = document.getElementById('minutesField');
    const minutesInput = document.getElementById('authorizedMinutes');
    const idem = document.getElementById('decideIdempotency');
    const candidate = {{ json_encode($candidateMinutes) }};

    const sync = () => {
        if (type.value === 'authorize') {
            minutesField.style.display = '';
            minutesInput.value = candidate;
            minutesInput.readOnly = true;
        } else if (type.value === 'authorize_partial') {
            minutesField.style.display = '';
            minutesInput.readOnly = false;
            if (Number(minutesInput.value) >= Number(candidate)) {
                minutesInput.value = Math.max(0, Number(candidate) - 0.01);
            }
        } else {
            minutesField.style.display = 'none';
            minutesInput.value = 0;
        }
    };

    openBtn?.addEventListener('click', () => {
        idem.value = 'decide-{{ $case->id }}-{{ $case->lock_version }}-' + Date.now();
        sync();
        modal.showModal();
    });
    closeBtn?.addEventListener('click', () => modal.close());
    type?.addEventListener('change', sync);
})();
</script>
@endif
@endsection
