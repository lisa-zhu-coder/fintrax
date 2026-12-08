<?php

namespace App\EmployeeChanges;

use App\Models\CompanyUser;
use App\Models\Employee;
use App\Models\Store;
use App\Models\User;
use App\Portal\PortalIdentity;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lee la clave exacta del rol. No usa el atajo de admin ni el permiso genérico de editar.
 */
final class EmployeeChangeAuthorizer
{
    public function __construct(
        private readonly EmployeeChangeFields $fields,
        private readonly PortalIdentity $identity,
    ) {}

    public function canReview(User $actor, Employee $employee, string $field): bool
    {
        if ($this->isSelf($actor, $employee) || ! $this->isActiveReviewer($actor)) {
            return false;
        }

        return $this->covers(
            $actor,
            $employee,
            $this->fields->reviewPermission($field),
            $this->fields->companyPermission($field),
        );
    }

    public function canViewBank(User $actor, Employee $employee): bool
    {
        if ($this->isSelf($actor, $employee)) {
            return true;
        }

        return $this->covers($actor, $employee, EmployeeChangePermissions::BANK_VIEW, EmployeeChangePermissions::BANK_SCOPE);
    }

    public function canEditBank(User $actor, Employee $employee): bool
    {
        if ($this->isSelf($actor, $employee)) {
            return false;
        }

        return $this->covers($actor, $employee, EmployeeChangePermissions::BANK_EDIT, EmployeeChangePermissions::BANK_SCOPE);
    }

    /**
     * Lectura en la ficha de oficina. El propio empleado no la abre por aquí:
     * su IBAN sigue en Workforce Móvil.
     */
    public function canViewEmployeeIban(User $actor, Employee $employee): bool
    {
        if ($this->isSelf($actor, $employee)) {
            return false;
        }

        return $this->covers($actor, $employee, EmployeeChangePermissions::BANK_VIEW, EmployeeChangePermissions::BANK_SCOPE);
    }

    public function canOfferIbanOnCreate(User $actor, int $companyId): bool
    {
        if (! $this->canUseBankKey($actor, $companyId, EmployeeChangePermissions::BANK_EDIT)) {
            return false;
        }
        if ($this->allows($actor, EmployeeChangePermissions::BANK_SCOPE, $companyId)) {
            return true;
        }

        return $this->storeIds($actor) !== [];
    }

    /**
     * @param  list<int|string>  $storeIds
     */
    public function canSetIbanOnCreate(User $actor, int $companyId, array $storeIds): bool
    {
        if (! $this->canUseBankKey($actor, $companyId, EmployeeChangePermissions::BANK_EDIT)) {
            return false;
        }
        $stores = $this->companyStoreIds($companyId, $storeIds);
        $requested = array_values(array_unique(array_filter(array_map('intval', $storeIds), fn (int $id) => $id > 0)));
        if ($stores === [] || count($stores) !== count($requested)) {
            return false;
        }
        if ($this->allows($actor, EmployeeChangePermissions::BANK_SCOPE, $companyId)) {
            return true;
        }

        $allowed = $this->storeIds($actor);

        return $allowed !== [] && array_diff($stores, $allowed) === [];
    }

    public function canAccessInbox(User $actor, int $companyId): bool
    {
        if ($companyId <= 0 || ! $this->isActiveReviewer($actor) || ! $this->inCompany($actor, $companyId)) {
            return false;
        }

        foreach ([
            EmployeeChangePermissions::PERSONAL_REVIEW,
            EmployeeChangePermissions::BANK_REVIEW,
            EmployeeChangePermissions::UNIFORM_REVIEW,
        ] as $permission) {
            if ($this->allows($actor, $permission, $companyId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return Collection<int, User>
     */
    public function reviewers(Employee $employee, string $field): Collection
    {
        $companyId = (int) $employee->company_id;
        $ids = User::query()
            ->where('is_active', true)
            ->where(function ($query) use ($companyId) {
                $query->where('company_id', $companyId);
                if (Schema::hasTable('company_user')) {
                    $query->orWhereIn('id', function ($inner) use ($companyId) {
                        $inner->select('user_id')->from('company_user')->where('company_id', $companyId);
                    });
                }
            })
            ->pluck('id');

        return User::query()
            ->with('role')
            ->whereIn('id', $ids)
            ->get()
            ->filter(fn (User $user) => $this->canReview($user, $employee, $field))
            ->values();
    }

    /**
     * @return list<int>
     */
    public function reviewStoreIds(User $actor, int $companyId): array
    {
        if (! $this->canAccessInbox($actor, $companyId) || ! Schema::hasTable('stores')) {
            return [];
        }
        $companyWide = false;
        foreach ([
            EmployeeChangePermissions::PERSONAL_COMPANY,
            EmployeeChangePermissions::BANK_COMPANY,
            EmployeeChangePermissions::UNIFORM_COMPANY,
        ] as $permission) {
            if ($this->allows($actor, $permission, $companyId)) {
                $companyWide = true;
                break;
            }
        }
        if (! $companyWide) {
            return $this->storeIds($actor);
        }
        $query = Store::withoutGlobalScopes()->where('company_id', $companyId);
        if (Schema::hasColumn('stores', 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        return $query->orderBy('name')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function inCompany(User $actor, int $companyId): bool
    {
        if ($actor->isSuperAdmin() || (int) $actor->company_id === $companyId) {
            return true;
        }

        return in_array($companyId, $actor->getCompanyAccessCompanyIds(), true);
    }

    private function covers(User $actor, Employee $employee, string $action, string $companyScope): bool
    {
        $companyId = (int) $employee->company_id;
        if (! $this->inCompany($actor, $companyId) || ! $this->allows($actor, $action, $companyId)) {
            return false;
        }
        if ($this->allows($actor, $companyScope, $companyId)) {
            return true;
        }

        $allowed = $this->storeIds($actor);
        if ($allowed === []) {
            return false;
        }

        return array_intersect($allowed, $this->identity->currentStoreIds($employee)) !== [];
    }

    private function allows(User $actor, string $permission, int $companyId): bool
    {
        $permissions = $this->permissions($actor, $companyId);

        return ($permissions[$permission] ?? false) === true;
    }

    /**
     * @return array<string, mixed>
     */
    private function permissions(User $actor, int $companyId): array
    {
        $role = $actor->role;
        if ($role !== null && ! $actor->isSuperAdmin() && Schema::hasTable('company_user')) {
            $pivot = CompanyUser::query()
                ->where('user_id', $actor->id)
                ->where('company_id', $companyId)
                ->first();
            if ($pivot?->role !== null) {
                $role = $pivot->role;
            }
        }
        if ($role === null || $role->key === 'portal_employee') {
            return [];
        }
        if (Schema::hasTable('company_role_permissions')) {
            return $role->getEffectivePermissions($companyId);
        }

        return $role->permissions ?? [];
    }

    /**
     * @return list<int>
     */
    private function storeIds(User $actor): array
    {
        if (! Schema::hasTable('user_store')) {
            return $actor->store_id ? [(int) $actor->store_id] : [];
        }
        $ids = DB::table('user_store')
            ->where('user_id', $actor->id)
            ->pluck('store_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        if ($ids === [] && $actor->store_id) {
            return [(int) $actor->store_id];
        }

        return $ids;
    }

    private function canUseBankKey(User $actor, int $companyId, string $permission): bool
    {
        return $companyId > 0
            && $this->isActiveReviewer($actor)
            && $this->inCompany($actor, $companyId)
            && $this->allows($actor, $permission, $companyId);
    }

    /**
     * @param  list<int|string>  $storeIds
     * @return list<int>
     */
    private function companyStoreIds(int $companyId, array $storeIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $storeIds), fn (int $id) => $id > 0)));
        if ($ids === [] || ! Schema::hasTable('stores')) {
            return [];
        }
        $query = Store::withoutGlobalScopes()->where('company_id', $companyId)->whereIn('id', $ids);
        if (Schema::hasColumn('stores', 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        return $query->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function isSelf(User $actor, Employee $employee): bool
    {
        return $employee->user_id !== null && (int) $employee->user_id === (int) $actor->id;
    }

    private function isActiveReviewer(User $actor): bool
    {
        return (bool) $actor->is_active && ! $actor->isPortalEmployee();
    }
}
