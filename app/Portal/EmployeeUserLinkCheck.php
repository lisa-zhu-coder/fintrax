<?php

namespace App\Portal;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Comprueba vínculos entre usuario y ficha.
 * Una cuenta puede tener una ficha en cada empresa, nunca dos en la misma.
 * Cuenta las fichas archivadas. No modifica, no fusiona y no elige una ficha ganadora.
 */
class EmployeeUserLinkCheck
{
    public const INDEX = 'employees_company_id_user_id_unique';

    /**
     * Misma cuenta y misma empresa en más de una ficha. Bloquea el índice.
     *
     * @return array<int, array{user_id: int, company_id: int|null, employee_ids: array<int, int>}>
     */
    public static function duplicateGroups(): array
    {
        $pairs = DB::table('employees')
            ->select('company_id', 'user_id')
            ->whereNotNull('user_id')
            ->groupBy('company_id', 'user_id')
            ->havingRaw('COUNT(*) > 1')
            ->orderBy('user_id')
            ->orderBy('company_id')
            ->get();

        $groups = [];
        foreach ($pairs as $pair) {
            $query = DB::table('employees')->where('user_id', $pair->user_id);
            $pair->company_id === null
                ? $query->whereNull('company_id')
                : $query->where('company_id', $pair->company_id);

            $groups[] = [
                'user_id' => (int) $pair->user_id,
                'company_id' => $pair->company_id === null ? null : (int) $pair->company_id,
                'employee_ids' => $query->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all(),
            ];
        }

        return $groups;
    }

    /**
     * Misma cuenta en fichas de empresas distintas. Es válido y no bloquea nada.
     *
     * @return array<int, array{user_id: int, company_ids: array<int, int>, employee_ids: array<int, int>}>
     */
    public static function crossCompanyGroups(): array
    {
        $userIds = DB::table('employees')
            ->select('user_id')
            ->whereNotNull('user_id')
            ->whereNotNull('company_id')
            ->groupBy('user_id')
            ->havingRaw('COUNT(DISTINCT company_id) > 1')
            ->orderBy('user_id')
            ->pluck('user_id');

        $groups = [];
        foreach ($userIds as $userId) {
            $rows = DB::table('employees')
                ->where('user_id', $userId)
                ->orderBy('company_id')
                ->orderBy('id')
                ->get(['id', 'company_id']);

            $groups[] = [
                'user_id' => (int) $userId,
                'company_ids' => $rows->pluck('company_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all(),
                'employee_ids' => $rows->pluck('id')->map(fn ($id) => (int) $id)->all(),
            ];
        }

        return $groups;
    }

    /**
     * Fichas vinculadas a una cuenta pero sin empresa. MySQL no las compara en el índice.
     *
     * @return array<int, int>
     */
    public static function linkedWithoutCompany(): array
    {
        return DB::table('employees')
            ->whereNotNull('user_id')
            ->whereNull('company_id')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public static function uniqueIndexExists(): bool
    {
        return self::uniqueIndexOn(['company_id', 'user_id']);
    }

    public static function globalUniqueIndexExists(): bool
    {
        return self::uniqueIndexOn(['user_id']);
    }

    /**
     * Solo cuentas y fichas por id. No incluye nombres ni correos.
     */
    public static function describe(array $groups): string
    {
        return collect($groups)
            ->map(fn (array $group) => 'user_id '.$group['user_id']
                .' en empresa '.($group['company_id'] ?? 'sin empresa')
                .': fichas '.implode(', ', $group['employee_ids']))
            ->implode('; ');
    }

    /**
     * Crea UNIQUE(company_id, user_id) solo si no hay duplicados dentro de una empresa.
     * Si los hay, aborta sin escribir en employees.
     */
    public static function addUniqueIndex(): void
    {
        $groups = self::duplicateGroups();
        if ($groups !== []) {
            throw new RuntimeException(
                'No se crea el índice único de employees (company_id, user_id) porque una cuenta tiene más de una ficha en la misma empresa. No se ha modificado ningún dato. '
                .self::describe($groups)
            );
        }

        if (self::globalUniqueIndexExists()) {
            throw new RuntimeException(
                'employees ya tiene un índice único solo sobre user_id. Impide una ficha por empresa. No se ha modificado ningún dato.'
            );
        }

        if (self::uniqueIndexExists()) {
            return;
        }

        Schema::table('employees', function ($table) {
            $table->unique(['company_id', 'user_id'], self::INDEX);
        });
    }

    public static function dropUniqueIndex(): void
    {
        if (! self::uniqueIndexExists()) {
            return;
        }

        $indexes = collect(Schema::getIndexes('employees'));
        $name = $indexes
            ->first(fn (array $index) => array_values($index['columns'] ?? []) === ['company_id', 'user_id'] && ! empty($index['unique']))['name']
            ?? self::INDEX;
        // MySQL retira el índice implícito de la FK de company_id al crear el compuesto.
        $keepsCompanyIndex = $indexes->contains(
            fn (array $index) => $index['name'] !== $name && ($index['columns'][0] ?? null) === 'company_id'
        );

        Schema::table('employees', function ($table) use ($name, $keepsCompanyIndex) {
            if (! $keepsCompanyIndex) {
                $table->index('company_id');
            }
            $table->dropUnique($name);
        });
    }

    /**
     * @param  array<int, string>  $columns
     */
    private static function uniqueIndexOn(array $columns): bool
    {
        foreach (Schema::getIndexes('employees') as $index) {
            if (array_values($index['columns'] ?? []) === $columns && ! empty($index['unique'])) {
                return true;
            }
        }

        return false;
    }
}
