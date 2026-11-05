<?php

namespace App\Services\Workforce;

use App\Models\WorkforceDevice;
use App\Models\WorkforceSyncBatch;
use Illuminate\Support\Facades\Cache;

final class PunchSyncService
{
    public function __construct(
        private readonly PunchIngestService $ingest,
    ) {
    }

    /**
     * Procesa un lote offline en orden. Un solo lote concurrente por dispositivo.
     *
     * @param  list<array<string, mixed>>  $events
     * @return array<string, mixed>
     */
    public function syncBatch(WorkforceDevice $device, array $events, ?string $batchUuid = null): array
    {
        if (! $device->isActive()) {
            return [
                'ok' => false,
                'code' => 'device_revoked',
                'message' => 'Dispositivo revocado. No se admiten sincronizaciones.',
                'results' => [],
            ];
        }

        $lockKey = 'workforce:sync:device:'.$device->id;
        $lock = null;
        try {
            $lock = Cache::lock($lockKey, 60);
            if (! $lock->get()) {
                return [
                    'ok' => false,
                    'code' => 'sync_in_progress',
                    'message' => 'Ya hay una sincronización en curso para este dispositivo.',
                    'results' => [],
                ];
            }
        } catch (\Throwable) {
            // Drivers sin soporte de locks (p. ej. array en tests): continuar en proceso único.
            $lock = null;
        }

        try {
            $max = (int) config('workforce.sync_max_batch_size', 100);
            if (count($events) > $max) {
                return [
                    'ok' => false,
                    'code' => 'batch_too_large',
                    'message' => "Máximo {$max} eventos por lote.",
                    'results' => [],
                ];
            }

            usort($events, function (array $a, array $b) {
                $sa = $a['device_sequence'] ?? PHP_INT_MAX;
                $sb = $b['device_sequence'] ?? PHP_INT_MAX;
                if ($sa === $sb) {
                    return strcmp((string) ($a['origin_recorded_at'] ?? ''), (string) ($b['origin_recorded_at'] ?? ''));
                }

                return $sa <=> $sb;
            });

            $batch = WorkforceSyncBatch::withoutGlobalScopes()->create([
                'uuid' => $batchUuid ?: null,
                'company_id' => $device->company_id,
                'store_id' => $device->store_id,
                'device_id' => $device->id,
                'events_count' => count($events),
                'status' => 'processing',
                'started_at' => now(),
            ]);

            $results = [];
            $accepted = 0;
            $rejected = 0;
            $pending = 0;

            foreach ($events as $event) {
                $result = $this->ingest->ingestOfflineEvent($device, $event);
                $results[] = $result;
                $status = $result['sync_status'] ?? null;
                if ($status === 'accepted') {
                    $accepted++;
                } elseif ($status === 'pending_review') {
                    $pending++;
                } elseif ($status === 'rejected' || ($result['ok'] ?? false) === false) {
                    $rejected++;
                }
            }

            $batch->update([
                'accepted_count' => $accepted,
                'rejected_count' => $rejected,
                'pending_review_count' => $pending,
                'status' => 'completed',
                'finished_at' => now(),
            ]);

            $device->forceFill(['last_synced_at' => now()])->saveQuietly();

            return [
                'ok' => true,
                'batch_uuid' => $batch->uuid,
                'server_time' => now()->toIso8601String(),
                'results' => $results,
            ];
        } finally {
            optional($lock)->release();
        }
    }
}
