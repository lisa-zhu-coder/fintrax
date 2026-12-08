<?php

namespace App\Support;

use App\Models\Company;
use Illuminate\Support\Collection;

class SettingsNavigation
{
    public static function company(): ?Company
    {
        $companyId = session('company_id');

        return $companyId
            ? Company::withoutGlobalScopes()->find($companyId)
            : null;
    }

    /**
     * @return array<string, array{label: string, module: ?string, hub_only?: bool}>
     */
    public static function groupMeta(): array
    {
        return [
            'dashboard' => ['label' => 'Ajuste dashboard', 'module' => null, 'hub_only' => true],
            'finance' => ['label' => 'Ajuste finanzas', 'module' => null],
            'invoices' => ['label' => 'Ajuste facturas', 'module' => null, 'hub_only' => true],
            'ai' => ['label' => 'Conexión IA', 'module' => null],
            'orders' => ['label' => 'Ajuste pedidos', 'module' => null],
            'inventory' => ['label' => 'Ajuste inventarios', 'module' => null],
            'hr' => ['label' => 'Ajuste RR.HH.', 'module' => null],
            'clients' => ['label' => 'Ajuste clientes', 'module' => 'clients', 'hub_only' => true],
        ];
    }

    /**
     * @return array<string, list<array{route: string, routes: list<string>, label: string, permission: ?string}>>
     */
    public static function tabDefinitions(): array
    {
        return [
            'finance' => [
                [
                    'route' => 'store-cash-reductions.index',
                    'routes' => ['store-cash-reductions.*'],
                    'label' => 'Reducción de efectivo por tienda',
                    'permission' => 'settings.cash_reduction.view',
                ],
                [
                    'route' => 'objectives-settings.index',
                    'routes' => ['objectives-settings.*'],
                    'label' => 'Objetivos de ventas',
                    'permission' => 'settings.objectives.view',
                ],
                [
                    'route' => 'daily-close-settings.index',
                    'routes' => ['daily-close-settings.*'],
                    'label' => 'Cierre de caja',
                    'permission' => 'settings.daily_close.view',
                ],
                [
                    'route' => 'expense-categories-settings.index',
                    'routes' => ['expense-categories-settings.*'],
                    'label' => 'Categorías de gastos',
                    'permission' => 'settings.expense_categories.view',
                ],
                [
                    'route' => 'loan-types-settings.index',
                    'routes' => ['loan-types-settings.*'],
                    'label' => 'Tipos de préstamo',
                    'permission' => 'settings.loan_types.manage',
                ],
            ],
            'inventory' => [
                [
                    'route' => 'product-settings.index',
                    'routes' => ['product-settings.*'],
                    'label' => 'Productos',
                    'permission' => 'settings.products.view',
                ],
            ],
            'hr' => [
                [
                    'key' => 'time-control',
                    'category' => 'schedules',
                    'route' => 'settings.workforce.time-control',
                    'routes' => ['settings.workforce.time-control*'],
                    'label' => 'Control horario',
                    'permission' => 'settings.workforce_time_control.view',
                ],
                [
                    'key' => 'store-operating-hours',
                    'category' => 'schedules',
                    'route' => 'settings.workforce.store-operating-hours',
                    'routes' => ['settings.workforce.store-operating-hours*'],
                    'label' => 'Horario y día operativo',
                    'permission' => 'settings.workforce_time_control.view',
                ],
                [
                    'key' => 'schedule-roles',
                    'category' => 'schedules',
                    'route' => 'workforce.schedule-roles.index',
                    'routes' => ['workforce.schedule-roles.*'],
                    'label' => 'Puestos de planificación',
                    'permission' => 'settings.workforce_schedule_roles.manage',
                ],
                [
                    'key' => 'devices',
                    'category' => 'schedules',
                    'route' => 'workforce.admin.devices',
                    'routes' => ['workforce.admin.devices*', 'workforce.devices.*'],
                    'label' => 'Tablets',
                    'permission' => 'hr.workforce_devices.manage',
                ],
                [
                    'key' => 'labor-policies',
                    'category' => 'policy',
                    'route' => 'settings.workforce.labor-policies',
                    'routes' => ['settings.workforce.labor-policies*'],
                    'label' => 'Políticas laborales',
                    'permission' => 'settings.workforce_labor_policies.view',
                ],
                [
                    'key' => 'contract-profiles',
                    'category' => 'policy',
                    'route' => 'settings.workforce.contract-profiles',
                    'routes' => ['settings.workforce.contract-profiles*'],
                    'label' => 'Perfiles contractuales',
                    'permission' => 'settings.workforce_contract_profiles.view',
                ],
                [
                    'key' => 'absence-types',
                    'category' => 'policy',
                    'route' => 'settings.workforce.absence-types',
                    'routes' => ['settings.workforce.absence-types*'],
                    'label' => 'Tipos de ausencia',
                    'permission' => 'settings.workforce_absence_types.view',
                ],
                [
                    'key' => 'overtime',
                    'category' => 'policy',
                    'route' => 'overtime-settings.index',
                    'routes' => ['overtime-settings.*', 'overtime-types.*'],
                    'label' => 'Ajustes de horas extras',
                    'permission' => 'settings.overtime.view',
                ],
                [
                    'key' => 'job-positions',
                    'category' => 'staff',
                    'route' => 'job-positions-settings.index',
                    'routes' => ['job-positions-settings.*'],
                    'label' => 'Puestos de empleado',
                    'permission' => 'settings.job_positions.manage',
                ],
                [
                    'key' => 'email-templates',
                    'category' => 'comms',
                    'route' => 'email-templates-settings.index',
                    'routes' => ['email-templates-settings.*'],
                    'label' => 'Plantillas de email RR. HH.',
                    'permission' => 'settings.payroll_templates.manage',
                ],
            ],
            'ai' => [
                [
                    'route' => 'settings.ai-connection.edit',
                    'routes' => ['settings.ai-connection.*'],
                    'label' => 'Proveedor y modelo',
                    'permission' => null,
                ],
            ],
            'orders' => [
                [
                    'route' => 'order-table-settings.index',
                    'routes' => ['order-table-settings.*'],
                    'label' => 'Columnas de tablas',
                    'permission' => 'orders.main.edit',
                ],
            ],
        ];
    }

    public static function isModuleEnabled(?string $module): bool
    {
        if ($module === null) {
            return true;
        }

        $company = self::company();
        if ($company === null) {
            return false;
        }

        return match ($module) {
            'clients' => (bool) $company->clients_module_enabled,
            'rings' => (bool) $company->rings_inventory_enabled,
            default => true,
        };
    }

    public static function userCanAccess(string|array|null $permission): bool
    {
        $user = auth()->user();
        if ($user === null) {
            return false;
        }

        if ($permission === null) {
            return $user->isSuperAdmin();
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        $keys = is_array($permission) ? $permission : [$permission];

        return $user->hasAnyPermission($keys);
    }

    /**
     * Categorías de Ajustes RR. HH. (primera fila de navegación).
     *
     * @return array<string, array{label: string}>
     */
    public static function hrCategoryMeta(): array
    {
        return [
            'schedules' => ['label' => 'Horarios y fichajes'],
            'policy' => ['label' => 'Normativa y contratos'],
            'staff' => ['label' => 'Personal'],
            'comms' => ['label' => 'Comunicaciones'],
        ];
    }

    /** @return Collection<int, array{href: string, label: string, active: bool, key?: string, category?: string}> */
    public static function tabsFor(string $group): Collection
    {
        $meta = self::groupMeta()[$group] ?? null;
        if ($meta === null || ! self::isModuleEnabled($meta['module'] ?? null)) {
            return collect();
        }

        return self::accessibleTabsFor($group);
    }

    /**
     * Navegación RR. HH. en dos niveles: categorías + subpestañas permitidas.
     *
     * @return array{
     *     categories: list<array{key: string, label: string, href: string, active: bool}>,
     *     subtabs: list<array{href: string, label: string, active: bool, key?: string}>,
     *     active_category: ?string
     * }
     */
    public static function hrNavigation(): array
    {
        $tabs = self::accessibleTabsFor('hr');
        $activeCategory = null;
        foreach ($tabs as $tab) {
            if (! empty($tab['active'])) {
                $activeCategory = $tab['category'] ?? null;
                break;
            }
        }

        // Si no hay ruta activa (hub), usar la primera categoría con tabs.
        if ($activeCategory === null && $tabs->isNotEmpty()) {
            $activeCategory = $tabs->first()['category'] ?? null;
        }

        $categories = [];
        foreach (self::hrCategoryMeta() as $key => $meta) {
            $categoryTabs = $tabs->where('category', $key)->values();
            if ($categoryTabs->isEmpty()) {
                continue;
            }
            $categories[] = [
                'key' => $key,
                'label' => $meta['label'],
                'href' => $categoryTabs->first()['href'],
                'active' => $activeCategory === $key,
            ];
        }

        $subtabs = $activeCategory
            ? $tabs->where('category', $activeCategory)->values()->all()
            : [];

        return [
            'categories' => $categories,
            'subtabs' => $subtabs,
            'active_category' => $activeCategory,
        ];
    }

    /** @return Collection<int, array{href: string, label: string, active: bool, key?: string, category?: string}> */
    private static function accessibleTabsFor(string $group): Collection
    {
        $definitions = self::tabDefinitions()[$group] ?? [];

        return collect($definitions)
            ->filter(fn (array $tab) => self::userCanAccess($tab['permission']))
            ->map(function (array $tab) {
                $active = collect($tab['routes'])->contains(fn (string $pattern) => request()->routeIs($pattern));

                return [
                    'href' => route($tab['route']),
                    'label' => $tab['label'],
                    'active' => $active,
                    'key' => $tab['key'] ?? null,
                    'category' => $tab['category'] ?? null,
                ];
            })
            ->values();
    }

    public static function isGroupVisible(string $group): bool
    {
        $meta = self::groupMeta()[$group] ?? null;
        if ($meta === null) {
            return false;
        }

        if (! self::isModuleEnabled($meta['module'] ?? null)) {
            return false;
        }

        if (! empty($meta['hub_only'])) {
            return self::userHasAnySettingsAccess();
        }

        return self::accessibleTabsFor($group)->isNotEmpty();
    }

    public static function groupHref(string $group): ?string
    {
        if (! self::isGroupVisible($group)) {
            return null;
        }

        $tabs = self::accessibleTabsFor($group);
        if ($tabs->isNotEmpty()) {
            return $tabs->first()['href'];
        }

        return route('settings-hub.show', ['group' => $group]);
    }

    public static function isGroupActive(string $group): bool
    {
        if (request()->routeIs('settings-hub.show') && request()->route('group') === $group) {
            return true;
        }

        $definitions = self::tabDefinitions()[$group] ?? [];
        foreach ($definitions as $tab) {
            foreach ($tab['routes'] as $pattern) {
                if (request()->routeIs($pattern)) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function currentGroup(): ?string
    {
        foreach (array_keys(self::groupMeta()) as $group) {
            if (self::isGroupActive($group)) {
                return $group;
            }
        }

        if (request()->routeIs('module-settings.*')) {
            return 'modules';
        }

        return null;
    }

    /** @return Collection<int, array{key: string, label: string, href: string}> */
    public static function sidebarGroups(): Collection
    {
        return collect(self::groupMeta())
            ->map(fn (array $meta, string $key) => [
                'key' => $key,
                'label' => $meta['label'],
                'href' => self::groupHref($key),
            ])
            ->filter(fn (array $item) => $item['href'] !== null)
            ->values();
    }

    public static function userHasAnySettingsAccess(): bool
    {
        $user = auth()->user();
        if ($user === null) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        $permissions = [
            'settings.cash_reduction.view',
            'settings.objectives.view',
            'settings.overtime.view',
            'settings.products.view',
            'settings.daily_close.view',
            'settings.expense_categories.view',
            'settings.loan_types.manage',
            'settings.job_positions.manage',
            'settings.payroll_templates.manage',
            'settings.workforce_time_control.view',
            'settings.workforce_labor_policies.view',
            'settings.workforce_contract_profiles.view',
            'settings.workforce_absence_types.view',
            'settings.workforce_schedule_roles.manage',
            'hr.workforce_devices.manage',
        ];

        return $user->hasAnyPermission($permissions);
    }

    public static function showSettingsMenu(): bool
    {
        return self::userHasAnySettingsAccess() || auth()->user()?->isSuperAdmin();
    }
}
