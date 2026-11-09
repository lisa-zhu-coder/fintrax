{{--
  Contrato y jornada — vista compacta.
  Habitual vs vigente; temporal en resumen + modal/detalle.
  Precedencia efectiva: personalización > perfil vigente > employees.hours
--}}
@php
    $canAssignContract = $canAssignContract ?? false;
    $contractProfiles = $contractProfiles ?? collect();
    $currentContract = $currentContract ?? null;
    $contractHistory = $contractHistory ?? collect();
    $oldInput = $oldInput ?? [];
    $mode = $mode ?? 'edit';
    $employeeHours = $employeeHours ?? null;
    $contractFeatureEnabled = ! empty($contractFeatureEnabled);
    $employeeModel = $employee ?? null;
    $employeeRouteId = $employeeModel?->id ?? $currentContract?->employee_id;

    $fmtHours = function ($value) {
        if ($value === null || $value === '') {
            return null;
        }

        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    };

    $today = now()->startOfDay();
    $openTemporary = $mode === 'edit'
        ? $contractHistory->first(function ($row) use ($today) {
            return $row->assignment_kind === \App\Models\WorkforceEmployeeContractAssignment::KIND_TEMPORARY
                && ($row->valid_to === null || $row->valid_to->greaterThanOrEqualTo($today));
        })
        : null;
    $returnForOpen = $openTemporary
        ? $contractHistory->first(fn ($row) => $row->change_group === $openTemporary->change_group
            && $row->assignment_kind === \App\Models\WorkforceEmployeeContractAssignment::KIND_RETURN)
        : null;

    $habitualAssignment = $returnForOpen
        ?? ($currentContract && ! $currentContract->isTemporary() ? $currentContract : null)
        ?? $contractHistory->first(fn ($row) => ! $row->isTemporary() && ! $row->isReturn());

    $habitualHours = $habitualAssignment?->weekly_hours_override
        ?? $habitualAssignment?->profile?->weekly_hours
        ?? $employeeHours;
    $habitualProfileName = $habitualAssignment?->profile?->name;

    $tempHours = $openTemporary?->effectiveWeeklyHours();
    $tempIsActive = $openTemporary
        && $openTemporary->valid_from
        && $openTemporary->valid_from->lessThanOrEqualTo($today)
        && ($openTemporary->valid_to === null || $openTemporary->valid_to->greaterThanOrEqualTo($today));
    $tempIsScheduled = $openTemporary && $openTemporary->valid_from && $openTemporary->valid_from->greaterThan($today);
    $returnDate = $returnForOpen?->valid_from;
    $tempTitle = trim((string) ($openTemporary?->notes ?: ''));
    if ($tempTitle === '' || $tempTitle === 'Cambio temporal de jornada') {
        $tempTitle = ($fmtHours($tempHours) ?? '—').' h/semana';
    }

    $selectedProfileId = old(
        'contract_profile_id',
        $oldInput['contract_profile_id'] ?? $habitualAssignment?->contract_profile_id
    );
    $useCustom = (bool) old(
        'use_custom_hours',
        $oldInput['use_custom_hours'] ?? ($habitualAssignment?->weekly_hours_override !== null)
    );
    $isManual = $selectedProfileId === null || $selectedProfileId === '';
    $selectedValidFrom = old(
        'contract_valid_from',
        $oldInput['contract_valid_from'] ?? $habitualAssignment?->valid_from?->format('Y-m-d')
    );
    $hoursValue = old('hours', $oldInput['hours'] ?? (
        $useCustom && $habitualAssignment?->weekly_hours_override !== null
            ? $habitualAssignment->weekly_hours_override
            : ($habitualHours ?? $employeeHours)
    ));
    $selectedProfile = $contractProfiles->firstWhere('id', (int) $selectedProfileId);
    $summaryHours = $selectedProfile?->weekly_hours ?? $hoursValue;

    $forceHabitualEdit = $mode === 'create'
        || old('contract_touched') === '1'
        || $errors->has('contract_profile_id')
        || $errors->has('contract_valid_from')
        || $errors->has('hours');
    $openTempModal = $errors->has('temp_valid_from')
        || $errors->has('temp_valid_to')
        || $errors->has('temp_weekly_hours')
        || $errors->has('temp_contract_profile_id');
    $openTempDetail = $errors->has('assignment') || request()->boolean('temp_detail');

    $profilesPayload = $contractProfiles->map(fn ($p) => [
        'id' => $p->id,
        'name' => $p->name,
        'weekly_hours' => $p->weekly_hours,
    ])->values();

    $currentMeta = [
        'id' => $habitualAssignment?->contract_profile_id,
        'name' => $habitualAssignment?->profile?->name,
        'hours' => $habitualHours,
        'valid_from' => $habitualAssignment?->valid_from?->format('Y-m-d'),
        'has_custom' => $habitualAssignment?->weekly_hours_override !== null,
        'fallback_hours' => $employeeHours,
    ];
@endphp

<div class="md:col-span-2 rounded-xl border border-emerald-200/80 dark:border-emerald-800/80 bg-white/80 dark:bg-slate-800/50 p-3 sm:p-4 space-y-3"
     id="labor-contract-block"
     data-profiles='@json($profilesPayload)'
     data-current='@json($currentMeta)'
     data-habitual-hours="{{ $fmtHours($habitualHours) ?? '' }}">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <p class="text-xs font-semibold uppercase tracking-wide text-emerald-800 dark:text-emerald-200">Contrato y jornada</p>
        @if($contractFeatureEnabled && (auth()->user()->hasPermission('settings.workforce_contract_profiles.view') || auth()->user()->hasPermission('settings.workforce_contract_profiles.edit')))
            <a href="{{ route('settings.workforce.contract-profiles') }}" class="text-[11px] font-semibold text-[#1F8F84] hover:underline">Gestionar tipos de jornada</a>
        @endif
    </div>

    <input type="hidden" name="contract_touched" id="contract_touched" value="{{ old('contract_touched', $mode === 'create' ? '1' : '0') }}">

    {{-- ——— Jornada habitual (lectura) ——— --}}
    <div id="habitual-readonly" class="space-y-1.5 {{ $forceHabitualEdit ? 'hidden' : '' }}">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <div>
                <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">Jornada habitual</p>
                <p class="text-sm text-slate-900 dark:text-slate-100">
                    <span class="font-semibold">{{ $fmtHours($habitualHours) ?? '—' }} h/semana</span>
                    @if($habitualProfileName)
                        <span class="text-slate-500 dark:text-slate-400">· {{ $habitualProfileName }}</span>
                    @elseif($habitualHours !== null)
                        <span class="text-slate-500 dark:text-slate-400">· Manual</span>
                    @endif
                </p>
            </div>
            @if($contractFeatureEnabled && $canAssignContract && $mode === 'edit')
                <button type="button" id="btn-edit-habitual"
                        class="text-[11px] font-semibold text-[#1F8F84] hover:underline">
                    Cambiar jornada habitual
                </button>
            @endif
        </div>

        @if($tempIsActive)
            <div class="rounded-lg border border-amber-200/70 dark:border-amber-800/50 bg-amber-50/50 dark:bg-amber-900/15 px-3 py-2 text-xs text-slate-700 dark:text-slate-200 space-y-0.5">
                <p>
                    Jornada vigente ahora:
                    <span class="font-semibold text-amber-800 dark:text-amber-200">{{ $fmtHours($tempHours) ?? '—' }} h/semana</span>
                </p>
                @if($returnDate)
                    <p class="text-slate-500 dark:text-slate-400">
                        Retorno a {{ $fmtHours($habitualHours) ?? '—' }} h el {{ $returnDate->format('d/m/Y') }}
                    </p>
                @endif
            </div>
        @elseif($tempIsScheduled)
            <p class="text-[11px] text-slate-500 dark:text-slate-400">
                Vigente ahora: {{ $fmtHours($habitualHours) ?? '—' }} h
                · Cambio temporal programado
            </p>
        @endif
    </div>

    {{-- ——— Edición permanente (solo al iniciar cambio / alta) ——— --}}
    <div id="habitual-edit" class="space-y-3 {{ $forceHabitualEdit ? '' : 'hidden' }}">
        @if($mode === 'edit' && $canAssignContract)
            <div class="flex items-center justify-between gap-2">
                <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Cambiar jornada habitual</p>
                <button type="button" id="btn-cancel-habitual-edit" class="text-[11px] font-semibold text-slate-500 hover:underline">
                    Cancelar
                </button>
            </div>
        @endif

        @if($contractFeatureEnabled && $canAssignContract && $contractProfiles->isNotEmpty())
            <label class="block" for="contract_profile_id">
                <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Tipo de jornada</span>
                <select name="contract_profile_id" id="contract_profile_id"
                        class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm outline-none ring-brand-200 focus:ring-4">
                    <option value="" @selected($isManual)>Introducir jornada manualmente</option>
                    @foreach($contractProfiles as $profile)
                        @php
                            $hoursPart = $profile->weekly_hours !== null
                                ? $fmtHours($profile->weekly_hours).' horas semanales'
                                : null;
                            $optionLabel = $hoursPart ? $profile->name.' — '.$hoursPart : $profile->name;
                        @endphp
                        <option value="{{ $profile->id }}"
                                data-hours="{{ $profile->weekly_hours }}"
                                @selected((string) $selectedProfileId === (string) $profile->id)>
                            {{ $optionLabel }}
                        </option>
                    @endforeach
                </select>
            </label>
        @elseif($contractFeatureEnabled && $contractProfiles->isEmpty() && $canAssignContract)
            <p class="text-sm text-slate-600 dark:text-slate-300">
                No hay tipos de jornada configurados.
                <a href="{{ route('settings.workforce.contract-profiles', ['new' => 1]) }}" class="font-semibold text-[#1F8F84] hover:underline">Crearlos en Ajustes RR. HH.</a>
            </p>
            <input type="hidden" name="contract_profile_id" value="">
        @elseif($contractFeatureEnabled)
            <div>
                <span class="text-xs font-semibold text-slate-500">Tipo de jornada</span>
                <p class="mt-1 text-sm font-semibold text-slate-900 dark:text-slate-100">
                    {{ $habitualProfileName ?? 'Jornada manual' }}
                </p>
            </div>
        @endif

        <div id="hours-summary" class="rounded-lg bg-emerald-50/70 dark:bg-emerald-900/20 px-3 py-2 text-sm text-slate-800 dark:text-slate-100 {{ ($isManual || $useCustom || ! $contractFeatureEnabled || ! $canAssignContract || $contractProfiles->isEmpty()) ? 'hidden' : '' }}">
            Jornada contratada:
            <span class="font-semibold" id="hours-summary-value">{{ $fmtHours($summaryHours) ?? '—' }}</span>
            horas semanales
        </div>

        @php
            $profileSummaryMode = $contractFeatureEnabled && $canAssignContract && $contractProfiles->isNotEmpty() && ! $isManual && ! $useCustom;
        @endphp
        <div id="hours-edit-wrap" class="{{ $profileSummaryMode ? 'hidden' : '' }}">
            <label class="block max-w-xs">
                <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Horas semanales *</span>
                <input type="number" name="hours" id="contract_weekly_hours" step="0.25" min="0"
                       value="{{ $hoursValue }}"
                       @disabled($profileSummaryMode)
                       @if(! $profileSummaryMode) required @endif
                       class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm outline-none ring-brand-200 focus:ring-4">
            </label>
        </div>
        <input type="hidden" name="hours" id="contract_weekly_hours_mirror" value="{{ $summaryHours }}"
               @disabled(! $profileSummaryMode)>

        @if($contractFeatureEnabled && $canAssignContract && $contractProfiles->isNotEmpty())
            <label id="custom-hours-wrap" class="inline-flex items-start gap-2 {{ $isManual ? 'hidden' : '' }}">
                <input type="checkbox" name="use_custom_hours" value="1" id="use_custom_hours" @checked($useCustom)
                       class="mt-0.5 rounded border-slate-300 text-[#25AD9F] focus:ring-[#25AD9F]">
                <span class="text-xs text-slate-600 dark:text-slate-300">
                    Este empleado tiene una jornada diferente a la del perfil
                </span>
            </label>
        @endif

        @if($contractFeatureEnabled && $canAssignContract)
            <label id="application-date-edit" class="block max-w-xs">
                <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Fecha de aplicación de esta jornada *</span>
                <input type="date" name="contract_valid_from" id="contract_valid_from"
                       value="{{ $selectedValidFrom }}"
                       class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm outline-none ring-brand-200 focus:ring-4">
                <span class="mt-0.5 block text-[11px] text-slate-500 dark:text-slate-400">Independiente de la fecha de incorporación.</span>
            </label>
        @elseif($contractFeatureEnabled)
            <div>
                <span class="text-xs font-semibold text-slate-500">Fecha de aplicación de esta jornada</span>
                <p class="mt-1 text-sm text-slate-900 dark:text-slate-100">
                    {{ $habitualAssignment?->valid_from?->format('d/m/Y') ?? 'Sin historial registrado' }}
                </p>
            </div>
        @endif
    </div>

    {{-- ——— Temporal: resumen o CTA ——— --}}
    @if($mode === 'edit' && $canAssignContract && ($currentContract || $habitualAssignment || $openTemporary))
        <div class="border-t border-emerald-100 dark:border-emerald-900/40 pt-2 space-y-2">
            @if($openTemporary)
                <div class="flex flex-wrap items-start justify-between gap-2 rounded-lg border border-slate-200 dark:border-slate-600 bg-slate-50/80 dark:bg-slate-900/30 px-3 py-2">
                    <div class="min-w-0 space-y-0.5">
                        <p class="text-sm font-semibold text-slate-900 dark:text-slate-100">
                            {{ $tempTitle }}
                            @if($tempHours !== null && ! str_contains($tempTitle, (string) $fmtHours($tempHours)))
                                <span class="font-normal text-slate-600 dark:text-slate-300">— {{ $fmtHours($tempHours) }} h/semana</span>
                            @endif
                            @if($tempIsScheduled)
                                <span class="ml-1 inline-flex rounded-full bg-slate-200/80 dark:bg-slate-700 px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-slate-600 dark:text-slate-300">Programado</span>
                            @elseif($tempIsActive)
                                <span class="ml-1 inline-flex rounded-full bg-amber-100 dark:bg-amber-900/40 px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-amber-800 dark:text-amber-200">Vigente</span>
                            @endif
                        </p>
                        <p class="text-[11px] text-slate-600 dark:text-slate-300">
                            Del {{ $openTemporary->valid_from?->format('d/m/Y') }}
                            al {{ $openTemporary->valid_to?->format('d/m/Y') ?? '—' }}
                            @if($returnDate)
                                · Retorno a {{ $fmtHours($habitualHours) ?? '—' }} h el {{ $returnDate->format('d/m/Y') }}
                            @endif
                        </p>
                    </div>
                    <button type="button" id="btn-view-temporary"
                            class="shrink-0 text-[11px] font-semibold text-[#1F8F84] hover:underline">
                        Ver cambio
                    </button>
                </div>
            @elseif($employeeRouteId)
                <button type="button" id="btn-open-temp-modal"
                        class="inline-flex items-center gap-1 text-[11px] font-semibold text-[#1F8F84] hover:underline">
                    <span aria-hidden="true">+</span> Programar cambio temporal
                </button>
            @endif
        </div>
    @endif

    {{-- ——— Historial ——— --}}
    @if($mode === 'edit')
        @if($contractHistory->isNotEmpty())
            @php $statusSvc = app(\App\Services\Workforce\ContractProfileService::class); @endphp
            <details class="border-t border-emerald-100 dark:border-emerald-900/40 pt-1 group">
                <summary class="cursor-pointer list-none py-1.5 text-xs font-semibold text-[#1F8F84] hover:underline">
                    Historial de jornada
                </summary>
                <div class="mt-1 overflow-x-auto rounded-lg border border-slate-200 dark:border-slate-600">
                    <table class="min-w-full text-xs">
                        <thead class="bg-slate-50 dark:bg-slate-900/40 text-slate-500">
                            <tr>
                                <th class="px-2 py-1.5 text-left font-semibold">Tipo de jornada</th>
                                <th class="px-2 py-1.5 text-left font-semibold">Horas</th>
                                <th class="px-2 py-1.5 text-left font-semibold">Desde</th>
                                <th class="px-2 py-1.5 text-left font-semibold">Hasta</th>
                                <th class="px-2 py-1.5 text-left font-semibold">Estado</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
                            @foreach($contractHistory as $row)
                                @php
                                    $status = $statusSvc->assignmentStatusLabel($row);
                                    $hours = $row->weekly_hours_override ?? $row->profile?->weekly_hours;
                                    $highlight = str_contains($status, 'vigente') || $status === 'Actual';
                                @endphp
                                <tr class="{{ $highlight ? 'bg-emerald-50/50 dark:bg-emerald-900/20' : '' }}">
                                    <td class="px-2 py-1.5 text-slate-800 dark:text-slate-100">
                                        {{ $row->profile?->name ?? 'Manual' }}
                                        @if($row->isTemporary())
                                            <span class="text-amber-700 dark:text-amber-300">(temporal)</span>
                                        @elseif($row->isReturn())
                                            <span class="text-slate-500">(retorno)</span>
                                        @endif
                                    </td>
                                    <td class="px-2 py-1.5 tabular-nums">
                                        @if($hours !== null)
                                            {{ $fmtHours($hours) }} h
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td class="px-2 py-1.5">{{ $row->valid_from?->format('d/m/Y') }}</td>
                                    <td class="px-2 py-1.5">{{ $row->valid_to?->format('d/m/Y') ?? '—' }}</td>
                                    <td class="px-2 py-1.5">
                                        <span class="{{ $highlight ? 'font-semibold text-emerald-700 dark:text-emerald-300' : 'text-slate-500' }}">{{ $status }}</span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </details>
        @else
            <p class="text-[11px] text-slate-500 dark:text-slate-400 border-t border-emerald-100 dark:border-emerald-900/40 pt-2">
                Sin historial registrado
            </p>
        @endif
    @endif
</div>

{{-- Modales fuera del <form> padre (teleport a body) --}}
@if($mode === 'edit' && $canAssignContract && $employeeRouteId)
<template id="labor-contract-modals-template">
    {{-- Modal: programar cambio temporal --}}
    <div id="temp-change-modal" class="{{ $openTempModal ? '' : 'hidden' }} fixed inset-0 z-[60] overflow-y-auto" role="dialog" aria-modal="true" aria-labelledby="temp-change-title">
        <div class="fixed inset-0 bg-slate-900/50" data-close-temp-modal></div>
        <div class="relative mx-auto flex min-h-full max-w-lg items-center p-4">
            <div class="relative w-full rounded-2xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-800 shadow-xl">
                <div class="flex items-start justify-between gap-2 border-b border-slate-100 dark:border-slate-700 px-4 py-3">
                    <div>
                        <h2 id="temp-change-title" class="text-sm font-semibold text-[#224D5F] dark:text-slate-100">Programar cambio temporal</h2>
                        <p class="text-[11px] text-slate-500 dark:text-slate-400">
                            Habitual actual: {{ $fmtHours($habitualHours) ?? '—' }} h/semana
                            @if($habitualProfileName) ({{ $habitualProfileName }}) @endif
                        </p>
                    </div>
                    <button type="button" class="rounded-lg border border-slate-200 dark:border-slate-600 px-2 py-1 text-sm" data-close-temp-modal aria-label="Cerrar">✕</button>
                </div>
                <form method="POST" action="{{ route('employees.contract-temporary', $employeeRouteId) }}" id="temporary-change-form" class="px-4 py-4 space-y-3">
                    @csrf
                    <label class="block">
                        <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Nueva jornada temporal</span>
                        <select name="temp_contract_profile_id" id="temp_contract_profile_id"
                                class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
                            <option value="">Horas manuales (sin cambiar el perfil habitual)</option>
                            @foreach($contractProfiles as $profile)
                                <option value="{{ $profile->id }}" data-hours="{{ $profile->weekly_hours }}"
                                    @selected((string) old('temp_contract_profile_id') === (string) $profile->id)>
                                    {{ $profile->name }} — {{ $fmtHours($profile->weekly_hours) }} h/semana
                                </option>
                            @endforeach
                        </select>
                    </label>
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <label class="block">
                            <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Horas semanales temporales</span>
                            <input type="number" name="temp_weekly_hours" id="temp_weekly_hours" step="0.25" min="0" max="80"
                                   value="{{ old('temp_weekly_hours') }}"
                                   class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
                        </label>
                        <label class="block">
                            <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Motivo (opcional)</span>
                            <input type="text" name="temp_reason" maxlength="500" value="{{ old('temp_reason') }}"
                                   placeholder="Ej. Campaña de Navidad"
                                   class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
                        </label>
                        <label class="block">
                            <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Fecha de inicio *</span>
                            <input type="date" name="temp_valid_from" id="temp_valid_from" required value="{{ old('temp_valid_from') }}"
                                   class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
                        </label>
                        <label class="block">
                            <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Fecha de finalización *</span>
                            <input type="date" name="temp_valid_to" id="temp_valid_to" required value="{{ old('temp_valid_to') }}"
                                   class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
                        </label>
                    </div>
                    <p id="temp-confirm-text" class="rounded-lg bg-emerald-50/80 dark:bg-emerald-900/20 px-3 py-2 text-[11px] text-slate-700 dark:text-slate-200">
                        Durante este período trabajará las horas indicadas. Al finalizar, volverá automáticamente a su jornada habitual de {{ $fmtHours($habitualHours) ?? '—' }} h.
                    </p>
                    @foreach(['temp_valid_from','temp_valid_to','temp_weekly_hours','temp_contract_profile_id'] as $errKey)
                        @error($errKey)<p class="text-xs text-rose-600">{{ $message }}</p>@enderror
                    @endforeach
                    <div class="flex flex-wrap justify-end gap-2 pt-1">
                        <button type="button" data-close-temp-modal class="rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-2 text-xs font-semibold text-slate-700 dark:text-slate-200">
                            Cancelar
                        </button>
                        <button type="submit" class="rounded-xl bg-[#25AD9F] px-3 py-2 text-xs font-semibold text-white hover:bg-[#1F8F84]">
                            Confirmar cambio temporal
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    @if($openTemporary)
    {{-- Modal: detalle del cambio temporal --}}
    <div id="temp-detail-modal" class="{{ $openTempDetail ? '' : 'hidden' }} fixed inset-0 z-[60] overflow-y-auto" role="dialog" aria-modal="true" aria-labelledby="temp-detail-title">
        <div class="fixed inset-0 bg-slate-900/50" data-close-temp-detail></div>
        <div class="relative mx-auto flex min-h-full max-w-lg items-center p-4">
            <div class="relative w-full rounded-2xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-800 shadow-xl">
                <div class="flex items-start justify-between gap-2 border-b border-slate-100 dark:border-slate-700 px-4 py-3">
                    <div>
                        <h2 id="temp-detail-title" class="text-sm font-semibold text-[#224D5F] dark:text-slate-100">Detalle del cambio temporal</h2>
                        <p class="text-[11px] text-slate-500 dark:text-slate-400">
                            {{ $tempIsActive ? 'Vigente ahora' : 'Programado' }}
                        </p>
                    </div>
                    <button type="button" class="rounded-lg border border-slate-200 dark:border-slate-600 px-2 py-1 text-sm" data-close-temp-detail aria-label="Cerrar">✕</button>
                </div>
                <div class="px-4 py-4 space-y-3 text-sm">
                    <dl class="grid grid-cols-1 gap-2 text-xs sm:grid-cols-2">
                        <div>
                            <dt class="font-semibold text-slate-500">Jornada temporal</dt>
                            <dd class="text-slate-900 dark:text-slate-100">{{ $fmtHours($tempHours) ?? '—' }} h/semana
                                @if($openTemporary->profile)
                                    · {{ $openTemporary->profile->name }}
                                @endif
                            </dd>
                        </div>
                        <div>
                            <dt class="font-semibold text-slate-500">Jornada de retorno</dt>
                            <dd class="text-slate-900 dark:text-slate-100">{{ $fmtHours($habitualHours) ?? '—' }} h/semana
                                @if($habitualProfileName)
                                    · {{ $habitualProfileName }}
                                @endif
                                @if($returnDate)
                                    <span class="block text-slate-500">desde {{ $returnDate->format('d/m/Y') }}</span>
                                @endif
                            </dd>
                        </div>
                        <div class="sm:col-span-2">
                            <dt class="font-semibold text-slate-500">Motivo</dt>
                            <dd class="text-slate-900 dark:text-slate-100">{{ $openTemporary->notes ?: '—' }}</dd>
                        </div>
                    </dl>

                    <div id="temp-detail-readonly" class="rounded-lg bg-slate-50 dark:bg-slate-900/40 px-3 py-2 text-xs text-slate-700 dark:text-slate-200">
                        Del {{ $openTemporary->valid_from?->format('d/m/Y') }}
                        al {{ $openTemporary->valid_to?->format('d/m/Y') ?? '—' }}
                    </div>

                    <div id="temp-detail-edit" class="hidden space-y-3">
                        <form method="POST" action="{{ route('employees.contract-temporary.reschedule', [$openTemporary->employee_id, $openTemporary]) }}"
                              class="space-y-3"
                              onsubmit="return confirm('¿Actualizar las fechas del cambio temporal?');">
                            @csrf
                            <div class="grid grid-cols-2 gap-3">
                                <label class="block">
                                    <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Inicio *</span>
                                    <input type="date" name="temp_valid_from" required value="{{ $openTemporary->valid_from?->format('Y-m-d') }}"
                                           class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
                                </label>
                                <label class="block">
                                    <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Fin *</span>
                                    <input type="date" name="temp_valid_to" required value="{{ $openTemporary->valid_to?->format('Y-m-d') }}"
                                           class="mt-1 w-full rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
                                </label>
                            </div>
                            <button type="submit" class="rounded-xl bg-[#25AD9F] px-3 py-2 text-xs font-semibold text-white hover:bg-[#1F8F84]">
                                Guardar periodo
                            </button>
                        </form>
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-2 border-t border-slate-100 dark:border-slate-700 pt-3">
                        <button type="button" id="btn-toggle-temp-edit" class="text-[11px] font-semibold text-[#1F8F84] hover:underline">
                            Modificar período
                        </button>
                        <form method="POST" action="{{ route('employees.contract-temporary.cancel', [$openTemporary->employee_id, $openTemporary]) }}"
                              onsubmit="return confirm('¿Cancelar el cambio temporal y restaurar la jornada habitual?');">
                            @csrf
                            <button type="submit" class="rounded-xl border border-rose-300 dark:border-rose-700 px-3 py-2 text-xs font-semibold text-rose-700 dark:text-rose-300">
                                Cancelar cambio temporal
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
    @endif
</template>
@endif

@if($contractFeatureEnabled && $canAssignContract)
<script>
(() => {
    const block = document.getElementById('labor-contract-block');
    const form = block?.closest('form');
    const profileSelect = document.getElementById('contract_profile_id');
    const customBox = document.getElementById('use_custom_hours');
    const hoursInput = document.getElementById('contract_weekly_hours');
    const hoursMirror = document.getElementById('contract_weekly_hours_mirror');
    const hoursSummary = document.getElementById('hours-summary');
    const hoursSummaryValue = document.getElementById('hours-summary-value');
    const hoursEditWrap = document.getElementById('hours-edit-wrap');
    const customWrap = document.getElementById('custom-hours-wrap');
    const touchedInput = document.getElementById('contract_touched');
    const validFrom = document.getElementById('contract_valid_from');
    const habitualReadonly = document.getElementById('habitual-readonly');
    const habitualEdit = document.getElementById('habitual-edit');
    const btnEditHabitual = document.getElementById('btn-edit-habitual');
    const btnCancelHabitual = document.getElementById('btn-cancel-habitual-edit');
    if (!block || !form) return;

    const profiles = JSON.parse(block.dataset.profiles || '[]');
    const current = JSON.parse(block.dataset.current || '{}');
    const habitualHoursLabel = block.dataset.habitualHours || '—';
    let confirmed = false;

    function fmt(value) {
        if (value == null || value === '') return '—';
        const n = Number(value);
        if (Number.isNaN(n)) return String(value);
        return String(n).replace(/\.0+$/, '').replace(/(\.\d*?)0+$/, '$1');
    }

    function fmtDate(iso) {
        if (!iso) return '—';
        const p = String(iso).split('-');
        return p.length === 3 ? (p[2] + '/' + p[1] + '/' + p[0]) : iso;
    }

    function selectedProfile() {
        if (!profileSelect) return null;
        const id = profileSelect.value;
        return profiles.find((p) => String(p.id) === String(id)) || null;
    }

    function showHabitualEdit() {
        habitualReadonly?.classList.add('hidden');
        habitualEdit?.classList.remove('hidden');
        if (touchedInput) touchedInput.value = '1';
        if (validFrom && !validFrom.value) {
            validFrom.value = new Date().toISOString().slice(0, 10);
        }
        if (validFrom) validFrom.required = true;
    }

    function hideHabitualEdit() {
        habitualReadonly?.classList.remove('hidden');
        habitualEdit?.classList.add('hidden');
        if (touchedInput) touchedInput.value = '0';
        if (validFrom) validFrom.required = false;
        confirmed = false;
    }

    function markTouched() {
        showHabitualEdit();
    }

    function syncUi({ fromProfileChange = false } = {}) {
        if (!hoursInput) return;
        const profile = selectedProfile();
        const custom = !!(customBox && customBox.checked);
        const manual = !profile;

        if (customWrap) customWrap.classList.toggle('hidden', manual);

        if (manual || custom || !profileSelect) {
            hoursSummary?.classList.add('hidden');
            hoursEditWrap?.classList.remove('hidden');
            hoursInput.disabled = false;
            if (hoursMirror) hoursMirror.disabled = true;
            if (fromProfileChange && manual && current.fallback_hours != null && current.fallback_hours !== '') {
                hoursInput.value = current.fallback_hours;
            }
        } else {
            hoursSummary?.classList.remove('hidden');
            hoursEditWrap?.classList.add('hidden');
            if (hoursSummaryValue) hoursSummaryValue.textContent = fmt(profile.weekly_hours);
            if (hoursMirror) {
                hoursMirror.disabled = false;
                hoursMirror.value = profile.weekly_hours ?? '';
            }
            hoursInput.disabled = true;
            if (profile.weekly_hours != null) hoursInput.value = profile.weekly_hours;
        }
    }

    function hasContractChange() {
        if (!profileSelect) return false;
        const nextId = profileSelect.value || '';
        const curId = current.id != null ? String(current.id) : '';
        const custom = !!(customBox && customBox.checked);
        const hadCustom = !!current.has_custom;
        if (nextId !== curId) return true;
        if (custom !== hadCustom) return true;
        if (custom && hoursInput) {
            const curHours = current.hours != null ? Number(current.hours) : null;
            const nextHours = Number(hoursInput.value);
            if (curHours === null || Math.abs(curHours - nextHours) >= 0.001) return true;
        }
        return false;
    }

    function buildConfirm() {
        const profile = selectedProfile();
        const custom = !!(customBox && customBox.checked);
        const hours = custom || !profile
            ? hoursInput?.value
            : (profile.weekly_hours ?? hoursInput?.value);
        const toLabel = profile
            ? (profile.name + ' (' + fmt(hours) + ' h' + (custom ? ', excepción' : '') + ')')
            : ('Jornada manual (' + fmt(hours) + ' h)');
        const fromLabel = current.name
            ? (current.name + ' (' + fmt(current.hours) + ' h)')
            : ('Jornada manual (' + fmt(current.fallback_hours) + ' h)');
        return [
            'Se aplicará un cambio de jornada:',
            '',
            'De: ' + fromLabel,
            'A: ' + toLabel,
            'Fecha de aplicación: ' + fmtDate(validFrom?.value),
            '',
            'Los periodos anteriores se conservarán. ¿Continuar?'
        ].join('\n');
    }

    btnEditHabitual?.addEventListener('click', () => {
        showHabitualEdit();
        syncUi();
    });
    btnCancelHabitual?.addEventListener('click', () => hideHabitualEdit());

    profileSelect?.addEventListener('change', () => {
        if (customBox) customBox.checked = false;
        markTouched();
        syncUi({ fromProfileChange: true });
        confirmed = false;
    });
    customBox?.addEventListener('change', () => {
        markTouched();
        syncUi();
        confirmed = false;
    });
    hoursInput?.addEventListener('input', () => {
        if (hoursInput && !hoursInput.disabled) markTouched();
        confirmed = false;
    });
    validFrom?.addEventListener('change', () => { confirmed = false; });

    form.addEventListener('submit', (event) => {
        if (!hoursInput) return;
        const profile = selectedProfile();
        const custom = !!(customBox && customBox.checked);
        if (profile && !custom && hoursMirror) {
            hoursMirror.disabled = false;
            hoursInput.disabled = true;
        } else {
            hoursInput.disabled = false;
            if (hoursMirror) hoursMirror.disabled = true;
        }

        if (touchedInput?.value !== '1' || !hasContractChange()) {
            if (touchedInput) touchedInput.value = '0';
            if (validFrom) validFrom.required = false;
            return;
        }

        if (!validFrom?.value) {
            event.preventDefault();
            markTouched();
            validFrom?.focus();
            return;
        }

        if (!confirmed) {
            const ok = window.confirm(buildConfirm());
            if (!ok) {
                event.preventDefault();
                event.stopPropagation();
                return;
            }
            confirmed = true;
        }
    });

    if (!habitualEdit?.classList.contains('hidden')) {
        syncUi();
    }

    // —— Modales temporal (teleport fuera del form padre) ——
    const tpl = document.getElementById('labor-contract-modals-template');
    if (tpl) {
        document.body.appendChild(tpl.content.cloneNode(true));
        tpl.remove();
    }

    const tempModal = document.getElementById('temp-change-modal');
    const detailModal = document.getElementById('temp-detail-modal');
    const tempForm = document.getElementById('temporary-change-form');
    const tempProfile = document.getElementById('temp_contract_profile_id');
    const tempHours = document.getElementById('temp_weekly_hours');
    const tempConfirm = document.getElementById('temp-confirm-text');
    const tempFrom = document.getElementById('temp_valid_from');
    const tempTo = document.getElementById('temp_valid_to');

    function openModal(el) { el?.classList.remove('hidden'); }
    function closeModal(el) { el?.classList.add('hidden'); }

    document.getElementById('btn-open-temp-modal')?.addEventListener('click', () => openModal(tempModal));
    document.getElementById('btn-view-temporary')?.addEventListener('click', () => openModal(detailModal));
    document.querySelectorAll('[data-close-temp-modal]').forEach((btn) => {
        btn.addEventListener('click', () => closeModal(tempModal));
    });
    document.querySelectorAll('[data-close-temp-detail]').forEach((btn) => {
        btn.addEventListener('click', () => closeModal(detailModal));
    });

    function updateTempSummary() {
        if (!tempConfirm) return;
        const hours = tempHours?.value || tempProfile?.selectedOptions?.[0]?.dataset?.hours || '—';
        tempConfirm.textContent =
            'Durante este período trabajará ' + fmt(hours) + ' h semanales. Al finalizar, volverá automáticamente a su jornada habitual de '
            + (habitualHoursLabel || '—') + ' h.';
    }

    tempProfile?.addEventListener('change', () => {
        const hours = tempProfile.selectedOptions?.[0]?.dataset?.hours;
        if (hours && tempHours) tempHours.value = hours;
        updateTempSummary();
    });
    tempHours?.addEventListener('input', updateTempSummary);
    tempFrom?.addEventListener('change', updateTempSummary);
    tempTo?.addEventListener('change', updateTempSummary);
    updateTempSummary();

    tempForm?.addEventListener('submit', (event) => {
        const hours = tempHours?.value || tempProfile?.selectedOptions?.[0]?.dataset?.hours || '—';
        const msg = (tempConfirm?.textContent || '')
            + '\n\n¿Registrar este cambio temporal?';
        if (!window.confirm(msg)) {
            event.preventDefault();
        }
    });

    const btnToggleEdit = document.getElementById('btn-toggle-temp-edit');
    const detailReadonly = document.getElementById('temp-detail-readonly');
    const detailEdit = document.getElementById('temp-detail-edit');
    btnToggleEdit?.addEventListener('click', () => {
        const opening = detailEdit?.classList.contains('hidden');
        detailEdit?.classList.toggle('hidden', !opening);
        detailReadonly?.classList.toggle('hidden', !!opening);
        if (btnToggleEdit) {
            btnToggleEdit.textContent = opening ? 'Ocultar edición' : 'Modificar período';
        }
    });
})();
</script>
@endif
