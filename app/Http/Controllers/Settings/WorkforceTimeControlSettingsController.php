<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Concerns\EnforcesStoreScope;
use App\Http\Controllers\Controller;
use App\Models\WorkforceTimeControlConfig;
use App\Services\Workforce\TimeControlRulesService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class WorkforceTimeControlSettingsController extends Controller
{
    use EnforcesStoreScope;

    public function __construct(private readonly TimeControlRulesService $rules)
    {
        $this->middleware('permission:settings.workforce_time_control.view')->only(['index', 'simulate']);
        $this->middleware('permission:settings.workforce_time_control.edit')->only(['update']);
    }

    public function index(Request $request): View
    {
        $companyId = (int) session('company_id');
        $storeId = $request->filled('store_id') ? (int) $request->input('store_id') : null;
        if ($storeId) {
            $this->authorizeStoreAccess($storeId);
        }

        $resolved = $this->rules->resolvedRules($companyId, $storeId);
        $history = WorkforceTimeControlConfig::query()
            ->where('company_id', $companyId)
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId), fn ($q) => $q->whereNull('store_id'))
            ->orderByDesc('version')
            ->limit(12)
            ->get();

        $simulation = $this->simulatePayload($request, $companyId, $storeId);

        return view('settings.workforce.time-control', [
            'stores' => $this->storesForCurrentUser()->sortBy('name')->values(),
            'selectedStoreId' => $storeId,
            'resolved' => $resolved,
            'rules' => $resolved['rules'],
            'defaults' => $this->rules->defaults(),
            'history' => $history,
            'simulation' => $simulation,
            'sources' => [
                TimeControlRulesService::SOURCE_PLANNED => 'Hora planificada',
                TimeControlRulesService::SOURCE_PUNCHED => 'Hora fichada',
                TimeControlRulesService::SOURCE_MANUAL => 'Revisión manual',
            ],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $companyId = (int) session('company_id');
        $data = $request->validate([
            'store_id' => ['nullable', 'integer'],
            'early_arrival' => ['required', 'in:planned,punched,manual'],
            'late_arrival' => ['required', 'in:planned,punched,manual'],
            'early_departure' => ['required', 'in:planned,punched,manual'],
            'late_departure' => ['required', 'in:planned,punched,manual'],
            'tolerance_early_arrival_minutes' => ['required', 'integer', 'min:0', 'max:120'],
            'tolerance_late_arrival_minutes' => ['required', 'integer', 'min:0', 'max:120'],
            'tolerance_early_departure_minutes' => ['required', 'integer', 'min:0', 'max:120'],
            'tolerance_late_departure_minutes' => ['required', 'integer', 'min:0', 'max:120'],
            'rounding_minutes' => ['required', 'integer', 'in:0,5,10,15'],
            'change_notes' => ['nullable', 'string', 'max:500'],
        ]);

        $storeId = ! empty($data['store_id']) ? (int) $data['store_id'] : null;
        if ($storeId) {
            $this->authorizeStoreAccess($storeId);
        }

        $config = $this->rules->publish(
            $request->user(),
            $companyId,
            $storeId,
            $data,
            $data['change_notes'] ?? null
        );

        return redirect()
            ->route('settings.workforce.time-control', array_filter(['store_id' => $storeId]))
            ->with('status', 'Reglas publicadas (versión '.$config->version.'). Las jornadas ya conciliadas conservan su versión anterior.');
    }

    public function simulate(Request $request): View
    {
        return $this->index($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function simulatePayload(Request $request, int $companyId, ?int $storeId): array
    {
        $plannedIn = $request->input('sim_planned_in', '10:00');
        $plannedOut = $request->input('sim_planned_out', '16:00');
        $punchedIn = $request->input('sim_punched_in', '09:53');
        $punchedOut = $request->input('sim_punched_out', '16:12');
        $simStoreId = $request->filled('sim_store_id') ? (int) $request->input('sim_store_id') : $storeId;
        $day = now('Europe/Madrid')->toDateString();

        // Planificado = hora civil Madrid; fichado = instante UTC (como en BD).
        $result = $this->rules->proposeForInterval(
            $companyId,
            $simStoreId,
            [
                'starts_at' => $day.' '.$plannedIn.':00',
                'ends_at' => $day.' '.$plannedOut.':00',
            ],
            [
                'clock_in' => CarbonImmutable::parse($day.' '.$punchedIn.':00', 'Europe/Madrid')->utc()->format('Y-m-d\TH:i:s\Z'),
                'clock_out' => CarbonImmutable::parse($day.' '.$punchedOut.':00', 'Europe/Madrid')->utc()->format('Y-m-d\TH:i:s\Z'),
            ],
            'Europe/Madrid',
        );

        $resolved = $this->rules->resolvedRules($companyId, $simStoreId);

        return [
            'inputs' => [
                'planned_in' => $plannedIn,
                'planned_out' => $plannedOut,
                'punched_in' => $punchedIn,
                'punched_out' => $punchedOut,
                'store_id' => $simStoreId,
            ],
            'resolved' => $resolved,
            'result' => $result,
        ];
    }
}
