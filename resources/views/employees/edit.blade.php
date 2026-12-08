@extends('layouts.app')

@section('title', 'Editar '.$employee->full_name)

@section('content')
@php
    $inputClass = 'ef-input';
    $labelClass = 'ef-label';
    $canEditSalary = auth()->user()->hasPermission('hr.employees.view_salary_store') || (auth()->user()->hasPermission('hr.employees.view_salary_own') && $employee->user_id === auth()->id());
    $showBankTab = ($canViewIban ?? false) || ($canEditIban ?? false);
    $editTabs = [
        ['id' => 'personales', 'label' => 'Datos personales'],
        ['id' => 'laborales', 'label' => 'Datos laborales'],
    ];
    if ($showBankTab) {
        $editTabs[] = ['id' => 'banco', 'label' => 'Datos bancarios'];
    }
    $editTabs[] = ['id' => 'documentos', 'label' => 'Documentos'];
    $editTabs[] = ['id' => 'acceso', 'label' => 'Acceso y fichaje'];
    $tabFields = [
        'personales' => ['first_name', 'last_name', 'birth_date', 'dni', 'phone', 'email', 'street', 'postal_code', 'city', 'social_security'],
        'laborales' => ['job_position_id', 'position', 'hours', 'start_date', 'end_date', 'store_ids', 'gross_salary', 'net_salary', 'additional_hour_rate', 'shirt_size', 'blazer_size', 'pants_size', 'user_id', 'contract_profile_id', 'contract_valid_from', 'pin_regeneration', 'confirm_pin_regeneration'],
        'banco' => ['iban'],
    ];
    $errorTab = null;
    foreach ($tabFields as $tabId => $fields) {
        foreach ($fields as $field) {
            if ($errors->has($field)) {
                $errorTab = $tabId;
                break 2;
            }
        }
    }
    if ($errorTab === 'banco' && ! $showBankTab) {
        $errorTab = 'personales';
    }
    $requestedTab = old('return_tab', 'personales');
    $initialTab = $errorTab
        ?? (collect($editTabs)->contains(fn ($tab) => $tab['id'] === $requestedTab) ? $requestedTab : 'personales');
    if ($employee->trashed()) {
        $employmentStatus = 'Archivado';
    } elseif ($employee->end_date && $employee->end_date->toDateString() < now()->toDateString()) {
        $employmentStatus = 'Finalizado';
    } else {
        $employmentStatus = 'Activo';
    }
    $companyName = $employee->company?->name;
    $totalStores = $stores->count();
    $storeLabel = $employee->stores->isEmpty()
        ? null
        : (($totalStores > 0 && $employee->stores->count() === $totalStores)
            ? 'Todas las tiendas'
            : $employee->stores->pluck('name')->join(', '));
    $selJp = old('job_position_id', $employee->job_position_id);
    if (! $selJp && $employee->position) {
        $selJp = $jobPositions->firstWhere('name', $employee->position)?->id;
    }
    $previewFirst = old('first_name', $employee->first_name);
    $previewLast = old('last_name', $employee->last_name);
    $previewComposed = ($previewFirst && $previewLast)
        ? \App\Models\Employee::composeFullName($previewFirst, $previewLast)
        : null;
@endphp
<div class="ef-edit-shell space-y-4" id="employee-edit">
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
            <div class="flex shrink-0 flex-wrap items-center gap-2" id="employee-edit-actions">
                <a href="{{ route('employees.show', $employee) }}" class="ef-btn-secondary">Cancelar</a>
                <button type="submit" form="employeeForm" id="employee-save" class="ef-btn-primary" data-employee-save>Guardar cambios</button>
            </div>
        </div>
    </header>

    <div class="ef-tabs" role="tablist" aria-label="Secciones de edición">
        @foreach($editTabs as $tab)
        <button type="button"
            role="tab"
            id="edit-tab-{{ $tab['id'] }}"
            data-edit-tab="{{ $tab['id'] }}"
            aria-controls="edit-{{ $tab['id'] }}"
            aria-selected="{{ $initialTab === $tab['id'] ? 'true' : 'false' }}"
            tabindex="{{ $initialTab === $tab['id'] ? '0' : '-1' }}"
            class="ef-tab">
            {{ $tab['label'] }}
        </button>
        @endforeach
    </div>

    <form method="POST" action="{{ route('employees.update', $employee) }}" id="employeeForm">
        @csrf
        @method('PUT')
        <input type="hidden" name="return_tab" id="return_tab" value="{{ $initialTab }}">

        @if ($errors->any())
            <div role="alert" class="ef-alert">
                <p class="font-semibold">No se han guardado los cambios</p>
                <ul class="mt-1 list-disc space-y-0.5 pl-4">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div id="employee-sheet" class="ef-card ef-pad {{ in_array($initialTab, ['personales', 'laborales'], true) ? '' : 'hidden' }}" @if(! in_array($initialTab, ['personales', 'laborales'], true)) hidden @endif>
            <div data-edit-panel="personales" id="edit-personales" class="{{ $initialTab === 'personales' ? '' : 'hidden' }}" @if($initialTab !== 'personales') hidden @endif>
                <h2 class="ef-title">Datos personales</h2>
                <div class="ef-fields">
                    <label class="block">
                        <span class="{{ $labelClass }}">Nombre</span>
                        <input type="text" name="first_name" value="{{ old('first_name', $employee->first_name) }}" class="{{ $inputClass }}"/>
                        @error('first_name')<span class="ef-error">{{ $message }}</span>@enderror
                    </label>
                    <label class="block">
                        <span class="{{ $labelClass }}">Apellidos</span>
                        <input type="text" name="last_name" value="{{ old('last_name', $employee->last_name) }}" class="{{ $inputClass }}"/>
                        @error('last_name')<span class="ef-error">{{ $message }}</span>@enderror
                    </label>
                    <p id="officialNamePreview" class="ef-help sm:col-span-2" data-current-name="{{ $employee->full_name }}">
                        @if($previewComposed)
                            Nombre completo: {{ $previewComposed }}
                        @else
                            Nombre en listados y nóminas: {{ $employee->full_name }}. Se actualizará al completar nombre y apellidos.
                        @endif
                    </p>
                    <label class="block">
                        <span class="{{ $labelClass }}">Fecha de nacimiento</span>
                        <input type="date" name="birth_date" value="{{ old('birth_date', $employee->birth_date?->format('Y-m-d')) }}" max="{{ now()->toDateString() }}" class="{{ $inputClass }}"/>
                        @error('birth_date')<span class="ef-error">{{ $message }}</span>@enderror
                    </label>
                    <label class="block">
                        <span class="{{ $labelClass }}">DNI/NIE</span>
                        <input type="text" name="dni" value="{{ old('dni', $employee->dni) }}" required class="{{ $inputClass }}"/>
                        @error('dni')<span class="ef-error">{{ $message }}</span>@enderror
                    </label>
                    <label class="block">
                        <span class="{{ $labelClass }}">Teléfono</span>
                        <input type="tel" name="phone" value="{{ old('phone', $employee->phone) }}" class="{{ $inputClass }}"/>
                        @error('phone')<span class="ef-error">{{ $message }}</span>@enderror
                    </label>
                    <label class="block">
                        <span class="{{ $labelClass }}">Correo electrónico</span>
                        <input type="email" name="email" value="{{ old('email', $employee->email) }}" class="{{ $inputClass }}"/>
                        @error('email')<span class="ef-error">{{ $message }}</span>@enderror
                    </label>
                    <div class="ef-group sm:col-span-2">
                        <h3 class="ef-subtitle">Dirección</h3>
                        <div class="ef-fields">
                            <label class="block sm:col-span-2">
                                <span class="{{ $labelClass }}">Calle</span>
                                <input type="text" name="street" value="{{ old('street', $employee->street) }}" class="{{ $inputClass }}"/>
                            </label>
                            <label class="block">
                                <span class="{{ $labelClass }}">Código postal</span>
                                <input type="text" name="postal_code" value="{{ old('postal_code', $employee->postal_code) }}" class="{{ $inputClass }}"/>
                            </label>
                            <label class="block">
                                <span class="{{ $labelClass }}">Ciudad</span>
                                <input type="text" name="city" value="{{ old('city', $employee->city) }}" class="{{ $inputClass }}"/>
                            </label>
                        </div>
                    </div>
                    <div class="ef-group sm:col-span-2">
                        <h3 class="ef-subtitle">Seguridad Social</h3>
                        <label class="block sm:max-w-[calc(50%-0.875rem)]">
                            <span class="{{ $labelClass }}">Número de Seguridad Social</span>
                            <input type="text" name="social_security" value="{{ old('social_security', $employee->social_security) }}" class="{{ $inputClass }}"/>
                            @error('social_security')<span class="ef-error">{{ $message }}</span>@enderror
                        </label>
                    </div>
                </div>
            </div>

            <div data-edit-panel="laborales" id="edit-laborales" class="{{ $initialTab === 'laborales' ? '' : 'hidden' }}" @if($initialTab !== 'laborales') hidden @endif>
                <h2 class="ef-title">Datos laborales</h2>
                <div class="ef-fields">
                    <label class="block sm:col-span-2">
                        <span class="{{ $labelClass }}">Puesto</span>
                        @if($jobPositions->isEmpty())
                            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Sin puestos en el catálogo. Puedes escribir el puesto.</p>
                            @if(auth()->user()->hasPermission('settings.job_positions.manage'))
                            <p class="mt-1 text-xs"><a href="{{ route('job-positions-settings.index') }}" class="font-semibold text-[#1F8F84] hover:underline">Definir puestos en Ajustes</a></p>
                            @endif
                            <input type="text" name="position" value="{{ old('position', $employee->position) }}" required maxlength="255" class="{{ $inputClass }}"/>
                        @else
                            <select name="job_position_id" required class="{{ $inputClass }}">
                                <option value="">Seleccionar puesto</option>
                                @foreach($jobPositions as $jp)
                                <option value="{{ $jp->id }}" @selected((string) $selJp === (string) $jp->id)>{{ $jp->name }}</option>
                                @endforeach
                            </select>
                            @if(auth()->user()->hasPermission('settings.job_positions.manage'))
                            <p class="mt-1 text-xs"><a href="{{ route('job-positions-settings.index') }}" class="font-semibold text-[#1F8F84] hover:underline">Gestionar puestos</a></p>
                            @endif
                        @endif
                        @error('job_position_id')<span class="ef-error">{{ $message }}</span>@enderror
                        @error('position')<span class="ef-error">{{ $message }}</span>@enderror
                    </label>
                    <div class="ef-group sm:col-span-2">
                        <h3 class="ef-subtitle">Empresa y establecimientos</h3>
                        <p class="ef-value">{{ $companyName ?: 'Sin empresa' }}</p>
                        <div class="mt-3 space-y-2">
                            @foreach($stores as $store)
                            <label class="flex items-center gap-2">
                                <input type="checkbox" name="store_ids[]" value="{{ $store->id }}"
                                    {{ in_array($store->id, old('store_ids', $employee->stores->pluck('id')->toArray())) ? 'checked' : '' }}
                                    class="employeeStoreCheckbox h-4 w-4 rounded border-slate-300 text-[#1F8F84] focus:ring-[#25AD9F]"/>
                                <span class="text-sm text-slate-700 dark:text-slate-200">{{ $store->name }}</span>
                            </label>
                            @endforeach
                        </div>
                        <div id="employeeStoresError" class="mt-1 hidden text-xs text-rose-700 dark:text-rose-300">Debe seleccionar al menos una tienda</div>
                        @error('store_ids')<span class="ef-error">{{ $message }}</span>@enderror
                        @error('pin_regeneration')
                            <div class="mt-3 text-sm text-slate-700 dark:text-slate-200">
                                <p>{{ $message }}</p>
                                <label class="mt-2 flex items-start gap-2">
                                    <input type="checkbox" name="confirm_pin_regeneration" value="1" class="mt-1" @checked(old('confirm_pin_regeneration'))>
                                    <span>Confirmo la regeneración. Se creará un único PIN nuevo para todas las tiendas y el anterior dejará de valer.</span>
                                </label>
                            </div>
                        @enderror
                    </div>
                    <label class="block">
                        <span class="{{ $labelClass }}">Fecha de inicio</span>
                        <input type="date" name="start_date" value="{{ old('start_date', $employee->start_date?->format('Y-m-d')) }}" required class="{{ $inputClass }}"/>
                        @error('start_date')<span class="ef-error">{{ $message }}</span>@enderror
                    </label>
                    <label class="block">
                        <span class="{{ $labelClass }}">Fecha de finalización</span>
                        <input type="date" name="end_date" value="{{ old('end_date', $employee->end_date?->format('Y-m-d')) }}" class="{{ $inputClass }}"/>
                        @error('end_date')<span class="ef-error">{{ $message }}</span>@enderror
                    </label>
                    @include('employees.partials.labor-contract-fields', [
                        'mode' => 'edit',
                        'employee' => $employee,
                        'employeeHours' => old('hours', $employee->hours),
                        'contractFeatureEnabled' => $contractFeatureEnabled ?? true,
                        'canAssignContract' => $canAssignContract ?? false,
                        'contractProfiles' => $contractProfiles ?? collect(),
                        'currentContract' => $currentContract ?? null,
                        'contractHistory' => $contractHistory ?? collect(),
                    ])
                    @if($canEditSalary)
                    <div class="ef-group sm:col-span-2">
                        <h3 class="ef-subtitle">Retribución</h3>
                        <div class="ef-fields">
                            <label class="block">
                                <span class="{{ $labelClass }}">Salario bruto mensual</span>
                                <input type="number" name="gross_salary" step="0.01" min="0" value="{{ old('gross_salary', $employee->gross_salary) }}" class="{{ $inputClass }}"/>
                            </label>
                            <label class="block">
                                <span class="{{ $labelClass }}">Salario neto mensual</span>
                                <input type="number" name="net_salary" step="0.01" min="0" value="{{ old('net_salary', $employee->net_salary) }}" class="{{ $inputClass }}"/>
                            </label>
                            <label class="block sm:col-span-2">
                                <span class="{{ $labelClass }}">Precio por hora adicional</span>
                                <input type="number" name="additional_hour_rate" step="0.01" min="0.01" value="{{ old('additional_hour_rate', $employee->additional_hour_rate) }}" class="{{ $inputClass }}"/>
                                <span class="ef-help">Opcional. No modifica el salario. Los pagos ya guardados conservan su precio.</span>
                            </label>
                        </div>
                    </div>
                    @endif
                    <div class="ef-group sm:col-span-2">
                        <h3 class="ef-subtitle">Uniforme</h3>
                        <div class="ef-fields ef-fields-3">
                            <label class="block">
                                <span class="{{ $labelClass }}">Talla de camiseta</span>
                                <input type="text" name="shirt_size" value="{{ old('shirt_size', $employee->shirt_size) }}" class="{{ $inputClass }}"/>
                            </label>
                            <label class="block">
                                <span class="{{ $labelClass }}">Talla de blazer</span>
                                <input type="text" name="blazer_size" value="{{ old('blazer_size', $employee->blazer_size) }}" class="{{ $inputClass }}"/>
                            </label>
                            <label class="block">
                                <span class="{{ $labelClass }}">Talla de pantalones</span>
                                <input type="text" name="pants_size" value="{{ old('pants_size', $employee->pants_size) }}" class="{{ $inputClass }}"/>
                            </label>
                        </div>
                    </div>
                    <div class="ef-group sm:col-span-2">
                        <h3 class="ef-subtitle">Usuario asociado</h3>
                        <label class="block sm:max-w-[calc(50%-0.875rem)]">
                            <span class="{{ $labelClass }}">Cuenta existente</span>
                            <select name="user_id" id="employeeUserId" class="{{ $inputClass }}">
                                <option value="">Sin usuario asignado</option>
                                @foreach($users as $user)
                                <option value="{{ $user->id }}" {{ (string) old('user_id', $employee->user_id) === (string) $user->id ? 'selected' : '' }}>{{ $user->name }} ({{ $user->role->name }})</option>
                                @endforeach
                            </select>
                        </label>
                        <p class="ef-help">Puedes vincular una cuenta ya existente. La invitación y el PIN se gestionan en Acceso y fichaje.</p>
                        @error('user_id')<span class="ef-error">{{ $message }}</span>@enderror
                    </div>
                </div>
            </div>
        </div>

        <div data-edit-panel="documentos" id="edit-documentos" class="ef-shortcut {{ $initialTab === 'documentos' ? '' : 'hidden' }}" @if($initialTab !== 'documentos') hidden @endif>
            <div>
                <p class="ef-shortcut-title">Documentos y nóminas</p>
                <p>Se gestionan en la ficha. Guardar este formulario no los modifica.</p>
            </div>
            <a href="{{ route('employees.show', $employee) }}?tab=documentos" class="ef-shortcut-link">Abrir documentos y nóminas</a>
        </div>

        <div data-edit-panel="acceso" id="edit-acceso" class="ef-shortcut {{ $initialTab === 'acceso' ? '' : 'hidden' }}" @if($initialTab !== 'acceso') hidden @endif>
            <div>
                <p class="ef-shortcut-title">Acceso y fichaje</p>
                <p>La invitación, la activación y el PIN se gestionan en la ficha.</p>
            </div>
            <a href="{{ route('employees.show', $employee) }}?tab=acceso" class="ef-shortcut-link">Abrir acceso y fichaje</a>
        </div>
    </form>

        @if($showBankTab)
        <div data-edit-panel="banco" id="edit-banco" class="ef-card ef-pad {{ $initialTab === 'banco' ? '' : 'hidden' }}" @if($initialTab !== 'banco') hidden @endif>
            <h2 class="ef-title">Datos bancarios</h2>
            @if($canViewIban ?? false)
            <dl>
                <div>
                    <dt class="{{ $labelClass }}">IBAN</dt>
                    <dd class="ef-value">{{ ($ibanPresent ?? false) ? $ibanMask : 'Sin dato' }}</dd>
                </div>
            </dl>
            @endif
            <a href="{{ route('employees.show', $employee) }}?tab=banco" class="ef-shortcut-link mt-3 inline-flex">Gestionar datos bancarios</a>
            @if(($canEditIban ?? false) && ($ibanPresent ?? false))
            <form method="POST" action="{{ route('employees.iban.destroy', $employee) }}" class="ef-group">
                @csrf
                <h3 class="ef-subtitle">Eliminar IBAN</h3>
                <p class="ef-help mt-0">Esta acción está separada de guardar la ficha. El IBAN solo se borra con esta confirmación.</p>
                <label class="mt-3 flex items-start gap-2 text-sm text-slate-700 dark:text-slate-200">
                    <input type="checkbox" name="confirm_iban_removal" value="1" class="mt-1 rounded border-slate-300">
                    <span>Confirmo que quiero eliminar el IBAN de esta ficha.</span>
                </label>
                @error('confirm_iban_removal')<span class="ef-error">{{ $message }}</span>@enderror
                @error('iban_removal')<span class="ef-error">{{ $message }}</span>@enderror
                <button type="submit" class="mt-3 rounded-xl border border-rose-200 px-3 py-1.5 text-sm font-semibold text-rose-700 hover:bg-rose-50 dark:border-rose-900/60 dark:text-rose-300 dark:hover:bg-rose-950/40">Eliminar IBAN</button>
            </form>
            @endif
        </div>
        @endif

    <div id="employee-savebar" class="ef-savebar" hidden aria-label="Acciones del formulario">
        <span class="ef-savebar-name">{{ $employee->full_name }}</span>
        <div class="flex items-center gap-2">
            <a href="{{ route('employees.show', $employee) }}" class="ef-btn-secondary">Cancelar</a>
            <button type="submit" form="employeeForm" class="ef-btn-primary" data-employee-save>Guardar cambios</button>
        </div>
    </div>
</div>
@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    var root = document.getElementById('employee-edit');
    var form = document.getElementById('employeeForm');
    var returnTab = document.getElementById('return_tab');
    var sheet = document.getElementById('employee-sheet');
    var panels = Array.prototype.slice.call(root.querySelectorAll('[data-edit-panel]'));
    var tabs = Array.prototype.slice.call(root.querySelectorAll('[data-edit-tab]'));

    function activate(id) {
        var dense = id === 'personales' || id === 'laborales';
        panels.forEach(function (panel) {
            var on = panel.getAttribute('data-edit-panel') === id;
            panel.classList.toggle('hidden', !on);
            if (on) panel.removeAttribute('hidden');
            else panel.setAttribute('hidden', '');
        });
        if (sheet) {
            sheet.classList.toggle('hidden', !dense);
            if (dense) sheet.removeAttribute('hidden');
            else sheet.setAttribute('hidden', '');
        }
        tabs.forEach(function (tab) {
            var on = tab.getAttribute('data-edit-tab') === id;
            tab.setAttribute('aria-selected', on ? 'true' : 'false');
            tab.tabIndex = on ? 0 : -1;
        });
        if (returnTab) returnTab.value = id;
    }

    tabs.forEach(function (tab) {
        tab.addEventListener('click', function () {
            activate(tab.getAttribute('data-edit-tab'));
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
            activate(tabs[next].getAttribute('data-edit-tab'));
            tabs[next].focus();
        });
    }

    var firstNameInput = form.querySelector('input[name="first_name"]');
    var lastNameInput = form.querySelector('input[name="last_name"]');
    var officialNamePreview = document.getElementById('officialNamePreview');

    function titleName(value) {
        return value.replace(/\s+/g, ' ').trim().toLocaleLowerCase('es-ES').replace(/(^|[\s'-])(\p{L})/gu, function (match, separator, letter) {
            return separator + letter.toLocaleUpperCase('es-ES');
        });
    }

    function refreshOfficialNamePreview() {
        if (!officialNamePreview) return;
        var first = firstNameInput ? firstNameInput.value.trim() : '';
        var last = lastNameInput ? lastNameInput.value.trim() : '';
        if (first && last) {
            officialNamePreview.textContent = 'Nombre completo: ' + titleName(first + ' ' + last);
            return;
        }
        var current = (officialNamePreview.dataset.currentName || '').trim();
        officialNamePreview.textContent = current
            ? 'Nombre en listados y nóminas: ' + current + '. Se actualizará al completar nombre y apellidos.'
            : 'El nombre completo se genera al completar nombre y apellidos.';
    }

    if (firstNameInput) firstNameInput.addEventListener('input', refreshOfficialNamePreview);
    if (lastNameInput) lastNameInput.addEventListener('input', refreshOfficialNamePreview);

    var saveButtons = Array.prototype.slice.call(root.querySelectorAll('[data-employee-save]'));

    form.addEventListener('submit', function (event) {
        var checkedStores = document.querySelectorAll('.employeeStoreCheckbox:checked');
        var errorDiv = document.getElementById('employeeStoresError');
        if (checkedStores.length === 0) {
            event.preventDefault();
            if (errorDiv) errorDiv.classList.remove('hidden');
            activate('laborales');
            saveButtons.forEach(function (button) { button.disabled = false; });
            return;
        }
        if (errorDiv) errorDiv.classList.add('hidden');
        if (form.dataset.submitted === '1') {
            event.preventDefault();
            return;
        }
        form.dataset.submitted = '1';
        saveButtons.forEach(function (button) { button.disabled = true; });
    });

    var actions = document.getElementById('employee-edit-actions');
    var savebar = document.getElementById('employee-savebar');
    if (actions && savebar && 'IntersectionObserver' in window) {
        function placeSavebar() {
            var box = root.getBoundingClientRect();
            savebar.style.left = box.left + 'px';
            savebar.style.width = box.width + 'px';
        }
        function toggleSavebar(show) {
            if (show) {
                placeSavebar();
                savebar.removeAttribute('hidden');
                root.style.paddingBottom = (savebar.offsetHeight + 16) + 'px';
            } else {
                savebar.setAttribute('hidden', '');
                root.style.paddingBottom = '';
            }
        }
        new IntersectionObserver(function (entries) {
            var entry = entries[0];
            toggleSavebar(!entry.isIntersecting && entry.boundingClientRect.bottom < 0);
        }).observe(actions);
        window.addEventListener('resize', function () {
            if (!savebar.hasAttribute('hidden')) placeSavebar();
        });
    }

    document.querySelectorAll('.employeeStoreCheckbox').forEach(function (checkbox) {
        checkbox.addEventListener('change', function () {
            var errorDiv = document.getElementById('employeeStoresError');
            if (document.querySelectorAll('.employeeStoreCheckbox:checked').length > 0 && errorDiv) {
                errorDiv.classList.add('hidden');
            }
        });
    });
});
</script>
@endpush
@endsection
