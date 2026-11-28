<?php

namespace App\Services\Workforce;

use App\Models\WorkforceDevice;
use App\Models\WorkforcePunchEvent;
use App\Models\WorkforceWorkday;
use App\Workforce\PunchIntent;
use App\Workforce\PunchSyncStatus;
use App\Workforce\PunchType;
use App\Workforce\WorkdayStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PunchIngestService
{
    public function __construct(
        private readonly PunchStateMachine $stateMachine,
        private readonly PinService $pins,
        private readonly DepartureChoiceTokenService $choiceTokens,
    ) {
    }

    /**
     * Fichaje online desde terminal (PIN + intent, o choice_token efímero).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function ingestOnline(WorkforceDevice $device, array $payload): array
    {
        $intent = (string) ($payload['intent'] ?? '');
        $employeeId = 0;

        $choiceToken = trim((string) ($payload['choice_token'] ?? ''));
        if ($choiceToken !== '') {
            $consumed = $this->choiceTokens->consume($choiceToken, $device, $intent);
            if ($consumed === null) {
                return [
                    'ok' => false,
                    'code' => 'choice_token_invalid',
                    'message' => 'La selección ha caducado. Vuelve a introducir el PIN.',
                    'sync_status' => null,
                ];
            }
            $employeeId = $consumed['employee_id'];
        } else {
            $verify = $this->pins->verifyForDevice($device, (string) ($payload['pin'] ?? ''));
            if (! $verify['ok']) {
                return [
                    'ok' => false,
                    'code' => $verify['code'],
                    'message' => $verify['message'],
                    'sync_status' => null,
                ];
            }
            $employeeId = (int) $verify['employee_id'];
        }

        $result = $this->ingestResolved(
            device: $device,
            employeeId: $employeeId,
            intent: $intent,
            eventType: null,
            source: 'online',
            idempotencyKey: (string) ($payload['idempotency_key'] ?? Str::uuid()),
            uuid: (string) ($payload['uuid'] ?? Str::uuid()),
            deviceSequence: isset($payload['device_sequence']) ? (int) $payload['device_sequence'] : null,
            originRecordedAt: $this->parseTime($payload['client_recorded_at'] ?? null) ?? CarbonImmutable::now('UTC'),
            originTimezone: $payload['timezone'] ?? null,
            originUtcOffset: isset($payload['utc_offset_minutes']) ? (int) $payload['utc_offset_minutes'] : null,
            trustedAnchor: $this->parseTime($payload['trusted_server_anchor_at'] ?? null),
            meta: [],
        );

        if (($result['requires_choice'] ?? false) === true) {
            $result['choice_token'] = $this->choiceTokens->issue($device, $employeeId);
            $result['choice_expires_in'] = 90;
        }

        return $result;
    }

    /**
     * Evento offline ya tipado (sin PIN en servidor; identidad viene del lote firmado por dispositivo).
     *
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    public function ingestOfflineEvent(WorkforceDevice $device, array $event): array
    {
        return $this->ingestResolved(
            device: $device,
            employeeId: (int) ($event['employee_id'] ?? 0),
            intent: null,
            eventType: (string) ($event['type'] ?? ''),
            source: 'offline',
            idempotencyKey: (string) ($event['idempotency_key'] ?? ''),
            uuid: (string) ($event['uuid'] ?? Str::uuid()),
            deviceSequence: isset($event['device_sequence']) ? (int) $event['device_sequence'] : null,
            originRecordedAt: $this->parseTime($event['origin_recorded_at'] ?? null) ?? CarbonImmutable::now('UTC'),
            originTimezone: $event['origin_timezone'] ?? null,
            originUtcOffset: isset($event['origin_utc_offset_minutes']) ? (int) $event['origin_utc_offset_minutes'] : null,
            trustedAnchor: $this->parseTime($event['trusted_server_anchor_at'] ?? null),
            meta: is_array($event['meta'] ?? null) ? $event['meta'] : [],
        );
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private function ingestResolved(
        WorkforceDevice $device,
        int $employeeId,
        ?string $intent,
        ?string $eventType,
        string $source,
        string $idempotencyKey,
        string $uuid,
        ?int $deviceSequence,
        CarbonImmutable $originRecordedAt,
        ?string $originTimezone,
        ?int $originUtcOffset,
        ?CarbonImmutable $trustedAnchor,
        array $meta,
    ): array {
        if ($employeeId <= 0 || $idempotencyKey === '') {
            return $this->rejectResponse('invalid_payload', 'Evento incompleto.');
        }

        $existing = WorkforcePunchEvent::withoutGlobalScopes()
            ->where('idempotency_key', $idempotencyKey)
            ->first();
        if ($existing) {
            return $this->eventResponse($existing, duplicated: true);
        }

        $existingUuid = WorkforcePunchEvent::withoutGlobalScopes()->where('uuid', $uuid)->first();
        if ($existingUuid) {
            return $this->eventResponse($existingUuid, duplicated: true);
        }

        return DB::transaction(function () use (
            $device, $employeeId, $intent, $eventType, $source, $idempotencyKey, $uuid,
            $deviceSequence, $originRecordedAt, $originTimezone, $originUtcOffset, $trustedAnchor, $meta
        ) {
            $open = WorkforceWorkday::withoutGlobalScopes()
                ->where('company_id', $device->company_id)
                ->where('store_id', $device->store_id)
                ->where('employee_id', $employeeId)
                ->whereIn('status', [WorkdayStatus::WORKING, WorkdayStatus::ON_BREAK])
                ->lockForUpdate()
                ->orderByDesc('opened_at')
                ->first();

            $currentStatus = $open?->status ?? WorkdayStatus::NONE;

            if ($intent !== null && $intent !== '') {
                $transition = $this->stateMachine->resolve($currentStatus, $intent);
            } else {
                $transition = $this->stateMachine->applyEvent($currentStatus, (string) $eventType);
            }

            if ($transition->requiresChoice) {
                return [
                    'ok' => false,
                    'code' => $transition->errorCode,
                    'message' => $transition->errorMessage,
                    'requires_choice' => true,
                    'allowed_intents' => $transition->allowedIntents,
                    'sync_status' => null,
                ];
            }

            $receivedAt = CarbonImmutable::now('UTC');
            $skew = $this->computeSkew($originRecordedAt, $receivedAt, $trustedAnchor);
            $anomaly = abs($skew['skew_seconds']) >= (int) config('workforce.clock_skew_review_seconds', 900);
            $warn = abs($skew['skew_seconds']) >= (int) config('workforce.clock_skew_warning_seconds', 120);

            if (! $transition->ok) {
                $event = WorkforcePunchEvent::withoutGlobalScopes()->create([
                    'uuid' => $uuid,
                    'company_id' => $device->company_id,
                    'store_id' => $device->store_id,
                    'employee_id' => $employeeId,
                    'device_id' => $device->id,
                    'workday_id' => $open?->id,
                    'type' => $eventType ?: ($intent === PunchIntent::ARRIVAL ? PunchType::CLOCK_IN : PunchType::CLOCK_OUT),
                    'source' => $source,
                    'sync_status' => PunchSyncStatus::REJECTED,
                    'idempotency_key' => $idempotencyKey,
                    'device_sequence' => $deviceSequence,
                    'origin_recorded_at' => $originRecordedAt,
                    'origin_timezone' => $originTimezone,
                    'origin_utc_offset_minutes' => $originUtcOffset,
                    'server_received_at' => $receivedAt,
                    'trusted_server_anchor_at' => $trustedAnchor,
                    'clock_skew_seconds' => $skew['skew_seconds'],
                    'clock_anomaly' => $anomaly,
                    'rejection_code' => $transition->errorCode,
                    'rejection_message' => $transition->errorMessage,
                    'meta' => array_merge($meta, ['transition' => $transition->toArray()]),
                ]);

                return $this->eventResponse($event);
            }

            $workday = $open;
            if ($transition->opensNewWorkday || ! $workday) {
                $workday = WorkforceWorkday::withoutGlobalScopes()->create([
                    'company_id' => $device->company_id,
                    'store_id' => $device->store_id,
                    'employee_id' => $employeeId,
                    'device_id' => $device->id,
                    'status' => WorkdayStatus::WORKING,
                    'opened_at' => $originRecordedAt,
                    'timezone' => $originTimezone ?: 'Europe/Madrid',
                ]);
            }

            // Piloto: todos los offline → pending_review. Anomalías de reloj también.
            // Post-piloto: config offline_events_require_review=false permite accepted limpio.
            $forceOfflineReview = $source === 'offline'
                && (bool) config('workforce.offline_events_require_review', true);
            $syncStatus = ($forceOfflineReview || $anomaly)
                ? PunchSyncStatus::PENDING_REVIEW
                : PunchSyncStatus::ACCEPTED;

            $event = WorkforcePunchEvent::withoutGlobalScopes()->create([
                'uuid' => $uuid,
                'company_id' => $device->company_id,
                'store_id' => $device->store_id,
                'employee_id' => $employeeId,
                'device_id' => $device->id,
                'workday_id' => $workday->id,
                'type' => $transition->eventType,
                'source' => $source,
                'sync_status' => $syncStatus,
                'idempotency_key' => $idempotencyKey,
                'device_sequence' => $deviceSequence,
                'origin_recorded_at' => $originRecordedAt,
                'origin_timezone' => $originTimezone,
                'origin_utc_offset_minutes' => $originUtcOffset,
                'server_received_at' => $receivedAt,
                'server_accepted_at' => $receivedAt,
                'trusted_server_anchor_at' => $trustedAnchor,
                'clock_skew_seconds' => $skew['skew_seconds'],
                'clock_anomaly' => $anomaly,
                'meta' => array_merge($meta, [
                    'transition' => $transition->toArray(),
                    'clock_warning' => $warn,
                ]),
            ]);

            $workdayUpdates = ['status' => $transition->nextStatus];
            if ($transition->closesWorkday) {
                $workdayUpdates['closed_at'] = $originRecordedAt;
            }
            $workday->update($workdayUpdates);

            return $this->eventResponse($event);
        });
    }

    /**
     * @return array{skew_seconds: int}
     */
    private function computeSkew(
        CarbonImmutable $origin,
        CarbonImmutable $received,
        ?CarbonImmutable $trustedAnchor,
    ): array {
        // Diferencia entre hora de origen declarada y recepción servidor.
        $skew = $origin->diffInSeconds($received, false);
        if ($trustedAnchor) {
            // Si hay ancla, también contrastar origen vs ancla (útil offline)
            $vsAnchor = $origin->diffInSeconds($trustedAnchor, false);
            if (abs($vsAnchor) > abs($skew)) {
                $skew = $vsAnchor;
            }
        }

        return ['skew_seconds' => (int) $skew];
    }

    private function parseTime(mixed $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse((string) $value)->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed> */
    private function rejectResponse(string $code, string $message): array
    {
        return [
            'ok' => false,
            'code' => $code,
            'message' => $message,
            'sync_status' => PunchSyncStatus::REJECTED,
        ];
    }

    /** @return array<string, mixed> */
    private function eventResponse(WorkforcePunchEvent $event, bool $duplicated = false): array
    {
        $ok = in_array($event->sync_status, [PunchSyncStatus::ACCEPTED, PunchSyncStatus::PENDING_REVIEW], true);

        return [
            'ok' => $ok,
            'duplicated' => $duplicated,
            'uuid' => $event->uuid,
            'idempotency_key' => $event->idempotency_key,
            'type' => $event->type,
            'sync_status' => $event->sync_status,
            'workday_id' => $event->workday_id,
            'workday_uuid' => $event->workday?->uuid,
            'code' => $event->rejection_code,
            'rejection_code' => $event->rejection_code,
            'rejection_message' => $event->rejection_message,
            'clock_anomaly' => $event->clock_anomaly,
            'server_received_at' => optional($event->server_received_at)?->toIso8601String(),
            'message' => $this->userMessage($event),
        ];
    }

    private function userMessage(WorkforcePunchEvent $event): string
    {
        return match ($event->sync_status) {
            PunchSyncStatus::ACCEPTED => 'Fichaje registrado y sincronizado.',
            PunchSyncStatus::PENDING_REVIEW => $event->source === 'offline'
                ? 'Fichaje recibido. Pendiente de revisión administrativa.'
                : 'Fichaje recibido con anomalía de reloj. Pendiente de revisión.',
            PunchSyncStatus::REJECTED => $event->rejection_message ?: 'Fichaje rechazado.',
            default => 'Fichaje recibido.',
        };
    }
}
