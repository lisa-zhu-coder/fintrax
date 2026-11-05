<?php

namespace App\Services\Workforce;

use App\Models\WorkforcePunchCorrection;
use App\Models\WorkforcePunchEvent;
use App\Models\WorkforceWorkday;
use App\Workforce\CorrectionAction;
use App\Workforce\CorrectionStatus;
use App\Workforce\PunchSyncStatus;
use App\Workforce\PunchType;
use App\Workforce\WorkdayStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Capa de lectura de jornada efectiva: originales inmutables + correcciones aprobadas.
 *
 * No escribe en workforce_punch_events.
 */
final class EffectiveWorkdayService
{
    public function __construct(
        private readonly WorkdaySummaryService $summaries,
        private readonly PunchStateMachine $stateMachine,
    ) {}

    /**
     * @return array{
     *   original_events: Collection<int, WorkforcePunchEvent>,
     *   approved_corrections: Collection<int, WorkforcePunchCorrection>,
     *   pending_corrections: Collection<int, WorkforcePunchCorrection>,
     *   effective_events: list<array{
     *     key: string,
     *     type: string,
     *     at: CarbonImmutable,
     *     source: string,
     *     punch_event_id: ?int,
     *     correction_id: ?int,
     *     sync_status: string,
     *     clock_anomaly: bool,
     *     is_virtual: bool,
     *     voided: bool
     *   }>,
     *   sequence_valid: bool,
     *   sequence_error: ?string,
     *   derived_status: string,
     *   original_summary: array,
     *   effective_summary: array,
     *   hours_consolidated: bool,
     *   sequence_stable: bool,
     *   labor_policy_final: bool,
     *   pending_incidents: list<string>
     * }
     *
     * hours_consolidated / sequence_stable = sin incidencias abiertas en la capa efectiva.
     * labor_policy_final = siempre false hasta Fase 4.4 (política de descansos / trabajo efectivo).
     */
    public function resolve(WorkforceWorkday $workday, ?Collection $extraApproved = null): array
    {
        $originalEvents = $workday->relationLoaded('punchEvents')
            ? $workday->punchEvents
            : $workday->punchEvents()->orderBy('origin_recorded_at')->orderBy('id')->get();

        $corrections = $workday->relationLoaded('corrections')
            ? $workday->corrections
            : $workday->corrections()->orderBy('id')->get();

        $approved = $corrections
            ->where('status', CorrectionStatus::APPROVED)
            ->values();

        if ($extraApproved !== null) {
            // Permite simular borradores sin id persistido.
            $approved = $approved
                ->concat($extraApproved)
                ->unique(fn (WorkforcePunchCorrection $c) => $c->id ? 'id:'.$c->id : 'tmp:'.spl_object_id($c))
                ->values();
        }

        $pending = $corrections
            ->where('status', CorrectionStatus::PENDING)
            ->values();

        $built = $this->buildEffectiveEvents($originalEvents, $approved);
        $validation = $this->validateSequence($built['events']);

        $originalSummary = $this->summaries->summarize($workday);
        $effectiveSummary = $this->summaries->summarizeEffective(
            $workday,
            collect($built['events'])->where('voided', false)->values()->all(),
            $validation['derived_status'],
        );

        // Pendientes de revisión no resueltos por accept/reject approved
        $unresolvedPendingReview = collect($built['events'])
            ->filter(fn (array $e) => ! $e['voided']
                && $e['sync_status'] === PunchSyncStatus::PENDING_REVIEW
                && ! ($e['accepted_pending'] ?? false))
            ->isNotEmpty();

        $unresolvedAnomaly = collect($built['events'])
            ->filter(fn (array $e) => ! $e['voided']
                && $e['clock_anomaly']
                && ! ($e['accepted_pending'] ?? false))
            ->isNotEmpty();

        $hoursConsolidated = $validation['sequence_valid']
            && ! $effectiveSummary['is_incomplete']
            && ! $effectiveSummary['has_open_break']
            && ! $unresolvedPendingReview
            && ! $unresolvedAnomaly
            && $pending->isEmpty();

        if ($unresolvedPendingReview) {
            $effectiveSummary['has_pending_review'] = true;
            $effectiveSummary['is_provisional'] = true;
        }
        if ($unresolvedAnomaly) {
            $effectiveSummary['has_anomaly'] = true;
            $effectiveSummary['is_provisional'] = true;
        }
        if (! $hoursConsolidated) {
            $effectiveSummary['is_provisional'] = true;
        } else {
            $effectiveSummary['is_provisional'] = false;
            $effectiveSummary['has_pending_review'] = false;
            $effectiveSummary['has_anomaly'] = false;
        }

        $pendingIncidents = $effectiveSummary['incidents'];
        if ($pending->isNotEmpty()) {
            $pendingIncidents[] = 'Hay '.$pending->count().' corrección(es) pendiente(s) de aprobación.';
        }
        if (! $validation['sequence_valid'] && $validation['sequence_error']) {
            $pendingIncidents[] = 'Secuencia efectiva inválida: '.$validation['sequence_error'];
        }

        return [
            'original_events' => $originalEvents,
            'approved_corrections' => $approved,
            'pending_corrections' => $pending,
            'effective_events' => $built['events'],
            'sequence_valid' => $validation['sequence_valid'],
            'sequence_error' => $validation['sequence_error'],
            'derived_status' => $validation['derived_status'],
            'original_summary' => $originalSummary,
            'effective_summary' => $effectiveSummary,
            'hours_consolidated' => $hoursConsolidated,
            'sequence_stable' => $hoursConsolidated,
            // Fase 4.4: política laboral de descansos / trabajo efectivo definitivo.
            'labor_policy_final' => false,
            'pending_incidents' => array_values(array_unique($pendingIncidents)),
        ];
    }

    /**
     * Valida si aplicar una corrección (como aprobada) produce secuencia válida.
     *
     * @throws InvalidArgumentException
     */
    public function assertCorrectionYieldsValidSequence(
        WorkforceWorkday $workday,
        WorkforcePunchCorrection $proposed,
    ): void {
        $workday->loadMissing(['punchEvents', 'corrections']);
        $resolved = $this->resolve($workday, collect([$proposed]));

        if (! $resolved['sequence_valid']) {
            throw new InvalidArgumentException(
                $resolved['sequence_error'] ?: 'La corrección generaría una secuencia de fichajes imposible.'
            );
        }
    }

    /**
     * @param  Collection<int, WorkforcePunchEvent>  $originalEvents
     * @param  Collection<int, WorkforcePunchCorrection>  $approved
     * @return array{events: list<array>}
     */
    private function buildEffectiveEvents(Collection $originalEvents, Collection $approved): array
    {
        $voidedIds = [];
        $acceptedPendingIds = [];
        $amends = [];
        $inserts = [];

        foreach ($approved as $correction) {
            match ($correction->action) {
                CorrectionAction::VOID, CorrectionAction::REJECT_PENDING => $voidedIds[$correction->punch_event_id] = true,
                CorrectionAction::ACCEPT_PENDING => $acceptedPendingIds[$correction->punch_event_id] = true,
                CorrectionAction::AMEND => $amends[$correction->punch_event_id] = $correction,
                CorrectionAction::INSERT => $inserts[] = $correction,
                default => null,
            };
        }

        $events = [];

        foreach ($originalEvents as $event) {
            $isVoided = isset($voidedIds[$event->id])
                || $event->sync_status === PunchSyncStatus::REJECTED;

            $type = $event->type;
            $at = $event->origin_recorded_at
                ? CarbonImmutable::instance($event->origin_recorded_at)
                : null;

            if (isset($amends[$event->id]) && ! $isVoided) {
                /** @var WorkforcePunchCorrection $amend */
                $amend = $amends[$event->id];
                if ($amend->corrected_type) {
                    $type = $amend->corrected_type;
                }
                if ($amend->corrected_origin_recorded_at) {
                    $at = CarbonImmutable::instance($amend->corrected_origin_recorded_at);
                }
            }

            if (! $at) {
                continue;
            }

            $sync = $event->sync_status;
            $acceptedPending = isset($acceptedPendingIds[$event->id]);
            if ($acceptedPending && $sync === PunchSyncStatus::PENDING_REVIEW) {
                $sync = PunchSyncStatus::ACCEPTED; // solo en capa efectiva
            }

            $events[] = [
                'key' => 'event:'.$event->id,
                'type' => $type,
                'at' => $at,
                'source' => isset($amends[$event->id]) ? 'amend' : 'original',
                'punch_event_id' => $event->id,
                'correction_id' => isset($amends[$event->id]) ? $amends[$event->id]->id : ($acceptedPending ? null : null),
                'sync_status' => $sync,
                'clock_anomaly' => (bool) $event->clock_anomaly && ! $acceptedPending,
                'is_virtual' => false,
                'voided' => $isVoided,
                'accepted_pending' => $acceptedPending,
            ];
        }

        foreach ($inserts as $insert) {
            if (! $insert->corrected_type || ! $insert->corrected_origin_recorded_at) {
                continue;
            }
            $events[] = [
                'key' => 'insert:'.$insert->id,
                'type' => $insert->corrected_type,
                'at' => CarbonImmutable::instance($insert->corrected_origin_recorded_at),
                'source' => 'insert',
                'punch_event_id' => null,
                'correction_id' => $insert->id,
                'sync_status' => PunchSyncStatus::ACCEPTED,
                'clock_anomaly' => false,
                'is_virtual' => true,
                'voided' => false,
                'accepted_pending' => false,
            ];
        }

        usort($events, function (array $a, array $b) {
            $cmp = $a['at']->timestamp <=> $b['at']->timestamp;
            if ($cmp !== 0) {
                return $cmp;
            }

            return ($a['punch_event_id'] ?? PHP_INT_MAX) <=> ($b['punch_event_id'] ?? PHP_INT_MAX);
        });

        return ['events' => $events];
    }

    /**
     * @param  list<array>  $events
     * @return array{sequence_valid: bool, sequence_error: ?string, derived_status: string}
     */
    private function validateSequence(array $events): array
    {
        $status = WorkdayStatus::NONE;
        $active = array_values(array_filter(
            $events,
            fn (array $e) => ! $e['voided']
                && in_array($e['sync_status'], [PunchSyncStatus::ACCEPTED, PunchSyncStatus::PENDING_REVIEW], true)
                && in_array($e['type'], PunchType::all(), true)
        ));

        foreach ($active as $event) {
            $result = $this->stateMachine->applyEvent($status, $event['type']);
            if (! $result->ok) {
                return [
                    'sequence_valid' => false,
                    'sequence_error' => $result->errorMessage ?: $result->errorCode,
                    'derived_status' => $status,
                ];
            }
            // Dentro de una misma jornada no se permite abrir otra (clock_in tras closed).
            if ($result->opensNewWorkday && $status !== WorkdayStatus::NONE) {
                return [
                    'sequence_valid' => false,
                    'sequence_error' => 'La secuencia implica una segunda jornada; no es válida como corrección de esta.',
                    'derived_status' => $status,
                ];
            }
            $status = $result->nextStatus ?? $status;
        }

        return [
            'sequence_valid' => true,
            'sequence_error' => null,
            'derived_status' => $status === WorkdayStatus::NONE ? WorkdayStatus::CLOSED : $status,
        ];
    }
}
