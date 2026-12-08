<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Portal\PortalHoursReader;
use App\Portal\PortalIdentity;
use App\Portal\PortalProfileReader;
use App\Portal\PortalScheduleReader;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

class PortalHomeController extends Controller
{
    public function __construct(
        private PortalIdentity $identity,
        private PortalScheduleReader $schedules,
        private PortalHoursReader $hours,
        private PortalProfileReader $profile,
    ) {}

    public function home()
    {
        return redirect()->route('portal.horarios');
    }

    public function horarios(Request $request)
    {
        $employee = $this->employee($request);
        $vista = $request->query('vista') === 'equipo' ? 'equipo' : 'mios';
        $today = CarbonImmutable::now('Europe/Madrid')->locale('es');
        $weekStart = $this->monday($request->query('semana'), $today);
        $selectedDay = $this->day($request->query('dia'), $today);
        $stores = $this->identity->currentStores($employee);
        $selectedStore = $stores->first();
        $requestedStore = (int) $request->query('establecimiento');
        if ($requestedStore > 0) {
            $match = $stores->firstWhere('id', $requestedStore);
            if ($match) {
                $selectedStore = $match;
            }
        }

        $focusDay = $this->focusDay($vista, $weekStart, $selectedDay, $today);

        return view('portal.horarios', [
            'employee' => $employee,
            'vista' => $vista,
            'weekStart' => $weekStart,
            'weeks' => $this->weeks($weekStart, $today),
            'days' => $this->schedules->ownWeek($employee, $weekStart),
            'teamDays' => collect(range(-45, 45))->map(
                fn (int $offset) => $selectedDay->addDays($offset)->locale('es')
            ),
            'teamItems' => $this->schedules->teamDay($employee, $selectedStore, $selectedDay),
            'stores' => $stores,
            'selectedStore' => $selectedStore,
            'selectedDay' => $selectedDay,
            'focusDay' => $focusDay,
            'today' => $today,
        ]);
    }

    public function horas(Request $request)
    {
        $employee = $this->employee($request);

        return view('portal.horas', array_merge(
            ['employee' => $employee],
            $this->hours->month($employee, $this->month($request)),
        ));
    }

    public function jornada(Request $request, int $workday)
    {
        $employee = $this->employee($request);
        $item = $this->hours->workday($employee, $workday);
        abort_if($item === null, 404);

        return view('portal.hora', [
            'employee' => $employee,
            'item' => $item,
        ]);
    }

    public function perfil(Request $request)
    {
        $employee = $this->employee($request);

        $companyId = (int) $employee->company_id;
        $authorizer = app(\App\EmployeeChanges\EmployeeChangeAuthorizer::class);
        $canReviewChanges = $authorizer->canAccessInbox($request->user(), $companyId);

        return view('portal.perfil', [
            'name' => $employee->full_name,
            'company' => $this->identity->companyName($employee),
            'canReviewChanges' => $canReviewChanges,
            'pendingReviews' => $canReviewChanges
                ? app(\App\EmployeeChanges\EmployeeChangeService::class)->pendingReviewCount($request->user(), $companyId)
                : 0,
        ]);
    }

    public function perfilPersonal(Request $request)
    {
        return view('portal.datos', [
            'title' => 'Datos personales',
            'groups' => $this->profile->personalGroups($this->employee($request)),
            'pending' => $this->pendingIds($request),
        ]);
    }

    public function perfilLaboral(Request $request)
    {
        $employee = $this->employee($request);

        return view('portal.datos', [
            'title' => 'Datos laborales',
            'groups' => $this->profile->laborGroups(
                $employee,
                $this->identity->companyName($employee),
                $this->identity->currentStores($employee),
            ),
        ]);
    }

    public function perfilBanco(Request $request)
    {
        $employee = $this->employee($request);

        return view('portal.banco', [
            'masked' => $this->profile->maskedIban($employee),
            'pendingId' => $this->pendingIds($request)['iban'] ?? null,
        ]);
    }

    public function perfilIban(Request $request)
    {
        $iban = $this->profile->readableIban($this->employee($request));
        abort_if($iban === null, 404);

        return response()->json(['iban' => $iban]);
    }

    public function perfilDocumentos()
    {
        return view('portal.seccion', [
            'title' => 'Mis documentos',
            'rows' => [],
            'note' => 'Los documentos de tu expediente se consultarán aquí cuando estén disponibles.',
        ]);
    }

    public function perfilUniforme(Request $request)
    {
        $employee = $this->employee($request);

        return view('portal.datos', [
            'title' => 'Uniforme',
            'groups' => [[
                'title' => 'Tallas',
                'items' => array_map(fn (array $row) => [
                    'kind' => 'field',
                    'label' => $row['label'],
                    'value' => $row['value'],
                    'wrap' => false,
                    'key' => $row['key'],
                ], $this->profile->uniform($employee)),
            ]],
            'pending' => $this->pendingIds($request),
        ]);
    }

    public function perfilSeguridad(Request $request)
    {
        return view('portal.seccion', [
            'title' => 'Seguridad y acceso',
            'groups' => [[
                'title' => 'Cuenta Fintrax',
                'rows' => [
                    ['label' => 'Usuario', 'value' => $this->profile->username($this->employee($request))],
                ],
            ]],
            'pin' => array_merge(
                ['intro' => 'Tu PIN se utiliza para registrar tus entradas y salidas.'],
                app(\App\Services\Workforce\PinService::class)->portalCard($this->employee($request)),
            ),
            'actionUrl' => route('portal.password.edit'),
            'actionLabel' => 'Cambiar contraseña',
        ]);
    }

    /**
     * @return list<array{start: CarbonImmutable, selected: bool, current: bool}>
     */
    private function weeks(CarbonImmutable $selected, CarbonImmutable $today): array
    {
        $current = $today->startOfWeek(CarbonImmutable::MONDAY)->startOfDay();
        $weeks = [];
        for ($offset = -8; $offset <= 8; $offset++) {
            $start = $selected->addWeeks($offset)->locale('es');
            $weeks[] = [
                'start' => $start,
                'selected' => $start->equalTo($selected),
                'current' => $start->equalTo($current),
            ];
        }

        return $weeks;
    }

    private function focusDay(
        string $vista,
        CarbonImmutable $weekStart,
        CarbonImmutable $selectedDay,
        CarbonImmutable $today,
    ): CarbonImmutable {
        $selectedDay = $selectedDay->startOfDay();
        if ($vista === 'equipo') {
            return $selectedDay;
        }

        $weekEnd = $weekStart->addDays(6);
        if ($selectedDay->betweenIncluded($weekStart, $weekEnd)) {
            return $selectedDay;
        }
        if ($today->startOfDay()->betweenIncluded($weekStart, $weekEnd)) {
            return $today->startOfDay();
        }

        return $weekStart;
    }

    private function monday(mixed $value, CarbonImmutable $today): CarbonImmutable
    {
        $fallback = $today->startOfWeek(CarbonImmutable::MONDAY)->startOfDay();
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return $fallback;
        }

        try {
            return CarbonImmutable::parse($value, 'Europe/Madrid')->startOfWeek(CarbonImmutable::MONDAY)->startOfDay()->locale('es');
        } catch (\Throwable) {
            return $fallback;
        }
    }

    private function month(Request $request): CarbonImmutable
    {
        $today = CarbonImmutable::now('Europe/Madrid')->startOfMonth()->locale('es');
        $year = $request->query('y');
        $month = $request->query('m');
        if (is_string($year) && is_string($month) && preg_match('/^\d{4}$/', $year) === 1 && preg_match('/^\d{1,2}$/', $month) === 1) {
            $parsed = $this->civilMonth((int) $year, (int) $month);
            if ($parsed) {
                return $parsed;
            }
        }

        $value = $request->query('mes');
        if (is_string($value) && preg_match('/^(\d{4})-(\d{2})$/', $value, $matches) === 1) {
            $parsed = $this->civilMonth((int) $matches[1], (int) $matches[2]);
            if ($parsed) {
                return $parsed;
            }
        }

        return $today;
    }

    private function civilMonth(int $year, int $month): ?CarbonImmutable
    {
        if ($month < 1 || $month > 12) {
            return null;
        }

        try {
            return CarbonImmutable::create($year, $month, 1, 0, 0, 0, 'Europe/Madrid')->startOfMonth()->locale('es');
        } catch (\Throwable) {
            return null;
        }
    }

    private function day(mixed $value, CarbonImmutable $today): CarbonImmutable
    {
        $fallback = $today->startOfDay();
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return $fallback;
        }

        try {
            return CarbonImmutable::parse($value, 'Europe/Madrid')->startOfDay()->locale('es');
        } catch (\Throwable) {
            return $fallback;
        }
    }

    /**
     * @return array<string, int>
     */
    private function pendingIds(Request $request): array
    {
        return app(\App\EmployeeChanges\EmployeeChangeService::class)->pendingIds($request->user());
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
