@extends('layouts.app')

@section('title', $employee->full_name)

@section('content')
@php
    $canViewSalary = auth()->user()->hasPermission('hr.employees.view_salary_store') || (auth()->user()->hasPermission('hr.employees.view_salary_own') && $employee->user_id === auth()->id());
    $showBankTab = ($canViewIban ?? false) || ($canEditIban ?? false);
    $showDocumentsTab = auth()->user()->hasPermission('hr.documents.view')
        || auth()->user()->hasPermission('hr.documents.upload')
        || auth()->user()->hasPermission('hr.documents.edit')
        || auth()->user()->hasPermission('hr.documents.delete')
        || auth()->user()->canViewPayrollSection($employee);
    $showAccessTab = (bool) $employee->user
        || auth()->user()->hasAnyPermission(['hr.employees.edit', 'hr.employees.configure', 'hr.employees.create'])
        || (auth()->user()->hasPermission('hr.workforce_pins.manage') && $employee->stores->isNotEmpty());
    $employeeTabs = [
        ['id' => 'personales', 'label' => 'Datos personales'],
        ['id' => 'laborales', 'label' => 'Datos laborales'],
    ];
    if ($showBankTab) {
        $employeeTabs[] = ['id' => 'banco', 'label' => 'Datos bancarios'];
    }
    if ($showDocumentsTab) {
        $employeeTabs[] = ['id' => 'documentos', 'label' => 'Documentos'];
    }
    if ($showAccessTab) {
        $employeeTabs[] = ['id' => 'acceso', 'label' => 'Acceso y fichaje'];
    }
    $requestedTab = (string) request('tab');
    $initialTab = collect($employeeTabs)->contains(fn ($tab) => $tab['id'] === $requestedTab)
        ? $requestedTab
        : $employeeTabs[0]['id'];
    if ($employee->trashed()) {
        $employmentStatus = 'Archivado';
    } elseif ($employee->end_date && $employee->end_date->toDateString() < now()->toDateString()) {
        $employmentStatus = 'Finalizado';
    } else {
        $employmentStatus = 'Activo';
    }
    $companyName = $employee->company?->name;
    $storeLabel = $employee->stores->isEmpty()
        ? null
        : (($totalStores > 0 && $employee->stores->count() === $totalStores)
            ? 'Todas las tiendas'
            : $employee->stores->pluck('name')->join(', '));
    $composedName = ($employee->first_name && $employee->last_name)
        ? \App\Models\Employee::composeFullName($employee->first_name, $employee->last_name)
        : null;
    $showInheritedName = trim((string) $employee->full_name) !== '' && $composedName !== $employee->full_name;
    $addressParts = array_values(array_filter([
        $employee->street,
        $employee->postal_code,
        $employee->city,
    ], fn ($part) => is_string($part) && trim($part) !== ''));
@endphp
<div class="space-y-4" id="employee-file" data-employee-id="{{ $employee->id }}" data-tab-return="{{ session()->has('success') || session()->has('error') || session('pin_once') || $errors->any() ? '1' : '0' }}">
    @include('employees.partials.file-chrome')
    <header class="ef-hero px-4 py-3">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2">
                    <h1 class="text-xl font-semibold tracking-tight text-[#224D5F] dark:text-slate-100">{{ $employee->full_name }}</h1>
                    <span @class([
                        'inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-semibold uppercase tracking-wide',
                        'bg-[#25AD9F]/15 text-[#1F8F84] dark:bg-[#25AD9F]/20 dark:text-[#7ddecf]' => $employmentStatus === 'Activo',
                        'bg-slate-100 text-slate-600 dark:bg-slate-700 dark:text-slate-300' => $employmentStatus === 'Finalizado',
                        'bg-amber-50 text-amber-800 dark:bg-amber-900/30 dark:text-amber-200' => $employmentStatus === 'Archivado',
                    ])>{{ $employmentStatus }}</span>
                </div>
                <p class="mt-1 text-sm text-slate-600 dark:text-slate-300">
                    {{ $employee->position ?: 'Sin puesto' }}
                    <span class="text-slate-300 dark:text-slate-600">·</span>
                    {{ $companyName ?: 'Sin empresa' }}
                </p>
                <p class="mt-0.5 text-sm text-slate-500 dark:text-slate-400">{{ $storeLabel ?: 'Sin establecimientos' }}</p>
            </div>
            <div class="flex shrink-0 flex-wrap items-center gap-2">
                @if($employee->trashed() && auth()->user()->hasPermission('hr.employees.archived_restore'))
                <form method="POST" action="{{ route('employees.restore', $employee->id) }}">
                    @csrf
                    <button type="submit" class="ef-btn-secondary">Restaurar</button>
                </form>
                @endif
                @if($employee->trashed() && auth()->user()->hasPermission('hr.employees.archived_permanent_delete'))
                <form method="POST" action="{{ route('employees.force-destroy', $employee->id) }}" onsubmit="return confirm('¿Eliminar definitivamente a este empleado? No se puede deshacer.');">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="ef-btn-danger">Eliminar definitivamente</button>
                </form>
                @endif
                @if(auth()->user()->hasPermission('hr.employees.configure'))
                <a href="{{ route('employees.edit', $employee) }}" class="ef-btn-primary">Editar</a>
                @endif
                <a href="{{ route('employees.index', $employee->trashed() ? ['archived' => 1] : []) }}" class="ef-btn-secondary">Volver</a>
            </div>
        </div>
    </header>

    @if($employee->trashed())
    <div class="rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800 dark:border-amber-900/50 dark:bg-amber-900/20 dark:text-amber-200">
        <strong>Empleado archivado.</strong> Ya no está en la empresa. Puedes restaurarlo desde la lista de empleados → Archivados.
    </div>
    @endif

    <div class="ef-tabs" role="tablist" aria-label="Secciones de la ficha">
        @foreach($employeeTabs as $tab)
        <button type="button"
            role="tab"
            id="tab-{{ $tab['id'] }}"
            data-employee-tab-target="{{ $tab['id'] }}"
            aria-controls="{{ $tab['id'] }}"
            aria-selected="{{ $initialTab === $tab['id'] ? 'true' : 'false' }}"
            tabindex="{{ $initialTab === $tab['id'] ? '0' : '-1' }}"
            class="ef-tab">
            {{ $tab['label'] }}
        </button>
        @endforeach
    </div>

    <div class="ef-card ef-pad">
        <div class="employee-panel space-y-4 {{ $initialTab === 'personales' ? '' : 'hidden' }}" id="personales" data-employee-panel="personales" role="tabpanel" aria-labelledby="tab-personales" @if($initialTab !== 'personales') hidden @endif>
            <section>
                <h2 class="ef-title">Información Personal</h2>
                <dl class="ef-fields">
                    <div>
                        <dt class="text-[11px] font-medium text-slate-500 dark:text-slate-400">Nombre</dt>
                        <dd class="mt-0.5 text-sm text-slate-900 dark:text-slate-100">@if($employee->first_name){{ $employee->first_name }}@else<span class="text-slate-400 dark:text-slate-500">Sin dato</span>@endif</dd>
                    </div>
                    <div>
                        <dt class="text-[11px] font-medium text-slate-500 dark:text-slate-400">Apellidos</dt>
                        <dd class="mt-0.5 text-sm text-slate-900 dark:text-slate-100">@if($employee->last_name){{ $employee->last_name }}@else<span class="text-slate-400 dark:text-slate-500">Sin dato</span>@endif</dd>
                    </div>
                    @if($showInheritedName)
                    <div class="sm:col-span-2">
                        <dt class="text-[11px] font-medium text-slate-500 dark:text-slate-400">Nombre heredado</dt>
                        <dd class="mt-0.5 text-sm text-slate-900 dark:text-slate-100">{{ $employee->full_name }} <span class="text-slate-400 dark:text-slate-500">· listados y nóminas</span></dd>
                    </div>
                    @endif
                    <div>
                        <dt class="text-[11px] font-medium text-slate-500 dark:text-slate-400">Fecha de nacimiento</dt>
                        <dd class="mt-0.5 text-sm text-slate-900 dark:text-slate-100">@if($employee->birth_date){{ $employee->birth_date->format('d/m/Y') }}@else<span class="text-slate-400 dark:text-slate-500">Sin dato</span>@endif</dd>
                    </div>
                    <div>
                        <dt class="text-[11px] font-medium text-slate-500 dark:text-slate-400">DNI/NIE</dt>
                        <dd class="mt-0.5 text-sm text-slate-900 dark:text-slate-100">@if($employee->dni){{ $employee->dni }}@else<span class="text-slate-400 dark:text-slate-500">Sin dato</span>@endif</dd>
                    </div>
                    <div>
                        <dt class="text-[11px] font-medium text-slate-500 dark:text-slate-400">Teléfono</dt>
                        <dd class="mt-0.5 text-sm text-slate-900 dark:text-slate-100">@if($employee->phone){{ $employee->phone }}@else<span class="text-slate-400 dark:text-slate-500">Sin dato</span>@endif</dd>
                    </div>
                    <div>
                        <dt class="text-[11px] font-medium text-slate-500 dark:text-slate-400">Correo electrónico</dt>
                        <dd class="mt-0.5 text-sm text-slate-900 dark:text-slate-100">@if($employee->email){{ $employee->email }}@else<span class="text-slate-400 dark:text-slate-500">Sin dato</span>@endif</dd>
                    </div>
                    <div class="sm:col-span-2">
                        <dt class="text-[11px] font-medium text-slate-500 dark:text-slate-400">Dirección</dt>
                        <dd class="mt-0.5 text-sm text-slate-900 dark:text-slate-100">@if($addressParts !== []){{ implode(', ', $addressParts) }}@else<span class="text-slate-400 dark:text-slate-500">Sin dato</span>@endif</dd>
                    </div>
                    <div>
                        <dt class="text-[11px] font-medium text-slate-500 dark:text-slate-400">Número de Seguridad Social</dt>
                        <dd class="mt-0.5 text-sm text-slate-900 dark:text-slate-100">@if($employee->social_security){{ $employee->social_security }}@else<span class="text-slate-400 dark:text-slate-500">Sin dato</span>@endif</dd>
                    </div>
                </dl>
            </section>
        </div>

        <div class="employee-panel space-y-6 {{ $initialTab === 'laborales' ? '' : 'hidden' }}" id="laborales" data-employee-panel="laborales" role="tabpanel" aria-labelledby="tab-laborales" @if($initialTab !== 'laborales') hidden @endif>
            @php
                $hoursOrigin = $hoursOrigin ?? 'ficha';
                $effectiveWeeklyHours = $effectiveWeeklyHours ?? ($employee->hours !== null ? (float) $employee->hours : null);
                $currentContract = $currentContract ?? null;
                $contractHistory = $contractHistory ?? collect();
                $originLabels = [
                    'personalizadas' => 'personalizadas',
                    'perfil' => 'del perfil',
                    'ficha' => 'de la ficha',
                ];
                $fmtShowHours = function ($value) {
                    if ($value === null || $value === '') {
                        return null;
                    }

                    return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
                };
                $showToday = now()->startOfDay();
                $openTemporary = $contractHistory->first(function ($row) use ($showToday) {
                    return $row->assignment_kind === \App\Models\WorkforceEmployeeContractAssignment::KIND_TEMPORARY
                        && ($row->valid_to === null || $row->valid_to->greaterThanOrEqualTo($showToday));
                });
                $returnForOpen = $openTemporary
                    ? $contractHistory->first(fn ($row) => $row->change_group === $openTemporary->change_group
                        && $row->assignment_kind === \App\Models\WorkforceEmployeeContractAssignment::KIND_RETURN)
                    : null;
                $habitualAssignment = $returnForOpen
                    ?? ($currentContract && ! $currentContract->isTemporary() ? $currentContract : null)
                    ?? $contractHistory->first(fn ($row) => ! $row->isTemporary() && ! $row->isReturn());
                $habitualHours = $habitualAssignment?->weekly_hours_override
                    ?? $habitualAssignment?->profile?->weekly_hours
                    ?? $employee->hours;
                $tempHours = $openTemporary?->effectiveWeeklyHours();
                $tempIsActive = (bool) ($openTemporary
                    && $openTemporary->valid_from
                    && $openTemporary->valid_from->lessThanOrEqualTo($showToday)
                    && ($openTemporary->valid_to === null || $openTemporary->valid_to->greaterThanOrEqualTo($showToday)));
                $tempIsScheduled = (bool) ($openTemporary && $openTemporary->valid_from && $openTemporary->valid_from->greaterThan($showToday));
                $returnDate = $returnForOpen?->valid_from;
                $tempTitle = trim((string) ($openTemporary?->notes ?: ''));
                if ($tempTitle === '' || $tempTitle === 'Cambio temporal de jornada') {
                    $tempTitle = ($fmtShowHours($tempHours) ?? '—').' h/semana';
                }
                $displayProfile = $tempIsActive
                    ? ($habitualAssignment?->profile?->name ?? 'Jornada manual')
                    : ($currentContract?->profile?->name ?? 'Jornada manual');
                $displayHours = $tempIsActive ? $habitualHours : $effectiveWeeklyHours;
                $displayValidFrom = $tempIsActive
                    ? ($habitualAssignment?->valid_from ?? $currentContract?->valid_from)
                    : $currentContract?->valid_from;
                $displayHoursOrigin = $tempIsActive
                    ? ($habitualAssignment?->weekly_hours_override !== null
                        ? 'personalizadas'
                        : ($habitualAssignment?->profile?->weekly_hours !== null ? 'perfil' : 'ficha'))
                    : $hoursOrigin;
            @endphp
            <section id="informacion-laboral">
                <div class="ef-section-row">
                    <h2 class="ef-title">Información Laboral</h2>
                    @if(auth()->user()->hasPermission('hr.employees.configure') || auth()->user()->hasPermission('hr.employees.edit'))
                        <a href="{{ route('employees.edit', $employee) }}" class="ef-shortcut-link">Editar jornada</a>
                    @endif
                </div>
                <dl class="ef-fields">
                    <div>
                        <dt class="text-[11px] font-medium text-slate-500 dark:text-slate-400">Puesto</dt>
                        <dd class="mt-0.5 text-sm text-slate-900 dark:text-slate-100">@if($employee->position){{ $employee->position }}@else<span class="text-slate-400 dark:text-slate-500">Sin dato</span>@endif</dd>
                    </div>
                    <div>
                        <dt class="text-[11px] font-medium text-slate-500 dark:text-slate-400">Empresa</dt>
                        <dd class="mt-0.5 text-sm text-slate-900 dark:text-slate-100">@if($companyName){{ $companyName }}@else<span class="text-slate-400 dark:text-slate-500">Sin dato</span>@endif</dd>
                    </div>
                    <div class="sm:col-span-2">
                        <dt class="text-[11px] font-medium text-slate-500 dark:text-slate-400">Establecimientos</dt>
                        <dd class="mt-1">
                            @if($employee->stores->count() > 0)
                                @if($employee->stores->count() == $totalStores && $totalStores > 0)
                                    <span class="inline-flex items-center rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700 dark:bg-slate-700 dark:text-slate-200">Todas las tiendas</span>
                                @else
                                    <span class="flex flex-wrap gap-1.5">
                                    @foreach($employee->stores as $store)
                                        <span class="inline-flex items-center rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700 dark:bg-slate-700 dark:text-slate-200">{{ $store->name }}</span>
                                    @endforeach
                                    </span>
                                @endif
                            @else
                                <span class="text-sm text-slate-400 dark:text-slate-500">Sin dato</span>
                            @endif
                        </dd>
                    </div>
                    <div>
                        <dt class="text-[11px] font-medium text-slate-500 dark:text-slate-400">Fecha de inicio</dt>
                        <dd class="mt-0.5 text-sm text-slate-900 dark:text-slate-100">{{ $employee->start_date->format('d/m/Y') }}</dd>
                    </div>
                    <div>
                        <dt class="text-[11px] font-medium text-slate-500 dark:text-slate-400">Fecha de finalización</dt>
                        <dd class="mt-0.5 text-sm text-slate-900 dark:text-slate-100">@if($employee->end_date){{ $employee->end_date->format('d/m/Y') }}@else<span class="text-slate-400 dark:text-slate-500">Sin dato</span>@endif</dd>
                    </div>
                </dl>
            </section>

            <section class="ef-group">
                    <h3 class="ef-subtitle">Contrato y jornada</h3>
                    <dl class="ef-fields">
                        <div>
                            <dt class="text-[11px] font-medium text-slate-500 dark:text-slate-400">{{ $tempIsActive ? 'Jornada habitual' : 'Tipo de jornada' }}</dt>
                            <dd class="mt-0.5 text-sm text-slate-900 dark:text-slate-100">{{ $displayProfile }}</dd>
                        </div>
                        <div>
                            <dt class="text-[11px] font-medium text-slate-500 dark:text-slate-400">{{ $tempIsActive ? 'Horas habituales' : 'Horas semanales contratadas' }}</dt>
                            <dd class="mt-0.5 text-sm text-slate-900 dark:text-slate-100">
                                @if($displayHours !== null)
                                    {{ $fmtShowHours($displayHours) }} horas semanales
                                    @if($displayHoursOrigin === 'personalizadas')
                                        <span class="text-xs text-slate-500 dark:text-slate-400">(excepción)</span>
                                    @elseif($displayHoursOrigin === 'perfil')
                                        <span class="text-xs text-slate-500 dark:text-slate-400">(del tipo de jornada)</span>
                                    @endif
                                @else
                                    <span class="text-slate-400 dark:text-slate-500">Sin dato</span>
                                @endif
                            </dd>
                        </div>
                        <div>
                            <dt class="text-[11px] font-medium text-slate-500 dark:text-slate-400">Fecha de aplicación</dt>
                            <dd class="mt-0.5 text-sm text-slate-900 dark:text-slate-100">@if($displayValidFrom){{ $displayValidFrom->format('d/m/Y') }}@else<span class="text-slate-400 dark:text-slate-500">Sin dato</span>@endif</dd>
                        </div>
                        @if(($tempIsActive ? $habitualAssignment : $currentContract)?->profile?->collective_agreement_ref)
                        <div>
                            <dt class="text-[11px] font-medium text-slate-500 dark:text-slate-400">Convenio de referencia</dt>
                            <dd class="mt-0.5 text-sm text-slate-900 dark:text-slate-100">{{ ($tempIsActive ? $habitualAssignment : $currentContract)->profile->collective_agreement_ref }}</dd>
                        </div>
                        @endif
                    </dl>

                    @if($tempIsActive)
                        <div class="ef-sep mt-3 space-y-0.5 border-t pt-3 text-sm text-slate-700 dark:text-slate-200">
                            <p>
                                Jornada vigente ahora:
                                <span class="font-semibold text-slate-900 dark:text-slate-100">{{ $fmtShowHours($tempHours) ?? 'Sin dato' }} h/semana</span>
                                @if($openTemporary?->profile?->name)
                                    <span class="text-slate-500 dark:text-slate-400">· {{ $openTemporary->profile->name }}</span>
                                @endif
                            </p>
                            @if($returnDate)
                                <p class="text-slate-500 dark:text-slate-400">
                                    Retorno a {{ $fmtShowHours($habitualHours) ?? 'Sin dato' }} h el {{ $returnDate->format('d/m/Y') }}
                                </p>
                            @endif
                        </div>
                    @endif

                    @if($openTemporary)
                        <div class="ef-sep mt-3 space-y-0.5 border-t pt-3">
                            <p class="text-sm text-slate-900 dark:text-slate-100">
                                <span class="font-semibold">{{ $tempTitle }}</span>
                                @if($tempHours !== null && ! str_contains($tempTitle, (string) ($fmtShowHours($tempHours) ?? '')))
                                    <span class="text-slate-600 dark:text-slate-300">— {{ $fmtShowHours($tempHours) }} h/semana</span>
                                @endif
                                @if($tempIsScheduled)
                                    <span class="ml-1 inline-flex rounded-full bg-slate-100 px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-slate-600 dark:bg-slate-700 dark:text-slate-300">Programado</span>
                                @elseif($tempIsActive)
                                    <span class="ml-1 inline-flex rounded-full bg-amber-100 px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-amber-800 dark:bg-amber-900/40 dark:text-amber-200">Vigente</span>
                                @endif
                            </p>
                            <p class="text-[11px] text-slate-600 dark:text-slate-300">
                                Del {{ $openTemporary->valid_from?->format('d/m/Y') }}
                                al {{ $openTemporary->valid_to?->format('d/m/Y') ?? 'Sin dato' }}
                                @if($returnDate)
                                    · Retorno a {{ $fmtShowHours($habitualHours) ?? 'Sin dato' }} h el {{ $returnDate->format('d/m/Y') }}
                                @endif
                            </p>
                            @if(auth()->user()->hasPermission('hr.employees.configure') || auth()->user()->hasPermission('hr.employees.edit'))
                                <p class="pt-0.5">
                                    <a href="{{ route('employees.edit', ['employee' => $employee, 'temp_detail' => 1]) }}#labor-contract-block"
                                       class="text-[11px] font-semibold text-[#1F8F84] hover:underline dark:text-[#7ddecf]">
                                        Ver o gestionar cambio
                                    </a>
                                </p>
                            @endif
                        </div>
                    @endif

                    @if(($contractHistory ?? collect())->isNotEmpty())
                        <details class="ef-sep mt-3 border-t pt-2">
                            <summary class="cursor-pointer list-none py-1 text-xs font-semibold text-[#1F8F84] hover:underline dark:text-[#7ddecf]">
                                Consultar cambios anteriores
                            </summary>
                            <div class="mt-2 overflow-x-auto">
                                <table class="min-w-full text-xs">
                                    <thead class="text-slate-500 dark:text-slate-400">
                                        <tr>
                                            <th class="px-2 py-1.5 text-left font-semibold">Tipo de jornada</th>
                                            <th class="px-2 py-1.5 text-left font-semibold">Horas</th>
                                            <th class="px-2 py-1.5 text-left font-semibold">Desde</th>
                                            <th class="px-2 py-1.5 text-left font-semibold">Hasta</th>
                                            <th class="px-2 py-1.5 text-left font-semibold">Estado</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
                                        @php $statusSvc = app(\App\Services\Workforce\ContractProfileService::class); @endphp
                                        @foreach($contractHistory as $row)
                                            @php
                                                $status = $statusSvc->assignmentStatusLabel($row);
                                                $highlight = str_contains($status, 'vigente') || $status === 'Actual';
                                            @endphp
                                            <tr>
                                                <td class="px-2 py-1.5 text-slate-900 dark:text-slate-100">
                                                    {{ $row->profile?->name ?? 'Manual' }}
                                                    @if($row->isTemporary())
                                                        <span class="text-amber-700 dark:text-amber-300">(temporal)</span>
                                                    @elseif($row->isReturn())
                                                        <span class="text-slate-500">(retorno)</span>
                                                    @endif
                                                </td>
                                                <td class="px-2 py-1.5 tabular-nums">
                                                    @if($row->weekly_hours_override !== null)
                                                        {{ rtrim(rtrim(number_format((float) $row->weekly_hours_override, 2, '.', ''), '0'), '.') }} h
                                                    @elseif($row->profile?->weekly_hours !== null)
                                                        {{ rtrim(rtrim(number_format((float) $row->profile->weekly_hours, 2, '.', ''), '0'), '.') }} h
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
                        <p class="ef-sep mt-3 border-t pt-3 text-[11px] text-slate-400 dark:text-slate-500">Sin historial registrado</p>
                    @endif
            </section>

            @php
                $hasSalaryInfo = $canViewSalary && ($employee->gross_salary || $employee->net_salary || $employee->additional_hour_rate);
            @endphp
            @if($hasSalaryInfo)
            <section class="ef-group">
                <h3 class="ef-subtitle">Retribución</h3>
                <dl class="ef-fields">
                    @if($employee->gross_salary)
                    <div>
                        <dt class="text-[11px] font-medium text-slate-500 dark:text-slate-400">Salario bruto mensual</dt>
                        <dd class="mt-0.5 text-sm text-slate-900 dark:text-slate-100">{{ number_format($employee->gross_salary, 2, ',', '.') }} €</dd>
                    </div>
                    @endif
                    @if($employee->net_salary)
                    <div>
                        <dt class="text-[11px] font-medium text-slate-500 dark:text-slate-400">Salario neto mensual</dt>
                        <dd class="mt-0.5 text-sm text-slate-900 dark:text-slate-100">{{ number_format($employee->net_salary, 2, ',', '.') }} €</dd>
                    </div>
                    @endif
                    @if($employee->additional_hour_rate)
                    <div>
                        <dt class="text-[11px] font-medium text-slate-500 dark:text-slate-400">Precio por hora adicional</dt>
                        <dd class="mt-0.5 text-sm text-slate-900 dark:text-slate-100">{{ number_format($employee->additional_hour_rate, 2, ',', '.') }} €</dd>
                    </div>
                    @endif
                </dl>
            </section>
            @endif

            @if($employee->shirt_size || $employee->blazer_size || $employee->pants_size)
            <section class="ef-group">
                <h3 class="ef-subtitle">Uniforme</h3>
                <dl class="ef-fields">
                    @if($employee->shirt_size)
                    <div>
                        <dt class="text-[11px] font-medium text-slate-500 dark:text-slate-400">Talla de camiseta</dt>
                        <dd class="mt-0.5 text-sm text-slate-900 dark:text-slate-100">{{ $employee->shirt_size }}</dd>
                    </div>
                    @endif
                    @if($employee->blazer_size)
                    <div>
                        <dt class="text-[11px] font-medium text-slate-500 dark:text-slate-400">Talla de blazer</dt>
                        <dd class="mt-0.5 text-sm text-slate-900 dark:text-slate-100">{{ $employee->blazer_size }}</dd>
                    </div>
                    @endif
                    @if($employee->pants_size)
                    <div>
                        <dt class="text-[11px] font-medium text-slate-500 dark:text-slate-400">Talla de pantalones</dt>
                        <dd class="mt-0.5 text-sm text-slate-900 dark:text-slate-100">{{ $employee->pants_size }}</dd>
                    </div>
                    @endif
                </dl>
            </section>
            @endif
        </div>

        @if($showBankTab)
        @php
            $ibanPresent = is_string($employee->iban ?? null) && trim($employee->iban) !== '';
        @endphp
        <div class="employee-panel {{ $initialTab === 'banco' ? '' : 'hidden' }}" id="banco" data-employee-panel="banco" role="tabpanel" aria-labelledby="tab-banco" @if($initialTab !== 'banco') hidden @endif>
            <section>
                <div id="iban-status" role="status" class="mb-3 hidden items-center gap-2 rounded-xl bg-emerald-50 px-3 py-2 text-sm text-emerald-800 ring-1 ring-emerald-100 dark:bg-emerald-900/70 dark:text-emerald-100 dark:ring-emerald-700">
                    <svg class="h-4 w-4 shrink-0" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/></svg>
                    <span id="iban-status-text"></span>
                </div>
                <h2 class="ef-title">Datos bancarios</h2>
                @if($canViewIban ?? false)
                <dl class="ef-fields">
                    <div>
                        <dt class="text-[11px] font-medium text-slate-500 dark:text-slate-400">IBAN</dt>
                        <dd class="mt-0.5 flex flex-wrap items-center gap-x-3 gap-y-1">
                            <span id="employee-iban-value" class="text-sm text-slate-900 dark:text-slate-100">@if($ibanPresent){{ $ibanMask }}@else<span class="text-slate-400 dark:text-slate-500">Sin dato</span>@endif</span>
                            @if($ibanPresent)
                            <button type="button" data-iban-reveal data-url="{{ route('employees.iban.reveal', $employee) }}" class="text-xs font-semibold text-[#1F8F84] hover:underline dark:text-[#7ddecf]">Mostrar</button>
                            @endif
                        </dd>
                    </div>
                </dl>
                @endif
                @if($canEditIban ?? false)
                <div class="mt-4 flex flex-wrap items-center gap-4">
                    <button type="button" id="iban-edit-open" class="text-sm font-semibold text-[#1F8F84] hover:underline dark:text-[#7ddecf]">Modificar IBAN</button>
                    @if($ibanPresent)
                    <button type="button" id="iban-delete-open" class="text-sm font-semibold text-rose-700 hover:underline dark:text-rose-300">Eliminar IBAN</button>
                    @endif
                </div>
                @endif
            </section>
        </div>
        @if($canEditIban ?? false)
        <dialog id="iban-edit-dialog" class="w-[min(28rem,calc(100vw-2rem))] rounded-2xl bg-white p-5 text-slate-900 shadow-xl ring-1 ring-slate-200 backdrop:bg-slate-900/50 dark:bg-slate-800 dark:text-slate-100 dark:ring-slate-700">
            <h2 class="text-base font-semibold text-[#224D5F] dark:text-slate-100">Modificar IBAN</h2>
            <p class="mt-2 text-sm text-slate-600 dark:text-slate-300">{{ $employee->full_name }}</p>
            @if($canViewIban ?? false)
            <p class="mt-3 text-sm text-slate-700 dark:text-slate-200">
                <span class="block text-[11px] font-medium text-slate-500 dark:text-slate-400">IBAN actual</span>
                <span class="mt-0.5 block">@if($ibanPresent){{ $ibanMask }}@else<span class="text-slate-400 dark:text-slate-500">Sin dato</span>@endif</span>
            </p>
            @endif
            <form id="iban-edit-form" method="POST" action="{{ route('employees.iban.update', $employee) }}" class="mt-4" data-reveal-url="{{ ($canViewIban ?? false) ? route('employees.iban.reveal', $employee) : '' }}">
                @csrf
                <label class="block">
                    <span class="text-xs font-semibold text-slate-600 dark:text-slate-300">Nuevo IBAN</span>
                    <input type="text" name="iban" value="" autocomplete="off" spellcheck="false" class="mt-1 block w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-600 dark:bg-slate-900 dark:text-slate-100">
                </label>
                <p class="mt-2 text-xs text-slate-500 dark:text-slate-400">Escribe el IBAN completo. Un campo vacío no lo borra.</p>
                <p id="iban-edit-error" hidden class="mt-2 text-sm text-rose-700 dark:text-rose-300"></p>
                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" data-close-dialog class="rounded-xl border border-slate-300 bg-white px-3 py-1.5 text-sm font-semibold text-slate-700 hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-slate-300 dark:border-slate-600 dark:bg-slate-800 dark:text-slate-200 dark:hover:bg-slate-700 dark:focus-visible:ring-slate-500">Cancelar</button>
                    <button type="submit" id="iban-edit-save" class="rounded-xl bg-[#25AD9F] px-3 py-1.5 text-sm font-semibold text-white hover:bg-[#1F8F84] disabled:cursor-wait disabled:opacity-60">Guardar IBAN</button>
                </div>
            </form>
        </dialog>
        @endif
        @if(($canEditIban ?? false) && $ibanPresent)
        <dialog id="iban-delete-dialog" class="w-[min(28rem,calc(100vw-2rem))] rounded-2xl bg-white p-5 text-slate-900 shadow-xl ring-1 ring-slate-200 backdrop:bg-slate-900/50 dark:bg-slate-800 dark:text-slate-100 dark:ring-slate-700" @if($errors->has('confirm_iban_removal') || $errors->has('iban_removal')) data-open @endif>
            <h2 class="text-base font-semibold text-[#224D5F] dark:text-slate-100">Eliminar IBAN</h2>
            <p class="mt-2 text-sm text-slate-600 dark:text-slate-300">¿Quieres eliminar el IBAN de {{ $employee->full_name }}? Esta acción está separada de guardar la ficha.</p>
            @error('confirm_iban_removal')
                <p class="mt-2 text-sm text-rose-700 dark:text-rose-300">{{ $message }}</p>
            @enderror
            @error('iban_removal')
                <p class="mt-2 text-sm text-rose-700 dark:text-rose-300">{{ $message }}</p>
            @enderror
            <form method="POST" action="{{ route('employees.iban.destroy', $employee) }}" class="mt-5 flex justify-end gap-2">
                @csrf
                <input type="hidden" name="confirm_iban_removal" value="1">
                <button type="button" data-close-dialog class="rounded-xl border border-slate-300 bg-white px-3 py-1.5 text-sm font-semibold text-slate-700 hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-slate-300 dark:border-slate-600 dark:bg-slate-800 dark:text-slate-200 dark:hover:bg-slate-700 dark:focus-visible:ring-slate-500">Cancelar</button>
                <button type="submit" class="rounded-xl border border-rose-200 px-3 py-1.5 text-sm font-semibold text-rose-700 hover:bg-rose-50 dark:border-rose-900/60 dark:text-rose-300 dark:hover:bg-rose-950/40">Eliminar IBAN</button>
            </form>
        </dialog>
        @endif
        @endif

        @if($showDocumentsTab)
        @php
            $canManageDocuments = auth()->user()->hasPermission('hr.documents.view')
                || auth()->user()->hasPermission('hr.documents.upload')
                || auth()->user()->hasPermission('hr.documents.edit')
                || auth()->user()->hasPermission('hr.documents.delete');
        @endphp
        <div class="employee-panel space-y-6 {{ $initialTab === 'documentos' ? '' : 'hidden' }}" id="documentos" data-employee-panel="documentos" role="tabpanel" aria-labelledby="tab-documentos" @if($initialTab !== 'documentos') hidden @endif>
            @if($canManageDocuments)
            <section>
                <div class="ef-section-row">
                    <h2 class="ef-title">Documentos del empleado</h2>
                    @if(auth()->user()->hasPermission('hr.documents.upload'))
                    <button type="button" onclick="document.getElementById('modalDocument').classList.remove('hidden')" class="ef-btn-primary shrink-0">Subir documento</button>
                    @endif
                </div>
                @if($employee->documents->isNotEmpty())
                <ul class="mt-2 divide-y divide-slate-100 dark:divide-slate-700">
                    @foreach($employee->documents as $doc)
                    @php
                        $documentType = filled($doc->type) ? (\App\Models\EmployeeDocument::TYPES[$doc->type] ?? $doc->type) : null;
                        $documentDate = $doc->document_date?->format('d/m/Y');
                    @endphp
                    <li class="flex flex-col gap-1.5 py-2.5 sm:flex-row sm:items-center sm:justify-between sm:gap-4">
                        <div class="min-w-0">
                            <p class="truncate text-sm text-slate-900 dark:text-slate-100">{{ $doc->title }}</p>
                            @if($documentType || $documentDate)
                            <p class="mt-0.5 text-[11px] text-slate-500 dark:text-slate-400">{{ collect([$documentType, $documentDate])->filter()->implode(' · ') }}</p>
                            @endif
                        </div>
                        <div class="flex shrink-0 flex-wrap items-center gap-x-3 gap-y-1 sm:justify-end">
                            @if(auth()->user()->hasPermission('hr.documents.view'))
                            <a href="{{ route('employees.documents.download', [$employee, $doc]) }}" class="text-xs font-semibold text-[#1F8F84] hover:underline dark:text-[#7ddecf]">Descargar</a>
                            @endif
                            @if(auth()->user()->hasPermission('hr.documents.edit'))
                            <button type="button"
                                class="btn-edit-document text-xs font-semibold text-slate-600 hover:underline dark:text-slate-300"
                                data-id="{{ $doc->id }}"
                                data-type="{{ $doc->type }}"
                                data-title="{{ $doc->title }}"
                                data-date="{{ $doc->document_date?->format('Y-m-d') }}"
                                data-action="{{ route('employees.documents.update', [$employee, $doc]) }}">
                                Editar
                            </button>
                            @endif
                            @if(auth()->user()->hasPermission('hr.documents.delete'))
                            <form method="POST" action="{{ route('employees.documents.destroy', [$employee, $doc]) }}" data-employee-tab="documentos" class="inline" onsubmit="return confirm('¿Eliminar este documento?');">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="text-xs font-semibold text-rose-700 hover:underline dark:text-rose-300">Eliminar</button>
                            </form>
                            @endif
                        </div>
                    </li>
                    @endforeach
                </ul>
                @else
                <p class="mt-2 text-sm text-slate-400 dark:text-slate-500">No hay documentos</p>
                @endif
            </section>
            @endif

            @if(auth()->user()->canViewPayrollSection($employee))
            <section class="ef-group">
                <div class="ef-section-row">
                    <h3 class="ef-subtitle">Nóminas</h3>
                    @if(auth()->user()->hasPermission('hr.payroll.upload') || auth()->user()->hasPermission('hr.employees.configure'))
                    <form method="POST" action="{{ route('employees.payrolls', $employee) }}" data-employee-tab="documentos" enctype="multipart/form-data" class="inline">
                        @csrf
                        <input type="file" name="payrolls[]" id="payrollFileInput" accept=".pdf" multiple class="hidden" onchange="this.form.submit()"/>
                        <button type="button" onclick="document.getElementById('payrollFileInput').click()" class="ef-btn-primary shrink-0">Subir nóminas (PDF)</button>
                    </form>
                    @endif
                </div>
                @if($employee->payrolls->isNotEmpty())
                <ul class="mt-2 divide-y divide-slate-100 dark:divide-slate-700">
                    @foreach($employee->payrolls as $payroll)
                    <li class="flex flex-col gap-1.5 py-2.5 sm:flex-row sm:items-center sm:justify-between sm:gap-4">
                        <div class="min-w-0">
                            @if(auth()->user()->canViewPayrollPdf($employee))
                            <a href="{{ route('payrolls.view', $payroll) }}" target="_blank" rel="noopener" class="block truncate text-sm text-slate-900 hover:underline dark:text-slate-100">{{ $payroll->file_name }}</a>
                            @else
                            <p class="truncate text-sm text-slate-900 dark:text-slate-100">{{ $payroll->file_name }}</p>
                            @endif
                            <p class="mt-0.5 text-[11px] text-slate-500 dark:text-slate-400">
                                @if($payroll->date){{ $payroll->date->format('d/m/Y') }} · @endif
                                @if($payroll->sent_at)<span class="text-emerald-700 dark:text-emerald-300">Enviado</span>@else<span class="text-amber-700 dark:text-amber-300">Pendiente</span>@endif
                            </p>
                        </div>
                        <div class="flex shrink-0 flex-wrap items-center gap-x-3 gap-y-1 sm:justify-end">
                            @if(auth()->user()->canViewPayrollPdf($employee))
                            <a href="{{ route('payrolls.view', $payroll) }}" target="_blank" rel="noopener" class="text-xs font-semibold text-[#1F8F84] hover:underline dark:text-[#7ddecf]">Ver</a>
                            @endif
                            @if(auth()->user()->hasPermission('hr.payroll.upload') || auth()->user()->hasPermission('hr.employees.configure'))
                            <button type="button"
                                class="btn-rename-payroll text-xs font-semibold text-slate-600 hover:underline dark:text-slate-300"
                                data-rename-url="{{ route('payroll.rename', $payroll) }}"
                                data-file-name="{{ $payroll->file_name }}">Editar nombre</button>
                            @endif
                            @if(auth()->user()->hasPermission('hr.payroll.delete'))
                            <form method="POST" action="{{ route('payroll.destroy', $payroll) }}" data-employee-tab="documentos" class="inline" onsubmit="return confirm('¿Eliminar esta nómina?');">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="text-xs font-semibold text-rose-700 hover:underline dark:text-rose-300">Eliminar</button>
                            </form>
                            @endif
                        </div>
                    </li>
                    @endforeach
                </ul>
                @else
                <p class="mt-2 text-sm text-slate-400 dark:text-slate-500">No hay nóminas asociadas</p>
                @endif
            </section>
            @endif
        </div>
        @endif

        @if($showAccessTab)
        <div class="employee-panel space-y-6 {{ $initialTab === 'acceso' ? '' : 'hidden' }}" id="acceso" data-employee-panel="acceso" role="tabpanel" aria-labelledby="tab-acceso" @if($initialTab !== 'acceso') hidden @endif>
            @include('employees._portal_access', ['employee' => $employee])

            @if(auth()->user()->hasPermission('hr.workforce_pins.manage') && $employee->stores->isNotEmpty())
            @php
                $pinCard = app(\App\Services\Workforce\PinService::class)->adminCard($employee);
                $pinConfigured = in_array($pinCard['state'], ['consultable', 'legacy', 'divergent'], true);
                $pinStatus = match ($pinCard['state']) {
                    'none' => 'Sin configurar',
                    'consultable', 'legacy', 'divergent' => 'Configurado',
                    default => $pinCard['label'],
                };
            @endphp
            <section class="ef-group">
                <div class="ef-section-row">
                    <h3 class="ef-subtitle">PIN de fichaje</h3>
                    @if($pinCard['can_regenerate'] && ! $pinConfigured)
                    <form method="POST" action="{{ route('workforce.pins.store', $employee) }}" data-employee-tab="acceso" class="inline">
                        @csrf
                        <input type="hidden" name="confirm" value="1">
                        <button type="submit" class="ef-btn-primary shrink-0">Generar PIN</button>
                    </form>
                    @elseif($pinCard['can_regenerate'])
                    <button type="button" id="pin-regenerate-open" class="ef-btn-primary shrink-0">Regenerar PIN</button>
                    @endif
                </div>
                <dl class="ef-fields">
                    <div>
                        <dt class="text-[11px] font-medium text-slate-500 dark:text-slate-400">Estado</dt>
                        <dd class="mt-0.5 text-sm text-slate-900 dark:text-slate-100">{{ $pinStatus }}</dd>
                    </div>
                </dl>
                @if(session('pin_once'))
                    <p class="mt-3 text-sm text-slate-900 dark:text-slate-100">PIN de esta vez: <span class="font-mono tracking-[0.25em]">{{ session('pin_once') }}</span></p>
                    <p class="mt-0.5 text-[11px] text-slate-500 dark:text-slate-400">Anota este PIN ahora. No se vuelve a mostrar y no se ha enviado por correo.</p>
                @endif
                @error('pin')<p class="mt-2 text-sm text-rose-700 dark:text-rose-300">{{ $message }}</p>@enderror
            </section>
            @endif
        </div>
        @if(auth()->user()->hasPermission('hr.workforce_pins.manage') && $employee->stores->isNotEmpty() && ($pinConfigured ?? false) && ($pinCard['can_regenerate'] ?? false))
        <dialog id="pin-regenerate-dialog" class="w-[min(28rem,calc(100vw-2rem))] rounded-2xl bg-white p-5 text-slate-900 shadow-xl ring-1 ring-slate-200 backdrop:bg-slate-900/50 dark:bg-slate-800 dark:text-slate-100 dark:ring-slate-700" @if($errors->has('confirm') || $errors->has('pin')) data-open @endif>
            <h2 class="text-base font-semibold text-[#224D5F] dark:text-slate-100">Regenerar PIN</h2>
            <p class="mt-2 text-sm text-slate-600 dark:text-slate-300">El PIN anterior dejará de valer en todos los establecimientos.</p>
            @error('confirm')<p class="mt-2 text-sm text-rose-700 dark:text-rose-300">{{ $message }}</p>@enderror
            @error('pin')<p class="mt-2 text-sm text-rose-700 dark:text-rose-300">{{ $message }}</p>@enderror
            <form method="POST" action="{{ route('workforce.pins.store', $employee) }}" data-employee-tab="acceso" class="mt-5 flex justify-end gap-2">
                @csrf
                <input type="hidden" name="confirm" value="1">
                <button type="button" data-close-dialog class="rounded-xl border border-slate-300 bg-white px-3 py-1.5 text-sm font-semibold text-slate-700 hover:bg-slate-50 dark:border-slate-600 dark:bg-slate-800 dark:text-slate-200 dark:hover:bg-slate-700">Cancelar</button>
                <button type="submit" class="rounded-xl bg-[#25AD9F] px-3 py-1.5 text-sm font-semibold text-white hover:bg-[#1F8F84]">Regenerar PIN</button>
            </form>
        </dialog>
        @push('scripts')
        <script>
        (function () {
            var open = document.getElementById('pin-regenerate-open');
            var dialog = document.getElementById('pin-regenerate-dialog');
            if (!dialog) return;
            if (open) open.addEventListener('click', function () { dialog.showModal(); });
            dialog.querySelectorAll('[data-close-dialog]').forEach(function (button) {
                button.addEventListener('click', function () { dialog.close(); });
            });
            if (dialog.hasAttribute('data-open')) dialog.showModal();
        })();
        </script>
        @endpush
        @endif
        @endif
    </div>
</div>
<script>
(function () {
    var root = document.getElementById('employee-file');
    if (!root) return;
    var panels = Array.prototype.slice.call(root.querySelectorAll('[data-employee-panel]'));
    var tabs = Array.prototype.slice.call(root.querySelectorAll('[data-employee-tab-target]'));
    var ids = panels.map(function (panel) { return panel.getAttribute('data-employee-panel'); });
    var employeeId = root.getAttribute('data-employee-id');
    var storageKey = 'fintrax-employee-tab-' + employeeId;
    function activate(id, updateHash) {
        if (ids.indexOf(id) === -1) id = ids[0];
        panels.forEach(function (panel) {
            var on = panel.getAttribute('data-employee-panel') === id;
            panel.classList.toggle('hidden', !on);
            if (on) panel.removeAttribute('hidden');
            else panel.setAttribute('hidden', '');
        });
        tabs.forEach(function (tab) {
            var on = tab.getAttribute('data-employee-tab-target') === id;
            tab.setAttribute('aria-selected', on ? 'true' : 'false');
            tab.tabIndex = on ? 0 : -1;
        });
        if (updateHash && window.location.hash !== '#' + id) {
            history.replaceState(null, '', '#' + id);
        }
    }

    var hash = window.location.hash.replace('#', '');
    var query = new URLSearchParams(window.location.search).get('tab') || '';
    var stored = '';
    try { stored = sessionStorage.getItem(storageKey) || ''; } catch (error) { stored = ''; }
    var initial = ids.indexOf(hash) !== -1 ? hash
        : ids.indexOf(query) !== -1 ? query
        : (root.getAttribute('data-tab-return') === '1' && ids.indexOf(stored) !== -1 ? stored : null);
    if (initial) activate(initial, ids.indexOf(hash) === -1);

    tabs.forEach(function (tab) {
        tab.addEventListener('click', function () {
            activate(tab.getAttribute('data-employee-tab-target'), true);
        });
    });

    var tablist = root.querySelector('[role="tablist"]');
    if (tablist) {
        tablist.addEventListener('keydown', function (event) {
            var current = tabs.findIndex(function (tab) { return tab.getAttribute('aria-selected') === 'true'; });
            if (current < 0) return;
            var next = current;
            if (event.key === 'ArrowRight') next = (current + 1) % tabs.length;
            else if (event.key === 'ArrowLeft') next = (current - 1 + tabs.length) % tabs.length;
            else if (event.key === 'Home') next = 0;
            else if (event.key === 'End') next = tabs.length - 1;
            else return;
            event.preventDefault();
            activate(tabs[next].getAttribute('data-employee-tab-target'), true);
            tabs[next].focus();
        });
    }

    window.addEventListener('hashchange', function () {
        var id = window.location.hash.replace('#', '');
        if (ids.indexOf(id) !== -1) activate(id, false);
    });

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!form || !form.getAttribute) return;
        var explicit = form.getAttribute('data-employee-tab');
        var panel = form.closest ? form.closest('[data-employee-panel]') : null;
        var id = explicit || (panel ? panel.getAttribute('data-employee-panel') : '');
        if (ids.indexOf(id) === -1) return;
        try { sessionStorage.setItem(storageKey, id); } catch (error) {}
    }, true);
})();
</script>

@if(auth()->user()->hasPermission('hr.payroll.upload') || auth()->user()->hasPermission('hr.employees.configure'))
<div id="modalRenamePayroll" class="hidden fixed inset-0 z-50 overflow-y-auto" aria-modal="true">
    <div class="flex min-h-screen items-center justify-center p-4">
        <div class="fixed inset-0 bg-slate-900/50" onclick="document.getElementById('modalRenamePayroll').classList.add('hidden')"></div>
        <div class="relative w-full max-w-md rounded-2xl bg-white p-6 text-slate-900 shadow-xl ring-1 ring-slate-200 dark:bg-slate-800 dark:text-slate-100 dark:ring-slate-700">
            <h3 class="mb-4 text-base font-semibold text-[#224D5F] dark:text-slate-100">Editar nombre de la nómina</h3>
            <form id="formRenamePayroll" method="POST" action="" data-employee-tab="documentos">
                @csrf
                @method('PATCH')
                <label class="block">
                    <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Nombre del archivo</span>
                    <input type="text" name="file_name" id="renamePayrollFileName" required maxlength="255" class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-600 dark:bg-slate-900 dark:text-slate-100" placeholder="Ej. Nómina Junio 2026.pdf">
                    <span class="mt-1 block text-xs text-slate-500 dark:text-slate-400">Si no incluyes la extensión, se añadirá «.pdf» automáticamente.</span>
                </label>
                <div class="flex justify-end gap-2 pt-4">
                    <button type="button" onclick="document.getElementById('modalRenamePayroll').classList.add('hidden')" class="rounded-xl border border-slate-300 bg-white px-3 py-1.5 text-sm font-semibold text-slate-700 hover:bg-slate-50 dark:border-slate-600 dark:bg-slate-800 dark:text-slate-200 dark:hover:bg-slate-700">Cancelar</button>
                    <button type="submit" class="rounded-xl bg-[#25AD9F] px-3 py-1.5 text-sm font-semibold text-white hover:bg-[#1F8F84]">Guardar</button>
                </div>
            </form>
        </div>
    </div>
</div>
@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function() {
    var modal = document.getElementById('modalRenamePayroll');
    var form = document.getElementById('formRenamePayroll');
    var input = document.getElementById('renamePayrollFileName');
    if (!modal || !form || !input) return;
    document.querySelectorAll('.btn-rename-payroll').forEach(function(btn) {
        btn.addEventListener('click', function() {
            form.setAttribute('action', this.dataset.renameUrl);
            input.value = this.dataset.fileName || '';
            modal.classList.remove('hidden');
            input.focus();
            input.select();
        });
    });
});
</script>
@endpush
@endif

@if(auth()->user()->hasPermission('hr.documents.upload'))
<div id="modalDocument" class="hidden fixed inset-0 z-50 overflow-y-auto" aria-modal="true">
    <div class="flex min-h-screen items-center justify-center p-4">
        <div class="fixed inset-0 bg-slate-900/50" onclick="document.getElementById('modalDocument').classList.add('hidden')"></div>
        <div class="relative w-full max-w-md rounded-2xl bg-white p-6 text-slate-900 shadow-xl ring-1 ring-slate-200 dark:bg-slate-800 dark:text-slate-100 dark:ring-slate-700">
            <h3 class="mb-4 text-base font-semibold text-[#224D5F] dark:text-slate-100">Subir documento</h3>
            <form method="POST" action="{{ route('employees.documents.store', $employee) }}" data-employee-tab="documentos" enctype="multipart/form-data" class="space-y-4">
                @csrf
                <label class="block">
                    <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Tipo de documento</span>
                    <select name="type" required class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-600 dark:bg-slate-900 dark:text-slate-100">
                        @foreach(\App\Models\EmployeeDocument::TYPES as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="block">
                    <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Nombre o título</span>
                    <input type="text" name="title" required maxlength="255" class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-600 dark:bg-slate-900 dark:text-slate-100" placeholder="Ej. Contrato indefinido">
                </label>
                <label class="block">
                    <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Fecha</span>
                    <input type="date" name="document_date" required class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-600 dark:bg-slate-900 dark:text-slate-100">
                </label>
                <label class="block">
                    <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Archivo (PDF)</span>
                    <input type="file" name="file" accept=".pdf" required class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-600 dark:bg-slate-900 dark:text-slate-100">
                </label>
                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" onclick="document.getElementById('modalDocument').classList.add('hidden')" class="rounded-xl border border-slate-300 bg-white px-3 py-1.5 text-sm font-semibold text-slate-700 hover:bg-slate-50 dark:border-slate-600 dark:bg-slate-800 dark:text-slate-200 dark:hover:bg-slate-700">Cancelar</button>
                    <button type="submit" class="rounded-xl bg-[#25AD9F] px-3 py-1.5 text-sm font-semibold text-white hover:bg-[#1F8F84]">Subir</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endif

@if(auth()->user()->hasPermission('hr.documents.edit'))
<div id="modalEditDocument" class="hidden fixed inset-0 z-50 overflow-y-auto" aria-modal="true">
    <div class="flex min-h-screen items-center justify-center p-4">
        <div class="fixed inset-0 bg-slate-900/50" onclick="document.getElementById('modalEditDocument').classList.add('hidden')"></div>
        <div class="relative w-full max-w-md rounded-2xl bg-white p-6 text-slate-900 shadow-xl ring-1 ring-slate-200 dark:bg-slate-800 dark:text-slate-100 dark:ring-slate-700">
            <h3 class="mb-4 text-base font-semibold text-[#224D5F] dark:text-slate-100">Editar documento</h3>
            <form id="formEditDocument" method="POST" action="" data-employee-tab="documentos" enctype="multipart/form-data" class="space-y-4">
                @csrf
                @method('PUT')
                <label class="block">
                    <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Tipo de documento</span>
                    <select name="type" id="editDocumentType" required class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-600 dark:bg-slate-900 dark:text-slate-100">
                        @foreach(\App\Models\EmployeeDocument::TYPES as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="block">
                    <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Nombre o título</span>
                    <input type="text" name="title" id="editDocumentTitle" required maxlength="255" class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-600 dark:bg-slate-900 dark:text-slate-100">
                </label>
                <label class="block">
                    <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Fecha</span>
                    <input type="date" name="document_date" id="editDocumentDate" required class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-600 dark:bg-slate-900 dark:text-slate-100">
                </label>
                <label class="block">
                    <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Reemplazar archivo (PDF, opcional)</span>
                    <input type="file" name="file" accept=".pdf" class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-600 dark:bg-slate-900 dark:text-slate-100">
                </label>
                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" onclick="document.getElementById('modalEditDocument').classList.add('hidden')" class="rounded-xl border border-slate-300 bg-white px-3 py-1.5 text-sm font-semibold text-slate-700 hover:bg-slate-50 dark:border-slate-600 dark:bg-slate-800 dark:text-slate-200 dark:hover:bg-slate-700">Cancelar</button>
                    <button type="submit" class="rounded-xl bg-[#25AD9F] px-3 py-1.5 text-sm font-semibold text-white hover:bg-[#1F8F84]">Guardar</button>
                </div>
            </form>
        </div>
    </div>
</div>
@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function() {
    var modal = document.getElementById('modalEditDocument');
    var form = document.getElementById('formEditDocument');
    if (!modal || !form) return;
    document.querySelectorAll('.btn-edit-document').forEach(function(btn) {
        btn.addEventListener('click', function() {
            form.setAttribute('action', this.dataset.action || '');
            document.getElementById('editDocumentType').value = this.dataset.type || '';
            document.getElementById('editDocumentTitle').value = this.dataset.title || '';
            document.getElementById('editDocumentDate').value = this.dataset.date || '';
            modal.classList.remove('hidden');
        });
    });
});
</script>
@endpush
@endif
@if(($canViewIban ?? false) || ($canEditIban ?? false))
@push('scripts')
<script>
(function () {
    var reveal = document.querySelector('[data-iban-reveal]');
    if (reveal) {
        reveal.addEventListener('click', function (event) {
            var button = event.currentTarget;
            var target = document.getElementById('employee-iban-value');
            var token = document.querySelector('meta[name="csrf-token"]');
            fetch(button.dataset.url, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': token ? token.content : '',
                    'Cache-Control': 'no-store'
                }
            }).then(function (response) {
                if (!response.ok) return null;
                return response.json();
            }).then(function (data) {
                if (data && target) target.textContent = data.iban || 'Sin dato';
            });
        });
    }
    var remove = document.getElementById('iban-delete-open');
    var dialog = document.getElementById('iban-delete-dialog');
    if (remove && dialog) {
        remove.addEventListener('click', function () { dialog.showModal(); });
    }
    if (dialog && dialog.hasAttribute('data-open')) dialog.showModal();
    document.querySelectorAll('#iban-delete-dialog [data-close-dialog]').forEach(function (button) {
        button.addEventListener('click', function () { dialog.close(); });
    });
    var editOpen = document.getElementById('iban-edit-open');
    var editDialog = document.getElementById('iban-edit-dialog');
    var editForm = document.getElementById('iban-edit-form');
    if (editOpen && editDialog && editForm) {
        var editInput = editForm.querySelector('input[name="iban"]');
        var editError = document.getElementById('iban-edit-error');
        var editSave = document.getElementById('iban-edit-save');
        var resetEdit = function () {
            editInput.value = '';
            editError.hidden = true;
            editError.textContent = '';
            editSave.disabled = false;
            editSave.textContent = 'Guardar IBAN';
        };
        editOpen.addEventListener('click', function () {
            resetEdit();
            editDialog.showModal();
        });
        editForm.querySelectorAll('[data-close-dialog]').forEach(function (button) {
            button.addEventListener('click', function () {
                resetEdit();
                editDialog.close();
            });
        });
        editForm.addEventListener('submit', function (event) {
            event.preventDefault();
            if (editSave.disabled) return;
            editSave.disabled = true;
            editSave.textContent = 'Guardando…';
            editError.hidden = true;
            var token = document.querySelector('meta[name="csrf-token"]');
            fetch(editForm.action, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': token ? token.content : ''
                },
                body: JSON.stringify({ iban: editInput.value })
            }).then(function (response) {
                return response.json().then(function (data) {
                    return { ok: response.ok, data: data };
                }).catch(function () {
                    return { ok: false, data: {} };
                });
            }).then(function (result) {
                if (!result.ok) {
                    editError.textContent = (result.data.errors && result.data.errors.iban && result.data.errors.iban[0]) || result.data.message || 'No se ha podido guardar el IBAN.';
                    editError.hidden = false;
                    editSave.disabled = false;
                    editSave.textContent = 'Guardar IBAN';
                    return;
                }
                var target = document.getElementById('employee-iban-value');
                if (result.data.mask && target) {
                    target.textContent = result.data.mask;
                    var url = editForm.getAttribute('data-reveal-url');
                    if (url && !document.querySelector('[data-iban-reveal]')) {
                        var button = document.createElement('button');
                        button.type = 'button';
                        button.setAttribute('data-iban-reveal', '');
                        button.dataset.url = url;
                        button.className = 'text-xs font-semibold text-[#1F8F84] hover:underline dark:text-[#7ddecf]';
                        button.textContent = 'Mostrar';
                        target.insertAdjacentElement('afterend', button);
                        if (reveal) reveal = button;
                        button.addEventListener('click', function (clickEvent) {
                            var current = clickEvent.currentTarget;
                            var tokenNode = document.querySelector('meta[name="csrf-token"]');
                            fetch(current.dataset.url, {
                                method: 'POST',
                                headers: {
                                    'Accept': 'application/json',
                                    'X-CSRF-TOKEN': tokenNode ? tokenNode.content : ''
                                }
                            }).then(function (response) {
                                if (!response.ok) return null;
                                return response.json();
                            }).then(function (data) {
                                if (data && target) target.textContent = data.iban || 'Sin dato';
                            });
                        });
                    }
                }
                var status = document.getElementById('iban-status');
                var statusText = document.getElementById('iban-status-text');
                if (status && statusText) {
                    status.classList.remove('hidden');
                    status.classList.add('flex');
                    statusText.textContent = result.data.message || 'IBAN actualizado correctamente';
                }
                resetEdit();
                editDialog.close();
            }).catch(function () {
                editError.textContent = 'No se ha podido guardar el IBAN.';
                editError.hidden = false;
                editSave.disabled = false;
                editSave.textContent = 'Guardar IBAN';
            });
        });
    }
})();
</script>
@endpush
@endif
@endsection
