<?php

namespace App\Services\Workforce;

use App\Models\WorkforceDailyLaborResult;
use App\Models\WorkforcePunchCorrection;
use App\Models\WorkforceWorkday;
use App\Models\WorkforceWorkdayValidation;
use App\Workforce\CorrectionStatus;
use App\Workforce\DailyLaborResultStatus;
use App\Workforce\PunchSyncStatus;
use App\Workforce\ValidationMatchStatus;
use App\Workforce\ValidationStatus;
use App\Workforce\WorkdayStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Agrega pendientes de revisión para la bandeja unificada de Control horario.
 * No muta datos; solo lectura.
 */
final class TimeControlReviewInboxService
{
    /**
     * @return array{
     *   items: list<array<string, mixed>>,
     *   total: int,
     *   by_type: array<string, int>
     * }
     */
    public function assemble(
        int $companyId,
        int $storeId,
        CarbonImmutable $from,
        CarbonImmutable $to,
        ?int $employeeId = null,
        ?string $typeFilter = null,
    ): array {
        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();

        $items = collect()
            ->merge($this->correctionItems($companyId, $storeId, $fromDate, $toDate, $employeeId))
            ->merge($this->incompleteWorkdayItems($companyId, $storeId, $fromDate, $toDate, $employeeId))
            ->merge($this->anomalyPunchItems($companyId, $storeId, $fromDate, $toDate, $employeeId))
            ->merge($this->ambiguousValidationItems($companyId, $storeId, $fromDate, $toDate, $employeeId))
            ->merge($this->validationIncidentItems($companyId, $storeId, $fromDate, $toDate, $employeeId))
            ->merge($this->dailyReviewItems($companyId, $storeId, $fromDate, $toDate, $employeeId));

        // Agrupar por empleado|fecha|workday cuando sea seguro (misma jornada).
        $grouped = $this->groupItems($items);

        if ($typeFilter) {
            $grouped = $grouped->filter(function (array $row) use ($typeFilter) {
                return collect($row['reasons'])->contains(fn ($r) => ($r['type'] ?? null) === $typeFilter);
            })->values();
        }

        $byType = [];
        foreach ($grouped as $row) {
            foreach ($row['reasons'] as $reason) {
                $t = (string) ($reason['type'] ?? 'other');
                $byType[$t] = ($byType[$t] ?? 0) + 1;
            }
        }

        return [
            'items' => $grouped->all(),
            'total' => $grouped->count(),
            'by_type' => $byType,
        ];
    }

    public function pendingCount(int $companyId, int $storeId): int
    {
        $from = CarbonImmutable::now('Europe/Madrid')->startOfWeek(CarbonImmutable::MONDAY)->subWeeks(2);
        $to = CarbonImmutable::now('Europe/Madrid')->endOfWeek(CarbonImmutable::SUNDAY);

        return $this->assemble($companyId, $storeId, $from, $to)['total'];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function correctionItems(int $companyId, int $storeId, string $from, string $to, ?int $employeeId): Collection
    {
        return WorkforcePunchCorrection::query()
            ->with(['employee:id,full_name', 'workday:id,opened_at'])
            ->where('company_id', $companyId)
            ->where('store_id', $storeId)
            ->where('status', CorrectionStatus::PENDING)
            ->when($employeeId, fn ($q) => $q->where('employee_id', $employeeId))
            ->whereHas('workday', function ($q) use ($from, $to) {
                $q->whereDate('opened_at', '>=', $from)->whereDate('opened_at', '<=', $to);
            })
            ->orderByDesc('id')
            ->get()
            ->map(function (WorkforcePunchCorrection $c) {
                $date = $c->workday?->opened_at
                    ? CarbonImmutable::parse($c->workday->opened_at)->toDateString()
                    : null;

                return $this->item(
                    type: 'correction',
                    companyId: (int) $c->company_id,
                    storeId: (int) $c->store_id,
                    employeeId: (int) $c->employee_id,
                    employeeName: (string) ($c->employee?->full_name ?? '—'),
                    workDate: $date,
                    workdayId: $c->workday_id ? (int) $c->workday_id : null,
                    title: 'Corrección solicitada',
                    detail: (string) ($c->reason ?: $c->action),
                    href: route('workforce.corrections.show', $c),
                    severity: 'warn',
                    subjectId: (int) $c->id,
                );
            });
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function incompleteWorkdayItems(int $companyId, int $storeId, string $from, string $to, ?int $employeeId): Collection
    {
        return WorkforceWorkday::query()
            ->with(['employee:id,full_name'])
            ->where('company_id', $companyId)
            ->where('store_id', $storeId)
            ->whereDate('opened_at', '>=', $from)
            ->whereDate('opened_at', '<=', $to)
            ->when($employeeId, fn ($q) => $q->where('employee_id', $employeeId))
            ->where(function ($q) {
                $q->whereIn('status', [WorkdayStatus::WORKING, WorkdayStatus::ON_BREAK])
                    ->where('opened_at', '<', now()->subHours(16));
            })
            ->get()
            ->map(function (WorkforceWorkday $w) {
                $date = CarbonImmutable::parse($w->opened_at)->toDateString();

                return $this->item(
                    type: 'incomplete',
                    companyId: (int) $w->company_id,
                    storeId: (int) $w->store_id,
                    employeeId: (int) $w->employee_id,
                    employeeName: (string) ($w->employee?->full_name ?? '—'),
                    workDate: $date,
                    workdayId: (int) $w->id,
                    title: 'Jornada incompleta',
                    detail: 'Faltan eventos de cierre o la jornada sigue abierta.',
                    href: route('workforce.validations.index', [
                        'store_id' => $w->store_id,
                        'week' => $date,
                        'employee_id' => $w->employee_id,
                        'focus_workday' => $w->id,
                        'day' => $date,
                    ]),
                    severity: 'danger',
                    subjectId: (int) $w->id,
                );
            });
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function anomalyPunchItems(int $companyId, int $storeId, string $from, string $to, ?int $employeeId): Collection
    {
        return WorkforceWorkday::query()
            ->with(['employee:id,full_name', 'punchEvents'])
            ->where('company_id', $companyId)
            ->where('store_id', $storeId)
            ->whereDate('opened_at', '>=', $from)
            ->whereDate('opened_at', '<=', $to)
            ->when($employeeId, fn ($q) => $q->where('employee_id', $employeeId))
            ->whereHas('punchEvents', function ($q) {
                $q->where(function ($inner) {
                    $inner->where('clock_anomaly', true)
                        ->orWhere('sync_status', PunchSyncStatus::PENDING_REVIEW);
                });
            })
            ->get()
            ->map(function (WorkforceWorkday $w) {
                $date = CarbonImmutable::parse($w->opened_at)->toDateString();
                $pending = $w->punchEvents->where('sync_status', PunchSyncStatus::PENDING_REVIEW)->count();
                $anomalies = $w->punchEvents->where('clock_anomaly', true)->count();

                return $this->item(
                    type: 'anomaly',
                    companyId: (int) $w->company_id,
                    storeId: (int) $w->store_id,
                    employeeId: (int) $w->employee_id,
                    employeeName: (string) ($w->employee?->full_name ?? '—'),
                    workDate: $date,
                    workdayId: (int) $w->id,
                    title: 'Fichajes anómalos o pendientes',
                    detail: trim(($anomalies ? "{$anomalies} anomalía(s)" : '').($pending ? " · {$pending} pendiente(s) de revisión" : '')),
                    href: route('workforce.workdays.show', $w),
                    severity: 'warn',
                    subjectId: (int) $w->id,
                );
            });
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function ambiguousValidationItems(int $companyId, int $storeId, string $from, string $to, ?int $employeeId): Collection
    {
        return WorkforceWorkdayValidation::query()
            ->with(['employee:id,full_name'])
            ->where('company_id', $companyId)
            ->where('store_id', $storeId)
            ->whereBetween('work_date', [$from, $to])
            ->when($employeeId, fn ($q) => $q->where('employee_id', $employeeId))
            ->where('match_status', ValidationMatchStatus::AMBIGUOUS)
            ->where('status', '!=', ValidationStatus::RECONCILED)
            ->get()
            ->map(function (WorkforceWorkdayValidation $v) {
                $date = $v->work_date->toDateString();

                return $this->item(
                    type: 'ambiguous',
                    companyId: (int) $v->company_id,
                    storeId: (int) $v->store_id,
                    employeeId: (int) $v->employee_id,
                    employeeName: (string) ($v->employee?->full_name ?? '—'),
                    workDate: $date,
                    workdayId: $v->workday_id ? (int) $v->workday_id : null,
                    title: 'Asociación ambigua con el plan',
                    detail: 'Varios turnos compatibles; requiere revisión manual.',
                    href: route('workforce.validations.index', [
                        'store_id' => $v->store_id,
                        'week' => $date,
                        'employee_id' => $v->employee_id,
                        'focus_workday' => $v->workday_id,
                        'day' => $date,
                    ]),
                    severity: 'warn',
                    subjectId: (int) $v->id,
                );
            });
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function validationIncidentItems(int $companyId, int $storeId, string $from, string $to, ?int $employeeId): Collection
    {
        return WorkforceWorkdayValidation::query()
            ->with(['employee:id,full_name'])
            ->where('company_id', $companyId)
            ->where('store_id', $storeId)
            ->whereBetween('work_date', [$from, $to])
            ->when($employeeId, fn ($q) => $q->where('employee_id', $employeeId))
            ->where(function ($q) {
                $q->whereIn('status', [
                    ValidationStatus::WITH_INCIDENT,
                    ValidationStatus::CORRECTION_PENDING,
                    ValidationStatus::REOPENED,
                    ValidationStatus::WITH_DIFFERENCES,
                ])->orWhere(function ($inner) {
                    $inner->where('status', ValidationStatus::PENDING)
                        ->whereNotNull('incident_flags');
                });
            })
            ->where('status', '!=', ValidationStatus::RECONCILED)
            ->get()
            ->map(function (WorkforceWorkdayValidation $v) {
                $date = $v->work_date->toDateString();

                return $this->item(
                    type: 'validation',
                    companyId: (int) $v->company_id,
                    storeId: (int) $v->store_id,
                    employeeId: (int) $v->employee_id,
                    employeeName: (string) ($v->employee?->full_name ?? '—'),
                    workDate: $date,
                    workdayId: $v->workday_id ? (int) $v->workday_id : null,
                    title: ValidationStatus::label((string) $v->status),
                    detail: 'La jornada requiere intervención antes de confirmar.',
                    href: route('workforce.validations.index', [
                        'store_id' => $v->store_id,
                        'week' => $date,
                        'employee_id' => $v->employee_id,
                        'focus_workday' => $v->workday_id,
                        'day' => $date,
                    ]),
                    severity: $v->status === ValidationStatus::WITH_INCIDENT ? 'danger' : 'warn',
                    subjectId: (int) $v->id,
                );
            });
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function dailyReviewItems(int $companyId, int $storeId, string $from, string $to, ?int $employeeId): Collection
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('workforce_daily_labor_results')) {
            return collect();
        }

        return WorkforceDailyLaborResult::query()
            ->with(['employee:id,full_name'])
            ->where('company_id', $companyId)
            ->where('store_id', $storeId)
            ->where('is_current', true)
            ->whereBetween('work_date', [$from, $to])
            ->when($employeeId, fn ($q) => $q->where('employee_id', $employeeId))
            ->where('status', DailyLaborResultStatus::NEEDS_REVIEW)
            ->get()
            ->map(function (WorkforceDailyLaborResult $r) {
                $date = $r->work_date->toDateString();
                $reasons = is_array($r->review_reasons) ? implode(' · ', array_slice($r->review_reasons, 0, 2)) : '';

                return $this->item(
                    type: 'daily_review',
                    companyId: (int) $r->company_id,
                    storeId: (int) $r->store_id,
                    employeeId: (int) $r->employee_id,
                    employeeName: (string) ($r->employee?->full_name ?? '—'),
                    workDate: $date,
                    workdayId: $r->workday_id ? (int) $r->workday_id : null,
                    title: 'Cálculo diario requiere revisión',
                    detail: $reasons !== '' ? $reasons : 'Resultado no definitivo.',
                    href: route('workforce.daily-labor.show', $r),
                    severity: 'warn',
                    subjectId: (int) $r->id,
                );
            });
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $items
     * @return Collection<int, array<string, mixed>>
     */
    private function groupItems(Collection $items): Collection
    {
        return $items
            ->groupBy(function (array $item) {
                if (! empty($item['workday_id'])) {
                    return 'wd:'.$item['workday_id'];
                }

                return 'emp:'.$item['employee_id'].'|'.($item['work_date'] ?? '');
            })
            ->map(function (Collection $group) {
                $first = $group->first();
                $reasons = $group->map(fn (array $i) => [
                    'type' => $i['type'],
                    'title' => $i['title'],
                    'detail' => $i['detail'],
                    'href' => $i['href'],
                    'severity' => $i['severity'],
                    'subject_id' => $i['subject_id'],
                ])->values()->all();

                $severity = $group->contains(fn ($i) => $i['severity'] === 'danger') ? 'danger' : 'warn';
                $correction = collect($reasons)->firstWhere('type', 'correction');
                $primaryHref = $correction['href'] ?? $reasons[0]['href'];

                return [
                    'employee_id' => $first['employee_id'],
                    'employee_name' => $first['employee_name'],
                    'work_date' => $first['work_date'],
                    'workday_id' => $first['workday_id'],
                    'store_id' => $first['store_id'],
                    'severity' => $severity,
                    'reasons' => $reasons,
                    'reason_count' => count($reasons),
                    'primary_href' => $primaryHref,
                    'jornadas_href' => route('workforce.validations.index', array_filter([
                        'store_id' => $first['store_id'],
                        'week' => $first['work_date'],
                        'employee_id' => $first['employee_id'],
                        'focus_workday' => $first['workday_id'],
                        'day' => $first['work_date'],
                    ])),
                ];
            })
            ->sortByDesc(fn (array $row) => ($row['work_date'] ?? '').'|'.$row['employee_name'])
            ->values();
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * @return array<string, mixed>
     */
    private function item(
        string $type,
        int $companyId,
        int $storeId,
        int $employeeId,
        string $employeeName,
        ?string $workDate,
        ?int $workdayId,
        string $title,
        string $detail,
        string $href,
        string $severity,
        int $subjectId,
    ): array {
        return [
            'type' => $type,
            'company_id' => $companyId,
            'store_id' => $storeId,
            'employee_id' => $employeeId,
            'employee_name' => $employeeName,
            'work_date' => $workDate,
            'workday_id' => $workdayId,
            'title' => $title,
            'detail' => $detail,
            'href' => $href,
            'severity' => $severity,
            'subject_id' => $subjectId,
        ];
    }
}
