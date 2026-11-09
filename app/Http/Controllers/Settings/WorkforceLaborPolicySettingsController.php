<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Concerns\EnforcesStoreScope;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\WorkforceContractProfile;
use App\Models\WorkforceLaborPolicy;
use App\Services\Workforce\LaborPolicyService;
use App\Services\Workforce\TimeControlRulesService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class WorkforceLaborPolicySettingsController extends Controller
{
    use EnforcesStoreScope;

    public function __construct(
        private readonly LaborPolicyService $policies,
        private readonly TimeControlRulesService $timeControl,
    ) {
        $this->middleware('permission:settings.workforce_labor_policies.view')->only(['index']);
        $this->middleware('permission:settings.workforce_labor_policies.edit')->only(['update']);
    }

    public function index(Request $request): View
    {
        $companyId = (int) session('company_id');
        $storeId = $request->filled('store_id') ? (int) $request->input('store_id') : null;
        $profileId = $request->filled('contract_profile_id') ? (int) $request->input('contract_profile_id') : null;
        if ($storeId) {
            $this->authorizeStoreAccess($storeId);
        }

        $resolved = $this->policies->resolvedRules($companyId, $storeId, $profileId);
        $history = WorkforceLaborPolicy::query()
            ->where('company_id', $companyId)
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId), fn ($q) => $q->whereNull('store_id'))
            ->when(
                $profileId,
                fn ($q) => $q->where('contract_profile_id', $profileId),
                fn ($q) => $q->whereNull('contract_profile_id')
            )
            ->orderByDesc('version')
            ->limit(12)
            ->get();

        $company = Company::withoutGlobalScopes()->find($companyId);
        $timeControlResolved = $this->timeControl->resolvedRules($companyId, $storeId);

        return view('settings.workforce.labor-policies', [
            'stores' => $this->storesForCurrentUser()->sortBy('name')->values(),
            'profiles' => WorkforceContractProfile::query()
                ->where('company_id', $companyId)
                ->where('is_active', true)
                ->orderBy('name')
                ->get(),
            'selectedStoreId' => $storeId,
            'selectedProfileId' => $profileId,
            'resolved' => $resolved,
            'rules' => $resolved['rules'],
            'defaults' => $this->policies->defaults(),
            'history' => $history,
            'companyName' => $company?->name ?? 'Empresa actual',
            'timeControlTolerances' => $timeControlResolved['rules'] ?? [],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $companyId = (int) session('company_id');
        $data = $request->validate([
            'store_id' => ['nullable', 'integer'],
            'contract_profile_id' => ['nullable', 'integer'],
            'breaks_auto_deduct_uncredited' => ['nullable', 'boolean'],
            'rounding_mode' => ['required', 'in:none,display_only'],
            'rounding_minutes' => ['required', 'integer', 'in:0,5,10,15'],
            'tolerance_early_arrival_minutes' => ['required', 'integer', 'min:0', 'max:120'],
            'tolerance_late_arrival_minutes' => ['required', 'integer', 'min:0', 'max:120'],
            'tolerance_early_departure_minutes' => ['required', 'integer', 'min:0', 'max:120'],
            'tolerance_late_departure_minutes' => ['required', 'integer', 'min:0', 'max:120'],
            'comparisons_vs_contractual' => ['nullable', 'boolean'],
            'comparisons_vs_planned' => ['nullable', 'boolean'],
            'contractual_balance_method' => ['required', 'in:period,calendar'],
            'detect_night' => ['nullable'],
            'detect_holiday' => ['nullable'],
            'change_notes' => ['nullable', 'string', 'max:500'],
            'section' => ['nullable', 'in:breaks,tolerances,hours,bands,advanced'],
        ]);

        $storeId = ! empty($data['store_id']) ? (int) $data['store_id'] : null;
        $profileId = ! empty($data['contract_profile_id']) ? (int) $data['contract_profile_id'] : null;
        if ($storeId) {
            $this->authorizeStoreAccess($storeId);
        }
        if ($profileId) {
            abort_unless(
                WorkforceContractProfile::query()->where('company_id', $companyId)->whereKey($profileId)->exists(),
                404
            );
        }

        // Descuento automático de pausas no acreditadas: bloqueado hasta validación jurídica.
        $this->policies->publish(
            $request->user(),
            $companyId,
            $storeId,
            $profileId,
            [
                'breaks' => [
                    'auto_deduct_uncredited' => false,
                    'mode' => 'prepare_only',
                ],
                'rounding' => [
                    'mode' => $data['rounding_mode'],
                    'minutes' => (int) $data['rounding_minutes'],
                ],
                'tolerances' => [
                    'early_arrival_minutes' => (int) $data['tolerance_early_arrival_minutes'],
                    'late_arrival_minutes' => (int) $data['tolerance_late_arrival_minutes'],
                    'early_departure_minutes' => (int) $data['tolerance_early_departure_minutes'],
                    'late_departure_minutes' => (int) $data['tolerance_late_departure_minutes'],
                ],
                'comparisons' => [
                    'vs_contractual' => in_array((string) $request->input('comparisons_vs_contractual'), ['1', 'true', 'on'], true),
                    'vs_planned' => in_array((string) $request->input('comparisons_vs_planned'), ['1', 'true', 'on'], true),
                ],
                'contractual_balance' => [
                    'method' => $data['contractual_balance_method'],
                ],
                'bands' => [
                    'detect_night' => in_array((string) $request->input('detect_night'), ['1', 'true', 'on'], true),
                    'detect_holiday' => in_array((string) $request->input('detect_holiday'), ['1', 'true', 'on'], true),
                    'compute_amounts' => false,
                ],
            ],
            $data['change_notes'] ?? null,
        );

        $section = $data['section'] ?? 'advanced';

        return redirect()
            ->route('settings.workforce.labor-policies', array_filter([
                'store_id' => $storeId,
                'contract_profile_id' => $profileId,
                'section' => $section,
            ]))
            ->with('status', 'Cambios guardados: se ha creado una nueva versión de la política. No recalcula periodos históricos.');
    }
}
