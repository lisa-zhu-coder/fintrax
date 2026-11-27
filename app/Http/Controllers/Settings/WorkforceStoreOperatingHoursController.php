<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Concerns\EnforcesStoreScope;
use App\Http\Controllers\Controller;
use App\Models\WorkforceStoreOperatingHours;
use App\Services\Workforce\StoreOperatingHoursService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class WorkforceStoreOperatingHoursController extends Controller
{
    use EnforcesStoreScope;

    public function __construct(private readonly StoreOperatingHoursService $hours)
    {
        $this->middleware('permission:settings.workforce_time_control.view')->only(['index']);
        $this->middleware('permission:settings.workforce_time_control.edit')->only(['update']);
    }

    public function index(Request $request): View
    {
        $companyId = (int) session('company_id');
        $stores = $this->storesForCurrentUser()->sortBy('name')->values();
        $storeId = $request->filled('store_id')
            ? (int) $request->input('store_id')
            : (int) ($stores->first()?->id ?? 0);

        if ($storeId > 0) {
            $this->authorizeStoreAccess($storeId);
        }

        $resolved = $storeId > 0
            ? $this->hours->resolveForStore($companyId, $storeId)
            : [
                'config' => null,
                'opening_time' => null,
                'closing_time' => null,
                'closes_next_day' => false,
                'operational_day_start' => null,
                'timezone' => 'Europe/Madrid',
                'version' => null,
                'configured' => false,
            ];

        $history = $storeId > 0
            ? WorkforceStoreOperatingHours::query()
                ->where('company_id', $companyId)
                ->where('store_id', $storeId)
                ->orderByDesc('version')
                ->limit(12)
                ->get()
            : collect();

        return view('settings.workforce.store-operating-hours', [
            'stores' => $stores,
            'selectedStoreId' => $storeId > 0 ? $storeId : null,
            'resolved' => $resolved,
            'history' => $history,
            'timezones' => ['Europe/Madrid'],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $companyId = (int) session('company_id');
        $data = $request->validate([
            'store_id' => ['required', 'integer'],
            'opening_time' => ['nullable', 'date_format:H:i'],
            'closing_time' => ['nullable', 'date_format:H:i'],
            'closes_next_day' => ['nullable', 'boolean'],
            'equal_hours_intent' => ['nullable', 'string', 'in:full_day,clear'],
            'operational_day_start' => ['nullable', 'date_format:H:i'],
            'timezone' => ['required', 'string', 'in:Europe/Madrid'],
            'change_notes' => ['nullable', 'string', 'max:500'],
        ]);

        $storeId = (int) $data['store_id'];
        $this->authorizeStoreAccess($storeId);

        $config = $this->hours->publish($request->user(), $companyId, $storeId, [
            'opening_time' => $data['opening_time'] ?? null,
            'closing_time' => $data['closing_time'] ?? null,
            'closes_next_day' => (bool) ($data['closes_next_day'] ?? false),
            'equal_hours_intent' => $data['equal_hours_intent'] ?? null,
            'operational_day_start' => $data['operational_day_start'] ?? null,
            'timezone' => $data['timezone'],
            'change_notes' => $data['change_notes'] ?? null,
        ]);

        return redirect()
            ->route('settings.workforce.store-operating-hours', ['store_id' => $storeId])
            ->with('status', 'Horario y día operativo guardados (versión '.$config->version.'). Los períodos cerrados conservan su interpretación histórica.');
    }
}
