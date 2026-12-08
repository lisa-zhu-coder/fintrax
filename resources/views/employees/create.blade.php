@extends('layouts.app')

@section('title', 'Nuevo empleado')

@section('content')
@php
    $oldInput = $oldInput ?? [];
    $val = function (string $key, $default = '') use ($oldInput) {
        return $oldInput[$key] ?? old($key, $default);
    };
    $canOfferIban = (bool) ($canOfferIban ?? false);
    $canViewSalary = auth()->user()->hasPermission('hr.employees.view_salary_store');
    $createTabs = [
        ['id' => 'personales', 'label' => 'Datos personales'],
        ['id' => 'laborales', 'label' => 'Datos laborales'],
    ];
    if ($canOfferIban) {
        $createTabs[] = ['id' => 'banco', 'label' => 'Datos bancarios'];
    }
    $createTabs[] = ['id' => 'acceso', 'label' => 'Acceso de usuario'];
    $tabIds = array_column($createTabs, 'id');
    $fieldTabs = [
        'first_name' => 'personales',
        'last_name' => 'personales',
        'dni' => 'personales',
        'phone' => 'personales',
        'email' => 'personales',
        'street' => 'personales',
        'postal_code' => 'personales',
        'city' => 'personales',
        'birth_date' => 'personales',
        'social_security' => 'personales',
        'job_position_id' => 'laborales',
        'position' => 'laborales',
        'hours' => 'laborales',
        'start_date' => 'laborales',
        'end_date' => 'laborales',
        'contract_profile_id' => 'laborales',
        'contract_valid_from' => 'laborales',
        'weekly_hours_override' => 'laborales',
        'use_custom_hours' => 'laborales',
        'shirt_size' => 'laborales',
        'blazer_size' => 'laborales',
        'pants_size' => 'laborales',
        'gross_salary' => 'laborales',
        'net_salary' => 'laborales',
        'additional_hour_rate' => 'laborales',
        'iban' => 'banco',
        'user_id' => 'acceso',
    ];
    $initialTab = 'personales';
    if ($errors->any()) {
        foreach ($errors->keys() as $key) {
            $tab = str_starts_with((string) $key, 'store_ids') ? 'laborales' : ($fieldTabs[$key] ?? null);
            if ($tab && in_array($tab, $tabIds, true)) {
                $initialTab = $tab;
                break;
            }
        }
    }
    $createBlocked = count($stores) === 0 || $jobPositions->isEmpty();
    $checkedStores = array_map('strval', (array) ($oldInput['store_ids'] ?? old('store_ids', [])));
    $previewFirst = $val('first_name');
    $previewLast = $val('last_name');
    $labelClass = 'ef-label';
    $inputClass = 'ef-input';
@endphp
<div class="space-y-4" id="employee-create">
    @include('employees.partials.file-chrome')
    <header class="ef-hero px-4 py-3">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
            <div class="min-w-0">
                <h1 class="text-xl font-semibold tracking-tight text-[#224D5F] dark:text-slate-100">Nuevo empleado</h1>
                <p class="mt-1 text-sm text-slate-600 dark:text-slate-300">{{ $companyName ?: 'Sin empresa' }}</p>
            </div>
            <div class="flex shrink-0 flex-wrap items-center gap-2" id="employee-create-actions">
                <a href="{{ route('employees.index') }}" class="ef-btn-secondary">Cancelar</a>
                <button type="submit" form="employeeForm" class="ef-btn-primary" data-employee-create @disabled($createBlocked)>Crear empleado</button>
            </div>
        </div>
    </header>

    <div class="ef-tabs" role="tablist" aria-label="Secciones del alta">
        @foreach($createTabs as $tab)
        <button type="button"
            role="tab"
            id="create-tab-{{ $tab['id'] }}"
            data-create-tab="{{ $tab['id'] }}"
            aria-controls="create-{{ $tab['id'] }}"
            aria-selected="{{ $initialTab === $tab['id'] ? 'true' : 'false' }}"
            tabindex="{{ $initialTab === $tab['id'] ? '0' : '-1' }}"
            class="ef-tab">
            {{ $tab['label'] }}
        </button>
        @endforeach
    </div>

    <form method="POST" action="{{ route('employees.store') }}" id="employeeForm">
        @csrf

        @if ($errors->any())
            <div role="alert" class="ef-alert">
                <p class="font-semibold">No se ha creado el empleado</p>
                <ul class="mt-1 list-disc space-y-0.5 pl-4">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="ef-card ef-pad">
            <div data-create-panel="personales" id="create-personales" class="{{ $initialTab === 'personales' ? '' : 'hidden' }}" @if($initialTab !== 'personales') hidden @endif>
                <h2 class="ef-title">Datos personales</h2>
                <div class="ef-fields">
                    <label class="block">
                        <span class="{{ $labelClass }}">Nombre</span>
                        <input type="text" name="first_name" value="{{ $val('first_name') }}" required class="{{ $inputClass }}"/>
                        @error('first_name')<span class="ef-error">{{ $message }}</span>@enderror
                    </label>
                    <label class="block">
                        <span class="{{ $labelClass }}">Apellidos</span>
                        <input type="text" name="last_name" value="{{ $val('last_name') }}" required class="{{ $inputClass }}"/>
                        @error('last_name')<span class="ef-error">{{ $message }}</span>@enderror
                    </label>
                    <p id="officialNamePreview" class="ef-help sm:col-span-2">
                        @if($previewFirst && $previewLast)
                            Nombre completo: {{ \App\Models\Employee::composeFullName($previewFirst, $previewLast) }}
                        @else
                            El nombre completo se genera al completar nombre y apellidos.
                        @endif
                    </p>
                    <label class="block">
                        <span class="{{ $labelClass }}">Fecha de nacimiento</span>
                        <input type="date" name="birth_date" value="{{ $val('birth_date') }}" max="{{ now()->toDateString() }}" class="{{ $inputClass }}"/>
                        @error('birth_date')<span class="ef-error">{{ $message }}</span>@enderror
                    </label>
                    <label class="block">
                        <span class="{{ $labelClass }}">DNI/NIE</span>
                        <input type="text" name="dni" value="{{ $val('dni') }}" required class="{{ $inputClass }}"/>
                        @error('dni')<span class="ef-error">{{ $message }}</span>@enderror
                    </label>
                    <label class="block">
                        <span class="{{ $labelClass }}">Teléfono</span>
                        <input type="tel" name="phone" value="{{ $val('phone') }}" class="{{ $inputClass }}"/>
                        @error('phone')<span class="ef-error">{{ $message }}</span>@enderror
                    </label>
                    <label class="block">
                        <span class="{{ $labelClass }}">Correo electrónico</span>
                        <input type="email" name="email" value="{{ $val('email') }}" class="{{ $inputClass }}"/>
                        @error('email')<span class="ef-error">{{ $message }}</span>@enderror
                    </label>
                    <div class="ef-group sm:col-span-2">
                        <h3 class="ef-subtitle">Dirección</h3>
                        <div class="ef-fields">
                            <label class="block sm:col-span-2">
                                <span class="{{ $labelClass }}">Calle</span>
                                <input type="text" name="street" value="{{ $val('street') }}" class="{{ $inputClass }}"/>
                                @error('street')<span class="ef-error">{{ $message }}</span>@enderror
                            </label>
                            <label class="block">
                                <span class="{{ $labelClass }}">Código postal</span>
                                <input type="text" name="postal_code" value="{{ $val('postal_code') }}" class="{{ $inputClass }}"/>
                                @error('postal_code')<span class="ef-error">{{ $message }}</span>@enderror
                            </label>
                            <label class="block">
                                <span class="{{ $labelClass }}">Ciudad</span>
                                <input type="text" name="city" value="{{ $val('city') }}" class="{{ $inputClass }}"/>
                                @error('city')<span class="ef-error">{{ $message }}</span>@enderror
                            </label>
                        </div>
                    </div>
                    <div class="ef-group sm:col-span-2">
                        <h3 class="ef-subtitle">Seguridad Social</h3>
                        <label class="block sm:max-w-[calc(50%-0.875rem)]">
                            <span class="{{ $labelClass }}">Número de Seguridad Social</span>
                            <input type="text" name="social_security" value="{{ $val('social_security') }}" class="{{ $inputClass }}"/>
                            @error('social_security')<span class="ef-error">{{ $message }}</span>@enderror
                        </label>
                    </div>
                </div>
            </div>

            <div data-create-panel="laborales" id="create-laborales" class="{{ $initialTab === 'laborales' ? '' : 'hidden' }}" @if($initialTab !== 'laborales') hidden @endif>
                <h2 class="ef-title">Datos laborales</h2>
                <div class="ef-fields">
                    <label class="block sm:col-span-2">
                        <span class="{{ $labelClass }}">Puesto</span>
                        @if($jobPositions->isEmpty())
                            <div class="ef-alert">
                                No hay puestos definidos.
                                @if(auth()->user()->hasPermission('settings.job_positions.manage'))
                                <a href="{{ route('job-positions-settings.index') }}" class="font-semibold underline">Crea puestos en Ajustes</a>
                                @else
                                Pide a un administrador que defina los puestos en Ajustes → Puestos de empleado.
                                @endif
                            </div>
                        @else
                            <select name="job_position_id" required class="{{ $inputClass }}">
                                <option value="">Seleccionar puesto</option>
                                @foreach($jobPositions as $jp)
                                <option value="{{ $jp->id }}" @selected((string) $val('job_position_id') === (string) $jp->id)>{{ $jp->name }}</option>
                                @endforeach
                            </select>
                            @if(auth()->user()->hasPermission('settings.job_positions.manage'))
                            <p class="ef-help"><a href="{{ route('job-positions-settings.index') }}" class="font-semibold text-[#1F8F84] hover:underline dark:text-[#7ddecf]">Gestionar puestos</a></p>
                            @endif
                        @endif
                        @error('job_position_id')<span class="ef-error">{{ $message }}</span>@enderror
                    </label>
                    <div class="ef-group sm:col-span-2">
                        <h3 class="ef-subtitle">Empresa y establecimientos</h3>
                        <p class="ef-value">{{ $companyName ?: 'Sin empresa' }}</p>
                        @if(count($stores) === 0)
                            <div class="ef-alert">
                                <p>No hay tiendas disponibles. Crea al menos una tienda antes de dar de alta un empleado.</p>
                                <a href="{{ route('company.show') }}" class="mt-1 inline-block font-semibold underline">Ir a Empresa</a>
                            </div>
                        @else
                            <div class="space-y-2">
                                @foreach($stores as $store)
                                <label class="flex items-center gap-2">
                                    <input type="checkbox" name="store_ids[]" value="{{ $store->id }}" class="employeeStoreCheckbox" {{ in_array((string) $store->id, $checkedStores, true) ? 'checked' : '' }}/>
                                    <span class="text-sm text-slate-700 dark:text-slate-200">{{ $store->name }}</span>
                                </label>
                                @endforeach
                            </div>
                            <div id="employeeStoresError" class="mt-1 hidden text-xs text-rose-700 dark:text-rose-300">Debe seleccionar al menos una tienda</div>
                            @error('store_ids')<span class="ef-error">{{ $message }}</span>@enderror
                            @error('store_ids.*')<span class="ef-error">{{ $message }}</span>@enderror
                        @endif
                    </div>
                    <label class="block">
                        <span class="{{ $labelClass }}">Fecha de inicio</span>
                        <input type="date" name="start_date" value="{{ $val('start_date') }}" required class="{{ $inputClass }}"/>
                        @error('start_date')<span class="ef-error">{{ $message }}</span>@enderror
                    </label>
                    <label class="block">
                        <span class="{{ $labelClass }}">Fecha de finalización</span>
                        <input type="date" name="end_date" value="{{ $val('end_date') }}" class="{{ $inputClass }}"/>
                        @error('end_date')<span class="ef-error">{{ $message }}</span>@enderror
                    </label>
                    @include('employees.partials.labor-contract-fields', [
                        'mode' => 'create',
                        'oldInput' => $oldInput,
                        'employeeHours' => $val('hours'),
                        'contractFeatureEnabled' => $contractFeatureEnabled ?? true,
                        'canAssignContract' => $canAssignContract ?? false,
                        'contractProfiles' => $contractProfiles ?? collect(),
                        'currentContract' => null,
                        'contractHistory' => collect(),
                    ])
                    @if($canViewSalary)
                    <div class="ef-group sm:col-span-2">
                        <h3 class="ef-subtitle">Retribución</h3>
                        <div class="ef-fields">
                            <label class="block">
                                <span class="{{ $labelClass }}">Salario bruto mensual</span>
                                <input type="number" name="gross_salary" step="0.01" min="0" value="{{ $val('gross_salary') }}" class="{{ $inputClass }}"/>
                                @error('gross_salary')<span class="ef-error">{{ $message }}</span>@enderror
                            </label>
                            <label class="block">
                                <span class="{{ $labelClass }}">Salario neto mensual</span>
                                <input type="number" name="net_salary" step="0.01" min="0" value="{{ $val('net_salary') }}" class="{{ $inputClass }}"/>
                                @error('net_salary')<span class="ef-error">{{ $message }}</span>@enderror
                            </label>
                            <label class="block sm:col-span-2">
                                <span class="{{ $labelClass }}">Precio por hora adicional</span>
                                <input type="number" name="additional_hour_rate" step="0.01" min="0.01" value="{{ $val('additional_hour_rate') }}" class="{{ $inputClass }}"/>
                                <span class="ef-help">Opcional. No modifica el salario.</span>
                                @error('additional_hour_rate')<span class="ef-error">{{ $message }}</span>@enderror
                            </label>
                        </div>
                    </div>
                    @endif
                    <div class="ef-group sm:col-span-2">
                        <h3 class="ef-subtitle">Uniforme</h3>
                        <div class="ef-fields ef-fields-3">
                            <label class="block">
                                <span class="{{ $labelClass }}">Talla de camiseta</span>
                                <input type="text" name="shirt_size" value="{{ $val('shirt_size') }}" class="{{ $inputClass }}"/>
                                @error('shirt_size')<span class="ef-error">{{ $message }}</span>@enderror
                            </label>
                            <label class="block">
                                <span class="{{ $labelClass }}">Talla de blazer</span>
                                <input type="text" name="blazer_size" value="{{ $val('blazer_size') }}" class="{{ $inputClass }}"/>
                                @error('blazer_size')<span class="ef-error">{{ $message }}</span>@enderror
                            </label>
                            <label class="block">
                                <span class="{{ $labelClass }}">Talla de pantalones</span>
                                <input type="text" name="pants_size" value="{{ $val('pants_size') }}" class="{{ $inputClass }}"/>
                                @error('pants_size')<span class="ef-error">{{ $message }}</span>@enderror
                            </label>
                        </div>
                    </div>
                </div>
            </div>

            @if($canOfferIban)
            <div data-create-panel="banco" id="create-banco" class="{{ $initialTab === 'banco' ? '' : 'hidden' }}" @if($initialTab !== 'banco') hidden @endif>
                <h2 class="ef-title">Datos bancarios</h2>
                <div class="ef-fields">
                    <label class="block sm:col-span-2 sm:max-w-[calc(50%-0.875rem)]">
                        <span class="{{ $labelClass }}">IBAN</span>
                        <input type="text" name="iban" value="" autocomplete="off" spellcheck="false" class="{{ $inputClass }}"/>
                        <span class="ef-help">Opcional. El campo empieza vacío y solo se guarda si los establecimientos de esta ficha están dentro de tu alcance.</span>
                        @error('iban')<span class="ef-error">{{ $message }}</span>@enderror
                    </label>
                </div>
            </div>
            @endif

            <div data-create-panel="acceso" id="create-acceso" class="{{ $initialTab === 'acceso' ? '' : 'hidden' }}" @if($initialTab !== 'acceso') hidden @endif>
                <h2 class="ef-title">Acceso de usuario</h2>
                <label class="block sm:max-w-[calc(50%-0.875rem)]">
                    <span class="{{ $labelClass }}">Usuario asociado</span>
                    <select name="user_id" id="employeeUserId" class="{{ $inputClass }}">
                        <option value="">Sin usuario asignado</option>
                        @foreach($users as $user)
                        <option value="{{ $user->id }}" @selected((string) $val('user_id') === (string) $user->id)>{{ $user->name }} ({{ $user->role->name }})</option>
                        @endforeach
                    </select>
                    @error('user_id')<span class="ef-error">{{ $message }}</span>@enderror
                </label>
                <p class="ef-help">Puedes vincular una cuenta ya existente. La invitación del portal se envía desde la ficha, cuando el empleado ya está creado.</p>
            </div>
        </div>
    </form>

    <div id="employee-create-savebar" class="ef-savebar" hidden aria-label="Acciones del formulario">
        <span class="ef-savebar-name">Nuevo empleado</span>
        <div class="flex items-center gap-2">
            <a href="{{ route('employees.index') }}" class="ef-btn-secondary">Cancelar</a>
            <button type="submit" form="employeeForm" class="ef-btn-primary" data-employee-create @disabled($createBlocked)>Crear empleado</button>
        </div>
    </div>
</div>
@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    var root = document.getElementById('employee-create');
    var form = document.getElementById('employeeForm');
    var panels = Array.prototype.slice.call(root.querySelectorAll('[data-create-panel]'));
    var tabs = Array.prototype.slice.call(root.querySelectorAll('[data-create-tab]'));
    var createBlocked = {{ $createBlocked ? 'true' : 'false' }};

    function activate(id) {
        panels.forEach(function (panel) {
            var on = panel.getAttribute('data-create-panel') === id;
            panel.classList.toggle('hidden', !on);
            if (on) panel.removeAttribute('hidden');
            else panel.setAttribute('hidden', '');
        });
        tabs.forEach(function (tab) {
            var on = tab.getAttribute('data-create-tab') === id;
            tab.setAttribute('aria-selected', on ? 'true' : 'false');
            tab.tabIndex = on ? 0 : -1;
        });
    }

    tabs.forEach(function (tab) {
        tab.addEventListener('click', function () {
            activate(tab.getAttribute('data-create-tab'));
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
            activate(tabs[next].getAttribute('data-create-tab'));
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
        officialNamePreview.textContent = first && last
            ? 'Nombre completo: ' + titleName(first + ' ' + last)
            : 'El nombre completo se genera al completar nombre y apellidos.';
    }

    if (firstNameInput) firstNameInput.addEventListener('input', refreshOfficialNamePreview);
    if (lastNameInput) lastNameInput.addEventListener('input', refreshOfficialNamePreview);

    var saveButtons = Array.prototype.slice.call(root.querySelectorAll('[data-employee-create]'));

    form.addEventListener('submit', function (event) {
        var checkedStores = document.querySelectorAll('.employeeStoreCheckbox:checked');
        var errorDiv = document.getElementById('employeeStoresError');
        if (checkedStores.length === 0) {
            event.preventDefault();
            if (errorDiv) errorDiv.classList.remove('hidden');
            activate('laborales');
            if (!createBlocked) saveButtons.forEach(function (button) { button.disabled = false; });
            return;
        }
        if (errorDiv) errorDiv.classList.add('hidden');
        if (!form.checkValidity()) {
            event.preventDefault();
            var invalid = form.querySelector(':invalid');
            var panel = invalid ? invalid.closest('[data-create-panel]') : null;
            if (panel) activate(panel.getAttribute('data-create-panel'));
            if (invalid && invalid.reportValidity) invalid.reportValidity();
            return;
        }
        if (form.dataset.submitted === '1') {
            event.preventDefault();
            return;
        }
        form.dataset.submitted = '1';
        saveButtons.forEach(function (button) { button.disabled = true; });
    });

    document.querySelectorAll('.employeeStoreCheckbox').forEach(function (checkbox) {
        checkbox.addEventListener('change', function () {
            var errorDiv = document.getElementById('employeeStoresError');
            if (document.querySelectorAll('.employeeStoreCheckbox:checked').length > 0 && errorDiv) {
                errorDiv.classList.add('hidden');
            }
        });
    });

    var actions = document.getElementById('employee-create-actions');
    var savebar = document.getElementById('employee-create-savebar');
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
});
</script>
@endpush
@endsection
