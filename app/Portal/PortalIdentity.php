<?php

namespace App\Portal;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Scopes\BelongsToCompanyScope;
use App\Models\Store;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Resuelve la ficha vinculada a la cuenta. Nunca usa un employee_id enviado por el navegador.
 * El rol no abre el portal: sirve la misma cuenta de Fintrax si existe una sola ficha autorizada.
 *
 * Historial de establecimientos: employee_store solo guarda la asignación actual.
 * Al quitar un establecimiento se borra la fila; no hay fecha de baja ni historial
 * de asignaciones. No se inventa un permiso para reconstruir ese vínculo.
 * Los turnos publicados conservan employee_id, store_id y company de la propia ficha.
 * Esa será la fuente de «Mis turnos» en la fase de horarios, también de tiendas
 * donde ya no está asignada. «Turnos del equipo» seguirá limitado a employee_store actual.
 */
class PortalIdentity
{
    public function resolve(User $user): Employee
    {
        $employees = Employee::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->orderBy('id')
            ->get();

        if ($employees->count() !== 1) {
            throw new PortalIdentityException(
                $employees->isEmpty()
                    ? 'Esta cuenta no está vinculada a una ficha de empleada.'
                    : 'Esta cuenta no puede usarse porque está vinculada a más de una ficha.'
            );
        }

        /** @var Employee $employee */
        $employee = $employees->first();

        if ($employee->trashed()) {
            throw new PortalIdentityException('Esta ficha ya no está activa.');
        }

        if (! $this->companyIsAuthorized($user, $employee)) {
            throw new PortalIdentityException('Esta cuenta no corresponde a la empresa de la ficha.');
        }

        if ($this->employmentHasEnded($employee)) {
            throw new PortalIdentityException('El acceso al portal ha finalizado.');
        }

        return $employee;
    }

    /**
     * Establecimientos asignados ahora mismo. No incluye tiendas anteriores.
     *
     * @return array<int, int>
     */
    public function currentStoreIds(Employee $employee): array
    {
        return $this->currentStores($employee)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Establecimientos actuales de la ficha. No usa la empresa activa del backoffice.
     *
     * @return Collection<int, Store>
     */
    public function currentStores(Employee $employee): Collection
    {
        return $employee->stores()
            ->withoutGlobalScope(BelongsToCompanyScope::class)
            ->where('stores.company_id', $employee->company_id)
            ->orderBy('stores.name')
            ->get();
    }

    public function companyName(Employee $employee): ?string
    {
        $name = Company::withoutGlobalScopes()
            ->whereKey($employee->company_id)
            ->value('name');

        return is_string($name) ? $name : null;
    }

    /**
     * La ficha solo es visible si la cuenta ya puede acceder a esa empresa.
     * No concede acceso a otra empresa por tener el portal abierto.
     */
    private function companyIsAuthorized(User $user, Employee $employee): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        $companyId = (int) $employee->company_id;
        if ((int) $user->company_id === $companyId) {
            return true;
        }

        return in_array($companyId, $user->getCompanyAccessCompanyIds(), true);
    }

    private function employmentHasEnded(Employee $employee): bool
    {
        if ($employee->end_date === null) {
            return false;
        }

        $today = CarbonImmutable::now('Europe/Madrid')->startOfDay();

        return CarbonImmutable::parse($employee->end_date->toDateString(), 'Europe/Madrid')->lt($today);
    }
}
