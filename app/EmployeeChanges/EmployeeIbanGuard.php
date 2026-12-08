<?php

namespace App\EmployeeChanges;

use App\Models\Employee;
use App\Models\User;
use App\Models\WorkforceAuditLog;
use App\Portal\PortalProfileReader;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Lectura y escritura directa del IBAN de la ficha.
 * La edición no concede lectura. La revisión de solicitudes tampoco.
 */
final class EmployeeIbanGuard
{
    public function __construct(
        private readonly EmployeeChangeAuthorizer $authorizer,
        private readonly EmployeeChangeFields $fields,
        private readonly PortalProfileReader $profiles,
    ) {}

    public function canView(User $actor, Employee $employee): bool
    {
        return $this->authorizer->canViewEmployeeIban($actor, $employee);
    }

    public function canEdit(User $actor, Employee $employee): bool
    {
        return $this->authorizer->canEditBank($actor, $employee);
    }

    public function canOfferOnCreate(User $actor, int $companyId): bool
    {
        return $this->authorizer->canOfferIbanOnCreate($actor, $companyId);
    }

    public function mask(Employee $employee): string
    {
        $compact = $this->compact($employee->getAttribute('iban'));
        if ($compact === null) {
            return 'Sin dato';
        }
        $tail = strlen($compact) <= 4 ? $compact : substr($compact, -4);

        return '•••• '.$tail;
    }

    public function readable(Employee $employee): ?string
    {
        return $this->profiles->readableIban($employee);
    }

    /**
     * @param  list<int|string>  $storeIds
     * @return array{write: bool, value: ?string}
     */
    public function consume(Request $request, User $actor, ?Employee $employee, int $companyId, array $storeIds): array
    {
        if (! $request->exists('iban')) {
            return ['write' => false, 'value' => null];
        }

        $raw = $request->input('iban');
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            return ['write' => false, 'value' => null];
        }

        $allowed = $employee instanceof Employee
            ? $this->authorizer->canEditBank($actor, $employee)
            : $this->authorizer->canSetIbanOnCreate($actor, $companyId, $storeIds);
        if (! $allowed) {
            $this->deny($actor, $employee, $employee ? (int) $employee->company_id : $companyId);

            throw ValidationException::withMessages([
                'iban' => 'No puedes modificar el IBAN.',
            ]);
        }
        if (! is_string($raw) || str_contains($raw, '•')) {
            throw ValidationException::withMessages([
                'iban' => 'El IBAN no es válido.',
            ]);
        }

        try {
            $value = $this->fields->proposed(EmployeeChangeFields::IBAN, $raw);
        } catch (EmployeeChangeException) {
            throw ValidationException::withMessages([
                'iban' => 'El IBAN no es válido.',
            ]);
        }
        if (! is_string($value) || $value === '') {
            throw ValidationException::withMessages([
                'iban' => 'El IBAN no es válido.',
            ]);
        }

        return ['write' => true, 'value' => $value];
    }

    /**
     * Sustituye solo employees.iban. Un valor vacío no lo borra.
     *
     * @return array{mask: ?string}
     */
    public function replace(User $actor, Employee $employee, mixed $raw): array
    {
        if (! is_string($raw) || trim($raw) === '') {
            throw ValidationException::withMessages([
                'iban' => 'Escribe el IBAN completo. Un campo vacío no lo borra.',
            ]);
        }
        if (! $this->canEdit($actor, $employee)) {
            $this->deny($actor, $employee, (int) $employee->company_id);

            throw ValidationException::withMessages([
                'iban' => 'No puedes modificar el IBAN.',
            ]);
        }
        if (str_contains($raw, '•')) {
            throw ValidationException::withMessages([
                'iban' => 'El IBAN no es válido.',
            ]);
        }

        try {
            $value = $this->fields->proposed(EmployeeChangeFields::IBAN, $raw);
        } catch (EmployeeChangeException) {
            throw ValidationException::withMessages([
                'iban' => 'El IBAN no es válido.',
            ]);
        }
        if (! is_string($value) || $value === '') {
            throw ValidationException::withMessages([
                'iban' => 'El IBAN no es válido.',
            ]);
        }

        $employee->update(['iban' => $value]);
        $this->updated($actor, $employee);

        return [
            'mask' => $this->canView($actor, $employee) ? $this->mask($employee->fresh()) : null,
        ];
    }

    public function remove(User $actor, Employee $employee, bool $confirmed): void
    {
        if (! $this->canEdit($actor, $employee)) {
            $this->deny($actor, $employee, (int) $employee->company_id);

            throw ValidationException::withMessages([
                'iban_removal' => 'No puedes eliminar el IBAN.',
            ]);
        }
        if (! $confirmed) {
            throw ValidationException::withMessages([
                'confirm_iban_removal' => 'Confirma que quieres eliminar el IBAN.',
            ]);
        }
        if ($this->compact($employee->getAttribute('iban')) === null) {
            return;
        }

        $employee->update(['iban' => null]);
        $this->removed($actor, $employee);
    }

    private function deny(User $actor, ?Employee $employee, int $companyId): void
    {
        if (! Schema::hasTable('workforce_audit_logs')) {
            return;
        }

        WorkforceAuditLog::query()->create([
            'company_id' => $companyId > 0 ? $companyId : null,
            'actor_user_id' => $actor->id,
            'action' => 'employee_bank.denied',
            'subject_type' => Employee::class,
            'subject_id' => $employee?->id,
            'after' => [
                'field' => 'iban',
                'result' => 'denied',
            ],
        ]);
    }

    private function updated(User $actor, Employee $employee): void
    {
        if (! Schema::hasTable('workforce_audit_logs')) {
            return;
        }

        WorkforceAuditLog::query()->create([
            'company_id' => (int) $employee->company_id ?: null,
            'actor_user_id' => $actor->id,
            'action' => 'employee_bank.updated',
            'subject_type' => Employee::class,
            'subject_id' => $employee->id,
            'after' => [
                'field' => 'iban',
                'result' => 'updated',
            ],
        ]);
    }

    private function removed(User $actor, Employee $employee): void
    {
        if (! Schema::hasTable('workforce_audit_logs')) {
            return;
        }

        WorkforceAuditLog::query()->create([
            'company_id' => (int) $employee->company_id ?: null,
            'actor_user_id' => $actor->id,
            'action' => 'employee_bank.removed',
            'subject_type' => Employee::class,
            'subject_id' => $employee->id,
            'after' => [
                'field' => 'iban',
                'result' => 'removed',
            ],
        ]);
    }

    private function compact(mixed $iban): ?string
    {
        if (! is_string($iban)) {
            return null;
        }
        $compact = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $iban));

        return $compact === '' ? null : $compact;
    }
}
