<?php

namespace App\Http\Controllers;

use App\EmployeeChanges\EmployeeChangeException;
use App\EmployeeChanges\EmployeeChangeFields;
use App\EmployeeChanges\EmployeeChangePresenter;
use App\EmployeeChanges\EmployeeChangeService;
use App\Models\Employee;
use App\Models\EmployeeChangeRequest;
use App\Models\Store;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class EmployeeChangeInboxController extends Controller
{
    public function __construct(
        private EmployeeChangeService $changes,
        private EmployeeChangePresenter $presenter,
        private EmployeeChangeFields $fields,
    ) {}

    public function index(Request $request)
    {
        $companyId = $this->companyId();
        $this->guard($request, $companyId);
        $filters = $this->filters($request);
        $rows = $this->changes->reviewQueue($request->user(), $companyId, $filters)->map(fn (EmployeeChangeRequest $row) => [
            'id' => (int) $row->id,
            'employee' => (string) ($row->employee?->full_name ?? 'Empleado'),
            'label' => $this->presenter->label($row->field_key),
            'date' => $this->presenter->when($row->created_at),
            'status' => $row->status,
            'status_label' => $this->presenter->status($row->status),
        ]);

        return $this->privatePage(view('employees.changes.index', [
            'rows' => $rows,
            'filters' => $filters,
            'fields' => $this->fieldOptions(),
            'stores' => $this->stores($request, $companyId),
            'canListUncovered' => $this->changes->canListUncovered($request->user(), $companyId),
        ]));
    }

    public function uncovered(Request $request)
    {
        $companyId = $this->companyId();
        try {
            $rows = $this->changes->uncovered($request->user(), $companyId);
        } catch (EmployeeChangeException) {
            abort(403);
        }
        $items = collect($rows)->map(function (array $row) {
            $employee = Employee::withoutGlobalScopes()->find($row['employee_id']);

            return [
                'employee' => (string) ($employee->full_name ?? 'Empleado'),
                'label' => $this->presenter->label($row['field_key']),
                'date' => $this->presenter->when($row['created_at'] ? new \DateTimeImmutable($row['created_at']) : null),
            ];
        });

        return $this->privatePage(view('employees.changes.uncovered', ['rows' => $items]));
    }

    public function show(Request $request, int $change)
    {
        $detail = $this->detail($request, $change);

        return $this->privatePage(view('employees.changes.show', $detail));
    }

    public function confirm(Request $request, int $change)
    {
        $detail = $this->detail($request, $change);
        if (! $detail['pending'] || $detail['conflict']) {
            return redirect()->route('employees.changes.show', $change);
        }

        return $this->privatePage(view('employees.changes.confirm', $detail));
    }

    public function approve(Request $request, int $change)
    {
        $companyId = $this->companyId();
        $this->find($request, $companyId, $change);
        try {
            $this->changes->approve($request->user(), $change);
        } catch (EmployeeChangeException $exception) {
            return redirect()
                ->route('employees.changes.show', $change)
                ->withErrors(['decision' => $this->decisionMessage($exception)]);
        }

        return redirect()
            ->route('employees.changes.show', $change)
            ->with('status', 'Solicitud aprobada correctamente');
    }

    public function reject(Request $request, int $change)
    {
        $companyId = $this->companyId();
        $this->find($request, $companyId, $change);
        $reason = trim((string) $request->input('reason'));
        if ($reason === '') {
            return redirect()
                ->route('employees.changes.show', $change)
                ->withErrors(['reason' => 'Escribe un motivo breve, sin el dato solicitado.']);
        }
        try {
            $this->changes->reject($request->user(), $change, $reason);
        } catch (EmployeeChangeException $exception) {
            return redirect()
                ->route('employees.changes.show', $change)
                ->withErrors(['reason' => $exception->getMessage()])
                ->withInput();
        }

        return redirect()
            ->route('employees.changes.show', $change)
            ->with('status', 'Solicitud rechazada.');
    }

    public function reveal(Request $request, int $change)
    {
        $companyId = $this->companyId();
        $row = $this->find($request, $companyId, $change);
        if (! $this->presenter->sensitive($row->field_key)) {
            abort(404);
        }
        $employee = $row->employee;
        $official = $this->fields->official($employee, $row->field_key);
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
        $companyId = $this->companyId();
        $row = $this->find($request, $companyId, $change);
        $employee = $row->employee;
        $official = $this->fields->official($employee, $row->field_key);
        $baseline = $this->changes->readBaseline($row);
        $sensitive = $this->presenter->sensitive($row->field_key);
        try {
            $proposed = $this->changes->proposedValue($row);
        } catch (EmployeeChangeException) {
            $proposed = null;
        }
        $reason = null;
        if ($row->status === EmployeeChangeRequest::REJECTED) {
            try {
                $reason = $this->changes->reason($row);
            } catch (EmployeeChangeException) {
                $reason = null;
            }
        }

        return [
            'change' => $row,
            'employee' => (string) $employee->full_name,
            'label' => $this->presenter->label($row->field_key),
            'status' => $this->presenter->status($row->status),
            'statusKey' => $row->status,
            'date' => $this->presenter->when($row->created_at),
            'reason' => $reason,
            'baseline' => $this->presenter->baseline($row->field_key, $baseline['available'], $baseline['value'], $sensitive),
            'current' => $this->presenter->show($row->field_key, $official, $sensitive),
            'proposed' => $proposed === null ? 'No disponible' : $this->presenter->show($row->field_key, $proposed, $sensitive),
            'sensitive' => $sensitive,
            'conflict' => $row->status === EmployeeChangeRequest::PENDING && $this->changes->officialChanged($row),
            'pending' => $row->status === EmployeeChangeRequest::PENDING,
        ];
    }

    private function find(Request $request, int $companyId, int $change): EmployeeChangeRequest
    {
        try {
            return $this->changes->reviewFind($request->user(), $companyId, $change);
        } catch (EmployeeChangeException) {
            abort(404);
        }
    }

    private function guard(Request $request, int $companyId): void
    {
        if (! app(\App\EmployeeChanges\EmployeeChangeAuthorizer::class)->canAccessInbox($request->user(), $companyId)) {
            abort(403);
        }
    }

    private function companyId(): int
    {
        return (int) session('company_id');
    }

    /**
     * @return array{status: string, field: string, store_id: int, q: string}
     */
    private function filters(Request $request): array
    {
        $status = (string) $request->query('status', EmployeeChangeRequest::PENDING);
        if (! in_array($status, [EmployeeChangeRequest::PENDING, EmployeeChangeRequest::APPROVED, EmployeeChangeRequest::REJECTED], true)) {
            $status = EmployeeChangeRequest::PENDING;
        }
        $field = (string) $request->query('field', '');
        if (! in_array($field, EmployeeChangeFields::KEYS, true)) {
            $field = '';
        }

        return [
            'status' => $status,
            'field' => $field,
            'store_id' => max(0, (int) $request->query('store_id')),
            'q' => mb_substr(trim((string) $request->query('q', '')), 0, 80),
        ];
    }

    /**
     * @return list<array{key: string, label: string}>
     */
    private function fieldOptions(): array
    {
        return array_map(fn (string $key) => [
            'key' => $key,
            'label' => $this->presenter->label($key),
        ], EmployeeChangeFields::KEYS);
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    private function stores(Request $request, int $companyId): array
    {
        $ids = app(\App\EmployeeChanges\EmployeeChangeAuthorizer::class)->reviewStoreIds($request->user(), $companyId);
        if ($ids === [] || ! Schema::hasTable('stores')) {
            return [];
        }
        $query = Store::withoutGlobalScopes()->whereIn('id', $ids);
        if (Schema::hasColumn('stores', 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        return $query->orderBy('name')->get(['id', 'name'])->map(fn (Store $store) => [
            'id' => (int) $store->id,
            'name' => (string) $store->name,
        ])->all();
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
