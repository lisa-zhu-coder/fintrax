<?php

namespace App\Services\Workforce;

use App\Models\User;
use App\Models\WorkforceAuditLog;
use App\Models\WorkforcePunchCorrection;
use App\Models\WorkforcePunchEvent;
use App\Models\WorkforceWorkday;
use App\Workforce\CorrectionAction;
use App\Workforce\CorrectionStatus;
use App\Workforce\PunchSyncStatus;
use App\Workforce\PunchType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class PunchCorrectionService
{
    public function __construct(
        private readonly EffectiveWorkdayService $effective,
    ) {}

    /**
     * @param  array{
     *   action: string,
     *   punch_event_id?: int|null,
     *   corrected_type?: string|null,
     *   corrected_at?: string|null,
     *   reason: string,
     *   notes?: string|null
     * }  $input
     */
    public function request(WorkforceWorkday $workday, User $requester, array $input): WorkforcePunchCorrection
    {
        $action = (string) $input['action'];
        if (! in_array($action, CorrectionAction::all(), true)) {
            throw ValidationException::withMessages(['action' => 'Tipo de corrección no válido.']);
        }

        $reason = trim((string) ($input['reason'] ?? ''));
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'El motivo es obligatorio.']);
        }

        $event = null;
        if (CorrectionAction::requiresEvent($action)) {
            $eventId = (int) ($input['punch_event_id'] ?? 0);
            $event = WorkforcePunchEvent::query()
                ->where('workday_id', $workday->id)
                ->where('company_id', $workday->company_id)
                ->find($eventId);

            if (! $event) {
                throw ValidationException::withMessages([
                    'punch_event_id' => 'Debes seleccionar un evento original de esta jornada.',
                ]);
            }
        } elseif (! empty($input['punch_event_id'])) {
            throw ValidationException::withMessages([
                'punch_event_id' => 'Los fichajes omitidos no se vinculan a un evento existente.',
            ]);
        }

        $correctedType = $input['corrected_type'] ?? null;
        $correctedAt = isset($input['corrected_at']) && $input['corrected_at'] !== ''
            ? CarbonImmutable::parse($input['corrected_at'], $workday->timezone ?: 'Europe/Madrid')
            : null;

        $this->assertActionPayload($action, $event, $correctedType, $correctedAt);

        if ($event && $this->hasOpenPendingForEvent((int) $event->id)) {
            throw ValidationException::withMessages([
                'punch_event_id' => 'Ya existe una corrección pendiente sobre este evento.',
            ]);
        }

        $draft = new WorkforcePunchCorrection([
            'company_id' => $workday->company_id,
            'workday_id' => $workday->id,
            'store_id' => $workday->store_id,
            'employee_id' => $workday->employee_id,
            'punch_event_id' => $event?->id,
            'original_type' => $event?->type,
            'original_origin_recorded_at' => $event?->origin_recorded_at,
            'corrected_type' => $this->resolveCorrectedType($action, $event, $correctedType),
            'corrected_origin_recorded_at' => $this->resolveCorrectedAt($action, $event, $correctedAt),
            'action' => $action,
            'status' => CorrectionStatus::PENDING,
            'reason' => $reason,
            'notes' => $input['notes'] ?? null,
            'requested_by' => $requester->id,
        ]);

        try {
            $this->effective->assertCorrectionYieldsValidSequence($workday, $draft);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['action' => $e->getMessage()]);
        }

        return DB::transaction(function () use ($draft, $workday, $requester) {
            $draft->save();

            WorkforceAuditLog::create([
                'company_id' => $workday->company_id,
                'store_id' => $workday->store_id,
                'actor_user_id' => $requester->id,
                'action' => 'punch_correction.requested',
                'subject_type' => WorkforcePunchCorrection::class,
                'subject_id' => $draft->id,
                'before' => null,
                'after' => $draft->toArray(),
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            return $draft->fresh([
                'requester', 'employee', 'store', 'workday', 'punchEvent',
            ]);
        });
    }

    public function approve(
        WorkforcePunchCorrection $correction,
        User $reviewer,
        ?string $resolutionNotes = null,
        bool $confirmSoleReviewer = false,
    ): WorkforcePunchCorrection {
        return $this->resolve(
            $correction,
            $reviewer,
            CorrectionStatus::APPROVED,
            $resolutionNotes,
            $confirmSoleReviewer,
        );
    }

    public function reject(
        WorkforcePunchCorrection $correction,
        User $reviewer,
        ?string $resolutionNotes = null,
    ): WorkforcePunchCorrection {
        // Rechazar la propia solicitud no usa la vía excepcional; se exige otro revisor
        // o cancelación futura. Evita auto-resoluciones silenciosas.
        return $this->resolve(
            $correction,
            $reviewer,
            CorrectionStatus::REJECTED,
            $resolutionNotes,
            false,
        );
    }

    /**
     * True si, en la empresa de la corrección, no hay otro usuario activo
     * con permiso hr.workforce_punches.correct distinto del revisor.
     */
    public function isSoleCorrectorInCompany(User $reviewer, int $companyId): bool
    {
        return $this->otherCorrectorsCount($reviewer, $companyId) === 0;
    }

    private function resolve(
        WorkforcePunchCorrection $correction,
        User $reviewer,
        string $newStatus,
        ?string $resolutionNotes,
        bool $confirmSoleReviewer,
    ): WorkforcePunchCorrection {
        $isSelf = $correction->requested_by && (int) $correction->requested_by === (int) $reviewer->id;
        $solePath = false;

        if ($isSelf) {
            if ($newStatus !== CorrectionStatus::APPROVED) {
                throw ValidationException::withMessages([
                    'review' => 'No puedes rechazar una corrección solicitada por ti mismo. Debe resolverla otro usuario autorizado.',
                ]);
            }

            if (! $this->isSoleCorrectorInCompany($reviewer, (int) $correction->company_id)) {
                throw ValidationException::withMessages([
                    'review' => 'No puedes aprobar una corrección solicitada por ti mismo mientras existan otros revisores autorizados.',
                ]);
            }

            if (! $confirmSoleReviewer) {
                throw ValidationException::withMessages([
                    'confirm_sole_reviewer' => 'Eres el único revisor autorizado. Debes confirmar explícitamente la aprobación excepcional.',
                ]);
            }

            $notes = trim((string) $resolutionNotes);
            if (mb_strlen($notes) < 15) {
                throw ValidationException::withMessages([
                    'resolution_notes' => 'En aprobación excepcional (revisor único) indica un motivo de resolución de al menos 15 caracteres.',
                ]);
            }

            $solePath = true;
        }

        return DB::transaction(function () use ($correction, $reviewer, $newStatus, $resolutionNotes, $solePath) {
            /** @var WorkforcePunchCorrection|null $locked */
            $locked = WorkforcePunchCorrection::query()
                ->whereKey($correction->id)
                ->lockForUpdate()
                ->first();

            if (! $locked) {
                throw ValidationException::withMessages(['review' => 'Corrección no encontrada.']);
            }

            if ($locked->status !== CorrectionStatus::PENDING) {
                throw ValidationException::withMessages([
                    'review' => 'Esta corrección ya fue resuelta ('.$locked->statusLabel().').',
                ]);
            }

            if ($newStatus === CorrectionStatus::APPROVED) {
                $workday = WorkforceWorkday::query()->with(['punchEvents', 'corrections'])->findOrFail($locked->workday_id);
                try {
                    $this->effective->assertCorrectionYieldsValidSequence($workday, $locked);
                } catch (InvalidArgumentException $e) {
                    throw ValidationException::withMessages(['review' => $e->getMessage()]);
                }
            }

            $before = $locked->toArray();
            $locked->status = $newStatus;
            $locked->reviewed_by = $reviewer->id;
            $locked->reviewed_at = now();
            $locked->resolution_notes = $resolutionNotes;
            $locked->save();

            // Inmutabilidad: nunca se actualiza workforce_punch_events.
            // Tampoco se tocan overtime_records ni nóminas.

            $auditAction = match (true) {
                $solePath && $newStatus === CorrectionStatus::APPROVED => 'punch_correction.approved_sole_reviewer',
                $newStatus === CorrectionStatus::APPROVED => 'punch_correction.approved',
                default => 'punch_correction.rejected',
            };

            WorkforceAuditLog::create([
                'company_id' => $locked->company_id,
                'store_id' => $locked->store_id,
                'actor_user_id' => $reviewer->id,
                'action' => $auditAction,
                'subject_type' => WorkforcePunchCorrection::class,
                'subject_id' => $locked->id,
                'before' => $before,
                'after' => array_merge($locked->toArray(), [
                    'sole_reviewer_exception' => $solePath,
                ]),
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            if ($newStatus === CorrectionStatus::APPROVED && $locked->workday_id) {
                $workday = WorkforceWorkday::query()->find($locked->workday_id);
                if ($workday) {
                    app(WorkdayValidationService::class)->onCorrectionApproved($workday, $reviewer);
                }
            }

            return $locked->fresh([
                'requester', 'reviewer', 'employee', 'store', 'workday', 'punchEvent',
            ]);
        });
    }

    private function otherCorrectorsCount(User $reviewer, int $companyId): int
    {
        $previousCompany = session('company_id');
        session(['company_id' => $companyId]);

        try {
            return User::query()
                ->where('company_id', $companyId)
                ->where('is_active', true)
                ->where('id', '!=', $reviewer->id)
                ->with('role')
                ->get()
                ->filter(fn (User $user) => $user->hasPermission('hr.workforce_punches.correct'))
                ->count();
        } finally {
            if ($previousCompany === null) {
                session()->forget('company_id');
            } else {
                session(['company_id' => $previousCompany]);
            }
        }
    }

    private function hasOpenPendingForEvent(int $eventId): bool
    {
        return WorkforcePunchCorrection::query()
            ->where('punch_event_id', $eventId)
            ->where('status', CorrectionStatus::PENDING)
            ->exists();
    }

    private function assertActionPayload(
        string $action,
        ?WorkforcePunchEvent $event,
        ?string $correctedType,
        ?CarbonImmutable $correctedAt,
    ): void {
        if ($action === CorrectionAction::INSERT) {
            if (! in_array($correctedType, PunchType::all(), true)) {
                throw ValidationException::withMessages([
                    'corrected_type' => 'Indica el tipo de fichaje omitido.',
                ]);
            }
            if (! $correctedAt) {
                throw ValidationException::withMessages([
                    'corrected_at' => 'Indica la fecha y hora del fichaje omitido.',
                ]);
            }

            return;
        }

        if ($action === CorrectionAction::AMEND) {
            if (! $event) {
                throw ValidationException::withMessages(['punch_event_id' => 'Selecciona el evento a corregir.']);
            }
            if (! $correctedAt) {
                throw ValidationException::withMessages([
                    'corrected_at' => 'Indica la nueva fecha y hora.',
                ]);
            }
            if ($correctedType !== null && $correctedType !== '' && ! in_array($correctedType, PunchType::all(), true)) {
                throw ValidationException::withMessages(['corrected_type' => 'Tipo corregido no válido.']);
            }

            return;
        }

        if (in_array($action, [CorrectionAction::VOID, CorrectionAction::ACCEPT_PENDING, CorrectionAction::REJECT_PENDING], true)) {
            if (! $event) {
                throw ValidationException::withMessages(['punch_event_id' => 'Selecciona el evento.']);
            }
            if ($action === CorrectionAction::ACCEPT_PENDING || $action === CorrectionAction::REJECT_PENDING) {
                $isReviewable = $event->sync_status === PunchSyncStatus::PENDING_REVIEW || $event->clock_anomaly;
                if (! $isReviewable) {
                    throw ValidationException::withMessages([
                        'punch_event_id' => 'Solo se pueden revisar eventos pending_review o con anomalía.',
                    ]);
                }
            }
        }
    }

    private function resolveCorrectedType(
        string $action,
        ?WorkforcePunchEvent $event,
        ?string $correctedType,
    ): ?string {
        return match ($action) {
            CorrectionAction::INSERT => $correctedType,
            CorrectionAction::AMEND => $correctedType ?: $event?->type,
            CorrectionAction::VOID,
            CorrectionAction::ACCEPT_PENDING,
            CorrectionAction::REJECT_PENDING => $event?->type,
            default => $correctedType,
        };
    }

    private function resolveCorrectedAt(
        string $action,
        ?WorkforcePunchEvent $event,
        ?CarbonImmutable $correctedAt,
    ): ?CarbonImmutable {
        return match ($action) {
            CorrectionAction::INSERT, CorrectionAction::AMEND => $correctedAt,
            CorrectionAction::VOID,
            CorrectionAction::ACCEPT_PENDING,
            CorrectionAction::REJECT_PENDING => $event?->origin_recorded_at
                ? CarbonImmutable::instance($event->origin_recorded_at)
                : null,
            default => $correctedAt,
        };
    }
}
