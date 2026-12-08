<?php

namespace App\Portal;

use App\Models\Employee;
use App\Models\Scopes\BelongsToCompanyScope;
use App\Models\WorkforceDailyLaborResult;
use App\Models\WorkforceHourBankAccount;
use App\Models\WorkforceMonthlyLaborBalance;
use App\Models\WorkforcePunchCorrection;
use App\Models\WorkforceWorkday;
use App\Models\WorkforceWorkdayValidation;
use App\Services\Workforce\EffectiveWorkdayService;
use App\Services\Workforce\HourBankService;
use App\Services\Workforce\MonthlyLaborBalanceService;
use App\Workforce\CorrectionStatus;
use App\Workforce\DailyLaborResultStatus;
use App\Workforce\MonthlyLaborBalanceStatus;
use App\Workforce\ValidationStatus;
use Carbon\CarbonImmutable;

/**
 * Consulta de solo lectura de las horas de la ficha de la sesión.
 * Los totales salen del balance mensual y de los resultados diarios ya calculados.
 * Los fichajes visibles salen de la capa efectiva (originales + correcciones aprobadas).
 */
class PortalHoursReader
{
    public function __construct(
        private MonthlyLaborBalanceService $months,
        private HourBankService $bank,
        private EffectiveWorkdayService $effective,
        private PortalScheduleReader $schedules,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function month(Employee $employee, CarbonImmutable $month): array
    {
        $month = $month->timezone('Europe/Madrid')->startOfMonth()->locale('es');
        $start = $month->startOfDay();
        $end = $start->addMonth();
        $bounds = $this->months->resolvePeriodBounds($month);
        $balance = WorkforceMonthlyLaborBalance::withoutGlobalScope(BelongsToCompanyScope::class)
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->where('period_type', $bounds['period_type'])
            ->where('period_key', $bounds['period_key'])
            ->where('is_current', true)
            ->first();

        $results = WorkforceDailyLaborResult::withoutGlobalScope(BelongsToCompanyScope::class)
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->where('is_current', true)
            ->whereDate('work_date', '>=', $start->toDateString())
            ->whereDate('work_date', '<=', $bounds['ends_on']->toDateString())
            ->get();

        $opened = $this->workdaysOpenedBetween($employee, $start, $end);
        $resultByWorkday = $results->filter(fn (WorkforceDailyLaborResult $row) => $row->workday_id)
            ->keyBy('workday_id');
        $ownedElsewhere = WorkforceDailyLaborResult::withoutGlobalScope(BelongsToCompanyScope::class)
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->where('is_current', true)
            ->whereIn('workday_id', $opened->pluck('id')->all() ?: [0])
            ->get()
            ->keyBy('workday_id');

        $workdays = $opened->filter(function (WorkforceWorkday $workday) use ($ownedElsewhere, $start, $end) {
            $result = $ownedElsewhere->get($workday->id);
            if (! $result) {
                return true;
            }
            $date = $result->work_date->toDateString();

            return $date >= $start->toDateString() && $date < $end->toDateString();
        })->keyBy('id');

        $missingIds = $results->pluck('workday_id')->filter()->map(fn ($id) => (int) $id)
            ->diff($workdays->keys())
            ->values()
            ->all();
        if ($missingIds !== []) {
            $extra = $this->workdaysByIds($employee, $missingIds);
            foreach ($extra as $workday) {
                $workdays->put($workday->id, $workday);
            }
        }

        $validations = WorkforceWorkdayValidation::withoutGlobalScope(BelongsToCompanyScope::class)
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->whereIn('workday_id', $workdays->keys()->all() ?: [0])
            ->get()
            ->keyBy('workday_id');

        $days = [];
        foreach ($workdays as $workday) {
            $result = $resultByWorkday->get($workday->id) ?? $ownedElsewhere->get($workday->id);
            $card = $this->card($workday, $result, $validations->get($workday->id));
            $days[$card['date']] ??= [
                'date' => $card['date'],
                'label' => $card['date_label'],
                'items' => [],
            ];
            $days[$card['date']]['items'][] = $card;
        }
        ksort($days);
        foreach ($days as &$day) {
            usort($day['items'], fn (array $a, array $b) => [$a['sort'], $a['id']] <=> [$b['sort'], $b['id']]);
        }
        unset($day);

        $published = $this->schedules->publishedWorkSeconds($employee, $start, $end);

        return [
            'month' => $month,
            'monthLabel' => $month->isoFormat('MMMM YYYY'),
            'prev' => $month->subMonth()->format('Y-m'),
            'next' => $month->addMonth()->format('Y-m'),
            'worked' => $this->workedSummary($balance),
            'planned' => $this->plannedSummary($balance, $published),
            'days' => array_values($days),
            'bank' => $this->bankSummary($employee),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function workday(Employee $employee, int $workdayId): ?array
    {
        $workday = WorkforceWorkday::withoutGlobalScope(BelongsToCompanyScope::class)
            ->with([
                'punchEvents',
                'corrections',
                'store' => fn ($query) => $query->withoutGlobalScope(BelongsToCompanyScope::class),
            ])
            ->whereKey($workdayId)
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->first();
        if (! $workday) {
            return null;
        }

        $result = WorkforceDailyLaborResult::withoutGlobalScope(BelongsToCompanyScope::class)
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->where('workday_id', $workday->id)
            ->where('is_current', true)
            ->first();
        $validation = WorkforceWorkdayValidation::withoutGlobalScope(BelongsToCompanyScope::class)
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->where('workday_id', $workday->id)
            ->first();

        return $this->card($workday, $result, $validation);
    }

    /**
     * @return array<string, mixed>
     */
    private function card(
        WorkforceWorkday $workday,
        ?WorkforceDailyLaborResult $result,
        ?WorkforceWorkdayValidation $validation,
    ): array {
        $resolved = $this->effective->resolve($workday);
        $summary = $resolved['effective_summary'];
        $opened = CarbonImmutable::parse($workday->opened_at)->timezone('Europe/Madrid');
        $date = $result?->work_date
            ? CarbonImmutable::parse($result->work_date->toDateString(), 'Europe/Madrid')
            : $opened->startOfDay();
        $date = $date->locale('es');
        $definitive = $this->isDefinitive($result, $validation);
        $duration = $result
            ? WorkforceMonthlyLaborBalance::formatSeconds((int) $result->computable_seconds)
            : null;

        return [
            'id' => (int) $workday->id,
            'date' => $date->toDateString(),
            'date_label' => $date->isoFormat('dddd D MMM'),
            'sort' => $summary['clock_in']?->getTimestamp() ?? $opened->getTimestamp(),
            'store' => $workday->store?->name,
            'intervals' => $this->intervals($summary['work_intervals'] ?? []),
            'breaks' => $this->breaks($summary['breaks'] ?? []),
            'duration' => $duration,
            'duration_kind' => $result ? 'computable' : null,
            'definitive' => $definitive,
            'badges' => $this->badges($result, $validation, $resolved['approved_corrections'], $summary),
            'corrected' => $resolved['approved_corrections']->isNotEmpty(),
        ];
    }

    /**
     * @param  list<array{start: CarbonImmutable, end: ?CarbonImmutable, incomplete?: bool}>  $intervals
     * @return list<array{start: string, end: ?string, overnight: bool, open: bool}>
     */
    private function intervals(array $intervals): array
    {
        $rows = [];
        foreach ($intervals as $interval) {
            $start = $interval['start'] ?? null;
            if (! $start) {
                continue;
            }
            $end = $interval['end'] ?? null;
            $rows[] = [
                'start' => $this->clock($start),
                'end' => $end ? $this->clock($end) : null,
                'overnight' => $end && $end->timezone('Europe/Madrid')->toDateString() !== $start->timezone('Europe/Madrid')->toDateString(),
                'open' => $end === null || (bool) ($interval['incomplete'] ?? false),
            ];
        }

        return $rows;
    }

    /**
     * @param  list<array{start: CarbonImmutable, end: ?CarbonImmutable}>  $breaks
     * @return list<array{start: string, end: ?string}>
     */
    private function breaks(array $breaks): array
    {
        $rows = [];
        foreach ($breaks as $break) {
            if (empty($break['start'])) {
                continue;
            }
            $rows[] = [
                'start' => $this->clock($break['start']),
                'end' => empty($break['end']) ? null : $this->clock($break['end']),
            ];
        }

        return $rows;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, WorkforcePunchCorrection>  $corrections
     * @param  array<string, mixed>  $summary
     * @return list<string>
     */
    private function badges(
        ?WorkforceDailyLaborResult $result,
        ?WorkforceWorkdayValidation $validation,
        $corrections,
        array $summary,
    ): array {
        $badges = [];
        if ($validation) {
            $badges[] = $validation->statusLabel();
        } elseif ($result) {
            $badges[] = $result->statusLabel();
        } elseif (! empty($summary['status_label'])) {
            $badges[] = (string) $summary['status_label'];
        }
        if ($corrections->contains(fn (WorkforcePunchCorrection $correction) => $correction->status === CorrectionStatus::APPROVED)) {
            $badges[] = 'Corregida';
        }
        if (! $this->isDefinitive($result, $validation)) {
            $badges[] = 'Provisional';
        }

        return array_values(array_unique($badges));
    }

    private function isDefinitive(?WorkforceDailyLaborResult $result, ?WorkforceWorkdayValidation $validation): bool
    {
        if (! $result || ! $validation) {
            return false;
        }
        if (! $result->validation_reconciled) {
            return false;
        }
        if (! in_array($result->status, [DailyLaborResultStatus::READY, DailyLaborResultStatus::LOCKED], true)) {
            return false;
        }

        return ValidationStatus::isTerminalReconciled((string) $validation->status);
    }

    /**
     * @return array{known: bool, label: ?string, definitive: bool, status_label: ?string, validated: ?string}
     */
    private function workedSummary(?WorkforceMonthlyLaborBalance $balance): array
    {
        if (! $balance) {
            return [
                'known' => false,
                'label' => null,
                'definitive' => false,
                'status_label' => null,
                'validated' => null,
            ];
        }

        $definitive = $balance->status === MonthlyLaborBalanceStatus::CLOSED;

        return [
            'known' => true,
            'label' => WorkforceMonthlyLaborBalance::formatSeconds((int) $balance->computable_seconds),
            'definitive' => $definitive,
            'status_label' => $balance->statusLabel(),
            'validated' => WorkforceMonthlyLaborBalance::formatSeconds((int) $balance->validated_seconds),
        ];
    }

    /**
     * @param  array{seconds: int, has_shifts: bool}  $published
     * @return array{known: bool, label: ?string, source: ?string}
     */
    private function plannedSummary(?WorkforceMonthlyLaborBalance $balance, array $published): array
    {
        // La publicación recalcula los meses abiertos. Esta lectura sigue cubriendo
        // un balance desactualizado si el recálculo no pudo dejar una fila vigente.
        $stale = $balance !== null && $balance->status === MonthlyLaborBalanceStatus::OUTDATED;
        if ($balance && ! $stale) {
            return [
                'known' => true,
                'label' => WorkforceMonthlyLaborBalance::formatSeconds((int) $balance->planned_seconds),
                'source' => 'balance',
                'stale' => false,
            ];
        }
        if (! $published['has_shifts']) {
            return ['known' => false, 'label' => null, 'source' => null, 'stale' => $stale];
        }

        return [
            'known' => true,
            'label' => WorkforceMonthlyLaborBalance::formatSeconds($published['seconds']),
            'source' => 'publicados',
            'stale' => $stale,
        ];
    }

    /**
     * @return array{exists: bool, available: string, recognized: string, compensated: string, paid: string, reserved: string}
     */
    private function bankSummary(Employee $employee): array
    {
        $account = WorkforceHourBankAccount::withoutGlobalScope(BelongsToCompanyScope::class)
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->first();
        if (! $account) {
            return ['exists' => false];
        }

        $balance = $this->bank->balanceForAccount($account);
        $paid = $this->bank->settledPaymentSecondsForAccount($account);

        return [
            'exists' => true,
            'available' => WorkforceMonthlyLaborBalance::formatSeconds((int) $balance['available_seconds']),
            'recognized' => WorkforceMonthlyLaborBalance::formatSeconds((int) $balance['credited_seconds']),
            'compensated' => WorkforceMonthlyLaborBalance::formatSeconds((int) $balance['consumed_seconds']),
            'paid' => WorkforceMonthlyLaborBalance::formatSeconds($paid),
            'reserved' => WorkforceMonthlyLaborBalance::formatSeconds((int) $balance['reserved_seconds']),
        ];
    }

    private function workdaysOpenedBetween(Employee $employee, CarbonImmutable $start, CarbonImmutable $end)
    {
        return WorkforceWorkday::withoutGlobalScope(BelongsToCompanyScope::class)
            ->with([
                'punchEvents',
                'corrections',
                'store' => fn ($query) => $query->withoutGlobalScope(BelongsToCompanyScope::class),
            ])
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->where('opened_at', '>=', $start->utc())
            ->where('opened_at', '<', $end->utc())
            ->orderBy('opened_at')
            ->get();
    }

    /**
     * @param  list<int>  $ids
     */
    private function workdaysByIds(Employee $employee, array $ids)
    {
        return WorkforceWorkday::withoutGlobalScope(BelongsToCompanyScope::class)
            ->with([
                'punchEvents',
                'corrections',
                'store' => fn ($query) => $query->withoutGlobalScope(BelongsToCompanyScope::class),
            ])
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->whereIn('id', $ids)
            ->get();
    }

    private function clock(CarbonImmutable $at): string
    {
        return $at->timezone('Europe/Madrid')->format('H:i');
    }
}
