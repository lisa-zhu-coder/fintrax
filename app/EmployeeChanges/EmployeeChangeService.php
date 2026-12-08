<?php

namespace App\EmployeeChanges;

use App\Models\Employee;
use App\Models\EmployeeChangeRequest;
use App\Models\User;
use App\Models\WorkforceAuditLog;
use App\Portal\PortalIdentity;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class EmployeeChangeService
{
    public function __construct(
        private readonly EmployeeChangeFields $fields,
        private readonly EmployeeChangeCrypto $crypto,
        private readonly EmployeeChangeAuthorizer $authorizer,
        private readonly PortalIdentity $identity,
        private readonly EmployeeChangePresenter $presenter,
        private readonly EmployeeChangeNotifier $notifier,
    ) {}

    /**
     * @return \Illuminate\Support\Collection<int, EmployeeChangeRequest>
     */
    public function ownList(User $user): \Illuminate\Support\Collection
    {
        $employee = $this->identity->resolve($user);
        if (! Schema::hasTable('employee_change_requests')) {
            return collect();
        }

        return EmployeeChangeRequest::withoutGlobalScopes()
            ->where('employee_id', $employee->id)
            ->where('company_id', $employee->company_id)
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @return array<string, int>
     */
    public function pendingIds(User $user): array
    {
        $employee = $this->identity->resolve($user);
        if (! Schema::hasTable('employee_change_requests')) {
            return [];
        }

        return EmployeeChangeRequest::withoutGlobalScopes()
            ->where('employee_id', $employee->id)
            ->where('company_id', $employee->company_id)
            ->where('status', EmployeeChangeRequest::PENDING)
            ->pluck('id', 'field_key')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function ownPending(User $user, string $field): ?EmployeeChangeRequest
    {
        $this->fields->assertAllowed($field);
        $id = $this->pendingIds($user)[$field] ?? null;
        if ($id === null) {
            return null;
        }

        return $this->ownFind($user, $id);
    }

    public function ownFind(User $user, int $requestId): EmployeeChangeRequest
    {
        $employee = $this->identity->resolve($user);
        $request = EmployeeChangeRequest::withoutGlobalScopes()
            ->whereKey($requestId)
            ->where('employee_id', $employee->id)
            ->where('company_id', $employee->company_id)
            ->first();
        if ($request === null) {
            throw new EmployeeChangeException(EmployeeChangeException::FORBIDDEN, 'La solicitud no está disponible.');
        }

        return $request;
    }

    public function proposedValue(EmployeeChangeRequest $request): mixed
    {
        return $this->crypto->decrypt(EmployeeChangeCrypto::VALUE, $request->proposed_encrypted, (int) $request->key_version, $request->field_key);
    }

    /**
     * El valor oficial cifrado al crear la solicitud.
     * available=false distingue un historial que no se guardó de un dato que estaba vacío.
     *
     * @return array{available: bool, value: mixed}
     */
    public function readBaseline(EmployeeChangeRequest $request): array
    {
        if (! is_string($request->baseline_encrypted) || $request->baseline_encrypted === '') {
            return ['available' => false, 'value' => null];
        }

        try {
            return [
                'available' => true,
                'value' => $this->crypto->decrypt(
                    EmployeeChangeCrypto::BASELINE,
                    $request->baseline_encrypted,
                    (int) $request->key_version,
                    $request->field_key,
                ),
            ];
        } catch (EmployeeChangeException) {
            return ['available' => false, 'value' => null];
        }
    }

    public function submit(User $requester, string $field, mixed $input): EmployeeChangeRequest
    {
        $this->fields->assertAllowed($field);
        $this->assertKeys();
        $employee = $this->identity->resolve($requester);
        $proposed = $this->fields->proposed($field, $input);

        $request = DB::transaction(function () use ($requester, $employee, $field, $proposed) {
            $locked = $this->lockEmployee((int) $employee->id);
            $official = $this->fields->official($locked, $field);
            if ($this->fields->same($official, $proposed)) {
                throw new EmployeeChangeException(EmployeeChangeException::UNCHANGED, 'El dato nuevo coincide con el de la ficha.');
            }
            $confirmed = $this->fields->proposed($field, $this->inputFromCanonical($field, $proposed));
            $pending = EmployeeChangeRequest::withoutGlobalScopes()
                ->where('employee_id', $locked->id)
                ->where('field_key', $field)
                ->where('status', EmployeeChangeRequest::PENDING)
                ->exists();
            if ($pending) {
                throw new EmployeeChangeException(EmployeeChangeException::DUPLICATE, 'Ya hay una solicitud pendiente para este dato.');
            }
            $version = $this->crypto->currentVersion();
            $encrypted = $this->crypto->encryptForVersion(EmployeeChangeCrypto::VALUE, $field, $confirmed, $version);
            $baseline = $this->crypto->encryptForVersion(EmployeeChangeCrypto::BASELINE, $field, $official, $version);

            try {
                $request = EmployeeChangeRequest::query()->create([
                    'company_id' => (int) $locked->company_id,
                    'employee_id' => (int) $locked->id,
                    'requested_by_user_id' => (int) $requester->id,
                    'field_key' => $field,
                    'proposed_encrypted' => $encrypted,
                    'baseline_encrypted' => $baseline,
                    'key_version' => $version,
                    'baseline_key_version' => $version,
                    'baseline_hmac' => $this->crypto->hmac($field, $official, $version),
                    'status' => EmployeeChangeRequest::PENDING,
                ]);
            } catch (QueryException $exception) {
                if ($this->isUniqueConflict($exception)) {
                    throw new EmployeeChangeException(EmployeeChangeException::DUPLICATE, 'Ya hay una solicitud pendiente para este dato.');
                }
                throw $exception;
            }

            $this->audit($requester, $locked, $request, 'employee_change.requested', EmployeeChangeRequest::PENDING);

            return $request;
        });
        $this->notifier->requested($request);

        return $request;
    }

    public function cancel(User $actor, int $requestId): EmployeeChangeRequest
    {
        return DB::transaction(function () use ($actor, $requestId) {
            $request = $this->lockRequest($requestId);
            $employee = $this->lockEmployee((int) $request->employee_id);
            $this->assertOwner($actor, $employee, $request);
            $this->assertPending($request);
            $request->forceFill([
                'status' => EmployeeChangeRequest::CANCELLED,
                'cancelled_at' => now(),
            ])->save();
            $this->audit($actor, $employee, $request, 'employee_change.cancelled', EmployeeChangeRequest::CANCELLED);

            return $request;
        });
    }

    public function approve(User $actor, int $requestId): EmployeeChangeRequest
    {
        $this->assertKeys();

        $request = DB::transaction(function () use ($actor, $requestId) {
            $request = $this->lockRequest($requestId);
            $employee = $this->lockEmployee((int) $request->employee_id);
            $this->assertPending($request);
            if ((int) $request->company_id !== (int) $employee->company_id
                || ! $this->authorizer->canReview($actor, $employee, $request->field_key)) {
                throw new EmployeeChangeException(EmployeeChangeException::FORBIDDEN, 'No puedes aprobar esta solicitud.');
            }
            $official = $this->fields->official($employee, $request->field_key);
            $current = $this->crypto->hmac($request->field_key, $official, (int) $request->baseline_key_version);
            if (! hash_equals($request->baseline_hmac, $current)) {
                throw new EmployeeChangeException(EmployeeChangeException::CONFLICT, 'La ficha ha cambiado. Esta solicitud no se puede aprobar.');
            }
            $proposed = $this->crypto->decrypt(EmployeeChangeCrypto::VALUE, $request->proposed_encrypted, (int) $request->key_version, $request->field_key);
            $confirmed = $this->fields->proposed($request->field_key, $this->inputFromCanonical($request->field_key, $proposed));
            $before = $this->snapshot($employee);
            $employee->forceFill($this->fields->attributesFor($employee, $request->field_key, $confirmed))->save();
            $request->forceFill([
                'status' => EmployeeChangeRequest::APPROVED,
                'decided_by_user_id' => (int) $actor->id,
                'decided_at' => now(),
            ])->save();
            $this->audit($actor, $employee, $request, 'employee_change.approved', EmployeeChangeRequest::APPROVED);
            $this->assertUntouched($before, $employee->fresh());

            return $request;
        });
        $this->notifier->decided($request);

        return $request;
    }

    public function reject(User $actor, int $requestId, string $reason): EmployeeChangeRequest
    {
        $this->assertKeys();

        $request = DB::transaction(function () use ($actor, $requestId, $reason) {
            $request = $this->lockRequest($requestId);
            $employee = $this->lockEmployee((int) $request->employee_id);
            $this->assertPending($request);
            if ((int) $request->company_id !== (int) $employee->company_id
                || ! $this->authorizer->canReview($actor, $employee, $request->field_key)) {
                throw new EmployeeChangeException(EmployeeChangeException::FORBIDDEN, 'No puedes rechazar esta solicitud.');
            }
            $official = $this->fields->official($employee, $request->field_key);
            $proposed = $this->crypto->decrypt(EmployeeChangeCrypto::VALUE, $request->proposed_encrypted, (int) $request->key_version, $request->field_key);
            $clean = $this->cleanReason($reason, $proposed, $official);
            $request->forceFill([
                'status' => EmployeeChangeRequest::REJECTED,
                'decided_by_user_id' => (int) $actor->id,
                'decided_at' => now(),
                'decision_reason_encrypted' => $this->crypto->encryptForVersion('reason', $request->field_key, $clean, (int) $request->key_version),
            ])->save();
            $this->audit($actor, $employee, $request, 'employee_change.rejected', EmployeeChangeRequest::REJECTED);

            return $request;
        });
        $this->notifier->decided($request);

        return $request;
    }

    public function reason(EmployeeChangeRequest $request): ?string
    {
        if ($request->decision_reason_encrypted === null) {
            return null;
        }

        $text = $this->crypto->decrypt(
            'reason',
            $request->decision_reason_encrypted,
            (int) $request->key_version,
            $request->field_key,
        );

        return is_string($text) ? $text : null;
    }

    /**
     * @return list<array{id: int, company_id: int, employee_id: int, field_key: string, created_at: string}>
     */
    public function uncovered(User $actor, int $companyId): array
    {
        if (! $actor->hasPermission('admin.roles.edit') || ! $this->authorizer->inCompany($actor, $companyId)) {
            throw new EmployeeChangeException(EmployeeChangeException::FORBIDDEN, 'No puedes consultar las solicitudes sin revisor.');
        }

        $rows = [];
        EmployeeChangeRequest::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('status', EmployeeChangeRequest::PENDING)
            ->orderBy('id')
            ->each(function (EmployeeChangeRequest $request) use (&$rows) {
                $employee = Employee::withoutGlobalScopes()->find($request->employee_id);
                if ($employee === null || $this->hasReviewer($employee, $request->field_key)) {
                    return;
                }
                $rows[] = [
                    'id' => (int) $request->id,
                    'company_id' => (int) $request->company_id,
                    'employee_id' => (int) $request->employee_id,
                    'field_key' => $request->field_key,
                    'created_at' => $request->created_at?->toDateTimeString() ?? '',
                ];
            });

        return $rows;
    }

    /**
     * @return array{seen: int, updated: int, unreadable: int}
     */
    public function rekey(): array
    {
        $this->assertKeys();
        $current = $this->crypto->currentVersion();
        $seen = 0;
        $updated = 0;
        $unreadable = 0;

        EmployeeChangeRequest::withoutGlobalScopes()->orderBy('id')->each(function (EmployeeChangeRequest $request) use ($current, &$seen, &$updated, &$unreadable) {
            $seen++;
            if ((int) $request->key_version === $current) {
                return;
            }
            try {
                $value = $this->crypto->decrypt(EmployeeChangeCrypto::VALUE, $request->proposed_encrypted, (int) $request->key_version, $request->field_key);
                $reason = $request->decision_reason_encrypted === null
                    ? null
                    : $this->crypto->decrypt(EmployeeChangeCrypto::REASON, $request->decision_reason_encrypted, (int) $request->key_version, $request->field_key);
                $hasBaseline = is_string($request->baseline_encrypted) && $request->baseline_encrypted !== '';
                $baseline = $hasBaseline
                    ? $this->crypto->decrypt(EmployeeChangeCrypto::BASELINE, $request->baseline_encrypted, (int) $request->key_version, $request->field_key)
                    : null;
                $request->forceFill([
                    'proposed_encrypted' => $this->crypto->encryptForVersion(EmployeeChangeCrypto::VALUE, $request->field_key, $value, $current),
                    'baseline_encrypted' => $hasBaseline
                        ? $this->crypto->encryptForVersion(EmployeeChangeCrypto::BASELINE, $request->field_key, $baseline, $current)
                        : null,
                    'decision_reason_encrypted' => $reason === null
                        ? null
                        : $this->crypto->encryptForVersion(EmployeeChangeCrypto::REASON, $request->field_key, $reason, $current),
                    'key_version' => $current,
                ])->save();
                $updated++;
            } catch (EmployeeChangeException) {
                $unreadable++;
            }
        });

        return ['seen' => $seen, 'updated' => $updated, 'unreadable' => $unreadable];
    }

    /**
     * @param  array{status?: string, field?: string, store_id?: int, q?: string}  $filters
     * @return \Illuminate\Support\Collection<int, EmployeeChangeRequest>
     */
    public function reviewQueue(User $actor, int $companyId, array $filters = []): \Illuminate\Support\Collection
    {
        if ($companyId <= 0 || ! $this->authorizer->canAccessInbox($actor, $companyId) || ! Schema::hasTable('employee_change_requests')) {
            return collect();
        }
        $status = $filters['status'] ?? EmployeeChangeRequest::PENDING;
        if (! in_array($status, [EmployeeChangeRequest::PENDING, EmployeeChangeRequest::APPROVED, EmployeeChangeRequest::REJECTED], true)) {
            $status = EmployeeChangeRequest::PENDING;
        }
        $query = EmployeeChangeRequest::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('status', $status)
            ->orderByDesc('id');
        $field = $filters['field'] ?? null;
        if (is_string($field) && in_array($field, EmployeeChangeFields::KEYS, true)) {
            $query->where('field_key', $field);
        }
        $storeId = (int) ($filters['store_id'] ?? 0);
        $needle = mb_strtolower(trim((string) ($filters['q'] ?? '')));

        return $query->get()->filter(function (EmployeeChangeRequest $request) use ($actor, $storeId, $needle) {
            $employee = Employee::withoutGlobalScopes()->find($request->employee_id);
            if ($employee === null || ! $this->authorizer->canReview($actor, $employee, $request->field_key)) {
                return false;
            }
            if ($storeId > 0 && ! in_array($storeId, $this->identity->currentStoreIds($employee), true)) {
                return false;
            }
            if ($needle !== '' && ! str_contains(mb_strtolower((string) $employee->full_name), $needle)) {
                return false;
            }
            $request->setRelation('employee', $employee);

            return true;
        })->values();
    }

    public function pendingReviewCount(User $actor, int $companyId): int
    {
        return $this->reviewQueue($actor, $companyId, ['status' => EmployeeChangeRequest::PENDING])->count();
    }

    public function reviewFind(User $actor, int $companyId, int $requestId): EmployeeChangeRequest
    {
        $request = EmployeeChangeRequest::withoutGlobalScopes()->find($requestId);
        $employee = $request === null ? null : Employee::withoutGlobalScopes()->find($request->employee_id);
        if ($request === null || $employee === null
            || (int) $request->company_id !== $companyId
            || (int) $request->company_id !== (int) $employee->company_id
            || ! $this->authorizer->canReview($actor, $employee, $request->field_key)) {
            throw new EmployeeChangeException(EmployeeChangeException::FORBIDDEN, 'La solicitud no está disponible.');
        }
        $request->setRelation('employee', $employee);

        return $request;
    }

    public function officialChanged(EmployeeChangeRequest $request): bool
    {
        try {
            $employee = $request->relationLoaded('employee')
                ? $request->employee
                : Employee::withoutGlobalScopes()->find($request->employee_id);
            if (! $employee instanceof Employee) {
                return true;
            }
            $official = $this->fields->official($employee, $request->field_key);
            $current = $this->crypto->hmac($request->field_key, $official, (int) $request->baseline_key_version);

            return ! hash_equals($request->baseline_hmac, $current);
        } catch (\Throwable) {
            return true;
        }
    }

    public function canListUncovered(User $actor, int $companyId): bool
    {
        return $actor->hasPermission('admin.roles.edit') && $this->authorizer->inCompany($actor, $companyId);
    }

    private function hasReviewer(Employee $employee, string $field): bool
    {
        return $this->authorizer->reviewers($employee, $field)->isNotEmpty();
    }

    private function lockEmployee(int $employeeId): Employee
    {
        $employee = Employee::withoutGlobalScopes()->whereKey($employeeId)->lockForUpdate()->first();
        if ($employee === null) {
            throw new EmployeeChangeException(EmployeeChangeException::FORBIDDEN, 'No puedes aprobar esta solicitud.');
        }

        return $employee;
    }

    private function lockRequest(int $requestId): EmployeeChangeRequest
    {
        $request = EmployeeChangeRequest::withoutGlobalScopes()->whereKey($requestId)->lockForUpdate()->first();
        if ($request === null) {
            throw new EmployeeChangeException(EmployeeChangeException::FORBIDDEN, 'La solicitud no está disponible.');
        }

        return $request;
    }

    private function assertOwner(User $actor, Employee $employee, EmployeeChangeRequest $request): void
    {
        if ((int) $actor->id !== (int) $employee->user_id || (int) $actor->id !== (int) $request->requested_by_user_id) {
            throw new EmployeeChangeException(EmployeeChangeException::FORBIDDEN, 'Solo puedes cancelar tu propia solicitud.');
        }
    }

    private function assertPending(EmployeeChangeRequest $request): void
    {
        if ($request->status !== EmployeeChangeRequest::PENDING) {
            throw new EmployeeChangeException(EmployeeChangeException::NOT_PENDING, 'Esta solicitud ya está resuelta.');
        }
    }

    private function assertKeys(): void
    {
        if (! $this->crypto->canUseCurrent()) {
            throw new EmployeeChangeException(EmployeeChangeException::KEYS, 'Faltan las claves para guardar la solicitud.');
        }
    }

    private function cleanReason(string $reason, mixed $proposed, mixed $official): string
    {
        $clean = preg_replace('/\s+/u', ' ', trim($reason)) ?? '';
        if ($clean === '' || mb_strlen($clean) > 280) {
            throw new EmployeeChangeException(EmployeeChangeException::REASON, 'Escribe un motivo breve, sin el dato solicitado.');
        }
        $folded = mb_strtolower($clean);
        foreach (array_merge($this->fields->needles($proposed), $this->fields->needles($official)) as $needle) {
            if (str_contains($folded, $needle)) {
                throw new EmployeeChangeException(EmployeeChangeException::REASON, 'El motivo no puede incluir el dato de la ficha.');
            }
        }
        if ($this->fields->looksLikeSecret($clean)) {
            throw new EmployeeChangeException(EmployeeChangeException::REASON, 'El motivo no puede incluir el dato de la ficha.');
        }

        return $clean;
    }

    private function inputFromCanonical(string $field, mixed $canonical): mixed
    {
        if ($field === EmployeeChangeFields::ADDRESS) {
            return is_array($canonical) ? $canonical : [];
        }

        return $canonical;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(Employee $employee): array
    {
        $current = Employee::withoutGlobalScopes()->find($employee->id) ?? $employee;
        $stores = '';
        if (Schema::hasTable('employee_store')) {
            $stores = $current->stores()->withoutGlobalScopes()->orderBy('stores.id')->pluck('stores.id')->implode(',');
        }

        return [
            'hours' => (string) $current->getAttribute('hours'),
            'position' => (string) $current->getAttribute('position'),
            'start_date' => (string) $current->getAttribute('start_date'),
            'end_date' => (string) $current->getAttribute('end_date'),
            'gross_salary' => (string) $current->getAttribute('gross_salary'),
            'net_salary' => (string) $current->getAttribute('net_salary'),
            'additional_hour_rate' => (string) $current->getAttribute('additional_hour_rate'),
            'user_id' => (string) $current->user_id,
            'stores' => $stores,
        ];
    }

    private function assertUntouched(array $before, Employee $employee): void
    {
        $after = $this->snapshot($employee);
        if ($before !== $after) {
            throw new EmployeeChangeException(EmployeeChangeException::INVALID, 'La aprobación ha intentado cambiar datos que no corresponden.');
        }
    }

    private function audit(User $actor, Employee $employee, EmployeeChangeRequest $request, string $action, string $status): void
    {
        if (! Schema::hasTable('workforce_audit_logs')) {
            return;
        }

        WorkforceAuditLog::query()->create([
            'company_id' => (int) $employee->company_id,
            'actor_user_id' => (int) $actor->id,
            'action' => $action,
            'subject_type' => Employee::class,
            'subject_id' => (int) $employee->id,
            'after' => [
                'request_id' => (int) $request->id,
                'field_key' => $request->field_key,
                'status' => $status,
            ],
        ]);
    }

    private function isUniqueConflict(QueryException $exception): bool
    {
        $state = $exception->errorInfo[0] ?? '';

        return $state === '23000' || str_contains(strtolower($exception->getMessage()), 'unique');
    }
}
