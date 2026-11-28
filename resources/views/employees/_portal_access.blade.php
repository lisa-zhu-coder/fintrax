@php
    $canManagePortal = auth()->user()->hasAnyPermission(['hr.employees.edit', 'hr.employees.configure', 'hr.employees.create']);
    $linked = $employee->user;
    $linkedIsPortal = $linked && $linked->role && $linked->role->key === 'portal_employee';
@endphp
@if($canManagePortal)
    <section class="rounded-2xl bg-white p-6 shadow-soft ring-1 ring-slate-100">
        <h3 class="text-sm font-semibold text-slate-900">Portal móvil</h3>
        <p class="mt-1 text-sm text-slate-500">Usa la misma cuenta de Fintrax. El PIN de fichaje sigue siendo independiente.</p>
        @if(session('status'))
            <p class="mt-3 rounded-xl bg-emerald-50 px-3 py-2 text-sm text-emerald-800">{{ session('status') }}</p>
        @endif
        @if($errors->has('portal'))
            <p class="mt-3 rounded-xl bg-rose-50 px-3 py-2 text-sm text-rose-700">{{ $errors->first('portal') }}</p>
        @endif
        @if(session('portal_temporary_access'))
            <div class="mt-3 rounded-xl bg-amber-50 px-3 py-3 text-sm text-amber-950">
                <p class="font-semibold">Contraseña temporal, se muestra solo ahora</p>
                <p class="mt-2">Usuario: {{ session('portal_temporary_access.username') }}</p>
                <p>Contraseña: {{ session('portal_temporary_access.password') }}</p>
            </div>
        @endif
        <div class="mt-4 text-sm text-slate-700">
            @if($employee->trashed())
                La ficha está archivada. El acceso al portal queda desactivado.
            @elseif($linked && ! $linkedIsPortal)
                Cuenta compartida: {{ $linked->username }}. Entra en el portal con su usuario y contraseña actuales.
            @elseif($linkedIsPortal)
                Usuario del portal: {{ $linked->username }}
                @if($employee->email)
                    · Correo de invitación: {{ $employee->email }}
                @else
                    · Sin correo: se usa contraseña temporal.
                @endif
            @else
                Todavía no tiene acceso al portal.
            @endif
        </div>
        @if(! $employee->trashed() && (! $linked || $linkedIsPortal))
            <form method="POST" action="{{ route('employees.portal-access.store', $employee) }}" class="mt-4">
                @csrf
                <button type="submit" class="rounded-xl bg-brand-600 px-4 py-2 text-sm font-semibold text-white">
                    {{ $employee->email ? 'Enviar invitación por correo' : 'Generar contraseña temporal' }}
                </button>
            </form>
        @endif
    </section>
@endif
