<?php

namespace App\Support\Workforce;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * Navegación unificada de Control horario (validación / registros / incidencias / tablets).
 * No concede permisos: solo expone las pestañas que el usuario ya puede ver.
 */
final class TimeControlNav
{
    public const TAB_VALIDATION = 'validation';

    public const TAB_RECORDS = 'records';

    public const TAB_INCIDENTS = 'incidents';

    public const TAB_DEVICES = 'devices';

    /**
     * @return list<array{key: string, label: string, route: string, permission: string}>
     */
    public static function definitions(): array
    {
        return [
            self::TAB_VALIDATION => [
                'key' => self::TAB_VALIDATION,
                'label' => 'Validación',
                'menu_label' => 'Validación de jornadas',
                'route' => 'workforce.validations.index',
                'permission' => 'hr.workforce_validations.view',
            ],
            self::TAB_RECORDS => [
                'key' => self::TAB_RECORDS,
                'label' => 'Registros',
                'menu_label' => 'Registro de fichajes',
                'route' => 'workforce.workdays.index',
                'permission' => 'hr.workforce_punches.view',
            ],
            self::TAB_INCIDENTS => [
                'key' => self::TAB_INCIDENTS,
                'label' => 'Incidencias',
                'menu_label' => 'Incidencias y correcciones',
                'route' => 'workforce.corrections.index',
                'permission' => 'hr.workforce_punches.view',
            ],
            self::TAB_DEVICES => [
                'key' => self::TAB_DEVICES,
                'label' => 'Tablets',
                'menu_label' => 'Tablets',
                'route' => 'workforce.admin.devices',
                'permission' => 'hr.workforce_devices.manage',
            ],
        ];
    }

    /**
     * Pestañas principales (sin tablets).
     *
     * @return list<array{key: string, label: string, route: string, permission: string}>
     */
    public static function mainTabsFor(?User $user): array
    {
        if (! $user) {
            return [];
        }

        $tabs = [];
        foreach ([self::TAB_VALIDATION, self::TAB_RECORDS, self::TAB_INCIDENTS] as $key) {
            $def = self::definitions()[$key];
            if ($user->hasPermission($def['permission'])) {
                $tabs[] = $def;
            }
        }

        return $tabs;
    }

    public static function canAccessModule(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return $user->hasAnyPermission([
            'hr.workforce_validations.view',
            'hr.workforce_punches.view',
            'hr.workforce_devices.manage',
        ]);
    }

    public static function defaultTabKey(?User $user): ?string
    {
        $tabs = self::mainTabsFor($user);
        if ($tabs === []) {
            if ($user && $user->hasPermission('hr.workforce_devices.manage')) {
                return self::TAB_DEVICES;
            }

            return null;
        }

        foreach ($tabs as $tab) {
            if ($tab['key'] === self::TAB_VALIDATION) {
                return self::TAB_VALIDATION;
            }
        }

        return $tabs[0]['key'];
    }

    public static function activeTabFromRequest(Request $request): ?string
    {
        if ($request->routeIs('workforce.validations.*')) {
            return self::TAB_VALIDATION;
        }
        if ($request->routeIs('workforce.workdays.*')) {
            return self::TAB_RECORDS;
        }
        if ($request->routeIs('workforce.corrections.*')) {
            return self::TAB_INCIDENTS;
        }
        if ($request->routeIs('workforce.admin.devices*') || $request->routeIs('workforce.devices.*')) {
            return self::TAB_DEVICES;
        }
        if ($request->routeIs('workforce.time-control*')) {
            return self::defaultTabKey($request->user());
        }

        return null;
    }

    /**
     * Contexto compartido entre pestañas (filtros).
     *
     * @return array<string, mixed>
     */
    public static function sharedContext(Request $request, array $extra = []): array
    {
        $ctx = array_filter([
            'store_id' => $request->input('store_id', $extra['store_id'] ?? null),
            'employee_id' => $request->input('employee_id', $extra['employee_id'] ?? null),
            'week' => $request->input('week', $extra['week'] ?? null),
            'date_from' => $request->input('date_from', $extra['date_from'] ?? null),
            'date_to' => $request->input('date_to', $extra['date_to'] ?? null),
            'status' => $request->input('status', $extra['status'] ?? null),
        ], fn ($v) => $v !== null && $v !== '');

        return $ctx;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public static function urlForTab(string $tabKey, array $context = []): string
    {
        $def = self::definitions()[$tabKey] ?? null;
        if (! $def) {
            return route('workforce.time-control');
        }

        $params = match ($tabKey) {
            self::TAB_VALIDATION => array_filter([
                'store_id' => $context['store_id'] ?? null,
                'employee_id' => $context['employee_id'] ?? null,
                'week' => $context['week'] ?? $context['date_from'] ?? null,
                'status' => ($context['status'] ?? null) && in_array($context['status'], [
                    'proposed', 'pending_match', 'ambiguous', 'awaiting_corrections', 'reconciled', 'reopened',
                ], true) ? $context['status'] : null,
            ], fn ($v) => $v !== null && $v !== ''),
            self::TAB_RECORDS => array_filter([
                'store_id' => $context['store_id'] ?? null,
                'employee_id' => $context['employee_id'] ?? null,
                'date_from' => $context['date_from'] ?? $context['week'] ?? null,
                'date_to' => $context['date_to'] ?? null,
                'status' => ($context['status'] ?? null) && in_array($context['status'], [
                    'working', 'on_break', 'closed', 'incomplete',
                ], true) ? $context['status'] : null,
            ], fn ($v) => $v !== null && $v !== ''),
            self::TAB_INCIDENTS => array_filter([
                'store_id' => $context['store_id'] ?? null,
                'employee_id' => $context['employee_id'] ?? null,
                'date_from' => $context['date_from'] ?? $context['week'] ?? null,
                'date_to' => $context['date_to'] ?? null,
                'status' => ($context['status'] ?? null) && in_array($context['status'], [
                    'pending', 'approved', 'rejected',
                ], true) ? $context['status'] : null,
            ], fn ($v) => $v !== null && $v !== ''),
            default => [],
        };

        return route($def['route'], $params);
    }

    /**
     * URL de retorno a validación tras corrección.
     *
     * @param  array<string, mixed>  $params
     */
    public static function validationReturnUrl(array $params): string
    {
        return route('workforce.validations.index', array_filter([
            'store_id' => $params['store_id'] ?? null,
            'week' => $params['week'] ?? null,
            'employee_id' => $params['employee_id'] ?? null,
            'focus_workday' => $params['workday_id'] ?? $params['focus_workday'] ?? null,
        ], fn ($v) => $v !== null && $v !== ''));
    }

    /**
     * Extrae y valida el contexto de retorno desde request/sesión.
     *
     * @return array{return_to: string, store_id?: mixed, week?: mixed, employee_id?: mixed, workday_id?: mixed}|null
     */
    public static function parseReturnContext(Request $request): ?array
    {
        $returnTo = $request->input('return_to', session('time_control_return.return_to'));
        if ($returnTo !== 'validation') {
            return null;
        }

        $ctx = [
            'return_to' => 'validation',
            'store_id' => $request->input('return_store_id', session('time_control_return.store_id')),
            'week' => $request->input('return_week', session('time_control_return.week')),
            'employee_id' => $request->input('return_employee_id', session('time_control_return.employee_id')),
            'workday_id' => $request->input('return_workday_id', session('time_control_return.workday_id')),
        ];

        return array_filter($ctx, fn ($v) => $v !== null && $v !== '');
    }

    /**
     * @param  array<string, mixed>  $ctx
     */
    public static function rememberReturnContext(array $ctx): void
    {
        session(['time_control_return' => $ctx]);
    }

    public static function forgetReturnContext(): void
    {
        session()->forget('time_control_return');
    }
}
