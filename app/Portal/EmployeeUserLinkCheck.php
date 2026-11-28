<?php

namespace App\Portal;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Comprueba vínculos duplicados entre usuario y ficha.
 * No modifica, no fusiona y no elige una ficha ganadora.
 */
class EmployeeUserLinkCheck
{
    /**
     * @return array<int, array{user_id: int, employee_ids: array<int, int>}>
     */
    public static function duplicateGroups(): array
    {
        $userIds = DB::table('employees')
            ->select('user_id')
            ->whereNotNull('user_id')
            ->groupBy('user_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('user_id');

        $groups = [];
        foreach ($userIds as $userId) {
            $employeeIds = DB::table('employees')
                ->where('user_id', $userId)
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $groups[] = [
                'user_id' => (int) $userId,
                'employee_ids' => $employeeIds,
            ];
        }

        return $groups;
    }

    public static function uniqueIndexExists(): bool
    {
        foreach (Schema::getIndexes('employees') as $index) {
            $columns = array_values($index['columns'] ?? []);
            if ($columns === ['user_id'] && ! empty($index['unique'])) {
                return true;
            }
        }

        return false;
    }

    public static function describe(array $groups): string
    {
        return collect($groups)
            ->map(fn (array $group) => 'user_id '.$group['user_id'].' en fichas '.implode(', ', $group['employee_ids']))
            ->implode('; ');
    }

    /**
     * Crea el índice único solo si no hay duplicados. Si los hay, aborta sin escribir en employees.
     */
    public static function addUniqueIndex(): void
    {
        $groups = self::duplicateGroups();
        if ($groups !== []) {
            throw new RuntimeException(
                'No se crea el índice único de employees.user_id porque hay vínculos duplicados. No se ha modificado ningún dato. '
                .self::describe($groups)
            );
        }

        if (self::uniqueIndexExists()) {
            return;
        }

        Schema::table('employees', function ($table) {
            $table->unique('user_id');
        });
    }
}
