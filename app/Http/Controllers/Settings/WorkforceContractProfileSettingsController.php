<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Concerns\EnforcesStoreScope;
use App\Http\Controllers\Controller;
use App\Models\WorkforceContractProfile;
use App\Services\Workforce\ContractProfileService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class WorkforceContractProfileSettingsController extends Controller
{
    use EnforcesStoreScope;

    public function __construct(private readonly ContractProfileService $profiles)
    {
        $this->middleware('permission:settings.workforce_contract_profiles.view')->only(['index']);
        $this->middleware('permission:settings.workforce_contract_profiles.edit')->only(['store', 'update', 'deactivate']);
    }

    public function index(Request $request): View
    {
        $companyId = (int) session('company_id');
        $profiles = WorkforceContractProfile::query()
            ->where('company_id', $companyId)
            ->withCount([
                'assignments as active_assignments_count' => function ($q) {
                    $q->where(function ($inner) {
                        $inner->whereNull('valid_to')
                            ->orWhere('valid_to', '>=', now()->toDateString());
                    });
                },
            ])
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get();

        return view('settings.workforce.contract-profiles', [
            'profiles' => $profiles,
            'stores' => $this->storesForCurrentUser()->sortBy('name')->values(),
            'canEdit' => $request->user()?->hasPermission('settings.workforce_contract_profiles.edit') ?? false,
            'openDrawer' => $request->boolean('new') || $request->filled('edit'),
            'editProfileId' => $request->integer('edit') ?: null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $companyId = (int) session('company_id');
        $data = $this->validatedProfile($request);
        if (! empty($data['store_id'])) {
            $this->authorizeStoreAccess((int) $data['store_id']);
        }

        $this->profiles->create($request->user(), $companyId, $data);

        return redirect()
            ->route('settings.workforce.contract-profiles')
            ->with('status', 'Perfil creado. Ya puedes asignarlo desde la ficha de cada empleado.');
    }

    public function update(Request $request, WorkforceContractProfile $profile): RedirectResponse
    {
        $companyId = (int) session('company_id');
        abort_unless((int) $profile->company_id === $companyId, 404);
        $data = $this->validatedProfile($request);
        if (! empty($data['store_id'])) {
            $this->authorizeStoreAccess((int) $data['store_id']);
        }

        $this->profiles->update($request->user(), $profile, $data);

        return redirect()
            ->route('settings.workforce.contract-profiles')
            ->with('status', 'Perfil actualizado.');
    }

    public function deactivate(Request $request, WorkforceContractProfile $profile): RedirectResponse
    {
        $companyId = (int) session('company_id');
        abort_unless((int) $profile->company_id === $companyId, 404);

        $this->profiles->deactivate($request->user(), $profile);

        return redirect()
            ->route('settings.workforce.contract-profiles')
            ->with('status', 'Perfil desactivado. Las asignaciones históricas se conservan.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedProfile(Request $request): array
    {
        $distributionMode = $request->input('distribution_mode', 'variable');
        if (! in_array($distributionMode, ['fixed', 'variable'], true)) {
            $distributionMode = 'variable';
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'store_id' => ['nullable', 'integer'],
            'weekly_hours' => ['nullable', 'numeric', 'min:0', 'max:80'],
            'collective_agreement_ref' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['nullable', 'boolean'],
            'dist_mon' => ['nullable', 'numeric', 'min:0', 'max:24'],
            'dist_tue' => ['nullable', 'numeric', 'min:0', 'max:24'],
            'dist_wed' => ['nullable', 'numeric', 'min:0', 'max:24'],
            'dist_thu' => ['nullable', 'numeric', 'min:0', 'max:24'],
            'dist_fri' => ['nullable', 'numeric', 'min:0', 'max:24'],
            'dist_sat' => ['nullable', 'numeric', 'min:0', 'max:24'],
            'dist_sun' => ['nullable', 'numeric', 'min:0', 'max:24'],
        ]);

        $data['is_active'] = $request->boolean('is_active', true);
        $data['store_id'] = ! empty($data['store_id']) ? (int) $data['store_id'] : null;
        $data['schedule_type'] = $distributionMode === 'fixed'
            ? WorkforceContractProfile::TYPE_DISTRIBUTED
            : WorkforceContractProfile::TYPE_WEEKLY_HOURS;

        if ($distributionMode === 'fixed') {
            $data['weekly_distribution'] = [
                'mon' => $this->nullableFloat($data['dist_mon'] ?? null),
                'tue' => $this->nullableFloat($data['dist_tue'] ?? null),
                'wed' => $this->nullableFloat($data['dist_wed'] ?? null),
                'thu' => $this->nullableFloat($data['dist_thu'] ?? null),
                'fri' => $this->nullableFloat($data['dist_fri'] ?? null),
                'sat' => $this->nullableFloat($data['dist_sat'] ?? null),
                'sun' => $this->nullableFloat($data['dist_sun'] ?? null),
            ];
            $sum = collect($data['weekly_distribution'])->filter(fn ($v) => $v !== null)->sum();
            if (
                isset($data['weekly_hours'])
                && $data['weekly_hours'] !== null
                && $sum > 0
                && abs((float) $data['weekly_hours'] - (float) $sum) > 0.05
            ) {
                throw ValidationException::withMessages([
                    'weekly_hours' => 'Las horas semanales ('.rtrim(rtrim(number_format((float) $data['weekly_hours'], 2, '.', ''), '0'), '.').' h) no coinciden con la suma del calendario ('.rtrim(rtrim(number_format((float) $sum, 2, '.', ''), '0'), '.').' h).',
                ]);
            }
            if (($data['weekly_hours'] === null || $data['weekly_hours'] === '') && $sum > 0) {
                $data['weekly_hours'] = round((float) $sum, 2);
            }
        } else {
            $data['weekly_distribution'] = null;
        }

        unset(
            $data['dist_mon'],
            $data['dist_tue'],
            $data['dist_wed'],
            $data['dist_thu'],
            $data['dist_fri'],
            $data['dist_sat'],
            $data['dist_sun']
        );

        return $data;
    }

    private function nullableFloat(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (float) $value;
    }
}
