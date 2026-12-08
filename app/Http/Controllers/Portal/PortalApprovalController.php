<?php

namespace App\Http\Controllers\Portal;

use App\EmployeeChanges\EmployeeChangeAuthorizer;
use App\EmployeeChanges\EmployeeChangeException;
use App\EmployeeChanges\EmployeeChangeFields;
use App\EmployeeChanges\EmployeeChangePresenter;
use App\EmployeeChanges\EmployeeChangeService;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeChangeRequest;
use Illuminate\Http\Request;

class PortalApprovalController extends Controller
{
    public function __construct(
        private EmployeeChangeService $changes,
        private EmployeeChangeAuthorizer $authorizer,
        private EmployeeChangePresenter $presenter,
        private EmployeeChangeFields $fields,
    ) {}

    public function index(Request $request)
    {
        $employee = $this->employee($request);
        $companyId = (int) $employee->company_id;
        if (! $this->authorizer->canAccessInbox($request->user(), $companyId)) {
            abort(403);
        }
        $status = (string) $request->query('estado', EmployeeChangeRequest::PENDING);
        if (! in_array($status, [EmployeeChangeRequest::PENDING, EmployeeChangeRequest::APPROVED, EmployeeChangeRequest::REJECTED], true)) {
            $status = EmployeeChangeRequest::PENDING;
        }
        $rows = $this->changes->reviewQueue($request->user(), $companyId, ['status' => $status])
            ->map(fn (EmployeeChangeRequest $row) => [
                'id' => (int) $row->id,
                'employee' => (string) ($row->employee?->full_name ?? 'Empleado'),
                'label' => $this->presenter->label($row->field_key),
                'date' => $this->presenter->when($row->created_at),
                'status' => $row->status,
                'status_label' => $this->presenter->status($row->status),
            ]);

        return $this->privatePage(view('portal.aprobaciones', [
            'rows' => $rows,
            'status' => $status,
        ]));
    }

    public function show(Request $request, int $change)
    {
        $detail = $this->detail($request, $change);

        return $this->privatePage(view('portal.aprobacion', $detail));
    }

    public function approve(Request $request, int $change)
    {
        $this->find($request, $change);
        try {
            $this->changes->approve($request->user(), $change);
        } catch (EmployeeChangeException $exception) {
            return redirect()
                ->route('portal.approvals.show', $change)
                ->withErrors(['decision' => $this->decisionMessage($exception)]);
        }

        return redirect()
            ->route('portal.approvals.show', $change)
            ->with('status', 'Solicitud aprobada.');
    }

    public function reject(Request $request, int $change)
    {
        $this->find($request, $change);
        $reason = trim((string) $request->input('reason'));
        if ($reason === '') {
            return redirect()
                ->route('portal.approvals.show', $change)
                ->withErrors(['reason' => 'Escribe un motivo breve, sin el dato solicitado.']);
        }
        try {
            $this->changes->reject($request->user(), $change, $reason);
        } catch (EmployeeChangeException $exception) {
            return redirect()
                ->route('portal.approvals.show', $change)
                ->withErrors(['reason' => $exception->getMessage()])
                ->withInput();
        }

        return redirect()
            ->route('portal.approvals.show', $change)
            ->with('status', 'Solicitud rechazada.');
    }

    public function reveal(Request $request, int $change)
    {
        $row = $this->find($request, $change);
        if (! $this->presenter->sensitive($row->field_key)) {
            abort(404);
        }
        $official = $this->fields->official($row->employee, $row->field_key);
        $baseline = $this->changes->readBaseline($row);
        try {
            $proposed = $this->changes->proposedValue($row);
        } catch (EmployeeChangeException) {
            $proposed = null;
        }

        return response()->json([
            'baseline' => $this->presenter->baseline($row->field_key, $baseline['available'], $baseline['value'], false),
            'current' => $this->presenter->show($row->field_key, $official, false),
            'proposed' => $proposed === null ? 'No disponible' : $this->presenter->show($row->field_key, $proposed, false),
        ])->header('Cache-Control', 'no-store, private');
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(Request $request, int $change): array
    {
        $row = $this->find($request, $change);
        $official = $this->fields->official($row->employee, $row->field_key);
        $baseline = $this->changes->readBaseline($row);
        $sensitive = $this->presenter->sensitive($row->field_key);
        try {
            $proposed = $this->changes->proposedValue($row);
        } catch (EmployeeChangeException) {
            $proposed = null;
        }
        $pending = $row->status === EmployeeChangeRequest::PENDING;
        $conflict = $pending && $this->changes->officialChanged($row);

        return [
            'change' => $row,
            'employee' => (string) $row->employee->full_name,
            'label' => $this->presenter->label($row->field_key),
            'status' => $this->presenter->status($row->status),
            'date' => $this->presenter->when($row->created_at),
            'baseline' => $this->presenter->baseline($row->field_key, $baseline['available'], $baseline['value'], $sensitive),
            'current' => $this->presenter->show($row->field_key, $official, $sensitive),
            'proposed' => $proposed === null ? 'No disponible' : $this->presenter->show($row->field_key, $proposed, $sensitive),
            'sensitive' => $sensitive,
            'conflict' => $conflict,
            'pending' => $pending,
        ];
    }

    private function find(Request $request, int $change): EmployeeChangeRequest
    {
        $employee = $this->employee($request);
        try {
            return $this->changes->reviewFind($request->user(), (int) $employee->company_id, $change);
        } catch (EmployeeChangeException) {
            abort(404);
        }
    }

    private function employee(Request $request): Employee
    {
        $employee = $request->attributes->get('portal_employee');
        if (! $employee instanceof Employee) {
            abort(403);
        }

        return $employee;
    }

    private function decisionMessage(EmployeeChangeException $exception): string
    {
        if ($exception->error === EmployeeChangeException::CONFLICT) {
            return 'Los datos oficiales han cambiado desde que se envió la solicitud.';
        }

        return $exception->getMessage();
    }

    private function privatePage(mixed $view): mixed
    {
        return response($view)->header('Cache-Control', 'no-store, private');
    }
}
