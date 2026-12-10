<?php

namespace App\Portal;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Archivar una ficha no debe apagar una cuenta que sigue autorizada
 * en otra tienda o empresa. La cuenta exclusiva de esa ficha sí se desactiva.
 */
class LinkedAccountGuard
{
    public function archive(Employee $employee): string
    {
        $user = $this->linkedUser($employee);
        if (! $user) {
            return 'none';
        }

        if ($this->retainsAdministrativeAccess($employee, $user) || $this->keepsEmployeeInAnotherCompany($employee, $user)) {
            return 'kept';
        }

        $user->is_active = false;
        $user->save();

        return 'deactivated';
    }

    /**
     * El borrado definitivo no elimina usuarios.
     * Desactiva solo la cuenta que no conserva otra autorización.
     */
    public function sealExclusiveAccount(Employee $employee): string
    {
        $user = $this->linkedUser($employee);
        if (! $user) {
            return 'none';
        }

        if ($this->retainsAdministrativeAccess($employee, $user) || $this->keepsEmployeeInAnotherCompany($employee, $user)) {
            return 'kept';
        }

        if ($user->is_active) {
            $user->is_active = false;
            $user->save();
        }

        return 'deactivated';
    }

    public function restore(Employee $employee): void
    {
        $user = $this->linkedUser($employee);
        if (! $user || $this->retainsAdministrativeAccess($employee, $user)) {
            return;
        }

        $user->is_active = true;
        $user->save();
    }

    public function retainsAdministrativeAccess(Employee $employee, User $user): bool
    {
        $roleKey = $user->role?->key;
        if ($roleKey === null || $roleKey === 'portal_employee') {
            return false;
        }

        if ($roleKey === 'super_admin' || $roleKey === 'admin') {
            return true;
        }

        $employeeCompany = (int) $employee->company_id;
        $companyIds = DB::table('company_user')
            ->where('user_id', $user->id)
            ->pluck('company_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        if ($user->company_id) {
            $companyIds[] = (int) $user->company_id;
        }
        foreach (array_unique($companyIds) as $companyId) {
            if ($companyId !== $employeeCompany) {
                return true;
            }
        }

        $adminInCompany = DB::table('company_user')
            ->join('roles', 'roles.id', '=', 'company_user.role_id')
            ->where('company_user.user_id', $user->id)
            ->where('company_user.company_id', $employeeCompany)
            ->where('roles.key', 'admin')
            ->whereNull('roles.deleted_at')
            ->exists();
        if ($adminInCompany) {
            return true;
        }

        $employeeStoreIds = DB::table('employee_store')
            ->where('employee_id', $employee->id)
            ->pluck('store_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $storeIds = DB::table('company_user')
            ->where('user_id', $user->id)
            ->whereNotNull('store_id')
            ->pluck('store_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        if (Schema::hasTable('user_store')) {
            $storeIds = array_merge(
                $storeIds,
                DB::table('user_store')->where('user_id', $user->id)->pluck('store_id')->map(fn ($id) => (int) $id)->all()
            );
        }
        if ($user->store_id) {
            $storeIds[] = (int) $user->store_id;
        }

        return array_diff(array_unique($storeIds), $employeeStoreIds) !== [];
    }

    /**
     * Otra empresa conserva una ficha activa con esta cuenta. Archivar aquí no la desactiva allí.
     */
    private function keepsEmployeeInAnotherCompany(Employee $employee, User $user): bool
    {
        return DB::table('employees')
            ->where('user_id', $user->id)
            ->where('id', '!=', $employee->id)
            ->where('company_id', '!=', $employee->company_id)
            ->whereNull('deleted_at')
            ->exists();
    }

    private function linkedUser(Employee $employee): ?User
    {
        if (! $employee->user_id) {
            return null;
        }

        return User::query()->with('role')->find($employee->user_id);
    }
}
