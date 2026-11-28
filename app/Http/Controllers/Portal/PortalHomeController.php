<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Portal\PortalIdentity;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

class PortalHomeController extends Controller
{
    public function __construct(private PortalIdentity $identity) {}
    public function home()
    {
        return redirect()->route('portal.horarios');
    }

    public function horarios(Request $request)
    {
        $employee = $this->employee($request);
        $vista = $request->query('vista') === 'equipo' ? 'equipo' : 'mios';
        $today = CarbonImmutable::now('Europe/Madrid')->locale('es');
        $weekStart = $today->startOfWeek(CarbonImmutable::MONDAY);
        $stores = $this->identity->currentStores($employee);
        $selectedStore = $stores->first();
        $requestedStore = (int) $request->query('establecimiento');
        if ($requestedStore > 0) {
            $match = $stores->firstWhere('id', $requestedStore);
            if ($match) {
                $selectedStore = $match;
            }
        }

        return view('portal.horarios', [
            'employee' => $employee,
            'vista' => $vista,
            'weekStart' => $weekStart,
            'days' => collect(range(0, 6))->map(fn (int $offset) => $weekStart->addDays($offset)),
            'stores' => $stores,
            'selectedStore' => $selectedStore,
            'today' => $today,
        ]);
    }

    public function horas(Request $request)
    {
        return view('portal.horas', [
            'employee' => $this->employee($request),
        ]);
    }

    public function perfil(Request $request)
    {
        $employee = $this->employee($request);

        return view('portal.perfil', [
            'employee' => $employee,
            'stores' => $this->identity->currentStores($employee),
            'portalCompanyName' => $this->identity->companyName($employee),
        ]);
    }

    private function employee(Request $request): Employee
    {
        $employee = $request->attributes->get('portal_employee');
        if (! $employee instanceof Employee) {
            abort(403);
        }

        return $employee;
    }
}
