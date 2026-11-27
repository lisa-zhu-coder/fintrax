<?php

namespace App\Services\Workforce;

use App\Models\Employee;
use App\Models\WorkforceDailyLaborResult;
use App\Models\WorkforceLaborPeriod;
use App\Models\WorkforceMonthlyLaborBalance;
use App\Workforce\DailyLaborResultStatus;
use App\Workforce\MonthlyLaborBalanceStatus;
use Carbon\CarbonImmutable;

/**
 * Agrupa incidencias de cierre de período por empleado con nombres reales.
 */
final class LaborPeriodBlockingIncidents
{
    /**
     * @return array{
     *   format: string,
     *   title: string,
     *   employees: list<array{
     *     employee_id: int,
     *     name: string,
     *     url: string|null,
     *     balance_id: int|null,
     *     issues: list<string>
     *   }>,
     *   general: list<string>
     * }
     */
    public function forPeriod(WorkforceLaborPeriod $period): array
    {
        $title = 'No se puede cerrar '.$this->periodLabel($period);

        /** @var \Illuminate\Support\Collection<int, WorkforceMonthlyLaborBalance> $balances */
        $balances = WorkforceMonthlyLaborBalance::query()
            ->with(['employee:id,full_name'])
            ->where('labor_period_id', $period->id)
            ->where('is_current', true)
            ->get();

        /** @var array<int, array{employee_id: int, name: string, url: ?string, balance_id: ?int, issues: list<string>}> $byEmployee */
        $byEmployee = [];
        $general = [];

        if ($balances->isEmpty()) {
            $general[] = 'No hay balances calculados para el período.';
        }

        foreach ($balances as $balance) {
            $issues = [];

            if ($balance->status === MonthlyLaborBalanceStatus::OUTDATED) {
                $issues[] = 'Balance desactualizado. Recalcular.';
            }
            if ($balance->status === MonthlyLaborBalanceStatus::NEEDS_REVIEW) {
                $issues[] = 'Pendiente de revisión.';
            }
            if ($balance->status === MonthlyLaborBalanceStatus::PROVISIONAL) {
                $issues[] = 'Balance provisional.';
            }
            if (! $balance->contractual_resolved) {
                $issues[] = 'Obligación contractual sin resolver.';
            }
            if ((int) $balance->ambiguous_days > 0) {
                $issues[] = 'Jornadas pendientes de revisión.';
            }

            if ($issues === []) {
                continue;
            }

            $employeeId = (int) $balance->employee_id;
            if (! isset($byEmployee[$employeeId])) {
                $byEmployee[$employeeId] = [
                    'employee_id' => $employeeId,
                    'name' => $this->employeeName($balance->employee, $employeeId),
                    'url' => route('workforce.time-control.employees', array_filter([
                        'employee_id' => $employeeId,
                        'period' => 'month',
                        'month' => $period->period_key,
                        'store_id' => collect($balance->store_ids ?? [])->map(fn ($id) => (int) $id)->first() ?: null,
                    ])),
                    'balance_id' => (int) $balance->id,
                    'issues' => [],
                ];
            }

            foreach ($issues as $issue) {
                if (! in_array($issue, $byEmployee[$employeeId]['issues'], true)) {
                    $byEmployee[$employeeId]['issues'][] = $issue;
                }
            }
        }

        $dailyBlocking = WorkforceDailyLaborResult::query()
            ->where('company_id', $period->company_id)
            ->where('is_current', true)
            ->whereDate('work_date', '>=', $period->starts_on->toDateString())
            ->whereDate('work_date', '<=', $period->ends_on->toDateString())
            ->whereIn('status', [
                DailyLaborResultStatus::NEEDS_REVIEW,
                DailyLaborResultStatus::OUTDATED,
            ])
            ->count();

        if ($dailyBlocking > 0) {
            $general[] = "Hay {$dailyBlocking} cálculos diarios bloqueantes o desactualizados.";
        }

        // Orden alfabético por nombre visible.
        $employees = array_values($byEmployee);
        usort($employees, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return [
            'format' => 'grouped_v1',
            'title' => $title,
            'employees' => $employees,
            'general' => array_values(array_unique($general)),
        ];
    }

    /**
     * @param  array<string, mixed>|list<string>|null  $stored
     * @return array{
     *   format: string,
     *   title: string,
     *   employees: list<array{employee_id: int, name: string, url: ?string, balance_id: ?int, issues: list<string>}>,
     *   general: list<string>
     * }
     */
    public function normalize(mixed $stored, ?WorkforceLaborPeriod $period = null): array
    {
        if (is_array($stored) && ($stored['format'] ?? null) === 'grouped_v1') {
            return [
                'format' => 'grouped_v1',
                'title' => (string) ($stored['title'] ?? ($period ? $this->forPeriod($period)['title'] : 'Incidencias del período')),
                'employees' => array_values($stored['employees'] ?? []),
                'general' => array_values($stored['general'] ?? []),
            ];
        }

        if ($period) {
            return $this->forPeriod($period);
        }

        $general = [];
        if (is_array($stored)) {
            foreach ($stored as $item) {
                if (is_string($item) && $item !== '') {
                    $general[] = $item;
                }
            }
        }

        return [
            'format' => 'grouped_v1',
            'title' => 'Incidencias del período',
            'employees' => [],
            'general' => $general,
        ];
    }

    public function isEmpty(array $incidents): bool
    {
        return ($incidents['employees'] ?? []) === [] && ($incidents['general'] ?? []) === [];
    }

    public function periodLabel(WorkforceLaborPeriod $period): string
    {
        try {
            $month = CarbonImmutable::createFromFormat('Y-m', (string) $period->period_key, 'Europe/Madrid')
                ?: CarbonImmutable::parse($period->starts_on);

            return $month->locale('es')->isoFormat('MMMM [de] YYYY');
        } catch (\Throwable) {
            return (string) $period->period_key;
        }
    }

    private function employeeName(?Employee $employee, int $employeeId): string
    {
        $name = trim((string) ($employee?->full_name ?? ''));

        return $name !== '' ? $name : 'Empleado';
    }
}
