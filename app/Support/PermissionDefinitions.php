<?php

namespace App\Support;

class PermissionDefinitions
{
    /**
     * Devuelve todas las claves de permiso en formato modulo.submodulo.accion
     *
     * @return array<string>
     */
    public static function allKeys(): array
    {
        $keys = [];
        foreach (config('permissions.modules', []) as $module) {
            $moduleKey = $module['key'];
            foreach ($module['items'] ?? [] as $item) {
                foreach ($item['actions'] ?? [] as $action) {
                    $keys[] = "{$moduleKey}.{$item['key']}.{$action}";
                }
            }
        }

        return $keys;
    }

    /**
     * Claves que siguen existiendo pero no se muestran en el formulario.
     * Guardar el rol no debe borrarlas ni ponerlas a falso.
     *
     * @return array<int, string>
     */
    public static function preservedKeys(): array
    {
        $keys = [];
        foreach (config('permissions.modules', []) as $module) {
            $moduleKey = $module['key'];
            foreach ($module['items'] ?? [] as $item) {
                if (empty($item['ui_hidden'])) {
                    continue;
                }
                foreach ($item['actions'] ?? [] as $action) {
                    $keys[] = "{$moduleKey}.{$item['key']}.{$action}";
                }
            }
        }

        return $keys;
    }

    /**
     * Estructura para la UI: módulos con ítems y cada ítem con permisos (key + label acción)
     *
     * @return array<int, array{key: string, label: string, items: array<int, array{key: string, label: string, permissions: array<int, array{key: string, action: string, label: string}>}>}>
     */
    public static function forUi(): array
    {
        $actionLabels = config('permissions.action_labels', []);
        $result = [];
        $grouped = [];

        foreach (config('permissions.modules', []) as $module) {
            $moduleKey = $module['key'];
            $itemsWithPermissions = [];
            foreach ($module['items'] ?? [] as $item) {
                if (! empty($item['ui_hidden'])) {
                    continue;
                }
                $built = self::itemForUi($moduleKey, $item, $actionLabels);
                if (! empty($item['ui_module'])) {
                    $group = $item['ui_group'] ?? $item['label'];
                    $grouped[$item['ui_module']][$group][] = $built;
                    continue;
                }
                $itemsWithPermissions[] = $built;
            }
            $result[] = [
                'key' => $moduleKey,
                'label' => $module['label'],
                'items' => $itemsWithPermissions,
                'groups' => [],
            ];
        }

        if (! empty($grouped['workforce'])) {
            $groups = [];
            foreach ($grouped['workforce'] as $label => $items) {
                $groups[] = ['label' => $label, 'items' => $items];
            }
            $workforceModule = [
                'key' => 'workforce',
                'label' => 'Workforce',
                'items' => [],
                'groups' => $groups,
            ];
            $placed = [];
            $inserted = false;
            foreach ($result as $module) {
                $placed[] = $module;
                if ($module['key'] === 'hr') {
                    $placed[] = $workforceModule;
                    $inserted = true;
                }
            }
            if (! $inserted) {
                $placed[] = $workforceModule;
            }
            $result = $placed;
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, string>  $actionLabels
     * @return array{key: string, label: string, permissions: array<int, array{key: string, action: string, label: string}>}
     */
    private static function itemForUi(string $moduleKey, array $item, array $actionLabels): array
    {
        $itemLabels = $item['action_labels'] ?? [];
        $permissions = [];
        foreach ($item['actions'] ?? [] as $action) {
            $permissions[] = [
                'key' => "{$moduleKey}.{$item['key']}.{$action}",
                'action' => $action,
                'label' => $itemLabels[$action] ?? $actionLabels[$action] ?? $action,
            ];
        }

        return [
            'key' => $item['key'],
            'label' => $item['label'],
            'permissions' => $permissions,
        ];
    }

    /**
     * Todas las claves de un módulo (por key de módulo)
     *
     * @return array<string, array<string>>
     */
    public static function keysByModule(): array
    {
        $byModule = [];
        $config = config('permissions', []);
        foreach ($config['modules'] ?? [] as $module) {
            $moduleKey = $module['key'];
            $byModule[$moduleKey] = [];
            foreach ($module['items'] ?? [] as $item) {
                $itemKey = $item['key'];
                foreach ($item['actions'] ?? [] as $action) {
                    $byModule[$moduleKey][] = "{$moduleKey}.{$itemKey}.{$action}";
                }
            }
        }
        return $byModule;
    }
}
