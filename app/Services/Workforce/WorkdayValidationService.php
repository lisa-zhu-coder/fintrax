<?php

namespace App\Services\Workforce;

use App\Models\Employee;
use App\Models\User;
use App\Models\WorkforceAuditLog;
use App\Models\WorkforcePunchCorrection;
use App\Models\WorkforceWorkday;
use App\Models\WorkforceWorkdayValidation;
use App\Models\WorkforceWorkdayValidationEvent;
use App\Support\Workforce\WorkforceDateTime;
use App\Workforce\CorrectionAction;
use App\Workforce\CorrectionStatus;
use App\Workforce\PunchType;
use App\Workforce\ValidationMatchStatus;
use App\Workforce\ValidationStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class WorkdayValidationService
{
    public function __construct(
        private readonly WorkdayShiftMatchingService $matching,
        private readonly WorkdayValidationAssembler $assembler,
        private readonly EffectiveWorkdayService $effective,
        private readonly PunchCorrectionService $corrections,
        private readonly MonthlyLaborBalanceRefresher $monthlyRefresh,
    ) {}

    /**
     * @param  array{
     *   company_id: int,
     *   store_id: int,
     *   employee_id: int,
     *   work_date: string,
     *   workday_id?: int|null,
     *   proposal_intervals?: list<array>,
     *   proposal_breaks?: list<array>,
     *   confirmed_schedule_shift_ids?: list<int>,
     *   notes?: string|null,
     *   lock_version?: int|null
     * }  $input
     */
    public function propose(User $actor, array $input): WorkforceWorkdayValidation
    {
        return DB::transaction(function () use ($actor, $input) {
            $row = $this->findOrCreateRow($input);
            $this->assertLock($row, $input['lock_version'] ?? null);

            $workday = ! empty($input['workday_id'])
                ? WorkforceWorkday::query()->with(['punchEvents', 'corrections'])->find($input['workday_id'])
                : ($row->workday_id ? WorkforceWorkday::query()->with(['punchEvents', 'corrections'])->find($row->workday_id) : null);

            $workDate = CarbonImmutable::parse($input['work_date'], WorkforceDateTime::DEFAULT_TZ);
            $version = $this->matching->resolvePlanVersionForDate(
                (int) $input['company_id'],
                (int) $input['store_id'],
                $workDate
            );

            $match = $workday
                ? $this->matching->matchWorkday($workday, $version)
                : $this->matching->matchInterval(
                    (int) $input['company_id'],
                    (int) $input['store_id'],
                    (int) $input['employee_id'],
                    $workDate->setTime(0, 0),
                    $workDate->setTime(23, 59, 59),
                    $version,
                );

            $manualWithoutPunches = (bool) ($input['manual_without_punches'] ?? false);
            $withoutWorkday = ! $workday;
            $plannedDayShiftIds = $this->plannedShiftIdsFromSnapshot($match['planned_snapshot'] ?? []);

            $confirmed = $input['confirmed_schedule_shift_ids'] ?? null;
            $matchStatus = $match['match_status'];
            $confirmedIds = null;

            if (is_array($confirmed) && $confirmed !== []) {
                if ($match['match_status'] === ValidationMatchStatus::AMBIGUOUS
                    || $match['match_status'] === ValidationMatchStatus::MATCHED
                    || $match['match_status'] === ValidationMatchStatus::UNMATCHED
                    || ($manualWithoutPunches || $withoutWorkday)) {
                    // Sin fichajes: los turnos válidos son los planificados del día (snapshot),
                    // no solo el solape por ventana de fichaje (que puede diferir o estar vacío).
                    $allowedCandidates = $match['candidates'];
                    if (($manualWithoutPunches || $withoutWorkday) && $plannedDayShiftIds !== []) {
                        $allowedCandidates = $this->candidatesForPlannedShiftIds(
                            $plannedDayShiftIds,
                            $match['candidates'],
                            $match['planned_snapshot'] ?? []
                        );
                    }

                    if ($allowedCandidates === [] && ! ($manualWithoutPunches || $withoutWorkday)) {
                        throw ValidationException::withMessages([
                            'confirmed_schedule_shift_ids' => 'No hay turnos candidatos que confirmar para esta jornada.',
                        ]);
                    }

                    if ($allowedCandidates === [] && ($manualWithoutPunches || $withoutWorkday)) {
                        // Confirmación/propuesta sin plan: no asociar turno arbitrario.
                        $confirmedIds = null;
                    } else {
                        try {
                            $confirmedIds = $this->matching->assertConfirmable($confirmed, $allowedCandidates);
                            $matchStatus = ValidationMatchStatus::CONFIRMED;
                        } catch (\InvalidArgumentException $e) {
                            // Si la UI envió IDs obsoletos (p. ej. tras republicar) y hay un único
                            // turno planificado ese día, usar esa referencia estable.
                            if (($manualWithoutPunches || $withoutWorkday) && count($plannedDayShiftIds) === 1) {
                                $confirmedIds = $plannedDayShiftIds;
                                $matchStatus = ValidationMatchStatus::CONFIRMED;
                            } elseif (($manualWithoutPunches || $withoutWorkday) && $plannedDayShiftIds !== []) {
                                $intersect = array_values(array_intersect(
                                    array_map('intval', $confirmed),
                                    $plannedDayShiftIds
                                ));
                                if ($intersect !== []) {
                                    $confirmedIds = $intersect;
                                    $matchStatus = ValidationMatchStatus::CONFIRMED;
                                } else {
                                    throw ValidationException::withMessages([
                                        'confirmed_schedule_shift_ids' => $e->getMessage(),
                                    ]);
                                }
                            } else {
                                throw ValidationException::withMessages([
                                    'confirmed_schedule_shift_ids' => $e->getMessage(),
                                ]);
                            }
                        }
                    }
                }
            } elseif ($match['match_status'] === ValidationMatchStatus::MATCHED) {
                $confirmedIds = [(int) $match['candidates'][0]['schedule_shift_id']];
            } elseif ($match['match_status'] === ValidationMatchStatus::AMBIGUOUS) {
                if ($manualWithoutPunches && count($plannedDayShiftIds) === 1) {
                    $confirmedIds = $plannedDayShiftIds;
                    $matchStatus = ValidationMatchStatus::CONFIRMED;
                } elseif ($manualWithoutPunches && $plannedDayShiftIds !== []) {
                    // Varios turnos el mismo día sin fichajes: asociar todos los planificados del día
                    // (referencia estable); no exigir coincidencia con fichajes inexistentes.
                    $confirmedIds = $plannedDayShiftIds;
                    $matchStatus = ValidationMatchStatus::CONFIRMED;
                } else {
                    throw ValidationException::withMessages([
                        'confirmed_schedule_shift_ids' => 'La asociación es ambigua: confirma manualmente el turno aplicable.',
                    ]);
                }
            } elseif ($manualWithoutPunches && count($plannedDayShiftIds) === 1) {
                $confirmedIds = $plannedDayShiftIds;
                $matchStatus = ValidationMatchStatus::CONFIRMED;
            }

            $before = $row->toArray();
            $row->workday_id = $workday?->id ?? $row->workday_id;
            $row->plan_version_id = $match['plan_version_id'];
            $row->match_status = $matchStatus;
            $row->matched_schedule_shift_ids = collect($match['candidates'])->pluck('schedule_shift_id')->all();
            $row->confirmed_schedule_shift_ids = $confirmedIds;
            $row->planned_snapshot = $match['planned_snapshot'];
            $row->proposal_intervals = $input['proposal_intervals'] ?? $row->proposal_intervals;
            $row->proposal_breaks = $input['proposal_breaks'] ?? $row->proposal_breaks;
            if (array_key_exists('proposal_rule_meta', $input)) {
                $row->proposal_rule_meta = $input['proposal_rule_meta'];
            }
            if (array_key_exists('time_control_config_id', $input)) {
                $row->time_control_config_id = $input['time_control_config_id'];
            } elseif (! $row->time_control_config_id) {
                $resolved = app(TimeControlRulesService::class)->resolvedRules(
                    (int) $input['company_id'],
                    (int) $input['store_id']
                );
                $row->time_control_config_id = $resolved['config_id'];
                if (! $row->proposal_rule_meta) {
                    $row->proposal_rule_meta = [
                        'scope' => $resolved['scope'],
                        'version' => $resolved['version'],
                        'frozen_at' => now()->toIso8601String(),
                    ];
                }
            }
            $row->notes = $input['notes'] ?? $row->notes;
            $row->proposed_by = $actor->id;
            $row->proposed_at = now();
            $row->status = $this->statusAfterPropose($row, $workday);
            $row->lock_version = (int) $row->lock_version + 1;
            $row->save();

            $this->recordEvent($row, $actor, 'propose', $before, $row->toArray());
            $this->audit($row, $actor, 'validation.proposed', $before, $row->toArray());

            return $row->fresh(['events']);
        });
    }

    /**
     * Propone horas distintas del efectivo y, si hace falta, crea correcciones 4.2.
     *
     * @param  array{
     *   company_id: int,
     *   store_id: int,
     *   employee_id: int,
     *   work_date: string,
     *   workday_id: int,
     *   proposal_intervals: list<array>,
     *   proposal_breaks?: list<array>,
     *   confirmed_schedule_shift_ids?: list<int>,
     *   reason: string,
     *   notes?: string|null,
     *   lock_version?: int|null
     * }  $input
     * @return array{validation: WorkforceWorkdayValidation, corrections: list<WorkforcePunchCorrection>}
     */
    public function confirmWithCorrections(User $actor, array $input): array
    {
        $reason = trim((string) ($input['reason'] ?? ''));
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'El motivo es obligatorio para alterar el horario efectivo.']);
        }

        $workday = WorkforceWorkday::query()
            ->with(['punchEvents', 'corrections'])
            ->findOrFail((int) $input['workday_id']);

        if ((int) $workday->company_id !== (int) $input['company_id']
            || (int) $workday->store_id !== (int) $input['store_id']
            || (int) $workday->employee_id !== (int) $input['employee_id']) {
            throw ValidationException::withMessages(['workday_id' => 'La jornada no coincide con empleado/establecimiento.']);
        }

        return DB::transaction(function () use ($actor, $input, $workday, $reason) {
            $validation = $this->propose($actor, array_merge($input, [
                'workday_id' => $workday->id,
            ]));

            $resolved = $this->effective->resolve($workday);
            $created = [];
            $diffs = $this->diffProposalVsEffective(
                $input['proposal_intervals'] ?? [],
                $input['proposal_breaks'] ?? [],
                $resolved
            );

            foreach ($diffs as $diff) {
                $created[] = $this->corrections->request($workday, $actor, array_merge($diff, [
                    'reason' => $reason,
                    'notes' => $input['notes'] ?? null,
                ]));
            }

            if ($created !== []) {
                $before = $validation->toArray();
                $validation->status = ValidationStatus::CORRECTION_PENDING;
                $validation->incident_flags = array_values(array_unique(array_merge(
                    $validation->incident_flags ?? [],
                    ['correction_pending']
                )));
                $validation->lock_version = (int) $validation->lock_version + 1;
                $validation->save();
                $this->recordEvent($validation, $actor, 'correction_linked', $before, [
                    'correction_ids' => collect($created)->pluck('id')->all(),
                ]);
            }

            return ['validation' => $validation->fresh(), 'corrections' => $created];
        });
    }

    /**
     * Confirma una jornada usando horas validadas sin crear ni alterar fichajes.
     * Obligatorio cuando faltan fichajes (u hay fichaje incompleto) y el responsable aporta motivo.
     *
     * @param  array{
     *   company_id: int,
     *   store_id: int,
     *   employee_id: int,
     *   work_date: string,
     *   workday_id?: int|null,
     *   proposal_intervals?: list<array>,
     *   proposal_breaks?: list<array>,
     *   confirmed_schedule_shift_ids?: list<int>,
     *   reason: string,
     *   notes?: string|null,
     *   lock_version?: int|null,
     *   acknowledge_non_working?: bool
     * }  $input
     */
    public function confirmManualWithoutPunches(User $actor, array $input): WorkforceWorkdayValidation
    {
        $reason = trim((string) ($input['reason'] ?? ''));
        if (mb_strlen($reason) < 5) {
            throw ValidationException::withMessages([
                'reason' => 'Indique el motivo (mín. 5 caracteres), p. ej. «Olvido de fichaje».',
            ]);
        }

        $this->assertPeriodOpenForMutation(
            (int) $input['company_id'],
            (string) $input['work_date']
        );

        return $this->monthlyRefresh->runBatched(function () use ($actor, $input, $reason) {
            $fresh = DB::transaction(function () use ($actor, $input, $reason) {
            $existing = WorkforceWorkdayValidation::query()
                ->where('company_id', $input['company_id'])
                ->where('store_id', $input['store_id'])
                ->where('employee_id', $input['employee_id'])
                ->whereDate('work_date', $input['work_date'])
                ->lockForUpdate()
                ->first();

            if ($existing?->status === ValidationStatus::RECONCILED) {
                throw ValidationException::withMessages(['status' => 'Esta jornada ya está conciliada.']);
            }
            if ($existing?->status === ValidationStatus::CORRECTION_PENDING) {
                throw ValidationException::withMessages(['status' => 'Tiene correcciones pendientes']);
            }

            $resolvedInput = $this->resolveManualConfirmShiftIds($input);

            // propose() valida el lock_version de entrada y lo incrementa.
            $validation = $this->propose($actor, array_merge($resolvedInput, [
                'notes' => $input['notes'] ?? null,
                'manual_without_punches' => true,
            ]));

            /** @var WorkforceWorkdayValidation $locked */
            $locked = WorkforceWorkdayValidation::query()->whereKey($validation->id)->lockForUpdate()->firstOrFail();

            $intervals = array_values(array_filter(
                $locked->proposal_intervals ?? [],
                fn ($i) => is_array($i) && (! empty($i['start']) || ! empty($i['starts_at'])) && (! empty($i['end']) || ! empty($i['ends_at']))
            ));
            $plannedIntervals = $locked->planned_snapshot['intervals'] ?? [];
            $plannedAbsences = $locked->planned_snapshot['absences'] ?? [];
            $acknowledgeNonWorking = (bool) ($input['acknowledge_non_working'] ?? false)
                || ($intervals === [] && $plannedIntervals === [] && $plannedAbsences !== []);

            if ($intervals === [] && ! $acknowledgeNonWorking) {
                throw ValidationException::withMessages([
                    'proposal_intervals' => 'Complete las horas validadas (o seleccione las planificadas) antes de confirmar.',
                ]);
            }

            if ($intervals !== []) {
                $this->assertValidProposalIntervals($intervals);
            }

            // No inventar fichajes: si hay workday, solo se usa como referencia; no se muta.
            $workday = $locked->workday_id
                ? WorkforceWorkday::query()->with(['punchEvents', 'corrections'])->find($locked->workday_id)
                : null;
            if ($workday) {
                $resolved = $this->effective->resolve($workday);
                if ($resolved['pending_corrections']->isNotEmpty()) {
                    throw ValidationException::withMessages(['status' => 'Corrección pendiente de aprobación']);
                }
            }

            $before = $locked->toArray();
            $flags = array_values(array_unique(array_merge(
                $locked->incident_flags ?? [],
                [$acknowledgeNonWorking ? 'confirmed_non_working_day' : 'manual_confirmation_without_punches']
            )));
            $locked->incident_flags = $flags;
            $locked->proposal_intervals = $intervals;
            if (array_key_exists('proposal_breaks', $input)) {
                $locked->proposal_breaks = $input['proposal_breaks'];
            }
            $locked->duration_seconds = $this->durationSecondsFromProposal($intervals, $locked->proposal_breaks ?? []);
            $baseNotes = is_string($locked->notes) ? preg_replace('/\n?Motivo:\s*.+$/u', '', $locked->notes) : '';
            $locked->notes = trim(($baseNotes ? rtrim($baseNotes)."\n" : '').'Motivo: '.$reason);
            $locked->status = ValidationStatus::RECONCILED;
            $locked->reconciled_by = $actor->id;
            $locked->reconciled_at = now();
            $locked->lock_version = (int) $locked->lock_version + 1;
            $locked->save();

            $after = array_merge($locked->toArray(), [
                'manual_reason' => $reason,
                'manual_confirmation' => true,
                'approved_intervals' => $intervals,
                'approved_breaks' => $locked->proposal_breaks ?? [],
            ]);

            $this->recordEvent($locked, $actor, 'manual_confirm_without_punches', $before, $after);
            $this->audit($locked, $actor, 'validation.manual_confirmed_without_punches', $before, $after);

            $this->recalculateDailyAfterValidation($locked, $actor);

            return $locked->fresh(['events']);
            });

            $this->deferMonthRefresh($fresh, $actor);

            return $fresh;
        });
    }

    public function reconcile(User $actor, WorkforceWorkdayValidation $validation, ?int $lockVersion = null): WorkforceWorkdayValidation
    {
        return $this->monthlyRefresh->runBatched(function () use ($actor, $validation, $lockVersion) {
            $fresh = DB::transaction(function () use ($actor, $validation, $lockVersion) {
            /** @var WorkforceWorkdayValidation $locked */
            $locked = WorkforceWorkdayValidation::query()->whereKey($validation->id)->lockForUpdate()->firstOrFail();
            $this->assertLock($locked, $lockVersion);
            $this->assertPeriodOpenForMutation(
                (int) $locked->company_id,
                CarbonImmutable::parse($locked->work_date)->toDateString()
            );

            if ($locked->status === ValidationStatus::RECONCILED) {
                throw ValidationException::withMessages(['status' => 'Esta jornada ya está conciliada.']);
            }

            $eligibility = $this->eligibilityForReconcile($locked);
            if (! $eligibility['ok']) {
                throw ValidationException::withMessages(['status' => $eligibility['reason']]);
            }

            $before = $locked->toArray();
            if (! empty($locked->proposal_intervals)) {
                $locked->duration_seconds = $this->durationSecondsFromProposal(
                    $locked->proposal_intervals,
                    $locked->proposal_breaks ?? []
                );
            }
            $locked->status = ValidationStatus::RECONCILED;
            $locked->reconciled_by = $actor->id;
            $locked->reconciled_at = now();
            $locked->lock_version = (int) $locked->lock_version + 1;
            $locked->save();

            $this->recordEvent($locked, $actor, 'reconcile', $before, $locked->toArray());
            $this->audit($locked, $actor, 'validation.reconciled', $before, $locked->toArray());

            $this->recalculateDailyAfterValidation($locked, $actor);
            $this->maybeConsumeScheduleCompensation($locked, $actor);

            return $locked->fresh();
            });

            $this->deferMonthRefresh($fresh, $actor);

            return $fresh;
        });
    }

    /**
     * @param  list<int>  $validationIds
     * @return array{reconciled: list<int>, excluded: list<array{id: int, reason: string}>}
     */
    public function reconcileBulk(User $actor, array $validationIds): array
    {
        return $this->monthlyRefresh->runBatched(function () use ($actor, $validationIds) {
            $reconciled = [];
            $excluded = [];

            foreach ($validationIds as $id) {
            $row = WorkforceWorkdayValidation::query()->find($id);
            if (! $row) {
                $excluded[] = ['id' => (int) $id, 'reason' => 'No encontrada'];
                continue;
            }
            $eligibility = $this->eligibilityForReconcile($row);
            if (! $eligibility['ok']) {
                $excluded[] = ['id' => (int) $id, 'reason' => $eligibility['reason']];
                $this->recordEvent($row, $actor, 'bulk_exclude', null, ['reason' => $eligibility['reason']]);
                continue;
            }
            try {
                $this->reconcile($actor, $row, $row->lock_version);
                $reconciled[] = (int) $id;
            } catch (ValidationException $e) {
                $excluded[] = ['id' => (int) $id, 'reason' => collect($e->errors())->flatten()->first() ?? 'No elegible'];
            }
            }

            return compact('reconciled', 'excluded');
        });
    }

    public function reopen(User $actor, WorkforceWorkdayValidation $validation, string $reason, bool $automatic = false): WorkforceWorkdayValidation
    {
        return $this->monthlyRefresh->runBatched(function () use ($actor, $validation, $reason, $automatic) {
            $fresh = DB::transaction(function () use ($actor, $validation, $reason, $automatic) {
            /** @var WorkforceWorkdayValidation $locked */
            $locked = WorkforceWorkdayValidation::query()->whereKey($validation->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== ValidationStatus::RECONCILED && $locked->status !== ValidationStatus::REOPENED) {
                // Permitir marcar reopened solo desde conciliada; si ya reopened, actualizar motivo.
                if ($locked->status !== ValidationStatus::REOPENED) {
                    throw ValidationException::withMessages(['status' => 'Solo se reabren jornadas conciliadas.']);
                }
            }

            $before = $locked->toArray();
            $locked->status = ValidationStatus::REOPENED;
            $locked->reopened_by = $actor->id;
            $locked->reopened_at = now();
            $locked->reopen_reason = $reason;
            $locked->reconciled_at = null;
            $locked->reconciled_by = null;
            $locked->lock_version = (int) $locked->lock_version + 1;
            $locked->save();

            $action = $automatic ? 'auto_reopen' : 'reopen';
            $this->recordEvent($locked, $actor, $action, $before, $locked->toArray());
            $this->audit($locked, $actor, 'validation.reopened', $before, $locked->toArray());

            // 4.4.2 — el resultado diario deja de ser vigente hasta un nuevo cálculo.
            app(DailyLaborCalculationService::class)->markOutdated(
                (int) $locked->company_id,
                (int) $locked->store_id,
                (int) $locked->employee_id,
                CarbonImmutable::parse($locked->work_date)->toDateString(),
                $actor,
                'Validación reabierta: resultado diario marcado como desactualizado.',
            );

            return $locked->fresh();
            });

            $this->deferMonthRefresh($fresh, $actor);

            return $fresh;
        });
    }

    public function onCorrectionApproved(WorkforceWorkday $workday, ?User $actor = null): void
    {
        $date = CarbonImmutable::parse($workday->opened_at, $workday->timezone ?: 'Europe/Madrid')->toDateString();

        // 4.4.2 — cualquier corrección aprobada invalida el resultado diario vigente.
        app(DailyLaborCalculationService::class)->markOutdated(
            (int) $workday->company_id,
            (int) $workday->store_id,
            (int) $workday->employee_id,
            $date,
            $actor,
            'Corrección de fichaje aprobada: resultado diario marcado como desactualizado.',
        );

        $row = WorkforceWorkdayValidation::query()
            ->where('company_id', $workday->company_id)
            ->where('store_id', $workday->store_id)
            ->where('employee_id', $workday->employee_id)
            ->whereDate('work_date', $date)
            ->where('status', ValidationStatus::RECONCILED)
            ->first();

        $this->monthlyRefresh->defer(
            (int) $workday->company_id,
            (int) $workday->employee_id,
            $date,
            $actor,
        );

        if (! $row) {
            // Si estaba en correction_pending, recalcular a with_differences/pending
            $pending = WorkforceWorkdayValidation::query()
                ->where('company_id', $workday->company_id)
                ->where('store_id', $workday->store_id)
                ->where('employee_id', $workday->employee_id)
                ->whereDate('work_date', $date)
                ->where('status', ValidationStatus::CORRECTION_PENDING)
                ->first();
            if ($pending) {
                $stillPending = WorkforcePunchCorrection::query()
                    ->where('workday_id', $workday->id)
                    ->where('status', CorrectionStatus::PENDING)
                    ->exists();
                if (! $stillPending) {
                    $pending->status = ValidationStatus::WITH_DIFFERENCES;
                    $pending->incident_flags = array_values(array_filter(
                        $pending->incident_flags ?? [],
                        fn ($f) => $f !== 'correction_pending'
                    ));
                    $pending->lock_version = (int) $pending->lock_version + 1;
                    $pending->save();
                    $this->recordEvent($pending, $actor, 'correction_resolved', null, ['status' => $pending->status]);
                }
            }

            $this->monthlyRefresh->flushIfIdle();

            return;
        }

        $systemActor = $actor ?? User::query()->find($row->reconciled_by) ?? User::query()->find($row->proposed_by);
        if (! $systemActor) {
            $this->monthlyRefresh->flushIfIdle();

            return;
        }

        $this->reopen(
            $systemActor,
            $row,
            'Reabierta automáticamente: se aprobó una corrección de fichaje posterior a la conciliación.',
            true
        );
    }

    public function onPlanPublished(int $companyId, int $storeId, string $periodStart, string $periodEnd, int $newPlanVersionId, User $actor): void
    {
        $rows = WorkforceWorkdayValidation::query()
            ->where('company_id', $companyId)
            ->where('store_id', $storeId)
            ->whereBetween('work_date', [$periodStart, $periodEnd])
            ->where('status', ValidationStatus::RECONCILED)
            ->where(function ($q) use ($newPlanVersionId) {
                $q->whereNull('plan_version_id')
                    ->orWhere('plan_version_id', '!=', $newPlanVersionId);
            })
            ->get();

        $this->monthlyRefresh->runBatched(function () use ($rows, $actor) {
            foreach ($rows as $row) {
                $this->reopen(
                    $actor,
                    $row,
                    'Reabierta automáticamente: se publicó una nueva versión del plan de la semana.',
                    true
                );
            }
        });
    }

    private function deferMonthRefresh(WorkforceWorkdayValidation $validation, ?User $actor): void
    {
        $workDate = $validation->work_date;
        $date = $workDate instanceof \DateTimeInterface
            ? CarbonImmutable::parse($workDate)->toDateString()
            : (string) $workDate;

        $this->monthlyRefresh->defer(
            (int) $validation->company_id,
            (int) $validation->employee_id,
            $date,
            $actor,
        );
    }

    /**
     * @return array{ok: bool, reason: string}
     */
    public function eligibilityForReconcile(WorkforceWorkdayValidation $row): array
    {
        if ($row->status === ValidationStatus::RECONCILED) {
            return ['ok' => false, 'reason' => 'Ya conciliada'];
        }
        if ($row->status === ValidationStatus::CORRECTION_PENDING) {
            return ['ok' => false, 'reason' => 'Tiene correcciones pendientes'];
        }
        if ($row->match_status === ValidationMatchStatus::AMBIGUOUS) {
            return ['ok' => false, 'reason' => 'Asociación turno-jornada ambigua'];
        }
        if ($row->match_status !== ValidationMatchStatus::CONFIRMED
            && $row->match_status !== ValidationMatchStatus::MATCHED
            && $row->match_status !== ValidationMatchStatus::NONE_PLANNED) {
            // unmatched with punches needs review
            if ($row->match_status === ValidationMatchStatus::UNMATCHED && $row->workday_id) {
                return ['ok' => false, 'reason' => 'Sin turno planificado coincidente'];
            }
        }

        if (! $row->workday_id) {
            // Bulk / reconcile estándar: no. Usar confirmación manual con motivo.
            return ['ok' => false, 'reason' => 'Sin fichajes — use confirmación manual con motivo'];
        }

        $workday = WorkforceWorkday::query()->with(['punchEvents', 'corrections'])->find($row->workday_id);
        if (! $workday) {
            return ['ok' => false, 'reason' => 'Jornada no encontrada'];
        }

        $resolved = $this->effective->resolve($workday);
        if ($resolved['pending_corrections']->isNotEmpty()) {
            return ['ok' => false, 'reason' => 'Corrección pendiente de aprobación'];
        }
        if (! $resolved['hours_consolidated']) {
            return ['ok' => false, 'reason' => 'Horas no consolidadas — use confirmación manual con motivo'];
        }

        // Si hay propuesta, debe coincidir con el efectivo (sin diferir silenciosamente)
        if (! empty($row->proposal_intervals)) {
            if (! $this->proposalEqualsEffective($row->proposal_intervals, $resolved)) {
                return ['ok' => false, 'reason' => 'La propuesta difiere del efectivo: usa confirmación con corrección'];
            }
        }

        if (! in_array($row->status, [
            ValidationStatus::NO_DISCREPANCY,
            ValidationStatus::PENDING,
            ValidationStatus::REOPENED,
            ValidationStatus::WITH_DIFFERENCES,
        ], true)) {
            // with_differences only if proposal equals effective after corrections
            if ($row->status === ValidationStatus::WITH_INCIDENT) {
                return ['ok' => false, 'reason' => 'Con incidencia abierta — use confirmación manual con motivo'];
            }
        }

        if ($row->status === ValidationStatus::WITH_DIFFERENCES && empty($row->proposal_intervals)) {
            return ['ok' => false, 'reason' => 'Hay diferencias sin propuesta de validación'];
        }

        return ['ok' => true, 'reason' => ''];
    }

    /**
     * ¿La fila requiere el flujo de confirmación manual (motivo obligatorio)?
     */
    public function requiresManualConfirmation(WorkforceWorkdayValidation $row): bool
    {
        if (! $row->workday_id) {
            return true;
        }
        $workday = WorkforceWorkday::query()->with(['punchEvents', 'corrections'])->find($row->workday_id);
        if (! $workday) {
            return true;
        }
        $resolved = $this->effective->resolve($workday);

        return ! $resolved['hours_consolidated']
            || ! empty($resolved['effective_summary']['is_incomplete']);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function findOrCreateRow(array $input): WorkforceWorkdayValidation
    {
        $existing = WorkforceWorkdayValidation::query()
            ->where('company_id', $input['company_id'])
            ->where('store_id', $input['store_id'])
            ->where('employee_id', $input['employee_id'])
            ->whereDate('work_date', $input['work_date'])
            ->lockForUpdate()
            ->first();

        if ($existing) {
            return $existing;
        }

        return WorkforceWorkdayValidation::create([
            'company_id' => $input['company_id'],
            'store_id' => $input['store_id'],
            'employee_id' => $input['employee_id'],
            'work_date' => $input['work_date'],
            'workday_id' => $input['workday_id'] ?? null,
            'status' => ValidationStatus::PENDING,
            'match_status' => ValidationMatchStatus::UNMATCHED,
            'lock_version' => 1,
        ]);
    }

    private function assertLock(WorkforceWorkdayValidation $row, mixed $lockVersion): void
    {
        if ($lockVersion === null) {
            return;
        }
        if ((int) $lockVersion !== (int) $row->lock_version) {
            throw ValidationException::withMessages([
                'lock_version' => 'La validación fue modificada por otro usuario. Recarga e inténtalo de nuevo.',
            ]);
        }
    }

    private function assertPeriodOpenForMutation(int $companyId, string $workDate): void
    {
        if (app(WorkdayValidationAssembler::class)->isPeriodClosed($companyId, $workDate)) {
            throw ValidationException::withMessages([
                'period' => 'El período está cerrado. Reábralo antes de confirmar jornadas.',
            ]);
        }
    }

    private function statusAfterPropose(WorkforceWorkdayValidation $row, ?WorkforceWorkday $workday): string
    {
        if ($row->match_status === ValidationMatchStatus::AMBIGUOUS && empty($row->confirmed_schedule_shift_ids)) {
            return ValidationStatus::WITH_INCIDENT;
        }
        if (! $workday) {
            // Sin fichajes: no bloquear como incidencia dura si hay propuesta o día no laboral.
            if (! empty($row->proposal_intervals)) {
                return ValidationStatus::WITH_DIFFERENCES;
            }
            $planned = $row->planned_snapshot['intervals'] ?? [];
            $absences = $row->planned_snapshot['absences'] ?? [];
            if ($planned === [] && $absences !== []) {
                return ValidationStatus::PENDING;
            }

            return ValidationStatus::PENDING;
        }
        $resolved = $this->effective->resolve($workday);
        if ($resolved['pending_corrections']->isNotEmpty()) {
            return ValidationStatus::CORRECTION_PENDING;
        }
        if (! $resolved['hours_consolidated']) {
            // Fichaje incompleto: permitir propuesta manual (no cierra como incidencia dura).
            if (! empty($row->proposal_intervals)) {
                return ValidationStatus::WITH_DIFFERENCES;
            }

            return ValidationStatus::WITH_INCIDENT;
        }
        if (! empty($row->proposal_intervals) && ! $this->proposalEqualsEffective($row->proposal_intervals, $resolved)) {
            return ValidationStatus::WITH_DIFFERENCES;
        }
        if (! empty($row->proposal_intervals) && $this->proposalEqualsEffective($row->proposal_intervals, $resolved)) {
            return ValidationStatus::NO_DISCREPANCY;
        }

        return ValidationStatus::PENDING;
    }

    /**
     * Sin fichajes: asociar a los turnos planificados del día (referencia estable),
     * descartando IDs obsoletos que la UI pueda arrastrar tras un republicado.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function resolveManualConfirmShiftIds(array $input): array
    {
        $workDate = CarbonImmutable::parse((string) $input['work_date'], WorkforceDateTime::DEFAULT_TZ);
        $version = $this->matching->resolvePlanVersionForDate(
            (int) $input['company_id'],
            (int) $input['store_id'],
            $workDate
        );

        if (! $version) {
            $input['confirmed_schedule_shift_ids'] = [];

            return $input;
        }

        $snapshot = $this->matching->buildPlannedSnapshot(
            $version,
            (int) $input['employee_id'],
            (int) $input['store_id'],
            $workDate->setTime(0, 0),
        );
        $plannedIds = $this->plannedShiftIdsFromSnapshot($snapshot);
        $requested = array_values(array_filter(array_map(
            'intval',
            is_array($input['confirmed_schedule_shift_ids'] ?? null)
                ? $input['confirmed_schedule_shift_ids']
                : []
        )));

        if ($plannedIds === []) {
            $input['confirmed_schedule_shift_ids'] = [];

            return $input;
        }

        $intersect = array_values(array_intersect($requested, $plannedIds));
        $input['confirmed_schedule_shift_ids'] = $intersect !== [] ? $intersect : $plannedIds;

        return $input;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return list<int>
     */
    private function plannedShiftIdsFromSnapshot(array $snapshot): array
    {
        return collect($snapshot['intervals'] ?? [])
            ->pluck('schedule_shift_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Construye candidatos confirmables a partir de los turnos planificados del día.
     *
     * @param  list<int>  $plannedShiftIds
     * @param  list<array<string, mixed>>  $matchCandidates
     * @param  array<string, mixed>  $snapshot
     * @return list<array<string, mixed>>
     */
    private function candidatesForPlannedShiftIds(array $plannedShiftIds, array $matchCandidates, array $snapshot): array
    {
        $byId = [];
        foreach ($matchCandidates as $candidate) {
            $id = (int) ($candidate['schedule_shift_id'] ?? 0);
            if ($id > 0) {
                $byId[$id] = $candidate;
            }
        }

        foreach ($plannedShiftIds as $id) {
            if (isset($byId[$id])) {
                continue;
            }
            $slots = collect($snapshot['intervals'] ?? [])
                ->filter(fn ($iv) => (int) ($iv['schedule_shift_id'] ?? 0) === $id)
                ->map(fn ($iv) => [
                    'starts_at' => $iv['starts_at'] ?? null,
                    'ends_at' => $iv['ends_at'] ?? null,
                ])
                ->values()
                ->all();

            $byId[$id] = [
                'schedule_shift_id' => $id,
                'slots' => $slots,
                'overlap_seconds' => 0,
                'from_planned_day' => true,
            ];
        }

        return array_values(array_intersect_key(
            $byId,
            array_flip($plannedShiftIds)
        ));
    }

    /**
     * @param  list<array<string, mixed>>  $intervals
     */
    private function assertValidProposalIntervals(array $intervals): void
    {
        if ($intervals === []) {
            return;
        }

        $tz = WorkforceDateTime::DEFAULT_TZ;
        $normalized = [];

        foreach ($intervals as $idx => $interval) {
            $start = WorkforceDateTime::proposalToUtc($interval['start'] ?? $interval['starts_at'] ?? null, $tz);
            $end = WorkforceDateTime::proposalToUtc($interval['end'] ?? $interval['ends_at'] ?? null, $tz);
            if (! $start || ! $end) {
                throw ValidationException::withMessages([
                    'proposal_intervals' => 'Hay intervalos incompletos en las horas validadas.',
                ]);
            }
            // Turno nocturno: si la salida queda ≤ entrada, asumir +1 día civil.
            if ($end->lessThanOrEqualTo($start)) {
                $end = $end->addDay();
            }
            if ($end->lessThanOrEqualTo($start)) {
                throw ValidationException::withMessages([
                    'proposal_intervals' => 'Intervalo inválido: la salida debe ser posterior a la entrada (índice '.($idx + 1).').',
                ]);
            }
            $normalized[] = ['start' => $start, 'end' => $end];
        }

        usort($normalized, fn ($a, $b) => $a['start']->timestamp <=> $b['start']->timestamp);
        for ($i = 1; $i < count($normalized); $i++) {
            if ($normalized[$i]['start']->lessThan($normalized[$i - 1]['end'])) {
                throw ValidationException::withMessages([
                    'proposal_intervals' => 'Los intervalos validados se solapan.',
                ]);
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $intervals
     * @param  list<array<string, mixed>>  $breaks
     */
    private function durationSecondsFromProposal(array $intervals, array $breaks = []): int
    {
        $tz = WorkforceDateTime::DEFAULT_TZ;
        $total = 0;
        foreach ($intervals as $interval) {
            $start = WorkforceDateTime::proposalToUtc($interval['start'] ?? $interval['starts_at'] ?? null, $tz);
            $end = WorkforceDateTime::proposalToUtc($interval['end'] ?? $interval['ends_at'] ?? null, $tz);
            if (! $start || ! $end) {
                continue;
            }
            if ($end->lessThanOrEqualTo($start)) {
                $end = $end->addDay();
            }
            $total += max(0, $end->getTimestamp() - $start->getTimestamp());
        }

        $breakSeconds = 0;
        foreach ($breaks as $break) {
            if (isset($break['minutes'])) {
                $breakSeconds += ((int) $break['minutes']) * 60;
                continue;
            }
            $bStart = WorkforceDateTime::proposalToUtc($break['start'] ?? null, $tz);
            $bEnd = WorkforceDateTime::proposalToUtc($break['end'] ?? null, $tz);
            if ($bStart && $bEnd && $bEnd->greaterThan($bStart)) {
                $breakSeconds += $bEnd->getTimestamp() - $bStart->getTimestamp();
            }
        }

        // Los minutos de descanso validados se restan solo informativamente del cómputo de duración
        // si se aportan como minutes; el cálculo diario aplica la política laboral.
        return max(0, $total);
    }

    private function recalculateDailyAfterValidation(WorkforceWorkdayValidation $locked, User $actor): void
    {
        $employee = Employee::query()->find($locked->employee_id);
        if (! $employee) {
            return;
        }

        try {
            app(DailyLaborCalculationService::class)->calculate(
                $employee,
                (int) $locked->store_id,
                CarbonImmutable::parse($locked->work_date)->toDateString(),
                $actor,
                true,
            );
        } catch (ValidationException $e) {
            // Período cerrado u otro bloqueo: marcar outdated si existe.
            app(DailyLaborCalculationService::class)->markOutdated(
                (int) $locked->company_id,
                (int) $locked->store_id,
                (int) $locked->employee_id,
                CarbonImmutable::parse($locked->work_date)->toDateString(),
                $actor,
                'Validación conciliada: no se pudo recalcular el diario ('.$e->getMessage().').',
            );
        }
    }

    /**
     * @param  list<array>  $proposalIntervals
     * @param  array<string, mixed>  $resolved
     */
    private function proposalEqualsEffective(array $proposalIntervals, array $resolved): bool
    {
        $summary = $resolved['effective_summary'] ?? [];
        $in = $summary['clock_in'] ?? null;
        $out = $summary['clock_out'] ?? null;
        if (! $in || ! $out || $proposalIntervals === []) {
            return false;
        }
        $tz = WorkforceDateTime::DEFAULT_TZ;
        $first = $proposalIntervals[0];
        $last = $proposalIntervals[array_key_last($proposalIntervals)];
        $pIn = WorkforceDateTime::proposalToUtc($first['start'] ?? $first['starts_at'] ?? null, $tz);
        $pOut = WorkforceDateTime::proposalToUtc($last['end'] ?? $last['ends_at'] ?? null, $tz);
        $eIn = WorkforceDateTime::instant($in);
        $eOut = WorkforceDateTime::instant($out);
        if (! $pIn || ! $pOut || ! $eIn || ! $eOut) {
            return false;
        }

        return $pIn->format('Y-m-d H:i') === $eIn->format('Y-m-d H:i')
            && $pOut->format('Y-m-d H:i') === $eOut->format('Y-m-d H:i');
    }

    /**
     * Genera payloads de corrección 4.2 mínimos para alinear efectivo con la propuesta.
     *
     * @param  list<array>  $intervals
     * @param  list<array>  $breaks
     * @param  array<string, mixed>  $resolved
     * @return list<array<string, mixed>>
     */
    private function diffProposalVsEffective(array $intervals, array $breaks, array $resolved): array
    {
        $summary = $resolved['effective_summary'] ?? [];
        $events = collect($resolved['effective_events'] ?? [])->where('voided', false)->values();
        $diffs = [];

        $tz = WorkforceDateTime::DEFAULT_TZ;
        if ($intervals !== []) {
            $first = $intervals[0];
            $last = $intervals[array_key_last($intervals)];
            $wantIn = WorkforceDateTime::proposalToUtc($first['start'] ?? $first['starts_at'] ?? null, $tz);
            $wantOut = WorkforceDateTime::proposalToUtc($last['end'] ?? $last['ends_at'] ?? null, $tz);
            $haveIn = $summary['clock_in'] ?? null;
            $haveOut = $summary['clock_out'] ?? null;

            $inEvent = $events->first(fn ($e) => ($e['type'] ?? null) === PunchType::CLOCK_IN);
            $outEvent = $events->last(fn ($e) => ($e['type'] ?? null) === PunchType::CLOCK_OUT);

            if ($wantIn) {
                $wantInLocal = $wantIn->timezone($tz)->format('Y-m-d H:i:s');
                if (! $haveIn) {
                    $diffs[] = [
                        'action' => CorrectionAction::INSERT,
                        'corrected_type' => PunchType::CLOCK_IN,
                        'corrected_at' => $wantInLocal,
                    ];
                } elseif (WorkforceDateTime::formatLocal($haveIn, 'Y-m-d H:i', $tz) !== $wantIn->timezone($tz)->format('Y-m-d H:i')) {
                    if (! empty($inEvent['punch_event_id']) && empty($inEvent['is_virtual'])) {
                        $diffs[] = [
                            'action' => CorrectionAction::AMEND,
                            'punch_event_id' => $inEvent['punch_event_id'],
                            'corrected_type' => PunchType::CLOCK_IN,
                            'corrected_at' => $wantInLocal,
                        ];
                    } else {
                        $diffs[] = [
                            'action' => CorrectionAction::INSERT,
                            'corrected_type' => PunchType::CLOCK_IN,
                            'corrected_at' => $wantInLocal,
                        ];
                    }
                }
            }

            if ($wantOut) {
                $wantOutLocal = $wantOut->timezone($tz)->format('Y-m-d H:i:s');
                if (! $haveOut) {
                    $diffs[] = [
                        'action' => CorrectionAction::INSERT,
                        'corrected_type' => PunchType::CLOCK_OUT,
                        'corrected_at' => $wantOutLocal,
                    ];
                } elseif (WorkforceDateTime::formatLocal($haveOut, 'Y-m-d H:i', $tz) !== $wantOut->timezone($tz)->format('Y-m-d H:i')) {
                    if (! empty($outEvent['punch_event_id']) && empty($outEvent['is_virtual'])) {
                        $diffs[] = [
                            'action' => CorrectionAction::AMEND,
                            'punch_event_id' => $outEvent['punch_event_id'],
                            'corrected_type' => PunchType::CLOCK_OUT,
                            'corrected_at' => $wantOutLocal,
                        ];
                    } else {
                        $diffs[] = [
                            'action' => CorrectionAction::INSERT,
                            'corrected_type' => PunchType::CLOCK_OUT,
                            'corrected_at' => $wantOutLocal,
                        ];
                    }
                }
            }
        }

        // Descansos: solo inserts simples si la propuesta aporta un tramo y no hay breaks efectivos.
        $effectiveBreaks = $summary['breaks'] ?? [];
        if ($breaks !== [] && $effectiveBreaks === []) {
            foreach ($breaks as $break) {
                if (empty($break['start']) || empty($break['end'])) {
                    continue;
                }
                $bStart = WorkforceDateTime::proposalToUtc($break['start'], $tz);
                $bEnd = WorkforceDateTime::proposalToUtc($break['end'], $tz);
                if (! $bStart || ! $bEnd) {
                    continue;
                }
                $diffs[] = [
                    'action' => CorrectionAction::INSERT,
                    'corrected_type' => PunchType::BREAK_START,
                    'corrected_at' => $bStart->timezone($tz)->format('Y-m-d H:i:s'),
                ];
                $diffs[] = [
                    'action' => CorrectionAction::INSERT,
                    'corrected_type' => PunchType::BREAK_END,
                    'corrected_at' => $bEnd->timezone($tz)->format('Y-m-d H:i:s'),
                ];
            }
        }

        return $diffs;
    }

    private function recordEvent(
        WorkforceWorkdayValidation $row,
        ?User $actor,
        string $action,
        ?array $before,
        ?array $after,
    ): void {
        WorkforceWorkdayValidationEvent::create([
            'validation_id' => $row->id,
            'actor_user_id' => $actor?->id,
            'action' => $action,
            'before' => $before,
            'after' => $after,
        ]);
    }

    private function audit(
        WorkforceWorkdayValidation $row,
        User $actor,
        string $action,
        ?array $before,
        ?array $after,
    ): void {
        WorkforceAuditLog::create([
            'company_id' => $row->company_id,
            'store_id' => $row->store_id,
            'actor_user_id' => $actor->id,
            'action' => $action,
            'subject_type' => WorkforceWorkdayValidation::class,
            'subject_id' => $row->id,
            'before' => $before,
            'after' => $after,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    /**
     * Tras conciliar, intenta consumir reservas de compensación planificada (4.5.2).
     * No fuerza consumo: si hay duda, queda pendiente de confirmación humana.
     */
    private function maybeConsumeScheduleCompensation(WorkforceWorkdayValidation $locked, User $actor): void
    {
        $weekStart = CarbonImmutable::parse(
            $locked->work_date instanceof \DateTimeInterface
                ? $locked->work_date->format('Y-m-d')
                : (string) $locked->work_date,
            'Europe/Madrid'
        )->startOfWeek(CarbonImmutable::MONDAY)->toDateString();

        app(ScheduleCompensationService::class)->tryConsumeForEmployeeWeek(
            (int) $locked->company_id,
            (int) $locked->employee_id,
            (int) $locked->store_id,
            $weekStart,
            $actor,
            false,
        );
    }
}
