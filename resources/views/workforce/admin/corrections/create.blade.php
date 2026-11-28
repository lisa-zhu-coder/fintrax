@extends('layouts.app')

@section('title', 'Solicitar corrección')

@section('content')
@php
    use App\Support\Workforce\TimeControlNav;
    use App\Workforce\CorrectionAction;
    use App\Workforce\PunchType;
    $tz = $workday->timezone ?: 'Europe/Madrid';
    $returnContext = $returnContext ?? null;
    $backUrl = $returnContext
        ? TimeControlNav::validationReturnUrl($returnContext)
        : route('workforce.workdays.show', $workday);
    $typeLabels = [
        PunchType::CLOCK_IN => 'Entrada',
        PunchType::BREAK_START => 'Inicio descanso',
        PunchType::BREAK_END => 'Regreso de descanso',
        PunchType::CLOCK_OUT => 'Salida',
    ];
@endphp
<div class="space-y-6">
    <header class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        <nav class="mb-1 text-xs text-slate-500 dark:text-slate-400">
            <a href="{{ route('workforce.time-control') }}" class="hover:text-brand-600">Control horario</a>
            <span class="mx-1">/</span>
            @if($returnContext)
                <a href="{{ $backUrl }}" class="hover:text-brand-600">Validación</a>
            @else
                <a href="{{ route('workforce.workdays.show', $workday) }}" class="hover:text-brand-600">Registros</a>
            @endif
            <span class="mx-1">/</span>
            <span class="text-slate-700 dark:text-slate-300">Solicitar corrección</span>
        </nav>
        <h1 class="text-lg font-semibold text-slate-900 dark:text-slate-100">Solicitar corrección</h1>
        <p class="text-sm text-slate-500 dark:text-slate-400">
            {{ $workday->employee?->full_name }} · {{ $workday->store?->name }} · {{ $workday->opened_at?->timezone($tz)->format('d/m/Y') }}
        </p>
        @if($returnContext)
            <p class="mt-1 text-xs text-brand-700 dark:text-brand-300">Contexto conservado desde Validación · tras guardar podrás volver a la misma jornada.</p>
        @endif
    </header>

    <div class="overflow-x-auto rounded-2xl bg-white dark:bg-slate-800 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700">
        <div class="border-b border-slate-100 dark:border-slate-700 px-4 py-3">
            <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Eventos originales (inmutables)</h2>
        </div>
        <table class="min-w-full text-sm">
            <thead class="bg-slate-50 dark:bg-slate-900/40 text-left text-xs uppercase tracking-wide text-slate-500">
                <tr>
                    <th class="px-4 py-3">ID</th>
                    <th class="px-4 py-3">Hora</th>
                    <th class="px-4 py-3">Tipo</th>
                    <th class="px-4 py-3">Sync</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
                @forelse($workday->punchEvents as $event)
                    <tr class="text-slate-800 dark:text-slate-200">
                        <td class="px-4 py-3 tabular-nums">#{{ $event->id }}</td>
                        <td class="px-4 py-3 tabular-nums">{{ $event->origin_recorded_at?->timezone($tz)->format('d/m/Y H:i:s') }}</td>
                        <td class="px-4 py-3">{{ $typeLabels[$event->type] ?? $event->type }}</td>
                        <td class="px-4 py-3">
                            {{ $event->sync_status }}
                            @if($event->clock_anomaly)
                                <span class="ml-1 text-xs font-semibold text-rose-600">anomalía</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="px-4 py-6 text-center text-slate-500">Sin eventos.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <form method="POST" action="{{ route('workforce.corrections.store', $workday) }}" class="rounded-2xl bg-white dark:bg-slate-800 p-4 shadow-soft ring-1 ring-slate-100 dark:ring-slate-700 space-y-4">
        @csrf
        @if($returnContext)
            <input type="hidden" name="return_to" value="validation">
            <input type="hidden" name="return_store_id" value="{{ $returnContext['store_id'] ?? $workday->store_id }}">
            <input type="hidden" name="return_week" value="{{ $returnContext['week'] ?? '' }}">
            <input type="hidden" name="return_employee_id" value="{{ $returnContext['employee_id'] ?? $workday->employee_id }}">
            <input type="hidden" name="return_workday_id" value="{{ $returnContext['workday_id'] ?? $workday->id }}">
        @endif
        <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Datos de la solicitud</h2>

        @if($errors->any())
            <div class="rounded-xl bg-rose-50 dark:bg-rose-900/30 px-4 py-3 text-sm text-rose-800 dark:text-rose-200 ring-1 ring-rose-100 dark:ring-rose-800">
                <ul class="list-disc pl-5 space-y-1">
                    @foreach($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <label class="block">
            <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Tipo de corrección</span>
            <select name="action" id="correction-action" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm text-slate-900 dark:text-slate-100" required>
                @foreach($actions as $action)
                    <option value="{{ $action }}" @selected(old('action') === $action)>{{ CorrectionAction::label($action) }}</option>
                @endforeach
            </select>
        </label>

        <label class="block" id="field-event">
            <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Evento original</span>
            <select name="punch_event_id" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm text-slate-900 dark:text-slate-100">
                <option value="">—</option>
                @foreach($workday->punchEvents as $event)
                    <option value="{{ $event->id }}" @selected((string)old('punch_event_id') === (string)$event->id)>
                        #{{ $event->id }} · {{ $typeLabels[$event->type] ?? $event->type }} · {{ $event->origin_recorded_at?->timezone($tz)->format('d/m/Y H:i') }} · {{ $event->sync_status }}
                    </option>
                @endforeach
            </select>
            <p class="mt-1 text-[11px] text-slate-500">Obligatorio salvo «Añadir fichaje omitido».</p>
        </label>

        <label class="block" id="field-type">
            <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Tipo de fichaje</span>
            <select name="corrected_type" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm text-slate-900 dark:text-slate-100">
                <option value="">—</option>
                @foreach($punchTypes as $type)
                    <option value="{{ $type }}" @selected(old('corrected_type') === $type)>{{ $typeLabels[$type] ?? $type }}</option>
                @endforeach
            </select>
        </label>

        <label class="block" id="field-at">
            <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Fecha y hora propuesta</span>
            <input type="datetime-local" name="corrected_at" value="{{ old('corrected_at') }}" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm text-slate-900 dark:text-slate-100"/>
        </label>

        <label class="block">
            <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Motivo <span class="text-rose-600">*</span></span>
            <textarea name="reason" rows="3" required class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm text-slate-900 dark:text-slate-100" placeholder="Explica por qué es necesaria la corrección">{{ old('reason') }}</textarea>
        </label>

        <label class="block">
            <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Observaciones (opcional)</span>
            <textarea name="notes" rows="2" class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm text-slate-900 dark:text-slate-100">{{ old('notes') }}</textarea>
        </label>

        <div class="flex flex-wrap gap-2 pt-2">
            <button type="submit" class="rounded-xl bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">Enviar solicitud</button>
            <a href="{{ $backUrl }}" class="rounded-xl border border-slate-200 dark:border-slate-600 px-4 py-2 text-sm font-semibold text-slate-700 dark:text-slate-200">
                {{ $returnContext ? 'Volver a validación' : 'Cancelar' }}
            </a>
        </div>
    </form>
</div>

<script>
(() => {
    const action = document.getElementById('correction-action');
    const fieldEvent = document.getElementById('field-event');
    const fieldType = document.getElementById('field-type');
    const fieldAt = document.getElementById('field-at');
    const sync = () => {
        const v = action.value;
        const needsEvent = ['amend','void','accept_pending','reject_pending'].includes(v);
        const needsType = v === 'insert' || v === 'amend';
        const needsAt = v === 'insert' || v === 'amend';
        fieldEvent.style.display = needsEvent || v === 'amend' ? '' : (v === 'insert' ? 'none' : '');
        fieldEvent.style.display = v === 'insert' ? 'none' : '';
        fieldType.style.display = needsType ? '' : 'none';
        fieldAt.style.display = needsAt ? '' : 'none';
    };
    action.addEventListener('change', sync);
    sync();
})();
</script>
@endsection
