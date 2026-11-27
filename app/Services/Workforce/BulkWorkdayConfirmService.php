<?php

namespace App\Services\Workforce;

use App\Models\Employee;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceWorkday;
use App\Models\WorkforceWorkdayValidation;
use App\Support\Workforce\WorkforceDateTime;
use App\Workforce\ValidationStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Revisión y confirmación masiva de jornadas (reutiliza reconcile + confirmManualWithoutPunches).
 */
final class BulkWorkdayConfirmService
{
    public function __construct(
        private readonly WorkdayValidationAssembler $assembler,
        private readonly WorkdayValidationService $validations,
        private readonly WorkdayShiftMatchingService $matching,
        private readonly MonthlyLaborBalanceRefresher $monthlyRefresh,
    ) {
    }

    /**
     * @param  list<array{store_id:int,employee_id:int,work_date:string}>  $items
     * @return array{
     *   ready: list<array<string,mixed>>,
     *   needs_manual: list<array<string,mixed>>,
     *   blocked: list<array<string,mixed>>,
     *   done: list<array<string,mixed>>,
     *   closed: list<array<string,mixed>>,
     *   skip: list<array<string,mixed>>,
     *   counts: array<string,int>
     * }
     */
    public function review(int $companyId, array $items): array
    {
        $buckets = [
            'ready' => [],
            'needs_manual' => [],
            'blocked' => [],
            'done' => [],
            'closed' => [],
            'skip' => [],
        ];

        foreach ($items as $item) {
            $classified = $this->classifyItem($companyId, $item);
            $bucket = $classified['bucket'];
            if (! isset($buckets[$bucket])) {
                $bucket = 'blocked';
            }
            $buckets[$bucket][] = $classified['payload'];
        }

        $counts = [];
        foreach ($buckets as $key => $list) {
            $counts[$key] = count($list);
        }
        $counts['total'] = array_sum($counts);

        return $buckets + ['counts' => $counts];
    }

    /**
     * @param  array{
     *   store_id: int,
     *   items_ready?: list<array{employee_id:int,work_date:string,lock_version?:int|null,validation_id?:int|null}>,
     *   items_manual?: list<array{employee_id:int,work_date:string,include?:bool,proposal_intervals?:list<array>,proposal_breaks?:list<array>,confirmed_schedule_shift_ids?:list<int>,lock_version?:int|null}>,
     *   manual_reason?: string|null,
     *   confirm_only_valid?: bool
     * }  $input
     * @return array{
     *   confirmed: list<array{employee_name:string,work_date:string,mode:string}>,
     *   excluded: list<array{employee_name:string,work_date:string,reason:string}>,
     *   ok: bool
     * }
     */
    public function confirm(User $actor, int $companyId, array $input): array
    {
        $storeId = (int) $input['store_id'];
        $confirmOnlyValid = (bool) ($input['confirm_only_valid'] ?? false);
        $manualReason = trim((string) ($input['manual_reason'] ?? ''));
        $itemsReady = array_values($input['items_ready'] ?? []);
        $itemsManual = array_values(array_filter(
            $input['items_manual'] ?? [],
            fn ($i) => (bool) ($i['include'] ?? false)
        ));

        if ($itemsManual !== [] && mb_strlen($manualReason) < 5) {
            throw ValidationException::withMessages([
                'manual_reason' => 'Indique el motivo (mín. 5 caracteres) para las jornadas sin fichajes incluidas.',
            ]);
        }

        if ($itemsReady === [] && $itemsManual === []) {
            throw ValidationException::withMessages([
                'items' => 'No hay jornadas válidas para confirmar.',
            ]);
        }

        // Pre-check: si no es confirm_only_valid, todas las ready/manual deben seguir clasificando bien.
        if (! $confirmOnlyValid) {
            foreach ($itemsReady as $item) {
                $c = $this->classifyItem($companyId, [
                    'store_id' => $storeId,
                    'employee_id' => (int) $item['employee_id'],
                    'work_date' => (string) $item['work_date'],
                ]);
                if ($c['bucket'] !== 'ready') {
                    throw ValidationException::withMessages([
                        'items' => sprintf(
                            '%s · %s: %s. Active «Confirmar solo las válidas» o desmarque esa jornada.',
                            $c['payload']['employee_name'],
                            $this->formatDateLabel((string) $item['work_date']),
                            $c['payload']['reason'] ?? 'No está lista para confirmar'
                        ),
                    ]);
                }
            }
            foreach ($itemsManual as $item) {
                $c = $this->classifyItem($companyId, [
                    'store_id' => $storeId,
                    'employee_id' => (int) $item['employee_id'],
                    'work_date' => (string) $item['work_date'],
                ]);
                if ($c['bucket'] !== 'needs_manual') {
                    throw ValidationException::withMessages([
                        'items' => sprintf(
                            '%s · %s: %s.',
                            $c['payload']['employee_name'],
                            $this->formatDateLabel((string) $item['work_date']),
                            $c['payload']['reason'] ?? 'No admite confirmación manual'
                        ),
                    ]);
                }
            }
        }

        return $this->monthlyRefresh->runBatched(function () use ($actor, $companyId, $storeId, $itemsReady, $itemsManual, $manualReason, $confirmOnlyValid) {
            return DB::transaction(function () use ($actor, $companyId, $storeId, $itemsReady, $itemsManual, $manualReason, $confirmOnlyValid) {
            $confirmed = [];
            $excluded = [];

            foreach ($itemsReady as $item) {
                $employeeId = (int) $item['employee_id'];
                $workDate = (string) $item['work_date'];
                $employee = Employee::query()->find($employeeId);
                $name = $employee?->full_name ?: 'Empleado';

                try {
                    if ($this->assembler->isPeriodClosed($companyId, $workDate)) {
                        throw ValidationException::withMessages(['period' => 'Período cerrado']);
                    }

                    $row = $this->assembler->buildRow(
                        $companyId,
                        $storeId,
                        $employee ?? new Employee(['id' => $employeeId, 'full_name' => $name]),
                        $workDate,
                        $this->findWorkday($companyId, $storeId, $employeeId, $workDate),
                        $this->findValidation($companyId, $storeId, $employeeId, $workDate),
                        $this->matching->resolvePlanVersionForDate($companyId, $storeId, CarbonImmutable::parse($workDate, 'Europe/Madrid')),
                    );

                    if (($row['bulk_bucket'] ?? '') !== 'ready') {
                        if (! $confirmOnlyValid) {
                            throw ValidationException::withMessages(['status' => $row['status_label'] ?? 'No elegible']);
                        }
                        $excluded[] = [
                            'employee_name' => $name,
                            'work_date' => $workDate,
                            'reason' => $this->blockReasonFromRow($row),
                        ];
                        continue;
                    }

                    $validation = $this->ensureReadyValidation($actor, $companyId, $storeId, $employeeId, $workDate, $row, $item);
                    // propose() incrementa lock_version: conciliar con la versión fresca.
                    $this->validations->reconcile($actor, $validation, (int) $validation->lock_version);
                    $confirmed[] = [
                        'employee_name' => $name,
                        'work_date' => $workDate,
                        'mode' => 'reconcile',
                    ];
                } catch (ValidationException $e) {
                    $reason = collect($e->errors())->flatten()->first() ?? 'No se pudo confirmar';
                    if (! $confirmOnlyValid) {
                        throw $e;
                    }
                    $excluded[] = [
                        'employee_name' => $name,
                        'work_date' => $workDate,
                        'reason' => (string) $reason,
                    ];
                }
            }

            foreach ($itemsManual as $item) {
                $employeeId = (int) $item['employee_id'];
                $workDate = (string) $item['work_date'];
                $employee = Employee::query()->find($employeeId);
                $name = $employee?->full_name ?: 'Empleado';

                try {
                    if ($this->assembler->isPeriodClosed($companyId, $workDate)) {
                        throw ValidationException::withMessages(['period' => 'Período cerrado']);
                    }

                    $intervals = $item['proposal_intervals'] ?? null;
                    if (! is_array($intervals) || $intervals === []) {
                        $row = $this->assembler->buildRow(
                            $companyId,
                            $storeId,
                            $employee ?? new Employee(['id' => $employeeId, 'full_name' => $name]),
                            $workDate,
                            null,
                            $this->findValidation($companyId, $storeId, $employeeId, $workDate),
                            $this->matching->resolvePlanVersionForDate($companyId, $storeId, CarbonImmutable::parse($workDate, 'Europe/Madrid')),
                        );
                        $intervals = $this->suggestedIntervalsFromRow($row);
                    }

                    $this->validations->confirmManualWithoutPunches($actor, [
                        'company_id' => $companyId,
                        'store_id' => $storeId,
                        'employee_id' => $employeeId,
                        'work_date' => $workDate,
                        'proposal_intervals' => $intervals,
                        'proposal_breaks' => $item['proposal_breaks'] ?? null,
                        'confirmed_schedule_shift_ids' => $item['confirmed_schedule_shift_ids'] ?? null,
                        'lock_version' => $item['lock_version'] ?? null,
                        'reason' => $manualReason,
                    ]);

                    $confirmed[] = [
                        'employee_name' => $name,
                        'work_date' => $workDate,
                        'mode' => 'manual',
                    ];
                } catch (ValidationException $e) {
                    $reason = collect($e->errors())->flatten()->first() ?? 'No se pudo confirmar';
                    if (! $confirmOnlyValid) {
                        throw $e;
                    }
                    $excluded[] = [
                        'employee_name' => $name,
                        'work_date' => $workDate,
                        'reason' => (string) $reason,
                    ];
                }
            }

            return [
                'ok' => true,
                'confirmed' => $confirmed,
                'excluded' => $excluded,
            ];
            });
        });
    }

    /**
     * @param  array{store_id:int,employee_id:int,work_date:string}  $item
     * @return array{bucket:string,payload:array<string,mixed>}
     */
    private function classifyItem(int $companyId, array $item): array
    {
        $storeId = (int) $item['store_id'];
        $employeeId = (int) $item['employee_id'];
        $workDate = (string) $item['work_date'];

        $employee = Employee::query()->find($employeeId);
        $name = trim((string) ($employee?->full_name ?? ''));
        if ($name === '') {
            $name = 'Empleado';
        }

        if (! $employee || (int) $employee->company_id !== $companyId) {
            return [
                'bucket' => 'blocked',
                'payload' => [
                    'employee_id' => $employeeId,
                    'employee_name' => $name,
                    'work_date' => $workDate,
                    'work_date_label' => $this->formatDateLabel($workDate),
                    'reason' => 'Empleado no válido para esta empresa',
                ],
            ];
        }

        $store = Store::query()->find($storeId);
        if (! $store || (int) $store->company_id !== $companyId) {
            return [
                'bucket' => 'blocked',
                'payload' => [
                    'employee_id' => $employeeId,
                    'employee_name' => $name,
                    'work_date' => $workDate,
                    'work_date_label' => $this->formatDateLabel($workDate),
                    'reason' => 'Establecimiento no válido',
                ],
            ];
        }

        $version = $this->matching->resolvePlanVersionForDate(
            $companyId,
            $storeId,
            CarbonImmutable::parse($workDate, 'Europe/Madrid')
        );
        $workday = $this->findWorkday($companyId, $storeId, $employeeId, $workDate);
        $validation = $this->findValidation($companyId, $storeId, $employeeId, $workDate);
        $row = $this->assembler->buildRow($companyId, $storeId, $employee, $workDate, $workday, $validation, $version);

        $bucket = (string) ($row['bulk_bucket'] ?? 'blocked');
        $payload = [
            'key' => $row['key'],
            'employee_id' => $employeeId,
            'employee_name' => $name,
            'work_date' => $workDate,
            'work_date_label' => $this->formatDateLabel($workDate),
            'validation_id' => $row['validation_id'],
            'lock_version' => $row['lock_version'],
            'workday_id' => $row['workday_id'],
            'status' => $row['status'],
            'status_label' => $row['status_label'],
            'label' => $row['proposal']['label'] ?? ($row['planned']['label'] ?? '—'),
            'planned_label' => $row['planned']['label'] ?? '—',
            'punched_label' => $row['punched']['label'] ?? '—',
            'reason' => $this->blockReasonFromRow($row),
            'suggested_intervals' => $this->suggestedIntervalsFromRow($row),
            'confirmed_schedule_shift_ids' => $row['confirmed_schedule_shift_ids'] ?? [],
            'source' => empty($row['workday_id']) ? 'planned' : 'punched',
            'include' => $bucket === 'needs_manual',
        ];

        return ['bucket' => $bucket, 'payload' => $payload];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $item
     */
    private function ensureReadyValidation(
        User $actor,
        int $companyId,
        int $storeId,
        int $employeeId,
        string $workDate,
        array $row,
        array $item,
    ): WorkforceWorkdayValidation {
        $existing = $this->findValidation($companyId, $storeId, $employeeId, $workDate);
        if ($existing && $existing->status === ValidationStatus::RECONCILED) {
            throw ValidationException::withMessages(['status' => 'Ya conciliada']);
        }

        $intervals = $row['proposal']['intervals'] ?? [];
        if ($intervals === [] && ! empty($row['punched']['intervals'])) {
            $intervals = collect($row['punched']['intervals'])->map(fn ($i) => [
                'start' => $i['starts_at'] ?? $i['start'] ?? null,
                'end' => $i['ends_at'] ?? $i['end'] ?? null,
                'source' => 'punched',
            ])->all();
        }

        $normalized = [];
        foreach ($intervals as $interval) {
            $start = WorkforceDateTime::civil($interval['starts_at'] ?? $interval['start'] ?? null);
            $end = WorkforceDateTime::civil($interval['ends_at'] ?? $interval['end'] ?? null);
            if (! $start || ! $end) {
                continue;
            }
            $normalized[] = [
                'start' => $start->format('Y-m-d H:i:s'),
                'end' => $end->format('Y-m-d H:i:s'),
                'source' => $interval['source'] ?? 'punched',
            ];
        }

        if ($normalized === []) {
            throw ValidationException::withMessages(['proposal_intervals' => 'Sin intervalos validados']);
        }

        return $this->validations->propose($actor, [
            'company_id' => $companyId,
            'store_id' => $storeId,
            'employee_id' => $employeeId,
            'work_date' => $workDate,
            'workday_id' => $row['workday_id'] ?? null,
            'proposal_intervals' => $normalized,
            'confirmed_schedule_shift_ids' => $row['confirmed_schedule_shift_ids'] ?? null,
            'lock_version' => $item['lock_version'] ?? $existing?->lock_version,
        ]);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<array{start:string,end:string,source:string}>
     */
    private function suggestedIntervalsFromRow(array $row): array
    {
        $planned = $row['planned']['intervals'] ?? [];
        $out = [];
        foreach ($planned as $interval) {
            $start = WorkforceDateTime::civil($interval['starts_at'] ?? null);
            $end = WorkforceDateTime::civil($interval['ends_at'] ?? null);
            if (! $start || ! $end) {
                continue;
            }
            $out[] = [
                'start' => $start->format('Y-m-d H:i:s'),
                'end' => $end->format('Y-m-d H:i:s'),
                'source' => 'planned',
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function blockReasonFromRow(array $row): string
    {
        $bucket = $row['bulk_bucket'] ?? 'blocked';
        return match ($bucket) {
            'done' => 'Ya confirmada',
            'closed' => 'Período cerrado',
            'skip' => $row['non_working_label'] ?? 'Día libre / ausencia',
            'needs_manual' => 'Sin fichajes — requiere motivo',
            'ready' => 'Lista para confirmar',
            default => $this->firstBlockingIncident($row),
        };
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function firstBlockingIncident(array $row): string
    {
        $incidents = $row['incidents'] ?? [];
        if ($incidents !== []) {
            return (string) $incidents[0];
        }
        if (($row['status'] ?? '') === ValidationStatus::CORRECTION_PENDING) {
            return 'Corrección pendiente';
        }
        if (! ($row['hours_consolidated'] ?? false) && ! empty($row['workday_id'])) {
            return 'Fichaje incompleto';
        }

        return $row['status_label'] ?? 'Requiere intervención';
    }

    private function findWorkday(int $companyId, int $storeId, int $employeeId, string $workDate): ?WorkforceWorkday
    {
        return WorkforceWorkday::query()
            ->with(['punchEvents', 'corrections'])
            ->where('company_id', $companyId)
            ->where('store_id', $storeId)
            ->where('employee_id', $employeeId)
            ->whereDate('opened_at', $workDate)
            ->orderByDesc('id')
            ->first();
    }

    private function findValidation(int $companyId, int $storeId, int $employeeId, string $workDate): ?WorkforceWorkdayValidation
    {
        return WorkforceWorkdayValidation::query()
            ->where('company_id', $companyId)
            ->where('store_id', $storeId)
            ->where('employee_id', $employeeId)
            ->whereDate('work_date', $workDate)
            ->first();
    }

    private function formatDateLabel(string $workDate): string
    {
        try {
            return CarbonImmutable::parse($workDate, 'Europe/Madrid')->locale('es')->isoFormat('ddd D/MM');
        } catch (\Throwable) {
            return $workDate;
        }
    }
}
