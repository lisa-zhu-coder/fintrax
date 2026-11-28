@extends('layouts.app')

@section('title', 'Detalle de Empleado')

@section('content')
<div class="space-y-6">
    <header class="rounded-2xl bg-white p-4 shadow-soft ring-1 ring-slate-100">
        <div class="flex items-center justify-between">
            <div>
                <h1 class="text-lg font-semibold">Detalle de Empleado</h1>
                <p class="text-sm text-slate-500">Información completa del empleado</p>
            </div>
            <div class="flex items-center gap-2">
                @if($employee->trashed() && auth()->user()->hasPermission('hr.employees.archived_restore'))
                <form method="POST" action="{{ route('employees.restore', $employee->id) }}" class="inline">
                    @csrf
                    <button type="submit" class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-2 text-sm font-semibold text-emerald-700 hover:bg-emerald-100">
                        Restaurar empleado
                    </button>
                </form>
                @endif
                @if($employee->trashed() && auth()->user()->hasPermission('hr.employees.archived_permanent_delete'))
                <form method="POST" action="{{ route('employees.force-destroy', $employee->id) }}" class="inline" onsubmit="return confirm('¿Eliminar definitivamente a este empleado? No se puede deshacer.');">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-2 text-sm font-semibold text-rose-700 hover:bg-rose-100">
                        Eliminar definitivamente
                    </button>
                </form>
                @endif
                @if(auth()->user()->hasPermission('hr.employees.configure'))
                <a href="{{ route('employees.edit', $employee) }}" class="rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">
                    Editar
                </a>
                @endif
                <a href="{{ route('employees.index', $employee->trashed() ? ['archived' => 1] : []) }}" class="rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">
                    ← Volver
                </a>
            </div>
        </div>
    </header>

    @if($employee->trashed())
    <div class="rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800">
        <strong>Empleado archivado.</strong> Ya no está en la empresa. Puedes restaurarlo desde la lista de empleados → Archivados.
    </div>
    @endif

    @include('employees._portal_access', ['employee' => $employee])

    <div class="rounded-2xl bg-white p-6 shadow-soft ring-1 ring-slate-100">
        <div class="space-y-6">
            <!-- Información Personal -->
            <div class="rounded-xl border-2 border-blue-100 bg-blue-50/30 p-4 ring-1 ring-blue-100">
                <h3 class="mb-4 text-sm font-semibold text-blue-900">Información Personal</h3>
                <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                    <div>
                        <span class="text-xs font-semibold text-slate-500">Nombre completo</span>
                        <div class="mt-1 text-sm font-semibold text-slate-900">{{ $employee->full_name }}</div>
                    </div>
                    <div>
                        <span class="text-xs font-semibold text-slate-500">DNI</span>
                        <div class="mt-1 text-sm text-slate-900">{{ $employee->dni ?? '—' }}</div>
                    </div>
                    <div>
                        <span class="text-xs font-semibold text-slate-500">Teléfono</span>
                        <div class="mt-1 text-sm text-slate-900">{{ $employee->phone ?? '—' }}</div>
                    </div>
                    <div>
                        <span class="text-xs font-semibold text-slate-500">Correo electrónico</span>
                        <div class="mt-1 text-sm text-slate-900">{{ $employee->email ?? '—' }}</div>
                    </div>
                    @if($employee->street || $employee->postal_code || $employee->city)
                    <div class="md:col-span-2">
                        <span class="text-xs font-semibold text-slate-500">Dirección</span>
                        <div class="mt-1 text-sm text-slate-900">
                            {{ $employee->street }}{{ $employee->postal_code ? ', ' . $employee->postal_code : '' }}{{ $employee->city ? ', ' . $employee->city : '' }}
                        </div>
                    </div>
                    @endif
                </div>
            </div>

            <!-- Cuenta de Usuario -->
            @if($employee->user)
            <div class="rounded-xl border-2 border-brand-100 bg-brand-50/30 p-4 ring-1 ring-brand-100">
                <h3 class="mb-4 text-sm font-semibold text-brand-900">Cuenta de Usuario</h3>
                <div>
                    <span class="text-xs font-semibold text-slate-500">Usuario asociado</span>
                    <div class="mt-1">
                        <span class="inline-flex items-center rounded-full px-2 py-1 text-xs font-medium bg-brand-100 text-brand-800">
                            {{ $employee->user->name }} ({{ $employee->user->role->name }})
                        </span>
                    </div>
                </div>
            </div>
            @endif

            <!-- Información Laboral -->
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
            <div class="rounded-xl border-2 border-emerald-100 dark:border-emerald-900/40 bg-emerald-50/30 dark:bg-emerald-900/10 p-4 ring-1 ring-emerald-100 dark:ring-emerald-900/30" id="informacion-laboral">
                <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
                    <h3 class="text-sm font-semibold text-emerald-900 dark:text-emerald-200">Información Laboral</h3>
                    @if(auth()->user()->hasPermission('hr.employees.configure') || auth()->user()->hasPermission('hr.employees.edit'))
                        <a href="{{ route('employees.edit', $employee) }}" class="text-xs font-semibold text-[#1F8F84] hover:underline">Editar jornada</a>
                    @endif
                </div>
                <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                    <div>
                        <span class="text-xs font-semibold text-slate-500">Puesto</span>
                        <div class="mt-1 text-sm font-semibold text-slate-900 dark:text-slate-100">{{ $employee->position }}</div>
                    </div>
                    <div>
                        <span class="text-xs font-semibold text-slate-500">Fecha de inicio</span>
                        <div class="mt-1 text-sm text-slate-900 dark:text-slate-100">{{ $employee->start_date->format('d/m/Y') }}</div>
                    </div>
                    <div>
                        <span class="text-xs font-semibold text-slate-500">Fecha de finalización</span>
                        <div class="mt-1 text-sm text-slate-900 dark:text-slate-100">{{ $employee->end_date ? $employee->end_date->format('d/m/Y') : '—' }}</div>
                    </div>
                    <div class="md:col-span-2">
                        <span class="text-xs font-semibold text-slate-500">Tiendas</span>
                        <div class="mt-1">
                            @if($employee->stores->count() > 0)
                                @if($employee->stores->count() == $totalStores && $totalStores > 0)
                                    <span class="inline-flex items-center rounded-full px-2 py-1 text-xs font-medium bg-brand-100 text-brand-800">
                                        Todas las tiendas
                                    </span>
                                @else
                                    @foreach($employee->stores as $store)
                                        <span class="inline-flex items-center rounded-full px-2 py-1 text-xs font-medium bg-slate-100 dark:bg-slate-700 text-slate-700 dark:text-slate-200 mr-2">
                                            {{ $store->name }}
                                        </span>
                                    @endforeach
                                @endif
                            @else
                                <span class="text-sm text-slate-500">—</span>
                            @endif
                        </div>
                    </div>
                </div>

                <div class="mt-4 rounded-xl border border-emerald-200/80 dark:border-emerald-800/80 bg-white/70 dark:bg-slate-800/40 p-3 space-y-3">
                    <p class="text-xs font-semibold uppercase tracking-wide text-emerald-800 dark:text-emerald-200">Contrato y jornada</p>
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <span class="text-xs font-semibold text-slate-500">{{ $tempIsActive ? 'Jornada habitual' : 'Tipo de jornada' }}</span>
                            <div class="mt-1 text-sm font-semibold text-slate-900 dark:text-slate-100">
                                {{ $displayProfile }}
                            </div>
                        </div>
                        <div>
                            <span class="text-xs font-semibold text-slate-500">{{ $tempIsActive ? 'Horas habituales' : 'Jornada contratada' }}</span>
                            <div class="mt-1 text-sm text-slate-900 dark:text-slate-100">
                                @if($displayHours !== null)
                                    {{ $fmtShowHours($displayHours) }} horas semanales
                                    @if($displayHoursOrigin === 'personalizadas')
                                        <span class="text-xs text-amber-700 dark:text-amber-300">(excepción)</span>
                                    @elseif($displayHoursOrigin === 'perfil')
                                        <span class="text-xs text-slate-500">(del tipo de jornada)</span>
                                    @endif
                                @else
                                    —
                                @endif
                            </div>
                        </div>
                        <div>
                            <span class="text-xs font-semibold text-slate-500">Fecha de aplicación</span>
                            <div class="mt-1 text-sm text-slate-900 dark:text-slate-100">
                                {{ $displayValidFrom?->format('d/m/Y') ?? 'Sin historial registrado' }}
                            </div>
                        </div>
                        @if(($tempIsActive ? $habitualAssignment : $currentContract)?->profile?->collective_agreement_ref)
                        <div>
                            <span class="text-xs font-semibold text-slate-500">Convenio de referencia</span>
                            <div class="mt-1 text-sm text-slate-900 dark:text-slate-100">{{ ($tempIsActive ? $habitualAssignment : $currentContract)->profile->collective_agreement_ref }}</div>
                        </div>
                        @endif
                    </div>

                    @if($tempIsActive)
                        <div class="rounded-lg border border-amber-200/70 dark:border-amber-800/50 bg-amber-50/50 dark:bg-amber-900/15 px-3 py-2 text-xs text-slate-700 dark:text-slate-200 space-y-0.5">
                            <p>
                                Jornada vigente ahora:
                                <span class="font-semibold text-amber-800 dark:text-amber-200">{{ $fmtShowHours($tempHours) ?? '—' }} h/semana</span>
                                @if($openTemporary?->profile?->name)
                                    <span class="text-slate-500 dark:text-slate-400">· {{ $openTemporary->profile->name }}</span>
                                @endif
                            </p>
                            @if($returnDate)
                                <p class="text-slate-500 dark:text-slate-400">
                                    Retorno a {{ $fmtShowHours($habitualHours) ?? '—' }} h el {{ $returnDate->format('d/m/Y') }}
                                </p>
                            @endif
                        </div>
                    @endif

                    @if($openTemporary)
                        <div class="rounded-lg border border-slate-200 dark:border-slate-600 bg-slate-50/80 dark:bg-slate-900/30 px-3 py-2 space-y-0.5">
                            <p class="text-sm font-semibold text-slate-900 dark:text-slate-100">
                                {{ $tempTitle }}
                                @if($tempHours !== null && ! str_contains($tempTitle, (string) ($fmtShowHours($tempHours) ?? '')))
                                    <span class="font-normal text-slate-600 dark:text-slate-300">— {{ $fmtShowHours($tempHours) }} h/semana</span>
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
                                    · Retorno a {{ $fmtShowHours($habitualHours) ?? '—' }} h el {{ $returnDate->format('d/m/Y') }}
                                @endif
                            </p>
                            @if(auth()->user()->hasPermission('hr.employees.configure') || auth()->user()->hasPermission('hr.employees.edit'))
                                <p class="pt-0.5">
                                    <a href="{{ route('employees.edit', ['employee' => $employee, 'temp_detail' => 1]) }}#labor-contract-block"
                                       class="text-[11px] font-semibold text-[#1F8F84] hover:underline">
                                        Ver o gestionar cambio
                                    </a>
                                </p>
                            @endif
                        </div>
                    @endif

                    @if(($contractHistory ?? collect())->isNotEmpty())
                        <details class="pt-1 border-t border-emerald-100 dark:border-emerald-900/40">
                            <summary class="cursor-pointer list-none py-1.5 text-xs font-semibold text-[#1F8F84] hover:underline">
                                Consultar cambios anteriores
                            </summary>
                            <div class="mt-1 overflow-x-auto rounded-lg border border-slate-200 dark:border-slate-600">
                                <table class="min-w-full text-xs">
                                    <thead class="bg-white/70 dark:bg-slate-800/70 text-slate-500">
                                        <tr>
                                            <th class="px-2 py-1.5 text-left font-semibold">Tipo de jornada</th>
                                            <th class="px-2 py-1.5 text-left font-semibold">Horas</th>
                                            <th class="px-2 py-1.5 text-left font-semibold">Desde</th>
                                            <th class="px-2 py-1.5 text-left font-semibold">Hasta</th>
                                            <th class="px-2 py-1.5 text-left font-semibold">Estado</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-slate-100 dark:divide-slate-700 bg-white dark:bg-slate-800/50">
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
                        <p class="text-[11px] text-slate-500 pt-1 border-t border-emerald-100 dark:border-emerald-900/40">Sin historial registrado</p>
                    @endif
                </div>
            </div>

            <!-- Información Financiera -->
            @php
                $canViewSalary = auth()->user()->hasPermission('hr.employees.view_salary_store') || (auth()->user()->hasPermission('hr.employees.view_salary_own') && $employee->user_id === auth()->id());
                $hasFinancialInfo = $employee->social_security || $employee->iban || ($canViewSalary && ($employee->gross_salary || $employee->net_salary || $employee->additional_hour_rate));
            @endphp
            @if($hasFinancialInfo)
            <div class="rounded-xl border-2 border-amber-100 bg-amber-50/30 p-4 ring-1 ring-amber-100">
                <h3 class="mb-4 text-sm font-semibold text-amber-900">Información Financiera</h3>
                <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                    @if($employee->social_security)
                    <div>
                        <span class="text-xs font-semibold text-slate-500">Nº Seguridad Social</span>
                        <div class="mt-1 text-sm text-slate-900">{{ $employee->social_security }}</div>
                    </div>
                    @endif
                    @if($employee->iban)
                    <div>
                        <span class="text-xs font-semibold text-slate-500">IBAN</span>
                        <div class="mt-1 text-sm text-slate-900">{{ $employee->iban }}</div>
                    </div>
                    @endif
                    @if($canViewSalary && $employee->gross_salary)
                    <div>
                        <span class="text-xs font-semibold text-slate-500">Salario bruto mensual</span>
                        <div class="mt-1 text-sm font-semibold text-slate-900">{{ number_format($employee->gross_salary, 2, ',', '.') }} €</div>
                    </div>
                    @endif
                    @if($canViewSalary && $employee->net_salary)
                    <div>
                        <span class="text-xs font-semibold text-slate-500">Salario neto mensual</span>
                        <div class="mt-1 text-sm font-semibold text-slate-900">{{ number_format($employee->net_salary, 2, ',', '.') }} €</div>
                    </div>
                    @endif
                    @if($canViewSalary && $employee->additional_hour_rate)
                    <div>
                        <span class="text-xs font-semibold text-slate-500">Precio por hora adicional</span>
                        <div class="mt-1 text-sm font-semibold text-slate-900">{{ number_format($employee->additional_hour_rate, 2, ',', '.') }} €</div>
                    </div>
                    @endif
                </div>
            </div>
            @endif

            <!-- Información de Uniforme -->
            @if($employee->shirt_size || $employee->blazer_size || $employee->pants_size)
            <div class="rounded-xl border-2 border-purple-100 bg-purple-50/30 p-4 ring-1 ring-purple-100">
                <h3 class="mb-4 text-sm font-semibold text-purple-900">Información de Uniforme</h3>
                <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                    @if($employee->shirt_size)
                    <div>
                        <span class="text-xs font-semibold text-slate-500">Talla de camiseta</span>
                        <div class="mt-1 text-sm text-slate-900">{{ $employee->shirt_size }}</div>
                    </div>
                    @endif
                    @if($employee->blazer_size)
                    <div>
                        <span class="text-xs font-semibold text-slate-500">Talla de blazer</span>
                        <div class="mt-1 text-sm text-slate-900">{{ $employee->blazer_size }}</div>
                    </div>
                    @endif
                    @if($employee->pants_size)
                    <div>
                        <span class="text-xs font-semibold text-slate-500">Talla de pantalones</span>
                        <div class="mt-1 text-sm text-slate-900">{{ $employee->pants_size }}</div>
                    </div>
                    @endif
                </div>
            </div>
            @endif

            @if(auth()->user()->hasPermission('hr.documents.view') || auth()->user()->hasPermission('hr.documents.upload') || auth()->user()->hasPermission('hr.documents.edit') || auth()->user()->hasPermission('hr.documents.delete'))
            <!-- Documentos -->
            <div class="rounded-xl border-2 border-slate-200 bg-slate-50/50 p-4 ring-1 ring-slate-200">
                <div class="mb-4 flex items-center justify-between">
                    <h3 class="text-sm font-semibold text-slate-900">Documentos</h3>
                    @if(auth()->user()->hasPermission('hr.documents.upload'))
                    <button type="button" onclick="document.getElementById('modalDocument').classList.remove('hidden')" class="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M17 8l-5-5-5 5M12 3v12" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        Subir documento
                    </button>
                    @endif
                </div>
                <div class="space-y-2">
                    @forelse($employee->documents as $doc)
                    <div class="flex items-center justify-between rounded-lg border border-slate-200 bg-white p-3 ring-1 ring-slate-100">
                        <div class="flex items-center gap-3">
                            <div class="grid h-10 w-10 place-items-center rounded-lg bg-slate-100 text-slate-600">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6Z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><path d="M14 2v6h6M16 13H8M16 17H8M10 9H8" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                            </div>
                            <div>
                                <div class="text-sm font-semibold text-slate-900">{{ $doc->title }}</div>
                                <div class="text-xs text-slate-500">{{ $doc->document_date->format('d/m/Y') }} · {{ \App\Models\EmployeeDocument::TYPES[$doc->type] ?? $doc->type }}</div>
                            </div>
                        </div>
                        <div class="flex items-center gap-2">
                            @if(auth()->user()->hasPermission('hr.documents.view'))
                            <a href="{{ route('employees.documents.download', [$employee, $doc]) }}" class="rounded-lg px-3 py-1.5 text-xs font-semibold text-brand-700 hover:bg-brand-50 ring-1 ring-transparent hover:ring-brand-100">Descargar</a>
                            @endif
                            @if(auth()->user()->hasPermission('hr.documents.edit'))
                            <button type="button"
                                class="btn-edit-document rounded-lg px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                                data-id="{{ $doc->id }}"
                                data-type="{{ $doc->type }}"
                                data-title="{{ $doc->title }}"
                                data-date="{{ $doc->document_date->format('Y-m-d') }}"
                                data-action="{{ route('employees.documents.update', [$employee, $doc]) }}">
                                Editar
                            </button>
                            @endif
                            @if(auth()->user()->hasPermission('hr.documents.delete'))
                            <form method="POST" action="{{ route('employees.documents.destroy', [$employee, $doc]) }}" class="inline" onsubmit="return confirm('¿Eliminar este documento?');">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="rounded-lg px-3 py-1.5 text-xs font-semibold text-rose-700 hover:bg-rose-50">Eliminar</button>
                            </form>
                            @endif
                        </div>
                    </div>
                    @empty
                    <div class="rounded-lg border border-slate-200 bg-slate-50 p-3 text-center text-xs text-slate-500">No hay documentos.</div>
                    @endforelse
                </div>
            </div>
            @endif

            @if(auth()->user()->hasPermission('hr.workforce_pins.manage') && $employee->stores->isNotEmpty())
            <div class="rounded-xl border-2 border-teal-100 bg-teal-50/30 p-4 ring-1 ring-teal-100 dark:border-teal-900/40 dark:bg-teal-900/10">
                <h3 class="mb-3 text-sm font-semibold text-teal-900 dark:text-teal-200">PIN Workforce (4 dígitos)</h3>
                <form method="POST" action="{{ route('workforce.pins.store', $employee) }}" class="flex flex-wrap items-end gap-3">
                    @csrf
                    <label class="block">
                        <span class="text-xs font-semibold text-slate-600 dark:text-slate-300">Establecimiento</span>
                        <select name="store_id" required class="mt-1 rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm">
                            @foreach($employee->stores as $store)
                                <option value="{{ $store->id }}">{{ $store->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="block">
                        <span class="text-xs font-semibold text-slate-600 dark:text-slate-300">Nuevo PIN</span>
                        <input type="password" name="pin" inputmode="numeric" pattern="\d{4}" maxlength="4" required placeholder="••••" class="mt-1 w-28 rounded-xl border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-3 py-2 text-sm tracking-widest"/>
                    </label>
                    <button type="submit" class="rounded-xl bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">Guardar PIN</button>
                </form>
                <p class="mt-2 text-xs text-slate-500">El PIN no se vuelve a mostrar. Debe ser único entre empleados activos del establecimiento.</p>
            </div>
            @endif

            @if(auth()->user()->canViewPayrollSection($employee))
            <!-- Nóminas -->
            <div class="rounded-xl border-2 border-indigo-100 bg-indigo-50/30 p-4 ring-1 ring-indigo-100">
                <div class="mb-4 flex items-center justify-between">
                    <h3 class="text-sm font-semibold text-indigo-900">Nóminas</h3>
                    @if(auth()->user()->hasPermission('hr.payroll.upload') || auth()->user()->hasPermission('hr.employees.configure'))
                    <form method="POST" action="{{ route('employees.payrolls', $employee) }}" enctype="multipart/form-data" class="inline">
                        @csrf
                        <input type="file" name="payrolls[]" id="payrollFileInput" accept=".pdf" multiple class="hidden" onchange="this.form.submit()"/>
                        <button type="button" onclick="document.getElementById('payrollFileInput').click()" class="inline-flex items-center justify-center gap-2 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M17 8l-5-5-5 5M12 3v12" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                            </svg>
                            Subir nóminas (PDF)
                        </button>
                    </form>
                    @endif
                </div>
                <div class="space-y-2">
                    @forelse($employee->payrolls as $payroll)
                        <div class="flex flex-col gap-3 rounded-lg border border-slate-200 bg-white p-3 ring-1 ring-slate-100 sm:flex-row sm:items-center sm:justify-between">
                            <div class="flex min-w-0 items-center gap-3">
                                <div class="grid h-10 w-10 shrink-0 place-items-center rounded-lg bg-indigo-100 text-indigo-700">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6Z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                                        <path d="M14 2v6h6M16 13H8M16 17H8M10 9H8" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                                    </svg>
                                </div>
                                <div class="min-w-0">
                                    @if(auth()->user()->canViewPayrollPdf($employee))
                                    <a href="{{ route('payrolls.view', $payroll) }}" target="_blank" rel="noopener" class="block max-w-full truncate text-left text-sm font-semibold text-slate-900 hover:text-brand-700">{{ $payroll->file_name }}</a>
                                    @else
                                    <div class="truncate text-sm font-semibold text-slate-900">{{ $payroll->file_name }}</div>
                                    @endif
                                    <div class="text-xs text-slate-500">{{ $payroll->date ? $payroll->date->format('d/m/Y') : '—' }} @if($payroll->sent_at)<span class="text-emerald-600">· Enviado</span>@else<span class="text-amber-600">· Pendiente</span>@endif</div>
                                </div>
                            </div>
                            <div class="flex shrink-0 flex-wrap items-center gap-2">
                                @if(auth()->user()->canViewPayrollPdf($employee))
                                <a href="{{ route('payrolls.view', $payroll) }}" target="_blank" rel="noopener" class="rounded-lg px-3 py-1.5 text-xs font-semibold text-brand-700 hover:bg-brand-50 ring-1 ring-transparent hover:ring-brand-100">Ver</a>
                                @endif
                                @if(auth()->user()->hasPermission('hr.payroll.upload') || auth()->user()->hasPermission('hr.employees.configure'))
                                <button type="button"
                                    class="btn-rename-payroll rounded-lg px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-100"
                                    data-rename-url="{{ route('payroll.rename', $payroll) }}"
                                    data-file-name="{{ $payroll->file_name }}">Editar nombre</button>
                                @endif
                                @if(auth()->user()->hasPermission('hr.payroll.delete'))
                                <form method="POST" action="{{ route('payroll.destroy', $payroll) }}" class="inline" onsubmit="return confirm('¿Eliminar esta nómina?');">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="rounded-lg px-3 py-1.5 text-xs font-semibold text-rose-700 hover:bg-rose-50">Eliminar</button>
                                </form>
                                @endif
                            </div>
                        </div>
                    @empty
                        <div class="rounded-lg border border-slate-200 bg-slate-50 p-3 text-center text-xs text-slate-500">
                            No hay nóminas asociadas.
                        </div>
                    @endforelse
                </div>
            </div>
            @endif
        </div>
    </div>
</div>

@if(auth()->user()->hasPermission('hr.payroll.upload') || auth()->user()->hasPermission('hr.employees.configure'))
<div id="modalRenamePayroll" class="hidden fixed inset-0 z-50 overflow-y-auto" aria-modal="true">
    <div class="flex min-h-screen items-center justify-center p-4">
        <div class="fixed inset-0 bg-slate-900/50" onclick="document.getElementById('modalRenamePayroll').classList.add('hidden')"></div>
        <div class="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-xl ring-1 ring-slate-200">
            <h3 class="mb-4 text-lg font-semibold text-slate-900">Editar nombre de la nómina</h3>
            <form id="formRenamePayroll" method="POST" action="">
                @csrf
                @method('PATCH')
                <label class="block">
                    <span class="text-xs font-semibold text-slate-700">Nombre del archivo</span>
                    <input type="text" name="file_name" id="renamePayrollFileName" required maxlength="255" class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm" placeholder="Ej. Nómina Junio 2026.pdf">
                    <span class="mt-1 block text-xs text-slate-500">Si no incluyes la extensión, se añadirá «.pdf» automáticamente.</span>
                </label>
                <div class="flex justify-end gap-2 pt-4">
                    <button type="button" onclick="document.getElementById('modalRenamePayroll').classList.add('hidden')" class="rounded-xl border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">Cancelar</button>
                    <button type="submit" class="rounded-xl bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">Guardar</button>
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
        <div class="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-xl ring-1 ring-slate-200">
            <h3 class="mb-4 text-lg font-semibold text-slate-900">Subir documento</h3>
            <form method="POST" action="{{ route('employees.documents.store', $employee) }}" enctype="multipart/form-data" class="space-y-4">
                @csrf
                <label class="block">
                    <span class="text-xs font-semibold text-slate-700">Tipo de documento</span>
                    <select name="type" required class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm">
                        @foreach(\App\Models\EmployeeDocument::TYPES as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="block">
                    <span class="text-xs font-semibold text-slate-700">Nombre o título</span>
                    <input type="text" name="title" required maxlength="255" class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm" placeholder="Ej. Contrato indefinido">
                </label>
                <label class="block">
                    <span class="text-xs font-semibold text-slate-700">Fecha</span>
                    <input type="date" name="document_date" required class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm">
                </label>
                <label class="block">
                    <span class="text-xs font-semibold text-slate-700">Archivo (PDF)</span>
                    <input type="file" name="file" accept=".pdf" required class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm">
                </label>
                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" onclick="document.getElementById('modalDocument').classList.add('hidden')" class="rounded-xl border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">Cancelar</button>
                    <button type="submit" class="rounded-xl bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">Subir</button>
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
        <div class="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-xl ring-1 ring-slate-200">
            <h3 class="mb-4 text-lg font-semibold text-slate-900">Editar documento</h3>
            <form id="formEditDocument" method="POST" action="" enctype="multipart/form-data" class="space-y-4">
                @csrf
                @method('PUT')
                <label class="block">
                    <span class="text-xs font-semibold text-slate-700">Tipo de documento</span>
                    <select name="type" id="editDocumentType" required class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm">
                        @foreach(\App\Models\EmployeeDocument::TYPES as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="block">
                    <span class="text-xs font-semibold text-slate-700">Nombre o título</span>
                    <input type="text" name="title" id="editDocumentTitle" required maxlength="255" class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm">
                </label>
                <label class="block">
                    <span class="text-xs font-semibold text-slate-700">Fecha</span>
                    <input type="date" name="document_date" id="editDocumentDate" required class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm">
                </label>
                <label class="block">
                    <span class="text-xs font-semibold text-slate-700">Reemplazar archivo (PDF, opcional)</span>
                    <input type="file" name="file" accept=".pdf" class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm">
                </label>
                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" onclick="document.getElementById('modalEditDocument').classList.add('hidden')" class="rounded-xl border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">Cancelar</button>
                    <button type="submit" class="rounded-xl bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">Guardar</button>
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
@endsection
