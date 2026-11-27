<?php

namespace App\Services\Workforce;

use App\Models\Employee;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Agrupa un recálculo de balance mensual por empleada y mes
 * al final de una validación, reapertura o confirmación masiva.
 */
final class MonthlyLaborBalanceRefresher
{
    /** @var array<string, array{company_id:int, employee_id:int, month:string, actor:?User}> */
    private static array $pending = [];

    private static int $depth = 0;

    public function defer(int $companyId, int $employeeId, string $workDate, ?User $actor): void
    {
        if ($companyId <= 0 || $employeeId <= 0 || $workDate === '') {
            return;
        }

        $month = CarbonImmutable::parse($workDate, 'Europe/Madrid')->startOfMonth();
        $key = $companyId.'|'.$employeeId.'|'.$month->format('Y-m');
        self::$pending[$key] = [
            'company_id' => $companyId,
            'employee_id' => $employeeId,
            'month' => $month->toDateString(),
            'actor' => $actor,
        ];
    }

    public function runBatched(callable $callback): mixed
    {
        self::$depth++;
        try {
            return $callback();
        } finally {
            self::$depth--;
            if (self::$depth <= 0) {
                self::$depth = 0;
                $this->flush();
            }
        }
    }

    public function flushIfIdle(): void
    {
        if (self::$depth === 0) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        $pending = self::$pending;
        self::$pending = [];
        if ($pending === []) {
            return;
        }

        $balances = app(MonthlyLaborBalanceService::class);
        foreach ($pending as $item) {
            $employee = Employee::query()->find($item['employee_id']);
            if (! $employee || (int) $employee->company_id !== $item['company_id']) {
                continue;
            }

            try {
                $balances->calculate($employee, $item['month'], $item['actor'], false);
            } catch (ValidationException) {
                // Período o balance cerrado: la validación ya quedó guardada.
            }
        }
    }
}
