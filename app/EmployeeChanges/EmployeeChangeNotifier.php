<?php

namespace App\EmployeeChanges;

use App\Mail\EmployeeChangeDecidedMail;
use App\Mail\EmployeeChangeRequestedMail;
use App\Models\Employee;
use App\Models\EmployeeChangeRequest;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Avisos después de guardar la solicitud. Un fallo de correo no deshace la decisión.
 */
final class EmployeeChangeNotifier
{
    public function __construct(
        private readonly EmployeeChangeAuthorizer $authorizer,
        private readonly EmployeeChangePresenter $presenter,
    ) {}

    public function requested(EmployeeChangeRequest $request): void
    {
        $employee = Employee::withoutGlobalScopes()->find($request->employee_id);
        if ($employee === null) {
            return;
        }
        $label = $this->presenter->label($request->field_key);
        $url = route('employees.changes.show', $request);
        foreach ($this->authorizer->reviewers($employee, $request->field_key) as $reviewer) {
            if ((int) $reviewer->id === (int) $request->requested_by_user_id) {
                continue;
            }
            $this->send(new EmployeeChangeRequestedMail((string) $employee->full_name, $label, $url), $reviewer->email, (int) $request->id, 'reviewer');
        }
    }

    public function decided(EmployeeChangeRequest $request): void
    {
        $employee = Employee::withoutGlobalScopes()->find($request->employee_id);
        if ($employee === null) {
            return;
        }
        $user = $employee->user_id === null ? null : User::query()->find($employee->user_id);
        $email = $this->address($user?->email) ?? $this->address($employee->email);
        $sent = $this->send(
            new EmployeeChangeDecidedMail(
                $this->presenter->label($request->field_key),
                $this->presenter->status($request->status),
                route('portal.perfil.solicitudes'),
            ),
            $email,
            (int) $request->id,
            'employee',
        );
        if ($sent) {
            $request->forceFill(['employee_notified_at' => now()])->save();
        }
    }

    private function send(EmployeeChangeRequestedMail|EmployeeChangeDecidedMail $mail, mixed $email, int $requestId, string $kind): bool
    {
        $address = $this->address($email);
        if ($address === null) {
            $this->failed($requestId, $kind);

            return false;
        }
        try {
            Mail::to($address)->send($mail);

            return true;
        } catch (Throwable) {
            $this->failed($requestId, $kind);

            return false;
        }
    }

    private function address(mixed $email): ?string
    {
        return is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    private function failed(int $requestId, string $kind): void
    {
        Log::warning('employee_change.mail_failed', [
            'request_id' => $requestId,
            'kind' => $kind,
        ]);
    }
}
