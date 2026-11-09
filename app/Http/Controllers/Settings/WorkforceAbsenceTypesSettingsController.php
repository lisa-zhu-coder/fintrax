<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Concerns\EnforcesStoreScope;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\WorkforceAbsenceType;
use App\Models\WorkforceAbsenceTypeRule;
use App\Models\WorkforceContractProfile;
use App\Services\Workforce\AbsenceTypeSettingsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class WorkforceAbsenceTypesSettingsController extends Controller
{
    use EnforcesStoreScope;

    public function __construct(private readonly AbsenceTypeSettingsService $settings)
    {
        $this->middleware('permission:settings.workforce_absence_types.view')->only(['index', 'advancedPanel']);
        $this->middleware('permission:settings.workforce_absence_types.edit')->only(['update', 'bulkUpdate', 'publishRule']);
    }

    public function index(Request $request): View
    {
        $companyId = (int) session('company_id');
        $filter = (string) $request->input('filter', 'all');
        $q = trim((string) $request->input('q', ''));

        $types = WorkforceAbsenceType::query()
            ->forCompany($companyId)
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($inner) use ($q) {
                    $inner->where('name', 'like', '%'.$q.'%')
                        ->orWhere('code', 'like', '%'.$q.'%');
                });
            })
            ->when($filter === 'included', fn ($query) => $query->where('counter_group', 'included')->where('is_active', true))
            ->when($filter === 'excluded', fn ($query) => $query->where('counter_group', 'excluded')->where('is_active', true))
            ->when($filter === 'neutral', fn ($query) => $query->where('counter_group', 'neutral')->where('is_active', true))
            ->when($filter === 'inactive', fn ($query) => $query->where('is_active', false))
            ->when($filter === 'all', fn ($query) => $query->where('is_active', true))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $company = Company::withoutGlobalScopes()->find($companyId);

        return view('settings.workforce.absence-types', [
            'types' => $types,
            'filter' => $filter,
            'q' => $q,
            'openAdvancedId' => $request->filled('advanced') ? (int) $request->input('advanced') : null,
            'canEdit' => $request->user()?->hasPermission('settings.workforce_absence_types.edit') ?? false,
            'companyId' => $companyId,
            'companyName' => $company?->name ?? 'Empresa actual',
        ]);
    }

    public function advancedPanel(Request $request, WorkforceAbsenceType $type): View
    {
        $companyId = (int) session('company_id');
        abort_unless(
            $type->company_id === null || (int) $type->company_id === $companyId,
            404
        );

        $history = WorkforceAbsenceTypeRule::query()
            ->with(['creator'])
            ->where('absence_type_id', $type->id)
            ->where(function ($query) use ($companyId) {
                $query->whereNull('company_id')->orWhere('company_id', $companyId);
            })
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        return view('settings.workforce.partials.absence-type-advanced', [
            'advancedType' => $type,
            'history' => $history,
            'stores' => $this->storesForCurrentUser()->sortBy('name')->values(),
            'profiles' => WorkforceContractProfile::query()
                ->where('company_id', $companyId)
                ->where('is_active', true)
                ->orderBy('name')
                ->get(),
            'canEdit' => $request->user()?->hasPermission('settings.workforce_absence_types.edit') ?? false,
            'filter' => (string) $request->input('filter', 'all'),
            'q' => trim((string) $request->input('q', '')),
            'companyName' => Company::withoutGlobalScopes()->find($companyId)?->name ?? 'Empresa actual',
        ]);
    }

    public function bulkUpdate(Request $request): RedirectResponse
    {
        $companyId = (int) session('company_id');
        $data = $request->validate([
            'rows' => ['required', 'array', 'min:1'],
            'rows.*.id' => ['required', 'integer'],
            'rows.*.is_active' => ['nullable'],
            'rows.*.counter_group' => ['nullable', 'in:included,excluded,neutral'],
            'rows.*.accrues_vacation_rights' => ['nullable', 'in:yes,no,pending'],
            'rows.*.employee_requestable' => ['nullable', 'in:yes,no,pending'],
            'filter' => ['nullable', 'string'],
            'q' => ['nullable', 'string'],
        ]);

        $updated = 0;
        foreach ($data['rows'] as $row) {
            $type = WorkforceAbsenceType::query()->forCompany($companyId)->find((int) $row['id']);
            if (! $type) {
                continue;
            }
            abort_unless(
                $type->company_id === null || (int) $type->company_id === $companyId,
                404
            );

            $payload = [
                'is_active' => in_array((string) ($row['is_active'] ?? '0'), ['1', 'true', 'on'], true),
                'sort_order' => $type->sort_order,
            ];

            if ($type->company_id !== null) {
                if (! empty($row['counter_group'])) {
                    $payload['counter_group'] = $row['counter_group'];
                }
                foreach (['accrues_vacation_rights', 'employee_requestable'] as $flag) {
                    if ($type->isFlagLocked($flag)) {
                        continue;
                    }
                    $decision = (string) ($row[$flag] ?? 'pending');
                    if ($decision === 'pending') {
                        continue;
                    }
                    $payload[$flag] = $decision === 'yes';
                    $payload['review_status'] = 'ok';
                }
            }

            $this->settings->updateType($request->user(), $type, $payload, $companyId);
            $updated++;
        }

        return redirect()
            ->route('settings.workforce.absence-types', $request->only(['filter', 'q']))
            ->with('status', $updated === 1
                ? '1 tipo de ausencia actualizado.'
                : "{$updated} tipos de ausencia actualizados.");
    }

    public function update(Request $request, WorkforceAbsenceType $type): RedirectResponse
    {
        $companyId = (int) session('company_id');
        abort_unless(
            $type->company_id === null || (int) $type->company_id === $companyId,
            404
        );

        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'counter_group' => ['nullable', 'in:included,excluded,neutral'],
            'is_justified' => ['nullable', 'boolean'],
            'counts_as_effective_work' => ['nullable', 'boolean'],
            'coverage_hours_method' => ['nullable', 'in:day,half,custom,from_plan,from_calendar'],
            'remuneration_treatment' => ['nullable', 'in:unpaid,employer_paid,benefit,unknown'],
            'accrues_vacation_rights' => ['nullable', 'boolean'],
            'employee_requestable' => ['nullable', 'boolean'],
            'requires_approval' => ['nullable', 'boolean'],
            'requires_documentation' => ['nullable', 'boolean'],
            'review_status' => ['nullable', 'in:ok,needs_review'],
            'filter' => ['nullable', 'string'],
            'q' => ['nullable', 'string'],
        ]);

        $payload = [
            'name' => $data['name'] ?? $type->name,
            'is_active' => $request->boolean('is_active'),
            'sort_order' => (int) ($data['sort_order'] ?? $type->sort_order),
            'counter_group' => $data['counter_group'] ?? $type->counter_group,
            'is_justified' => $request->boolean('is_justified'),
            'counts_as_effective_work' => $request->boolean('counts_as_effective_work'),
            'coverage_hours_method' => $data['coverage_hours_method'] ?? $type->coverage_hours_method,
            'remuneration_treatment' => $data['remuneration_treatment'] ?? $type->remuneration_treatment,
            'accrues_vacation_rights' => $request->boolean('accrues_vacation_rights'),
            'employee_requestable' => $request->boolean('employee_requestable'),
            'requires_approval' => $request->boolean('requires_approval'),
            'requires_documentation' => $request->boolean('requires_documentation'),
            'review_status' => $data['review_status'] ?? $type->review_status,
        ];

        $this->settings->updateType($request->user(), $type, $payload, $companyId);

        return redirect()
            ->route('settings.workforce.absence-types', array_filter([
                'filter' => $request->input('filter'),
                'q' => $request->input('q'),
                'advanced' => $type->id,
            ]))
            ->with('status', 'Configuración avanzada guardada. En planificación la ausencia sigue mostrándose en gris.');
    }

    public function publishRule(Request $request, WorkforceAbsenceType $type): RedirectResponse
    {
        $companyId = (int) session('company_id');
        abort_unless(
            $type->company_id === null || (int) $type->company_id === $companyId,
            404
        );

        $data = $request->validate([
            'store_id' => ['nullable', 'integer'],
            'contract_profile_id' => ['nullable', 'integer'],
            'valid_from' => ['nullable', 'date'],
            'valid_to' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'counter_group' => ['required', 'in:included,excluded,neutral'],
            'is_justified' => ['nullable', 'boolean'],
            'counts_as_effective_work' => ['nullable', 'boolean'],
            'coverage_hours_method' => ['nullable', 'in:day,half,custom,from_plan,from_calendar'],
            'remuneration_treatment' => ['nullable', 'in:unpaid,employer_paid,benefit,unknown'],
            'accrues_vacation_rights' => ['nullable', 'boolean'],
            'employee_requestable' => ['nullable', 'boolean'],
            'requires_approval' => ['nullable', 'boolean'],
            'requires_documentation' => ['nullable', 'boolean'],
            'change_notes' => ['nullable', 'string', 'max:500'],
            'confirm_publish' => ['accepted'],
            'filter' => ['nullable', 'string'],
            'q' => ['nullable', 'string'],
        ]);

        $storeId = ! empty($data['store_id']) ? (int) $data['store_id'] : null;
        if ($storeId) {
            $this->authorizeStoreAccess($storeId);
        }

        $this->settings->publishRule(
            $request->user(),
            $type,
            $companyId,
            [
                'counter_group' => $data['counter_group'],
                'is_justified' => $request->boolean('is_justified'),
                'counts_as_effective_work' => $request->boolean('counts_as_effective_work'),
                'coverage_hours_method' => $data['coverage_hours_method'] ?? 'day',
                'remuneration_treatment' => $data['remuneration_treatment'] ?? 'unknown',
                'accrues_vacation_rights' => $request->boolean('accrues_vacation_rights'),
                'employee_requestable' => $request->boolean('employee_requestable'),
                'requires_approval' => $request->boolean('requires_approval'),
                'requires_documentation' => $request->boolean('requires_documentation'),
            ],
            $storeId,
            ! empty($data['contract_profile_id']) ? (int) $data['contract_profile_id'] : null,
            $data['valid_from'] ?? null,
            $data['valid_to'] ?? null,
            $data['change_notes'] ?? null,
        );

        return redirect()
            ->route('settings.workforce.absence-types', array_filter([
                'filter' => $request->input('filter'),
                'q' => $request->input('q'),
                'advanced' => $type->id,
            ]))
            ->with('status', 'Configuración avanzada publicada. No modifica ausencias históricas ni saldos.');
    }
}
