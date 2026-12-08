<?php

namespace App\Services\Workforce;

use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceAuditLog;
use App\Models\WorkforceSchedulePlan;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceShift;
use App\Workforce\SchedulePlanUiStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class SchedulePublishService
{
    /** @var list<array{company_id: int, employee_ids: list<int>, period_start: string, period_end: string}> */
    private array $pendingBalanceRefresh = [];

    public function __construct(
        private readonly SchedulePlanService $plans,
        private readonly ScheduleVersionDiffService $diff,
        private readonly ScheduleCompensationService $compensations,
        private readonly MonthlyLaborBalanceService $balances,
    ) {}

    public function publish(
        WorkforceSchedulePlanVersion $draft,
        User $actor,
        ?string $notes = null,
        ?string $batchId = null,
        array $compensationDecisions = [],
    ): WorkforceSchedulePlanVersion {
        $draft->loadMissing('plan');
        $plan = $draft->plan;
        $weekStart = $plan->period_start instanceof \DateTimeInterface
            ? $plan->period_start->format('Y-m-d')
            : (string) $plan->period_start;

        $result = $this->publishMany(
            Store::query()->findOrFail((int) $plan->store_id),
            [$weekStart],
            $actor,
            $batchId,
            [],
            $notes,
            $compensationDecisions,
        );

        return $result['published'][0];
    }

    /**
     * Publicación todo-o-nada de varias semanas del mismo establecimiento.
     *
     * @param  list<string>  $weekStarts  Fechas Y-m-d (cualquier día de la semana; se normaliza a lunes)
     * @param  array<string, string>  $expectedFingerprints  weekStart => fingerprint del draft en la revisión
     * @param  array<string, string>  $compensationDecisions  "employeeId:weekStart" => accept|discard
     * @return array{
     *     batch_id: string,
     *     published: list<WorkforceSchedulePlanVersion>,
     *     weeks: list<string>,
     *     compensations: list<array<string, mixed>>,
     * }
     */
    public function publishMany(
        Store $store,
        array $weekStarts,
        User $actor,
        ?string $batchId = null,
        array $expectedFingerprints = [],
        ?string $notes = null,
        array $compensationDecisions = [],
    ): array {
        if (! $actor->hasPermission('hr.workforce_schedules.publish')) {
            throw new HttpException(403, 'No tiene permiso para publicar horarios.');
        }
        if (! $actor->canAccessStore((int) $store->id)) {
            throw new HttpException(403, 'No tiene acceso a este establecimiento.');
        }

        $normalized = collect($weekStarts)
            ->map(fn ($d) => $this->plans->weekBounds(CarbonImmutable::parse($d, 'Europe/Madrid'))[0]->toDateString())
            ->unique()
            ->values()
            ->all();

        if ($normalized === []) {
            throw ValidationException::withMessages(['weeks' => 'Selecciona al menos una semana.']);
        }

        $batchId = $batchId ?: (string) Str::uuid();
        $this->pendingBalanceRefresh = [];

        // Idempotencia: el batch solo puede reutilizarse para la misma tienda
        // y exactamente el mismo conjunto de semanas.
        $existing = WorkforceSchedulePlanVersion::query()
            ->where('publish_batch_id', $batchId)
            ->where('status', 'published')
            ->with('plan')
            ->get();
        if ($existing->isNotEmpty()) {
            $belongsToStore = $existing->every(fn (WorkforceSchedulePlanVersion $version) => (int) $version->plan?->company_id === (int) $store->company_id
                && (int) $version->plan?->store_id === (int) $store->id
            );
            $existingWeeks = $existing
                ->map(fn (WorkforceSchedulePlanVersion $version) => $version->plan->period_start->format('Y-m-d'))
                ->sort()
                ->values()
                ->all();
            $requestedWeeks = collect($normalized)->sort()->values()->all();

            if (! $belongsToStore || $existingWeeks !== $requestedWeeks) {
                throw ValidationException::withMessages([
                    'batch_id' => 'El identificador de publicación ya se utilizó para otra operación.',
                ]);
            }

            return [
                'batch_id' => $batchId,
                'published' => $existing->all(),
                'weeks' => $existingWeeks,
                'compensations' => [],
            ];
        }

        try {
            return DB::transaction(function () use (
                $store,
                $normalized,
                $actor,
                $batchId,
                $expectedFingerprints,
                $notes,
                $compensationDecisions,
            ) {
                $prepared = [];
                $proposalWeeks = [];
                $employees = $this->plans->employeesForStore($store);

                foreach ($normalized as $weekStart) {
                    $bundle = $this->plans->getOrCreateDraft($store, CarbonImmutable::parse($weekStart, 'Europe/Madrid'), $actor);
                    $plan = $bundle['plan'];
                    $draft = $bundle['draft']->load(['shifts.slots', 'absences.type', 'plan']);
                    $published = $plan->publishedVersion();
                    $status = $this->diff->statusForVersions($draft, $published);

                    if (! SchedulePlanUiStatus::isPublishable($status['status'])) {
                        throw ValidationException::withMessages([
                            'weeks' => sprintf(
                                'La semana %s no es publicable (%s).',
                                $weekStart,
                                $status['label'],
                            ),
                        ]);
                    }

                    $fp = $status['fingerprint_draft'];
                    if (
                        isset($expectedFingerprints[$weekStart])
                        && $expectedFingerprints[$weekStart] !== ''
                        && $expectedFingerprints[$weekStart] !== $fp
                    ) {
                        throw ValidationException::withMessages([
                            'weeks' => sprintf(
                                'La semana %s cambió desde la revisión. Vuelve a revisar antes de publicar.',
                                $weekStart,
                            ),
                        ]);
                    }

                    if (! $draft->isDraft()) {
                        throw ValidationException::withMessages(['weeks' => 'Solo se publica un borrador.']);
                    }

                    [$start, $end] = $this->plans->weekBounds(CarbonImmutable::parse($weekStart, 'Europe/Madrid'));
                    $prepared[] = compact('plan', 'draft', 'published', 'weekStart', 'fp');
                    $proposalWeeks[] = [
                        'week_start' => $start->toDateString(),
                        'week_end' => $end->toDateString(),
                        'draft' => $draft,
                        'employees' => $employees,
                    ];
                }

                $proposals = $this->compensations->proposeForPublishBatch($store, $proposalWeeks);

                $publishedVersions = [];
                $compensationResults = [];
                foreach ($prepared as $item) {
                    $publishedVersion = $this->publishOneInsideTransaction(
                        $item['draft'],
                        $actor,
                        $batchId,
                        $notes,
                    );
                    $publishedVersions[] = $publishedVersion;

                    $reservations = $this->compensations->applyOnPublish(
                        $store,
                        $publishedVersion,
                        $item['weekStart'],
                        $actor,
                        $batchId,
                        $compensationDecisions,
                        $proposals,
                    );
                    foreach ($reservations as $reservation) {
                        $compensationResults[] = [
                            'employee_id' => (int) $reservation->employee_id,
                            'week_start' => $item['weekStart'],
                            'reservation_id' => (int) $reservation->id,
                            'seconds' => (int) $reservation->seconds,
                        ];
                    }
                }

                foreach ($this->pendingBalanceRefresh as $refresh) {
                    $this->balances->refreshAfterSchedulePublish(
                        $refresh['company_id'],
                        $refresh['employee_ids'],
                        $refresh['period_start'],
                        $refresh['period_end'],
                        $actor,
                    );
                }
                $this->pendingBalanceRefresh = [];

                WorkforceAuditLog::create([
                    'company_id' => $store->company_id,
                    'store_id' => $store->id,
                    'actor_user_id' => $actor->id,
                    'action' => 'schedule.batch_published',
                    'subject_type' => Store::class,
                    'subject_id' => $store->id,
                    'before' => null,
                    'after' => [
                        'batch_id' => $batchId,
                        'weeks' => $normalized,
                        'published_version_ids' => collect($publishedVersions)->pluck('id')->all(),
                        'compensations' => $compensationResults,
                    ],
                    'ip_address' => request()->ip(),
                    'user_agent' => request()->userAgent(),
                ]);

                return [
                    'batch_id' => $batchId,
                    'published' => $publishedVersions,
                    'weeks' => $normalized,
                    'compensations' => $compensationResults,
                ];
            });
        } finally {
            $this->pendingBalanceRefresh = [];
        }
    }

    /**
     * Resume de revisión previa (sin publicar).
     *
     * @param  list<string>  $weekStarts
     * @return array{
     *     store_id: int,
     *     store_name: string,
     *     period_start: string,
     *     period_end: string,
     *     weeks: list<array<string, mixed>>,
     *     totals: array<string, int>,
     *     blocking_errors: list<string>,
     *     warnings: list<string>,
     *     compensations: list<array<string, mixed>>,
     * }
     */
    public function review(Store $store, array $weekStarts, User $actor): array
    {
        $normalized = collect($weekStarts)
            ->map(fn ($d) => $this->plans->weekBounds(CarbonImmutable::parse($d, 'Europe/Madrid'))[0]->toDateString())
            ->unique()
            ->sort()
            ->values();

        $weeks = [];
        $totals = [
            'employees_affected' => 0,
            'shifts_added' => 0,
            'shifts_modified' => 0,
            'shifts_removed' => 0,
            'absences_added' => 0,
            'absences_modified' => 0,
            'absences_removed' => 0,
        ];
        $employees = [];
        $blocking = [];
        $warnings = [];
        $proposalWeeks = [];
        $storeEmployees = $this->plans->employeesForStore($store);

        foreach ($normalized as $weekStart) {
            [$start, $end] = $this->plans->weekBounds(CarbonImmutable::parse($weekStart, 'Europe/Madrid'));
            $bundle = $this->plans->getOrCreateDraft($store, $start, $actor);
            $draft = $bundle['draft']->load(['shifts.slots', 'shifts.employee', 'absences.type', 'absences.employee']);
            $published = $bundle['plan']->publishedVersion();
            if ($published) {
                $published->load(['shifts.slots', 'shifts.employee', 'absences.type', 'absences.employee']);
            }
            $status = $this->diff->statusForVersions($draft, $published);
            $diff = $this->diff->diff($draft, $published);

            if (! SchedulePlanUiStatus::isPublishable($status['status'])) {
                $blocking[] = sprintf('%s–%s: %s', $start->format('d/m/Y'), $end->format('d/m/Y'), $status['label']);
            }

            foreach ($diff['shifts'] as $row) {
                if (! empty($row['employee'])) {
                    $employees[$row['employee']] = true;
                }
            }
            foreach ($diff['absences'] as $row) {
                if (! empty($row['employee'])) {
                    $employees[$row['employee']] = true;
                }
            }

            foreach (['shifts_added', 'shifts_modified', 'shifts_removed', 'absences_added', 'absences_modified', 'absences_removed'] as $k) {
                $totals[$k] += $diff['summary'][$k];
            }

            $weeks[] = [
                'week_start' => $start->toDateString(),
                'week_end' => $end->toDateString(),
                'label' => $start->format('d/m/Y').' – '.$end->format('d/m/Y'),
                'status' => $status['status'],
                'status_label' => $status['label'],
                'fingerprint' => $status['fingerprint_draft'],
                'diff' => $diff,
                'publishable' => SchedulePlanUiStatus::isPublishable($status['status']),
            ];

            $proposalWeeks[] = [
                'week_start' => $start->toDateString(),
                'week_end' => $end->toDateString(),
                'draft' => $draft,
                'employees' => $storeEmployees,
            ];
        }

        $totals['employees_affected'] = count($employees);
        $compensations = $this->compensations->proposeForPublishBatch($store, $proposalWeeks);
        foreach ($compensations as $proposal) {
            if (($proposal['status'] ?? '') === 'needs_review') {
                $warnings[] = sprintf(
                    '%s (%s): compensación pendiente de revisión.',
                    $proposal['employee_name'] ?? 'Empleado',
                    $proposal['week_start'] ?? '',
                );
            }
        }

        $periodStart = $normalized->isEmpty()
            ? null
            : $this->plans->weekBounds(CarbonImmutable::parse($normalized->first(), 'Europe/Madrid'))[0]->toDateString();
        $periodEnd = $normalized->isEmpty()
            ? null
            : $this->plans->weekBounds(CarbonImmutable::parse($normalized->last(), 'Europe/Madrid'))[1]->toDateString();

        return [
            'store_id' => (int) $store->id,
            'store_name' => (string) $store->name,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'weeks' => $weeks,
            'totals' => $totals,
            'blocking_errors' => $blocking,
            'warnings' => $warnings,
            'compensations' => $compensations,
        ];
    }

    /**
     * Semanas de un mes natural (+ bordes) con estado de publicación.
     *
     * @return list<array<string, mixed>>
     */
    public function weeksForMonth(Store $store, CarbonImmutable $monthAnchor, User $actor): array
    {
        $monthStart = $monthAnchor->startOfMonth();
        $cursor = $monthStart->startOfWeek(CarbonImmutable::MONDAY);
        $last = $monthStart->endOfMonth()->startOfWeek(CarbonImmutable::MONDAY);
        $out = [];

        while ($cursor->lte($last)) {
            [$start, $end] = $this->plans->weekBounds($cursor);
            $plan = WorkforceSchedulePlan::query()
                ->where('store_id', $store->id)
                ->whereDate('period_start', $start->toDateString())
                ->first();

            if ($plan) {
                $status = $this->diff->statusForPlan($plan);
                $draft = $plan->draftVersion();
                $published = $plan->publishedVersion();
            } else {
                $status = [
                    'status' => SchedulePlanUiStatus::UNPLANNED,
                    'label' => SchedulePlanUiStatus::label(SchedulePlanUiStatus::UNPLANNED),
                    'fingerprint_draft' => null,
                    'fingerprint_published' => null,
                    'is_empty' => true,
                    'has_published' => false,
                ];
                $draft = null;
                $published = null;
            }

            $out[] = [
                'week_start' => $start->toDateString(),
                'week_end' => $end->toDateString(),
                'label' => $start->format('d/m/Y').' – '.$end->format('d/m/Y'),
                'status' => $status['status'],
                'status_label' => $status['label'],
                'badge_classes' => SchedulePlanUiStatus::badgeClasses($status['status']),
                'publishable' => SchedulePlanUiStatus::isPublishable($status['status']),
                'fingerprint' => $status['fingerprint_draft'],
                'draft_version' => $draft?->version,
                'published_version' => $published?->version,
                'in_month' => $start->month === $monthStart->month || $end->month === $monthStart->month,
            ];
            $cursor = $cursor->addWeek();
        }

        return $out;
    }

    private function publishOneInsideTransaction(
        WorkforceSchedulePlanVersion $draft,
        User $actor,
        ?string $batchId,
        ?string $notes,
    ): WorkforceSchedulePlanVersion {
        $draft->loadMissing(['plan', 'shifts.slots', 'absences']);
        $plan = $draft->plan;

        $previousPublished = $plan->versions()
            ->where('status', 'published')
            ->orderByDesc('version')
            ->with(['absences', 'shifts'])
            ->first();

        $employeeIds = $draft->absences->pluck('employee_id')
            ->merge($draft->shifts->pluck('employee_id'))
            ->merge($previousPublished?->absences->pluck('employee_id') ?? [])
            ->merge($previousPublished?->shifts->pluck('employee_id') ?? [])
            ->filter()
            ->unique()
            ->values();

        $plan->versions()
            ->where('status', 'published')
            ->update(['status' => 'archived']);

        $draft->status = 'published';
        $draft->published_by = $actor->id;
        $draft->published_at = now();
        $draft->notes = $notes ?? $draft->notes;
        $draft->publish_batch_id = $batchId;
        $draft->save();

        WorkforceShift::query()
            ->where('plan_version_id', $draft->id)
            ->delete();

        foreach ($draft->shifts as $scheduleShift) {
            if ($scheduleShift->employee_id === null) {
                continue;
            }
            foreach ($scheduleShift->slots as $slot) {
                WorkforceShift::create([
                    'uuid' => (string) Str::uuid(),
                    'company_id' => $plan->company_id,
                    'store_id' => $scheduleShift->store_id,
                    'employee_id' => $scheduleShift->employee_id,
                    'schedule_role_id' => $scheduleShift->schedule_role_id,
                    'plan_version_id' => $draft->id,
                    'schedule_shift_id' => $scheduleShift->id,
                    'starts_at' => $slot->starts_at,
                    'ends_at' => $slot->ends_at,
                    'timezone' => $plan->timezone ?: 'Europe/Madrid',
                    'status' => 'scheduled',
                    'notes' => $scheduleShift->notes,
                    'created_by' => $actor->id,
                ]);
            }
        }

        $newDraft = WorkforceSchedulePlanVersion::create([
            'plan_id' => $plan->id,
            'status' => 'draft',
            'version' => ((int) $plan->versions()->max('version')) + 1,
            'created_by' => $actor->id,
        ]);

        $this->plans->cloneVersionContents($draft, $newDraft);

        WorkforceAuditLog::create([
            'company_id' => $plan->company_id,
            'store_id' => $plan->store_id,
            'actor_user_id' => $actor->id,
            'action' => 'schedule.published',
            'subject_type' => WorkforceSchedulePlanVersion::class,
            'subject_id' => $draft->id,
            'before' => null,
            'after' => [
                'published_version' => $draft->version,
                'new_draft' => $newDraft->id,
                'batch_id' => $batchId,
            ],
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);

        $periodStart = $plan->period_start instanceof \DateTimeInterface
            ? $plan->period_start->format('Y-m-d')
            : (string) $plan->period_start;
        $periodEnd = $plan->period_end instanceof \DateTimeInterface
            ? $plan->period_end->format('Y-m-d')
            : (string) $plan->period_end;

        app(WorkdayValidationService::class)->onPlanPublished(
            (int) $plan->company_id,
            (int) $plan->store_id,
            $periodStart,
            $periodEnd,
            (int) $draft->id,
            $actor,
        );

        $this->pendingBalanceRefresh[] = [
            'company_id' => (int) $plan->company_id,
            'employee_ids' => $employeeIds->map(fn ($id) => (int) $id)->all(),
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
        ];

        return $draft->fresh();
    }
}
