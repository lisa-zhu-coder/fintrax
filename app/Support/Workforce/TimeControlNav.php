<?php

namespace App\Support\Workforce;

use App\Models\User;
use App\Workforce\ValidationStatus;
use Illuminate\Http\Request;

/**
 * Navegación unificada de Control horario (UX tipo Skello / Fintrax).
 * Tres pestañas principales: Jornada · Empleados · Historial.
 * Rutas legacy (Registros, Incidencias, Pendientes, Cálculo diario) se conservan.
 */
final class TimeControlNav
{
    /** Pantalla operativa diaria: Planificado / Fichado / Validado. */
    public const TAB_JORNADA = 'jornada';

    /** Vista semanal por empleado. */
    public const TAB_EMPLEADOS = 'empleados';

    /** Consulta histórica de validaciones y correcciones. */
    public const TAB_HISTORIAL = 'historial';

    /** @deprecated Alias → TAB_JORNADA */
    public const TAB_JORNADAS = self::TAB_JORNADA;

    /** @deprecated Alias → TAB_JORNADA */
    public const TAB_VALIDATION = self::TAB_JORNADA;

    /** @deprecated Integrado en Historial / bandeja secundaria */
    public const TAB_PENDIENTES = 'pendientes';

    /** @deprecated Vista secundaria */
    public const TAB_RECORDS = 'records';

    /** @deprecated Vista secundaria */
    public const TAB_INCIDENTS = 'incidents';

    /** @deprecated Resumen integrado en Jornada */
    public const TAB_DAILY_LABOR = 'daily_labor';

    /** @deprecated Tablets en Ajustes RR. HH. */
    public const TAB_DEVICES = 'devices';

    /**
     * @return array<string, array{key: string, label: string, route: string, permission: string, primary?: bool}>
     */
    public static function definitions(): array
    {
        return [
            self::TAB_JORNADA => [
                'key' => self::TAB_JORNADA,
                'label' => 'Jornada',
                'menu_label' => 'Jornada',
                'route' => 'workforce.validations.index',
                'permission' => 'hr.workforce_validations.view',
                'primary' => true,
            ],
            self::TAB_EMPLEADOS => [
                'key' => self::TAB_EMPLEADOS,
                'label' => 'Empleados',
                'menu_label' => 'Empleados',
                'route' => 'workforce.time-control.employees',
                'permission' => 'hr.workforce_validations.view',
                'primary' => true,
            ],
            self::TAB_HISTORIAL => [
                'key' => self::TAB_HISTORIAL,
                'label' => 'Historial',
                'menu_label' => 'Historial',
                'route' => 'workforce.time-control.history',
                'permission' => 'hr.workforce_punches.view',
                'primary' => true,
            ],
            // Secundarias (URL / enlaces; no tabs principales).
            self::TAB_PENDIENTES => [
                'key' => self::TAB_PENDIENTES,
                'label' => 'Pendientes de revisión',
                'menu_label' => 'Pendientes de revisión',
                'route' => 'workforce.time-control.pending',
                'permission' => 'hr.workforce_punches.view',
                'primary' => false,
            ],
            self::TAB_RECORDS => [
                'key' => self::TAB_RECORDS,
                'label' => 'Registros',
                'menu_label' => 'Registro de fichajes',
                'route' => 'workforce.workdays.index',
                'permission' => 'hr.workforce_punches.view',
                'primary' => false,
            ],
            self::TAB_INCIDENTS => [
                'key' => self::TAB_INCIDENTS,
                'label' => 'Incidencias',
                'menu_label' => 'Incidencias y correcciones',
                'route' => 'workforce.corrections.index',
                'permission' => 'hr.workforce_punches.view',
                'primary' => false,
            ],
            self::TAB_DAILY_LABOR => [
                'key' => self::TAB_DAILY_LABOR,
                'label' => 'Cálculo diario',
                'menu_label' => 'Cálculo diario de horas',
                'route' => 'workforce.daily-labor.index',
                'permission' => 'hr.workforce_validations.view',
                'primary' => false,
            ],
        ];
    }

    /**
     * @return list<array{key: string, label: string, route: string, permission: string}>
     */
    public static function mainTabsFor(?User $user): array
    {
        if (! $user) {
            return [];
        }

        $tabs = [];
        foreach ([self::TAB_JORNADA, self::TAB_EMPLEADOS, self::TAB_HISTORIAL] as $key) {
            $def = self::definitions()[$key];
            if ($user->hasPermission($def['permission'])) {
                $tabs[] = $def;
            }
        }

        // Solo punches.view → Historial; si también tiene validations, Empleados/Jornada ya están.
        // Si solo validations.view, Historial con permiso fallback.
        if ($user->hasPermission('hr.workforce_validations.view')
            && ! collect($tabs)->contains(fn ($t) => $t['key'] === self::TAB_HISTORIAL)
        ) {
            $hist = self::definitions()[self::TAB_HISTORIAL];
            $hist['permission'] = 'hr.workforce_validations.view';
            $tabs[] = $hist;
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
        ]);
    }

    public static function defaultTabKey(?User $user): ?string
    {
        $tabs = self::mainTabsFor($user);
        if ($tabs === []) {
            return null;
        }

        foreach ($tabs as $tab) {
            if ($tab['key'] === self::TAB_JORNADA) {
                return self::TAB_JORNADA;
            }
        }

        return $tabs[0]['key'];
    }

    public static function activeTabFromRequest(Request $request): ?string
    {
        if ($request->routeIs('workforce.validations.*')) {
            return self::TAB_JORNADA;
        }
        if ($request->routeIs('workforce.time-control.employees') || $request->routeIs('workforce.time-control.employees.*')) {
            return self::TAB_EMPLEADOS;
        }
        if ($request->routeIs('workforce.time-control.history') || $request->routeIs('workforce.time-control.history.*')) {
            return self::TAB_HISTORIAL;
        }
        if ($request->routeIs('workforce.time-control.pending') || $request->routeIs('workforce.corrections.*')) {
            return self::TAB_HISTORIAL;
        }
        if ($request->routeIs('workforce.workdays.*') || $request->routeIs('workforce.daily-labor.*')) {
            return self::TAB_JORNADA;
        }
        if ($request->routeIs('workforce.time-control') || $request->routeIs('workforce.time-control.export*')) {
            return self::defaultTabKey($request->user());
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public static function sharedContext(Request $request, array $extra = []): array
    {
        return array_filter([
            'store_id' => $request->input('store_id', $extra['store_id'] ?? null),
            'employee_id' => $request->input('employee_id', $extra['employee_id'] ?? null),
            'week' => $request->input('week', $extra['week'] ?? null),
            'day' => $request->input('day', $extra['day'] ?? null),
            'view' => $request->input('view', $extra['view'] ?? null),
            'date_from' => $request->input('date_from', $extra['date_from'] ?? null),
            'date_to' => $request->input('date_to', $extra['date_to'] ?? null),
            'status' => $request->input('status', $extra['status'] ?? null),
            'type' => $request->input('type', $extra['type'] ?? null),
        ], fn ($v) => $v !== null && $v !== '');
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public static function urlForTab(string $tabKey, array $context = []): string
    {
        // Alias legacy.
        if (in_array($tabKey, ['validation', 'jornadas', 'validations'], true)) {
            $tabKey = self::TAB_JORNADA;
        }
        if ($tabKey === 'incidents' || $tabKey === 'pendientes') {
            $tabKey = self::TAB_HISTORIAL;
        }

        $def = self::definitions()[$tabKey] ?? null;
        if (! $def) {
            return route('workforce.time-control');
        }

        $week = $context['week'] ?? $context['date_from'] ?? null;
        $dateFrom = $context['date_from'] ?? $context['week'] ?? null;
        $dateTo = $context['date_to'] ?? null;

        $params = match ($tabKey) {
            self::TAB_JORNADA => array_filter([
                'store_id' => $context['store_id'] ?? null,
                'employee_id' => $context['employee_id'] ?? null,
                'week' => $week,
                'day' => $context['day'] ?? null,
                'view' => in_array($context['view'] ?? null, ['programados', 'ausencias'], true)
                    ? $context['view']
                    : null,
                'status' => ($context['status'] ?? null) && in_array($context['status'], ValidationStatus::all(), true)
                    ? $context['status']
                    : null,
            ], fn ($v) => $v !== null && $v !== ''),
            self::TAB_EMPLEADOS => array_filter([
                'store_id' => $context['store_id'] ?? null,
                'employee_id' => $context['employee_id'] ?? null,
                'week' => $week,
            ], fn ($v) => $v !== null && $v !== ''),
            self::TAB_HISTORIAL => array_filter([
                'store_id' => $context['store_id'] ?? null,
                'employee_id' => $context['employee_id'] ?? null,
                'week' => $week,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'status' => $context['status'] ?? null,
                'type' => $context['type'] ?? null,
            ], fn ($v) => $v !== null && $v !== ''),
            self::TAB_PENDIENTES => array_filter([
                'store_id' => $context['store_id'] ?? null,
                'employee_id' => $context['employee_id'] ?? null,
                'week' => $week,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'type' => ($context['type'] ?? null) && in_array($context['type'], [
                    'correction', 'incomplete', 'anomaly', 'ambiguous', 'daily_review', 'validation',
                ], true) ? $context['type'] : null,
                'status' => ($context['status'] ?? null) && in_array($context['status'], [
                    'pending', 'open',
                ], true) ? $context['status'] : null,
            ], fn ($v) => $v !== null && $v !== ''),
            self::TAB_RECORDS => array_filter([
                'store_id' => $context['store_id'] ?? null,
                'employee_id' => $context['employee_id'] ?? null,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'status' => ($context['status'] ?? null) && in_array($context['status'], [
                    'working', 'on_break', 'closed', 'incomplete',
                ], true) ? $context['status'] : null,
            ], fn ($v) => $v !== null && $v !== ''),
            self::TAB_INCIDENTS => array_filter([
                'store_id' => $context['store_id'] ?? null,
                'employee_id' => $context['employee_id'] ?? null,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'status' => ($context['status'] ?? null) && in_array($context['status'], [
                    'pending', 'approved', 'rejected',
                ], true) ? $context['status'] : null,
            ], fn ($v) => $v !== null && $v !== ''),
            self::TAB_DAILY_LABOR => array_filter([
                'store_id' => $context['store_id'] ?? null,
                'employee_id' => $context['employee_id'] ?? null,
                'week' => $week,
                'status' => ($context['status'] ?? null) && in_array($context['status'], [
                    'ready', 'provisional', 'needs_review',
                ], true) ? $context['status'] : null,
            ], fn ($v) => $v !== null && $v !== ''),
            default => [],
        };

        return route($def['route'], $params);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public static function validationReturnUrl(array $params): string
    {
        return route('workforce.validations.index', array_filter([
            'store_id' => $params['store_id'] ?? null,
            'week' => $params['week'] ?? null,
            'employee_id' => $params['employee_id'] ?? null,
            'day' => $params['day'] ?? null,
            'focus_workday' => $params['workday_id'] ?? $params['focus_workday'] ?? null,
        ], fn ($v) => $v !== null && $v !== ''));
    }

    /**
     * @return array{return_to: string, store_id?: mixed, week?: mixed, employee_id?: mixed, workday_id?: mixed}|null
     */
    public static function parseReturnContext(Request $request): ?array
    {
        $returnTo = $request->input('return_to', session('time_control_return.return_to'));
        if (! in_array($returnTo, ['validation', 'jornadas', 'jornada'], true)) {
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
