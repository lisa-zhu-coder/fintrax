@extends('layouts.app')

@section('title', 'Editar Rol')

@section('content')
<div class="space-y-6">
    <header class="rounded-2xl bg-white p-4 shadow-soft ring-1 ring-slate-100">
        <div class="flex items-center justify-between">
            <div>
                <h1 class="text-lg font-semibold">Editar Rol: {{ $role->name }}</h1>
                <p class="text-sm text-slate-500">Permisos por módulo y acción (modulo.submodulo.accion)</p>
                @if(session('company_id'))
                <p class="mt-1 text-xs text-amber-600">Los permisos se guardan solo para la empresa actual y no afectan a otras empresas.</p>
                @endif
            </div>
            <a href="{{ route('roles.index') }}" class="rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">
                Volver
            </a>
        </div>
    </header>

    <div class="rounded-2xl bg-white p-6 shadow-soft ring-1 ring-slate-100">
        <form method="POST" action="{{ route('roles.update', $role) }}" id="role-form" class="space-y-6">
            @csrf
            @method('PUT')

            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <label class="block">
                    <span class="text-xs font-semibold text-slate-700">Nombre</span>
                    <input type="text" name="name" value="{{ old('name', $role->name) }}" required class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm outline-none ring-brand-200 focus:ring-4"/>
                </label>
                <label class="block">
                    <span class="text-xs font-semibold text-slate-700">Descripción</span>
                    <input type="text" name="description" value="{{ old('description', $role->description) }}" class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm outline-none ring-brand-200 focus:ring-4"/>
                </label>
            </div>

            @php
                $currentPermissions = old('permissions', $effectivePermissions ?? $role->permissions ?? []);
            @endphp

            <div class="border-t border-slate-200 pt-6">
                <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-base font-semibold">Permisos por módulo</h2>
                    <div class="flex flex-wrap gap-2">
                        <button type="button" data-action="select-all" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-50">
                            Seleccionar todo
                        </button>
                        <button type="button" data-action="read-only" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-50">
                            Solo lectura
                        </button>
                        <button type="button" data-action="full-access" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-50">
                            Acceso completo
                        </button>
                    </div>
                </div>

                <div class="space-y-2">
                    @include('roles._permission_modules')
                </div>
            </div>
        </form>

            <div class="flex items-center justify-end gap-2 border-t border-slate-200 pt-4">
                @if(session('company_id'))
                <form method="POST" action="{{ route('roles.reset-permissions', $role) }}" class="inline" onsubmit="return confirm('¿Restaurar los permisos por defecto del rol? Se eliminará la personalización de esta empresa.');">
                    @csrf
                    <button type="submit" class="rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">
                        Restaurar valores por defecto
                    </button>
                </form>
                @endif
                <button type="submit" form="role-form" class="rounded-xl bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">
                    Guardar cambios
                </button>
            </div>
    </div>
</div>

<script>
(function() {
    const form = document.getElementById('role-form');
    if (!form) return;

    const allCbs = form.querySelectorAll('.perm-cb');
    const byModule = {};
    allCbs.forEach(cb => {
        const m = cb.dataset.module;
        if (!byModule[m]) byModule[m] = [];
        byModule[m].push(cb);
    });

    function setAll(checked) {
        allCbs.forEach(cb => { cb.checked = checked; });
    }

    function setReadOnly() {
        allCbs.forEach(cb => {
            cb.checked = cb.dataset.action === 'view';
        });
    }

    function setFullAccess() {
        allCbs.forEach(cb => { cb.checked = true; });
    }

    function setModule(moduleKey, set) {
        const cbs = byModule[moduleKey] || [];
        if (set === 'all') cbs.forEach(cb => { cb.checked = true; });
        else if (set === 'view') cbs.forEach(cb => { cb.checked = cb.dataset.action === 'view'; });
        else if (set === 'none') cbs.forEach(cb => { cb.checked = false; });
    }

    form.querySelectorAll('[data-action="select-all"]').forEach(btn => {
        btn.addEventListener('click', () => setAll(true));
    });
    form.querySelectorAll('[data-action="read-only"]').forEach(btn => {
        btn.addEventListener('click', setReadOnly);
    });
    form.querySelectorAll('[data-action="full-access"]').forEach(btn => {
        btn.addEventListener('click', setFullAccess);
    });

    form.querySelectorAll('.module-btn').forEach(btn => {
        btn.addEventListener('click', (e) => {
            e.preventDefault();
            setModule(btn.dataset.module, btn.dataset.set);
        });
    });
})();
</script>
@endsection
