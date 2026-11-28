<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Portal\PortalAccessService;
use Illuminate\Http\Request;

class PortalAccessAdminController extends Controller
{
    public function __construct(private PortalAccessService $access) {}

    public function store(Request $request, Employee $employee)
    {
        $actor = $request->user();
        if (! $actor->hasAnyPermission(['hr.employees.edit', 'hr.employees.configure', 'hr.employees.create'])) {
            abort(403);
        }

        $result = $this->access->activate($employee, $actor);

        $message = match ($result->channel) {
            'email' => 'Invitación enviada a '.$result->maskedEmail.'. El enlace caduca y solo puede usarse una vez.',
            'existing' => 'Esta ficha ya usa la cuenta '.$result->username.'. Puede entrar en el portal con su usuario y contraseña actuales.',
            default => 'Acceso temporal creado. Entrega el usuario y la contraseña a la empleada. Deberá cambiarla al entrar.',
        };

        $redirect = redirect()
            ->route('employees.show', $employee)
            ->with('status', $message);

        if ($result->channel === 'temporary') {
            $redirect->with('portal_temporary_access', [
                'username' => $result->username,
                'password' => $result->temporaryPassword,
            ]);
        }

        return $redirect;
    }
}
