@php
    $canManagePortal = auth()->user()->hasAnyPermission(['hr.employees.edit', 'hr.employees.configure', 'hr.employees.create']);
    $linked = $employee->user;
    $linkedIsPortal = $linked && $linked->role && $linked->role->key === 'portal_employee';
    $portalActive = $linkedIsPortal && $linked->portalAccessIsActive();
    $proposedUsername = $canManagePortal
        ? app(\App\Portal\PortalAccessService::class)->proposedUsername($employee)
        : null;
    $inviteEmail = is_string($employee->email) ? trim($employee->email) : '';
    $canInvite = $canManagePortal && ! $employee->trashed() && (! $linked || ($linkedIsPortal && ! $portalActive));
    if ($employee->trashed()) {
        $accountStatus = 'Desactivado';
    } elseif ($linkedIsPortal && ! $portalActive) {
        $accountStatus = 'Invitación pendiente';
    } elseif ($linked && ! $linked->is_active) {
        $accountStatus = 'Inactiva';
    } elseif ($linked) {
        $accountStatus = 'Activa';
    } else {
        $accountStatus = 'Sin cuenta';
    }
@endphp
@if($linked || $canManagePortal)
    <section>
        <div class="ef-section-row">
            <h2 class="ef-title">Cuenta de usuario</h2>
            @if($canInvite)
            <button type="button" id="openPortalInvite" class="ef-btn-primary shrink-0">
                {{ $linkedIsPortal ? 'Reenviar invitación' : 'Dar acceso al portal' }}
            </button>
            @endif
        </div>
        @if($canManagePortal && session('status'))
            <p class="mt-2 text-sm text-emerald-700 dark:text-emerald-300">{{ session('status') }}</p>
        @endif
        @if($canManagePortal && $errors->has('portal'))
            <p class="mt-2 text-sm text-rose-700 dark:text-rose-300">{{ $errors->first('portal') }}</p>
        @endif
        @if($linked)
        <dl class="ef-fields ef-fields-3">
            <div>
                <dt class="text-[11px] font-medium text-slate-500 dark:text-slate-400">Nombre de usuario</dt>
                <dd class="mt-0.5 text-sm text-slate-900 dark:text-slate-100">{{ $linked->username }}</dd>
            </div>
            <div>
                <dt class="text-[11px] font-medium text-slate-500 dark:text-slate-400">Rol</dt>
                <dd class="mt-0.5 text-sm text-slate-900 dark:text-slate-100">{{ $linked->role->name ?? 'Sin dato' }}</dd>
            </div>
            <div>
                <dt class="text-[11px] font-medium text-slate-500 dark:text-slate-400">Estado</dt>
                <dd class="mt-0.5 text-sm text-slate-900 dark:text-slate-100">{{ $accountStatus }}</dd>
            </div>
        </dl>
        @else
        <p class="mt-2 text-sm text-slate-400 dark:text-slate-500">Sin cuenta</p>
        @endif
    </section>

    @if($canInvite)
        <div id="portalInviteModal" class="fixed inset-0 z-50 hidden" aria-hidden="true">
            <div class="fixed inset-0 bg-slate-900/50" id="portalInviteBackdrop"></div>
            <div class="fixed left-1/2 top-1/2 z-50 w-[min(28rem,calc(100vw-2rem))] -translate-x-1/2 -translate-y-1/2 rounded-2xl bg-white p-5 shadow-xl ring-1 ring-slate-200 dark:bg-slate-800 dark:ring-slate-700" role="dialog" aria-modal="true" aria-labelledby="portalInviteTitle">
                <h3 id="portalInviteTitle" class="text-base font-semibold text-[#224D5F] dark:text-slate-100">Acceso de Workforce</h3>
                <p class="mt-2 text-sm text-slate-600 dark:text-slate-300">Se usa la información guardada en la ficha. El rol será el de portal y el empleado elegirá su contraseña.</p>
                <dl class="mt-4 space-y-3 text-sm">
                    <div>
                        <dt class="text-xs font-semibold text-slate-500">Usuario</dt>
                        <dd class="mt-1 text-slate-900 dark:text-slate-100">{{ $proposedUsername ?: 'Completa nombre y apellidos' }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs font-semibold text-slate-500">Correo</dt>
                        <dd class="mt-1 text-slate-900 dark:text-slate-100">{{ $inviteEmail !== '' ? $inviteEmail : 'Completa el correo en Información personal' }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs font-semibold text-slate-500">Rol</dt>
                        <dd class="mt-1 text-slate-900 dark:text-slate-100">Empleado del portal</dd>
                    </div>
                </dl>
                <form method="POST" action="{{ route('employees.portal-access.store', $employee) }}" data-employee-tab="acceso" class="mt-5 flex justify-end gap-2">
                    @csrf
                    <button type="button" id="closePortalInvite" class="rounded-xl border border-slate-300 bg-white px-3 py-1.5 text-sm font-semibold text-slate-700 hover:bg-slate-50 dark:border-slate-600 dark:bg-slate-800 dark:text-slate-200 dark:hover:bg-slate-700">Cancelar</button>
                    <button type="submit" class="rounded-xl bg-[#25AD9F] px-3 py-1.5 text-sm font-semibold text-white hover:bg-[#1F8F84]" @disabled($proposedUsername === null || $inviteEmail === '')>
                        {{ $linkedIsPortal ? 'Reenviar invitación' : 'Enviar invitación' }}
                    </button>
                </form>
            </div>
        </div>
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                const modal = document.getElementById('portalInviteModal');
                const open = document.getElementById('openPortalInvite');
                const close = document.getElementById('closePortalInvite');
                const backdrop = document.getElementById('portalInviteBackdrop');
                if (open) open.addEventListener('click', function () { modal.classList.remove('hidden'); });
                if (close) close.addEventListener('click', function () { modal.classList.add('hidden'); });
                if (backdrop) backdrop.addEventListener('click', function () { modal.classList.add('hidden'); });
            });
        </script>
    @endif
@endif
