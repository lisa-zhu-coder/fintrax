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
 * Resuelve la ficha del portal. Una cuenta puede tener una ficha por empresa.
 * Dos fichas en la misma empresa no se pueden usar. La cuenta de portal entra
 * por el vínculo de la ficha. El resto de roles solo ve empresas a las que la
 * cuenta ya tiene acceso. La ficha elegida vive en la sesión y se vuelve a
 * comprobar en cada petición: un company_id del navegador no selecciona datos.
 * Una ficha archivada o con la baja ya cumplida no se ofrece.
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
    public const SESSION_EMPLOYEE = 'portal_employee_id';

    public function resolve(User $user): Employee
    {
        $accessible = $this->accessible($user);
        $selectedId = (int) session(self::SESSION_EMPLOYEE, 0);
        if ($selectedId > 0) {
            $selected = $accessible->first(fn (Employee $employee) => (int) $employee->id === $selectedId);
            if ($selected instanceof Employee) {
                return $selected;
            }

            $this->forgetSelection($user);
        }

        if ($accessible->count() === 1) {
            return $accessible->first();
        }

        if ($accessible->count() > 1) {
            throw new PortalCompanyChoiceRequired();
        }

        throw new PortalIdentityException($this->unavailableMessage($user));
    }

    /**
     * Fichas que el portal puede mostrar. Como mucho una por empresa.
     *
     * @return Collection<int, Employee>
     */
    public function accessible(User $user): Collection
    {
        return $this->eligible($user)
            ->groupBy(fn (Employee $employee) => (int) $employee->company_id)
            ->filter(fn (Collection $group) => $group->count() === 1)
            ->map(fn (Collection $group) => $group->first())
            ->sortBy('id')
            ->values();
    }

    public function remember(User $user, Employee $employee): void
    {
        session([self::SESSION_EMPLOYEE => (int) $employee->id]);
        if ($user->isPortalEmployee()) {
            session(['company_id' => (int) $employee->company_id]);
        }
    }

    public function forgetSelection(User $user): void
    {
        session()->forget(self::SESSION_EMPLOYEE);
        if ($user->isPortalEmployee()) {
            session()->forget('company_id');
        }
    }

    public function unavailableMessage(User $user): string
    {
        $linked = Employee::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->orderBy('id')
            ->get();

        if ($linked->isEmpty()) {
            return 'Esta cuenta no está vinculada a una ficha de empleada.';
        }

        $active = $linked->reject(fn (Employee $employee) => $employee->trashed())->values();
        if ($active->isEmpty()) {
            return 'Esta ficha ya no está activa.';
        }

        $current = $active->reject(fn (Employee $employee) => $this->employmentHasEnded($employee))->values();
        if ($current->isEmpty()) {
            return 'El acceso al portal ha finalizado.';
        }

        $companies = $current
            ->filter(fn (Employee $employee) => $employee->company_id !== null)
            ->groupBy(fn (Employee $employee) => (int) $employee->company_id);

        if ($companies->contains(fn (Collection $group) => $group->count() > 1)) {
            return 'Esta cuenta no puede usarse porque tiene más de una ficha en la misma empresa.';
        }

        return 'Esta cuenta no corresponde a la empresa de la ficha.';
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
     * La ficha de portal autoriza su empresa. Un rol de backoffice no entra en una
     * empresa que su cuenta no tenga ya asignada.
     */
    private function companyIsAuthorized(User $user, Employee $employee): bool
    {
        if ($user->isSuperAdmin() || $user->isPortalEmployee()) {
            return true;
        }

        $companyId = (int) $employee->company_id;
        if ((int) $user->company_id === $companyId) {
            return true;
        }

        return in_array($companyId, $user->getCompanyAccessCompanyIds(), true);
    }

    /**
     * @return Collection<int, Employee>
     */
    private function eligible(User $user): Collection
    {
        return Employee::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->whereNotNull('company_id')
            ->orderBy('id')
            ->get()
            ->filter(fn (Employee $employee) => ! $employee->trashed()
                && ! $this->employmentHasEnded($employee)
                && $this->companyIsAuthorized($user, $employee))
            ->values();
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
