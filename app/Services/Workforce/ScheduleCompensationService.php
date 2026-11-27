<?php

namespace App\Services\Workforce;

use App\Models\Employee;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceHourBankReservation;
use App\Models\WorkforceScheduleCompensationDecision;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceWorkdayValidation;
use App\Workforce\HourBankReservationStatus;
use App\Workforce\ScheduleCompensationProposalStatus;
use App\Workforce\ValidationStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Compensaciones automáticas desde Horarios (Fase 4.5.2).
 * Detecta déficit planificado vs contrato + saldo bolsa; reserva al publicar; consume tras disfrute validado.
 */
final class ScheduleCompensationService
{
    public function __construct(
        private readonly ScheduleCoverageService $coverage,
        private readonly HourBankService $hourBank,
        private readonly ContractProfileService $contracts,
    ) {}

    /**
     * Propuesta para un empleado/semana (borrador).
     *
     * @return array{
     *   employee_id: int,
     *   employee_name: string,
     *   week_start: string,
     *   week_end: string,
     *   status: string,
     *   proposed_seconds: int,
     *   contractual_minutes: int,
     *   planned_minutes: int,
     *   covered_minutes: int,
     *   uncovered_minutes: int,
     *   bank_available_seconds: int,
     *   ambiguity_reasons: list<string>,
     *   default_accept: bool,
     *   message: string
     * }
     */
    public function proposeForEmployeeWeek(
        Employee $employee,
        WorkforceSchedulePlanVersion $version,
        CarbonImmutable $weekStart,
        CarbonImmutable $weekEnd,
        ?int $availableSecondsOverride = null,
    ): array {
        $summary = $this->coverage->summarizeEmployeeWeek($employee, $version, $weekStart, $weekEnd);
        $uncovered = (int) ($summary['uncovered_minutes'] ?? 0);
        $available = $availableSecondsOverride
            ?? $this->hourBank->balanceFor((int) $employee->company_id, (int) $employee->id)['available_seconds'];

        $ambiguity = [];
        $status = ScheduleCompensationProposalStatus::NONE;
        $proposed = 0;

        if (($summary['unjustified_absence_count'] ?? 0) > 0) {
            $ambiguity[] = 'Hay faltas injustificadas en la semana.';
            $status = ScheduleCompensationProposalStatus::BLOCKED;
        } elseif ($uncovered <= 0) {
            $status = ScheduleCompensationProposalStatus::NONE;
        } else {
            if (($summary['justified_absence_minutes'] ?? 0) > 0) {
                $ambiguity[] = 'Existen ausencias justificadas; revise que el déficit no esté ya cubierto.';
            }

            $absenceHints = $this->absenceAmbiguityHints($version, (int) $employee->id, $weekStart, $weekEnd);
            foreach ($absenceHints as $hint) {
                $ambiguity[] = $hint;
            }

            $assignmentStart = $this->contracts->resolveForEmployee($employee, $weekStart);
            $assignmentEnd = $this->contracts->resolveForEmployee($employee, $weekEnd);
            if (
                ($assignmentStart?->id ?? null) !== ($assignmentEnd?->id ?? null)
                || ($assignmentStart?->isTemporary() ?? false)
                || ($assignmentEnd?->isTemporary() ?? false)
            ) {
                $ambiguity[] = 'Hay cambio contractual en la semana.';
            }

            // Distribución irregular: plan concentrado en pocos días vs cuota diaria uniforme.
            $contractMinutes = (int) round(((float) ($summary['contractual_hours'] ?? 0)) * 60);
            if ($contractMinutes > 0 && (int) ($summary['planned_work_minutes'] ?? 0) > 0) {
                $dailyQuota = (int) round($contractMinutes / 5);
                if ($dailyQuota > 0) {
                    $plannedDays = max(1, (int) ceil(((int) $summary['planned_work_minutes']) / max($dailyQuota, 1)));
                    if ($plannedDays <= 3 && $uncovered >= 60) {
                        $ambiguity[] = 'Posible distribución irregular de jornada; no asumir descanso compensatorio.';
                    }
                }
            }

            $proposedMinutes = $uncovered;
            $proposedSeconds = $proposedMinutes * 60;

            if ($available <= 0) {
                $status = ScheduleCompensationProposalStatus::INSUFFICIENT;
                $proposed = 0;
                $ambiguity[] = 'Sin saldo disponible en bolsa.';
            } else {
                $proposed = min($proposedSeconds, $available);
                $status = $ambiguity === []
                    ? ScheduleCompensationProposalStatus::READY
                    : ScheduleCompensationProposalStatus::NEEDS_REVIEW;
            }
        }

        $contractH = (float) ($summary['contractual_hours'] ?? 0);
        $plannedH = round(((int) ($summary['planned_work_minutes'] ?? 0)) / 60, 2);
        $proposedH = round($proposed / 3600, 2);
        $availableH = round($available / 3600, 2);

        $message = match ($status) {
            ScheduleCompensationProposalStatus::READY,
            ScheduleCompensationProposalStatus::NEEDS_REVIEW => sprintf(
                '%s · Contrato %sh · Planificado %sh · %sh compensables disponibles',
                $employee->full_name,
                rtrim(rtrim(number_format($contractH, 2, '.', ''), '0'), '.'),
                rtrim(rtrim(number_format($plannedH, 2, '.', ''), '0'), '.'),
                rtrim(rtrim(number_format($availableH, 2, '.', ''), '0'), '.')
            ).($proposedH > 0 ? sprintf(' · Propuesta %sh', rtrim(rtrim(number_format($proposedH, 2, '.', ''), '0'), '.')) : ''),
            ScheduleCompensationProposalStatus::INSUFFICIENT => sprintf(
                '%s · Déficit planificado, pero sin saldo suficiente en bolsa.',
                $employee->full_name
            ),
            ScheduleCompensationProposalStatus::BLOCKED => sprintf(
                '%s · Compensación no aplicable automáticamente.',
                $employee->full_name
            ),
            default => '',
        };

        return [
            'employee_id' => (int) $employee->id,
            'employee_name' => (string) $employee->full_name,
            'week_start' => $weekStart->toDateString(),
            'week_end' => $weekEnd->toDateString(),
            'status' => $status,
            'proposed_seconds' => $proposed,
            'contractual_minutes' => (int) round($contractH * 60),
            'planned_minutes' => (int) ($summary['planned_work_minutes'] ?? 0),
            'covered_minutes' => (int) ($summary['covered_obligation_minutes'] ?? 0),
            'uncovered_minutes' => $uncovered,
            'bank_available_seconds' => (int) $available,
            'ambiguity_reasons' => array_values(array_unique($ambiguity)),
            'default_accept' => $status === ScheduleCompensationProposalStatus::READY && $proposed > 0,
            'message' => $message,
            'key' => (int) $employee->id.':'.$weekStart->toDateString(),
        ];
    }

    /**
     * Propuestas de un borrador semanal para todos los empleados del store.
     *
     * @param  Collection<int, Employee>  $employees
     * @return list<array<string, mixed>>
     */
    public function proposeForDraftWeek(
        Store $store,
        WorkforceSchedulePlanVersion $draft,
        CarbonImmutable $weekStart,
        CarbonImmutable $weekEnd,
        Collection $employees,
    ): array {
        $out = [];
        $remainingByEmployee = [];

        foreach ($employees as $employee) {
            $eid = (int) $employee->id;
            if (! array_key_exists($eid, $remainingByEmployee)) {
                $remainingByEmployee[$eid] = $this->hourBank->balanceFor((int) $store->company_id, $eid)['available_seconds'];
            }

            $proposal = $this->proposeForEmployeeWeek(
                $employee,
                $draft,
                $weekStart,
                $weekEnd,
                $remainingByEmployee[$eid],
            );

            if ($proposal['proposed_seconds'] > 0) {
                $remainingByEmployee[$eid] = max(0, $remainingByEmployee[$eid] - $proposal['proposed_seconds']);
                $out[] = $proposal;
            } elseif (in_array($proposal['status'], [
                ScheduleCompensationProposalStatus::INSUFFICIENT,
                ScheduleCompensationProposalStatus::BLOCKED,
                ScheduleCompensationProposalStatus::NEEDS_REVIEW,
            ], true) && $proposal['uncovered_minutes'] > 0) {
                $out[] = $proposal;
            }
        }

        return $out;
    }

    /**
     * Asigna saldo entre varias semanas (orden cronológico) sin exceder disponible.
     *
     * @param  list<array{week_start: string, week_end: string, draft: WorkforceSchedulePlanVersion, employees: Collection<int, Employee>}>  $weeks
     * @return list<array<string, mixed>>
     */
    public function proposeForPublishBatch(Store $store, array $weeks): array
    {
        $remainingByEmployee = [];
        $all = [];

        usort($weeks, fn ($a, $b) => strcmp($a['week_start'], $b['week_start']));

        foreach ($weeks as $week) {
            foreach ($week['employees'] as $employee) {
                $eid = (int) $employee->id;
                if (! array_key_exists($eid, $remainingByEmployee)) {
                    $remainingByEmployee[$eid] = $this->hourBank->balanceFor((int) $store->company_id, $eid)['available_seconds'];
                    // Restar reservas schedule abiertas futuras no vinculadas a este batch
                    $openScheduleReserved = (int) WorkforceHourBankReservation::query()
                        ->where('company_id', $store->company_id)
                        ->where('employee_id', $eid)
                        ->where('status', HourBankReservationStatus::RESERVED)
                        ->where('source', 'schedule_publish')
                        ->sum('seconds');
                    // available del ledger ya descuenta reserved; no restar de nuevo.
                    unset($openScheduleReserved);
                }

                $proposal = $this->proposeForEmployeeWeek(
                    $employee,
                    $week['draft'],
                    CarbonImmutable::parse($week['week_start'], 'Europe/Madrid'),
                    CarbonImmutable::parse($week['week_end'], 'Europe/Madrid'),
                    $remainingByEmployee[$eid],
                );

                if ($proposal['proposed_seconds'] > 0
                    || ($proposal['uncovered_minutes'] > 0 && $proposal['status'] !== ScheduleCompensationProposalStatus::NONE)
                ) {
                    if ($proposal['proposed_seconds'] > 0) {
                        $remainingByEmployee[$eid] = max(0, $remainingByEmployee[$eid] - $proposal['proposed_seconds']);
                    }
                    $all[] = $proposal;
                }
            }
        }

        return $all;
    }

    /**
     * Aplica decisiones accept/discard dentro de la TX de publicación.
     *
     * @param  array<string, string>  $decisions  key "employeeId:weekStart" => accept|discard
     * @param  list<array<string, mixed>>  $proposals
     * @return list<WorkforceHourBankReservation>
     */
    public function applyOnPublish(
        Store $store,
        WorkforceSchedulePlanVersion $publishedVersion,
        string $weekStart,
        User $actor,
        string $batchId,
        array $decisions,
        array $proposals,
    ): array {
        $created = [];
        $weekProposals = array_values(array_filter(
            $proposals,
            fn ($p) => ($p['week_start'] ?? null) === $weekStart
        ));

        // Liberar reservas schedule previas de esta tienda/semana (incluye empleados
        // que ya no tienen déficit: al republicar a jornada completa deben liberarse).
        $this->releasePreviousForWeek($store, $weekStart, [], $actor, $batchId);

        foreach ($weekProposals as $proposal) {
            $key = (string) ($proposal['key'] ?? ((int) $proposal['employee_id'].':'.$weekStart));
            $choice = $decisions[$key] ?? ($proposal['default_accept'] ? 'accept' : 'discard');

            WorkforceScheduleCompensationDecision::query()->create([
                'company_id' => $store->company_id,
                'employee_id' => $proposal['employee_id'],
                'store_id' => $store->id,
                'week_start' => $weekStart,
                'plan_version_id' => $publishedVersion->id,
                'decision' => $choice,
                'proposed_seconds' => (int) $proposal['proposed_seconds'],
                'accepted_seconds' => $choice === 'accept' ? (int) $proposal['proposed_seconds'] : 0,
                'proposal_status' => $proposal['status'],
                'ambiguity_reasons' => $proposal['ambiguity_reasons'] ?? [],
                'publish_batch_id' => $batchId,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'snapshot' => $proposal,
            ]);

            if ($choice !== 'accept' || (int) $proposal['proposed_seconds'] <= 0) {
                continue;
            }

            if (! in_array($proposal['status'], [
                ScheduleCompensationProposalStatus::READY,
                ScheduleCompensationProposalStatus::NEEDS_REVIEW,
            ], true)) {
                throw ValidationException::withMessages([
                    'compensations' => sprintf(
                        'No se puede aceptar la compensación de %s (%s): estado %s.',
                        $proposal['employee_name'],
                        $weekStart,
                        $proposal['status']
                    ),
                ]);
            }

            $employee = Employee::query()->findOrFail($proposal['employee_id']);
            $idem = 'schedule-comp:'.$batchId.':'.$store->id.':'.$employee->id.':'.$weekStart;
            $reservation = $this->hourBank->reserve(
                $employee,
                $actor,
                (int) $proposal['proposed_seconds'],
                sprintf('Compensación automática semana %s (publicación horarios)', $weekStart),
                CarbonImmutable::parse($weekStart, 'Europe/Madrid'),
                (int) $store->id,
                $idem,
                null,
                [
                    'source' => 'schedule_publish',
                    'plan_version_id' => $publishedVersion->id,
                    'week_start' => $weekStart,
                    'publish_batch_id' => $batchId,
                    'proposal_snapshot' => $proposal,
                ],
            );

            WorkforceScheduleCompensationDecision::query()
                ->where('publish_batch_id', $batchId)
                ->where('store_id', $store->id)
                ->where('employee_id', $employee->id)
                ->whereDate('week_start', $weekStart)
                ->update(['reservation_id' => $reservation->id]);

            $created[] = $reservation;
        }

        return $created;
    }

    /**
     * @param  list<int>  $employeeIds  Vacío = todos los empleados con reserva abierta en la semana/tienda
     */
    public function releasePreviousForWeek(
        Store $store,
        string $weekStart,
        array $employeeIds,
        User $actor,
        string $batchId,
    ): void {
        $query = WorkforceHourBankReservation::query()
            ->where('company_id', $store->company_id)
            ->where('store_id', $store->id)
            ->whereDate('week_start', $weekStart)
            ->where('source', 'schedule_publish')
            ->where('status', HourBankReservationStatus::RESERVED);

        if ($employeeIds !== []) {
            $query->whereIn('employee_id', $employeeIds);
        }

        foreach ($query->get() as $reservation) {
            $this->hourBank->release(
                $reservation,
                $actor,
                'Liberación por republicación de horarios '.$weekStart,
                'release-schedule-comp:'.$batchId.':'.$reservation->id,
            );
        }
    }

    /**
     * Intenta consumir una reserva schedule tras validación de disfrute.
     *
     * @return array{consumed: bool, reason: string, movement_id: ?int}
     */
    public function enjoymentStatus(WorkforceHourBankReservation $reservation): string
    {
        return $this->assessEnjoyment($reservation)['reason'];
    }

    public function tryConsumeAfterValidation(
        WorkforceHourBankReservation $reservation,
        User $actor,
        bool $forceHumanConfirm = false,
    ): array {
        $assessment = $this->assessEnjoyment($reservation);
        $reason = $assessment['reason'];

        if ($reason === 'worked_more_than_planned'
            || ! in_array($reason, ['ready', 'needs_human_confirmation'], true)) {
            return ['consumed' => false, 'reason' => $reason, 'movement_id' => null];
        }

        if ($reason === 'needs_human_confirmation' && ! $forceHumanConfirm) {
            return ['consumed' => false, 'reason' => $reason, 'movement_id' => null];
        }

        $weekStart = $assessment['week_start'];
        $movement = $this->hourBank->consume(
            $reservation,
            $actor,
            'Consumo por disfrute de compensación planificada '.$weekStart->toDateString(),
            [
                'summary' => $forceHumanConfirm
                    ? 'Confirmación humana de disfrute de compensación semanal'
                    : 'Disfrute inequívoco tras validación de jornadas de la semana',
                'week_start' => $weekStart->toDateString(),
                'worked_seconds' => $assessment['worked_seconds'],
                'planned_seconds' => $assessment['planned_seconds'],
                'reconciled_days' => $assessment['reconciled_days'],
                'force_human' => $forceHumanConfirm,
            ],
            'consume-schedule-comp:'.$reservation->id,
        );

        return ['consumed' => true, 'reason' => 'consumed', 'movement_id' => $movement->id];
    }

    /**
     * @return array{
     *   reason: string,
     *   week_start: ?CarbonImmutable,
     *   worked_seconds: int,
     *   planned_seconds: int,
     *   reconciled_days: int
     * }
     */
    private function assessEnjoyment(WorkforceHourBankReservation $reservation): array
    {
        $empty = function (string $reason, ?CarbonImmutable $weekStart = null) {
            return [
                'reason' => $reason,
                'week_start' => $weekStart,
                'worked_seconds' => 0,
                'planned_seconds' => 0,
                'reconciled_days' => 0,
            ];
        };

        if ($reservation->source !== 'schedule_publish' || ! $reservation->isOpen()) {
            return $empty('not_applicable');
        }

        $weekStart = $reservation->week_start
            ? CarbonImmutable::parse($reservation->week_start->toDateString(), 'Europe/Madrid')
            : null;
        if (! $weekStart) {
            return $empty('missing_week');
        }
        $weekEnd = $weekStart->addDays(6);

        $validations = WorkforceWorkdayValidation::query()
            ->where('company_id', $reservation->company_id)
            ->where('employee_id', $reservation->employee_id)
            ->when($reservation->store_id, fn ($q) => $q->where('store_id', $reservation->store_id))
            ->whereDate('work_date', '>=', $weekStart->toDateString())
            ->whereDate('work_date', '<=', $weekEnd->toDateString())
            ->get();

        $reconciled = $validations->where('status', ValidationStatus::RECONCILED);
        if ($reconciled->isEmpty()) {
            return $empty('no_reconciled_days', $weekStart);
        }

        $manualWithoutPunches = $reconciled->contains(function ($v) {
            $flags = $v->incident_flags ?? [];

            return in_array('manual_confirmation_without_punches', $flags, true)
                || in_array('confirmed_non_working_day', $flags, true);
        });

        $workedSeconds = (int) $reconciled->sum(fn ($v) => (int) ($v->duration_seconds ?? 0));
        $plannedSecondsHint = (int) data_get($reservation->proposal_snapshot, 'planned_minutes', 0) * 60;
        $reconciledDays = $reconciled->count();

        $base = [
            'week_start' => $weekStart,
            'worked_seconds' => $workedSeconds,
            'planned_seconds' => $plannedSecondsHint,
            'reconciled_days' => $reconciledDays,
        ];

        if ($plannedSecondsHint > 0 && $workedSeconds > $plannedSecondsHint + 900) {
            return $base + ['reason' => 'worked_more_than_planned'];
        }

        if ($manualWithoutPunches) {
            return $base + ['reason' => 'needs_human_confirmation'];
        }

        $weekdaysWithPlan = 0;
        for ($d = $weekStart; $d->lte($weekEnd); $d = $d->addDay()) {
            if ($d->dayOfWeekIso <= 5) {
                $weekdaysWithPlan++;
            }
        }
        $reconciledWeekdays = $reconciled->filter(function ($v) {
            $dow = CarbonImmutable::parse($v->work_date->toDateString(), 'Europe/Madrid')->dayOfWeekIso;

            return $dow <= 5;
        })->count();

        $unequivocal = $reconciledWeekdays >= max(1, $weekdaysWithPlan - 1)
            && $workedSeconds <= $plannedSecondsHint + 900;

        return $base + ['reason' => $unequivocal ? 'ready' : 'needs_human_confirmation'];
    }

    public function tryConsumeForEmployeeWeek(
        int $companyId,
        int $employeeId,
        ?int $storeId,
        string $weekStart,
        User $actor,
        bool $forceHumanConfirm = false,
    ): array {
        $reservation = WorkforceHourBankReservation::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->whereDate('week_start', $weekStart)
            ->where('source', 'schedule_publish')
            ->where('status', HourBankReservationStatus::RESERVED)
            ->orderByDesc('id')
            ->first();

        if (! $reservation) {
            return ['consumed' => false, 'reason' => 'no_reservation', 'movement_id' => null];
        }

        return $this->tryConsumeAfterValidation($reservation, $actor, $forceHumanConfirm);
    }

    /**
     * @return list<string>
     */
    private function absenceAmbiguityHints(
        WorkforceSchedulePlanVersion $version,
        int $employeeId,
        CarbonImmutable $weekStart,
        CarbonImmutable $weekEnd,
    ): array {
        $hints = [];
        $absences = $version->relationLoaded('absences')
            ? $version->absences->where('employee_id', $employeeId)
            : $version->absences()->with('type')->where('employee_id', $employeeId)->get();

        foreach ($absences as $absence) {
            $starts = CarbonImmutable::parse($absence->getRawOriginal('starts_on') ?? $absence->starts_on, 'Europe/Madrid');
            $ends = CarbonImmutable::parse($absence->getRawOriginal('ends_on') ?? $absence->ends_on, 'Europe/Madrid');
            if ($ends->lt($weekStart) || $starts->gt($weekEnd)) {
                continue;
            }

            $code = strtolower((string) ($absence->type?->code ?? ''));
            $name = strtolower((string) ($absence->type?->name ?? ''));
            $blob = $code.' '.$name;

            if (str_contains($blob, 'vacac') || str_contains($blob, 'holiday') || $code === 'vac') {
                $hints[] = 'La semana incluye vacaciones.';
            } elseif (str_contains($blob, 'baja') || str_contains($blob, 'it') || str_contains($blob, 'enfermedad') || str_contains($blob, 'sick')) {
                $hints[] = 'La semana incluye baja o incapacidad temporal.';
            } elseif (str_contains($blob, 'festiv') || str_contains($blob, 'holiday') || str_contains($blob, 'permiso')) {
                $hints[] = 'La semana incluye festivo o permiso.';
            }
        }

        return array_values(array_unique($hints));
    }
}
