<?php

namespace App\Http\Controllers\Portal;

use App\EmployeeChanges\EmployeeChangeException;
use App\EmployeeChanges\EmployeeChangeFields;
use App\EmployeeChanges\EmployeeChangePresenter;
use App\EmployeeChanges\EmployeeChangeService;
use App\Http\Controllers\Controller;
use App\Models\EmployeeChangeRequest;
use App\Portal\PortalIdentity;
use Illuminate\Http\Request;

class PortalChangeController extends Controller
{
    private const DRAFT = 'portal_change_draft';

    public function __construct(
        private EmployeeChangeService $changes,
        private EmployeeChangeFields $fields,
        private EmployeeChangePresenter $presenter,
        private PortalIdentity $identity,
    ) {}

    public function index(Request $request)
    {
        $rows = $this->changes->ownList($request->user())->map(fn (EmployeeChangeRequest $row) => [
            'id' => (int) $row->id,
            'label' => $this->presenter->label($row->field_key),
            'status' => $row->status,
            'status_label' => $this->presenter->status($row->status),
            'date' => $this->presenter->when($row->created_at),
        ]);

        return view('portal.solicitudes', ['rows' => $rows]);
    }

    public function create(Request $request, string $field)
    {
        $this->guard($field);
        $pending = $this->changes->ownPending($request->user(), $field);
        if ($pending !== null) {
            return redirect()
                ->route('portal.changes.show', $pending)
                ->with('status', 'Ya hay una solicitud en revisión para este dato.');
        }

        $draft = session(self::DRAFT);
        $old = is_array($draft) && ($draft['field'] ?? null) === $field ? ($draft['input'] ?? null) : null;
        if (session()->has('portal_change_input')) {
            $old = session('portal_change_input');
        }

        return view('portal.cambio', [
            'field' => $field,
            'label' => $this->presenter->label($field),
            'current' => $this->current($request, $field, true),
            'inputType' => $this->presenter->inputType($field),
            'back' => route($this->presenter->section($field)),
            'old' => $old,
        ]);
    }

    public function review(Request $request)
    {
        $field = (string) $request->input('field');
        $this->guard($field);
        $input = $this->input($request, $field);
        try {
            $canonical = $this->fields->proposed($field, $input);
            $official = $this->fields->official($this->identity->resolve($request->user()), $field);
            if ($this->fields->same($official, $canonical)) {
                throw new EmployeeChangeException(EmployeeChangeException::UNCHANGED, 'El dato nuevo coincide con el de la ficha.');
            }
        } catch (EmployeeChangeException $exception) {
            return redirect()
                ->route('portal.changes.create', $field)
                ->withErrors(['value' => $exception->getMessage()])
                ->with('portal_change_input', $input);
        }

        session([self::DRAFT => ['field' => $field, 'input' => $input]]);

        return redirect()->route('portal.changes.confirm');
    }

    public function confirm(Request $request)
    {
        $draft = session(self::DRAFT);
        if (! is_array($draft) || ! is_string($draft['field'] ?? null)) {
            return redirect()->route('portal.perfil');
        }
        $field = $draft['field'];
        try {
            $this->fields->assertAllowed($field);
            $canonical = $this->fields->proposed($field, $draft['input'] ?? null);
        } catch (EmployeeChangeException) {
            session()->forget(self::DRAFT);

            return redirect()->route('portal.perfil');
        }

        return view('portal.cambio-revisar', [
            'field' => $field,
            'label' => $this->presenter->label($field),
            'current' => $this->current($request, $field, true),
            'proposed' => $this->presenter->show($field, $canonical, true),
        ]);
    }

    public function store(Request $request)
    {
        $draft = session(self::DRAFT);
        if (! is_array($draft) || ! is_string($draft['field'] ?? null)) {
            return redirect()->route('portal.perfil');
        }
        $field = $draft['field'];
        try {
            $created = $this->changes->submit($request->user(), $field, $draft['input'] ?? null);
        } catch (EmployeeChangeException $exception) {
            if ($exception->error === EmployeeChangeException::DUPLICATE) {
                session()->forget(self::DRAFT);
                $pending = $this->changes->ownPending($request->user(), $field);
                if ($pending === null) {
                    return redirect()->route('portal.perfil.solicitudes');
                }

                return redirect()
                    ->route('portal.changes.show', $pending)
                    ->with('status', 'Ya hay una solicitud en revisión para este dato.');
            }

            return redirect()
                ->route('portal.changes.create', $field)
                ->withErrors(['value' => $exception->getMessage()]);
        }
        session()->forget(self::DRAFT);

        return redirect()
            ->route('portal.changes.show', $created)
            ->with('status', 'Solicitud enviada. Queda pendiente de aprobación.');
    }

    public function show(Request $request, int $change)
    {
        try {
            $row = $this->changes->ownFind($request->user(), $change);
        } catch (EmployeeChangeException) {
            abort(404);
        }
        $proposed = null;
        try {
            $proposed = $this->changes->proposedValue($row);
        } catch (EmployeeChangeException) {
            $proposed = null;
        }
        $baseline = $this->changes->readBaseline($row);
        $reason = null;
        if ($row->status === EmployeeChangeRequest::REJECTED) {
            try {
                $reason = $this->changes->reason($row);
            } catch (EmployeeChangeException) {
                $reason = null;
            }
        }

        return view('portal.solicitud', [
            'row' => $row,
            'label' => $this->presenter->label($row->field_key),
            'status' => $this->presenter->status($row->status),
            'baseline' => $this->presenter->baseline($row->field_key, $baseline['available'], $baseline['value'], true),
            'current' => $this->current($request, $row->field_key, true),
            'proposed' => $proposed === null ? 'No disponible' : $this->presenter->show($row->field_key, $proposed, true),
            'requestedOn' => $this->presenter->when($row->created_at),
            'decidedOn' => $this->presenter->when($row->decided_at),
            'reason' => $reason,
        ]);
    }

    public function cancel(Request $request, int $change)
    {
        try {
            $row = $this->changes->cancel($request->user(), $change);
        } catch (EmployeeChangeException $exception) {
            if ($exception->error === EmployeeChangeException::FORBIDDEN) {
                abort(404);
            }

            return redirect()
                ->route('portal.changes.show', $change)
                ->withErrors(['cancel' => $exception->getMessage()]);
        }

        return redirect()
            ->route('portal.changes.show', $row)
            ->with('status', 'Solicitud cancelada.');
    }

    private function guard(string $field): void
    {
        if (! in_array($field, EmployeeChangeFields::KEYS, true)) {
            abort(404);
        }
    }

    private function current(Request $request, string $field, bool $mask): string
    {
        $official = $this->fields->official($this->identity->resolve($request->user()), $field);

        return $this->presenter->show($field, $official, $mask);
    }

    private function input(Request $request, string $field): mixed
    {
        if ($field === EmployeeChangeFields::ADDRESS) {
            return $request->only(['street', 'postal_code', 'city']);
        }

        return $request->input('value');
    }
}
