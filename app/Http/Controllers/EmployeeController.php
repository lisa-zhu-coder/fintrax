<?php

namespace App\Http\Controllers;

use App\EmployeeChanges\EmployeeIbanGuard;
use App\Http\Controllers\Concerns\EnforcesStoreScope;
use App\Http\Controllers\Concerns\SyncsStoresFromBusinesses;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\JobPosition;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceContractProfile;
use App\Models\WorkforceEmployeeContractAssignment;
use App\Models\WorkforceHourSettlement;
use App\Portal\LinkedAccountGuard;
use App\Services\Workforce\ContractProfileService;
use App\Support\PrivateDocumentStorage;
use App\Support\PrivateDocumentStorageException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use setasign\Fpdi\Fpdi;
use Smalot\PdfParser\Parser as PdfParser;

class EmployeeController extends Controller
{
    use EnforcesStoreScope;
    use SyncsStoresFromBusinesses;

    public function __construct()
    {
        $this->middleware('permission:hr.employees.create')->only(['create', 'store', 'storeQuickUser']);
        $this->middleware('permission:hr.employees.edit')->only(['edit', 'update', 'reorder']);
        $this->middleware('permission:hr.employees.delete')->only(['destroy']);
        $this->middleware('permission:hr.employees.archived_restore')->only(['restore']);
        $this->middleware('permission:hr.employees.archived_permanent_delete')->only(['forceDestroy']);
        $this->middleware('permission:hr.documents.upload')->only(['storeDocument']);
        $this->middleware('permission:hr.documents.edit')->only(['updateDocument']);
        $this->middleware('permission:hr.documents.delete')->only(['destroyDocument']);
        $this->middleware('permission:hr.documents.view')->only(['downloadDocument']);
        $this->middleware('permission:settings.workforce_contract_profiles.edit')->only([
            'assignContractProfile',
            'assignContractProfileLegacy',
            'storeTemporaryContractChange',
            'cancelTemporaryContractChange',
            'rescheduleTemporaryContractChange',
        ]);
    }

    public function index(Request $request)
    {
        $this->syncStoresFromBusinesses();

        $user = Auth::user();
        $canViewStore = $user->hasPermission('hr.employees.view_store');
        $canViewOwn = $user->hasPermission('hr.employees.view_own');
        if (! $canViewStore && ! $canViewOwn) {
            abort(403, 'No tienes permiso para ver empleados.');
        }

        $query = $this->employeeIndexQuery($request, true);
        $employees = $query->orderBy('sort_order')->orderBy('full_name')->get();

        $fromJobs = JobPosition::orderBy('name')->pluck('name');
        $legacy = $this->employeeIndexQuery($request, false)
            ->whereNull('job_position_id')
            ->whereNotNull('position')
            ->where('position', '!=', '')
            ->pluck('position')
            ->unique();
        $positions = $fromJobs->merge($legacy)->unique()->sort()->values();

        $storesForFilter = Store::orderBy('name')->get();
        $totalStores = Store::count();

        $hasFilters = $request->filled('position') || $request->filled('store_id') || $request->filled('q');
        $showArchived = $request->boolean('archived');
        $canReorder = $user->hasPermission('hr.employees.edit')
            && ! $showArchived
            && ! $hasFilters
            && $employees->count() > 1;

        return view('employees.index', compact(
            'employees',
            'totalStores',
            'showArchived',
            'positions',
            'storesForFilter',
            'hasFilters',
            'canReorder'
        ));
    }

    /**
     * Query base de la lista de empleados (permisos, archivados).
     *
     * @param  bool  $applyListFilters  Si aplicar filtros GET de puesto y tienda
     */
    protected function employeeIndexQuery(Request $request, bool $applyListFilters): \Illuminate\Database\Eloquent\Builder
    {
        $user = Auth::user();
        $showArchived = $request->boolean('archived');
        $query = Employee::with(['user', 'stores']);

        if ($showArchived) {
            $query->onlyTrashed();
        }

        if ($user->isSuperAdmin() || $user->isAdmin()) {
            //
        } elseif ($user->hasPermission('hr.employees.view_store')) {
            $enforcedStoreId = $user->getEnforcedStoreId();
            if ($enforcedStoreId !== null) {
                $query->whereHas('stores', function ($q) use ($enforcedStoreId) {
                    $q->where('stores.id', $enforcedStoreId);
                });
            }
        } else {
            $query->where('user_id', $user->id);
        }

        if ($applyListFilters) {
            if ($request->filled('q')) {
                $term = '%'.addcslashes(trim((string) $request->input('q')), '%_\\').'%';
                $query->where(function ($inner) use ($term) {
                    $inner->where('full_name', 'like', $term);
                    if (Schema::hasColumn('employees', 'first_name')) {
                        $inner->orWhere('first_name', 'like', $term)
                            ->orWhere('last_name', 'like', $term);
                    }
                });
            }
            if ($request->filled('position')) {
                $query->where('position', $request->input('position'));
            }
            if ($request->filled('store_id')) {
                $sid = (int) $request->input('store_id');
                $query->whereHas('stores', function ($q) use ($sid) {
                    $q->where('stores.id', $sid);
                });
            }
        }

        return $query;
    }

    /**
     * Guardar orden de empleados (arrastre). Solo sin filtros y empleados activos.
     */
    public function reorder(Request $request)
    {
        $user = Auth::user();
        if (! $user->hasPermission('hr.employees.edit')) {
            abort(403);
        }

        $validated = $request->validate([
            'order' => 'required|array|min:1',
            'order.*' => 'integer|exists:employees,id',
        ]);

        $listReq = Request::create('/', 'GET', ['archived' => 0]);
        $allowedIds = $this->employeeIndexQuery($listReq, false)
            ->orderBy('sort_order')
            ->orderBy('full_name')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $submitted = array_map('intval', $validated['order']);
        sort($allowedIds);
        $submittedSorted = $submitted;
        sort($submittedSorted);

        if (count($submitted) !== count($allowedIds) || $allowedIds !== $submittedSorted) {
            return response()->json([
                'ok' => false,
                'message' => 'La lista no coincide con tus empleados visibles. Quita filtros y recarga.',
            ], 422);
        }

        foreach ($submitted as $index => $id) {
            Employee::where('id', $id)->update(['sort_order' => $index + 1]);
        }

        return response()->json(['ok' => true, 'message' => 'Orden guardado.']);
    }

    /**
     * Roles que el usuario actual puede asignar al crear una cuenta (solo roles de su mismo nivel o inferior).
     */
    private function rolesAllowedForNewUser()
    {
        $user = Auth::user();
        if ($user->isSuperAdmin()) {
            return Role::orderBy('level')->get();
        }
        $effectiveRole = $user->getEffectiveRole();
        if (! $effectiveRole) {
            return Role::orderBy('level')->get();
        }

        return Role::where('level', '>=', $effectiveRole->level)->orderBy('level')->get();
    }

    public function create(EmployeeIbanGuard $iban)
    {
        $this->syncStoresFromBusinesses();

        $stores = $this->storesForCurrentUser();
        $users = User::with('role')->get();
        $roles = $this->rolesAllowedForNewUser();
        $jobPositions = JobPosition::orderBy('sort_order')->orderBy('name')->get();
        $contractCtx = $this->contractFormContext();
        $canOfferIban = $iban->canOfferOnCreate(Auth::user(), (int) session('company_id'));

        return response()->view('employees.create', array_merge(
            compact('stores', 'users', 'roles', 'jobPositions', 'canOfferIban'),
            $contractCtx
        ))->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request, EmployeeIbanGuard $iban)
    {
        // Sincronizar stores antes de validar
        $this->syncStoresFromBusinesses();

        try {
            $this->prepareNameFields($request);
            $validated = $request->validate([
                'first_name' => 'required|string|max:120',
                'last_name' => 'required|string|max:120',
                'dni' => 'required|string|max:255',
                'phone' => 'nullable|string|max:255',
                'email' => 'nullable|email|max:255',
                'street' => 'nullable|string|max:255',
                'postal_code' => 'nullable|string|max:10',
                'city' => 'nullable|string|max:255',
                'job_position_id' => [
                    'required',
                    'integer',
                    Rule::exists('job_positions', 'id')->where(fn ($q) => $q->where('company_id', session('company_id'))),
                ],
                'hours' => 'required|numeric|min:0',
                'start_date' => 'required|date',
                'end_date' => 'nullable|date|after:start_date',
                'birth_date' => 'nullable|date|before_or_equal:today|after:1900-01-01',
                'social_security' => 'nullable|string|max:255',
                'iban' => 'nullable|string|max:255',
                'gross_salary' => 'nullable|numeric|min:0',
                'net_salary' => 'nullable|numeric|min:0',
                'additional_hour_rate' => 'nullable|numeric|min:0.01',
                'shirt_size' => 'nullable|string|max:50',
                'blazer_size' => 'nullable|string|max:50',
                'pants_size' => 'nullable|string|max:50',
                'user_id' => $this->linkedUserRules(session('company_id')),
                'store_ids' => 'required|array|min:1',
                'store_ids.*' => 'exists:stores,id',
            ] + $this->contractAssignmentRules(), [
                'user_id.unique' => 'Esa cuenta ya está vinculada a otra ficha de esta empresa.',
                'birth_date.date' => 'La fecha de nacimiento no es válida.',
                'birth_date.before_or_equal' => 'La fecha de nacimiento no puede ser posterior a hoy.',
                'birth_date.after' => 'La fecha de nacimiento no es válida.',
                'first_name.required' => 'El nombre es obligatorio.',
                'last_name.required' => 'Los apellidos son obligatorios.',
                'dni.required' => 'El DNI es obligatorio.',
                'job_position_id.required' => 'Selecciona un puesto.',
                'hours.required' => 'Las horas contratadas son obligatorias.',
                'start_date.required' => 'La fecha de inicio es obligatoria.',
                'store_ids.required' => 'Debe seleccionar al menos una tienda.',
                'store_ids.min' => 'Debe seleccionar al menos una tienda.',
                'store_ids.*.exists' => 'Una o más tiendas seleccionadas no existen. Por favor, recarga la página e intenta de nuevo.',
                'contract_valid_from.required_with' => 'Indica desde cuándo aplica el perfil de jornada.',
            ]);

            $validated = array_merge($validated, Employee::officialNameAttributes(
                $validated['first_name'],
                $validated['last_name']
            ));

            // Convertir user_id vacío a null
            if (empty($validated['user_id'])) {
                $validated['user_id'] = null;
            }

            // Convertir end_date vacío a null para que quede vacío si no se rellena
            if (empty($validated['end_date'])) {
                $validated['end_date'] = null;
            }

            // MySQL no acepta '' en columnas decimal: convertir vacíos a null
            foreach (['gross_salary', 'net_salary', 'additional_hour_rate'] as $key) {
                if (isset($validated[$key]) && $validated[$key] === '') {
                    $validated[$key] = null;
                }
            }
            if (isset($validated['hours']) && $validated['hours'] === '') {
                $validated['hours'] = 0;
            }

            $jp = JobPosition::findOrFail($validated['job_position_id']);
            $validated['position'] = $jp->name;

            $user = Auth::user();
            if (! $user->isSuperAdmin() && ! $user->isAdmin()) {
                $enforcedStoreId = $user->getEnforcedStoreId();
                if ($enforcedStoreId !== null) {
                    $validated['store_ids'] = array_values(array_unique(array_merge($validated['store_ids'], [$enforcedStoreId])));
                    $validated['store_ids'] = array_filter($validated['store_ids'], fn ($id) => (int) $id === $enforcedStoreId);
                }
            }

            // Asegurar company_id: sesión o, si no hay, de la primera tienda seleccionada (evita empleados huérfanos en producción)
            $companyId = session('company_id');
            if ($companyId === null && ! empty($validated['store_ids'])) {
                $firstStore = Store::withoutGlobalScope(\App\Models\Scopes\BelongsToCompanyScope::class)
                    ->find($validated['store_ids'][0]);
                if ($firstStore && $firstStore->company_id !== null) {
                    $companyId = $firstStore->company_id;
                }
            }
            $validated['company_id'] = $companyId;

            $storeIds = $validated['store_ids'];
            unset($validated['store_ids']);
            $contractPayload = $this->extractContractPayload($validated, $request);
            unset(
                $validated['contract_profile_id'],
                $validated['contract_valid_from'],
                $validated['use_custom_hours'],
                $validated['weekly_hours_override'],
                $validated['contract_touched']
            );

            // Solo permitir salarios si el usuario tiene permiso (en creación solo view_salary_store)
            if (! $user->hasPermission('hr.employees.view_salary_store')) {
                unset($validated['gross_salary'], $validated['net_salary'], $validated['additional_hour_rate']);
            }

            $ibanWrite = $iban->consume($request, $user, null, (int) $companyId, $storeIds);
            unset($validated['iban']);
            if ($ibanWrite['write']) {
                $validated['iban'] = $ibanWrite['value'];
            }

            $employee = DB::transaction(function () use ($validated, $storeIds, $contractPayload, $request) {
                $formHours = isset($validated['hours']) ? (float) $validated['hours'] : null;
                $validated['hours'] = $this->legacyHoursForSave(null, $contractPayload, $formHours);

                $employee = Employee::create($validated);
                $employee->stores()->sync($storeIds);
                $maxSort = (int) Employee::max('sort_order');
                $employee->update(['sort_order' => $maxSort + 1]);
                $this->applyContractAssignmentIfNeeded($request->user(), $employee, $contractPayload);

                return $employee->fresh();
            });

            Log::info('Employee created', [
                'employee_id' => $employee->id,
                'company_id' => $employee->company_id,
                'full_name' => $employee->full_name,
            ]);

            return redirect()->route('employees.index')->with('success', 'Empleado creado correctamente.');
        } catch (ValidationException $e) {
            Log::warning('Employee create validation failed', [
                'errors' => $e->errors(),
                'input_store_ids' => $request->input('store_ids'),
            ]);
            // Devolver la vista en la misma respuesta (sin redirect) para que los datos y errores se muestren
            // aunque la sesión no persista en producción
            $this->syncStoresFromBusinesses();
            $stores = $this->storesForCurrentUser();
            $users = User::with('role')->get();
            $roles = $this->rolesAllowedForNewUser();
            $jobPositions = JobPosition::orderBy('sort_order')->orderBy('name')->get();
            $oldInput = $request->except('password', '_token', 'iban');
            $contractCtx = $this->contractFormContext();
            $canOfferIban = app(EmployeeIbanGuard::class)->canOfferOnCreate(Auth::user(), (int) session('company_id'));

            $view = view('employees.create', array_merge(
                compact('stores', 'users', 'roles', 'jobPositions', 'oldInput', 'canOfferIban'),
                $contractCtx
            ))->withErrors($e->errors());

            return response($view)->header('Cache-Control', 'no-store, private');
        } catch (\Exception $e) {
            Log::error('Employee create failed', [
                'message' => $this->redactIban($e->getMessage(), $request),
            ]);
            $this->syncStoresFromBusinesses();
            $stores = $this->storesForCurrentUser();
            $users = User::with('role')->get();
            $roles = $this->rolesAllowedForNewUser();
            $jobPositions = JobPosition::orderBy('sort_order')->orderBy('name')->get();
            $oldInput = $request->except('password', '_token', 'iban');
            $contractCtx = $this->contractFormContext();
            $canOfferIban = app(EmployeeIbanGuard::class)->canOfferOnCreate(Auth::user(), (int) session('company_id'));

            $view = view('employees.create', array_merge(
                compact('stores', 'users', 'roles', 'jobPositions', 'oldInput', 'canOfferIban'),
                $contractCtx
            ))->withErrors(['error' => 'Error al crear el empleado: '.$this->redactIban($e->getMessage(), $request)]);

            return response($view)->header('Cache-Control', 'no-store, private');
        }
    }

    public function show(Employee $employee, EmployeeIbanGuard $iban)
    {
        $user = Auth::user();
        $canViewStore = $user->hasPermission('hr.employees.view_store');
        $canViewOwn = $user->hasPermission('hr.employees.view_own');
        if (! $canViewStore && ! $canViewOwn) {
            abort(403, 'No tienes permiso para ver fichas de empleado.');
        }

        $isOwn = (int) $employee->user_id === (int) $user->id;
        if ($user->isSuperAdmin() || $user->isAdmin()) {
            // Acceso total
        } elseif ($isOwn && $canViewOwn) {
            // Ve solo su ficha y es la suya
        } elseif ($canViewStore) {
            $enforcedStoreId = $user->getEnforcedStoreId();
            if ($enforcedStoreId === null || ! $employee->stores->contains('id', $enforcedStoreId)) {
                abort(403, 'No tienes acceso a los datos de este empleado.');
            }
        } else {
            abort(403, 'Solo puedes ver tu propia ficha de empleado.');
        }

        $employee->load([
            'user.role',
            'stores',
            'documents',
            'payrolls' => function ($query) {
                $query->select([
                    'id',
                    'employee_id',
                    'file_name',
                    'date',
                    'month',
                    'year',
                    'sent_at',
                    'file_path',
                ])->orderByDesc('date')->orderByDesc('id');
            },
        ]);
        $totalStores = Store::count();

        $contractCtx = $this->contractFormContext($employee);
        $canViewIban = $iban->canView($user, $employee);
        $canEditIban = $iban->canEdit($user, $employee);
        $ibanMask = $canViewIban ? $iban->mask($employee) : null;

        return response()->view('employees.show', array_merge(
            compact('employee', 'totalStores', 'canViewIban', 'canEditIban', 'ibanMask'),
            $contractCtx
        ))->header('Cache-Control', 'no-store, private');
    }

    public function revealIban(Employee $employee, EmployeeIbanGuard $iban)
    {
        $user = Auth::user();
        if (! $this->canReachEmployeeFile($user, $employee) || ! $iban->canView($user, $employee)) {
            return response()->json(['message' => 'No disponible.'], 404)
                ->header('Cache-Control', 'no-store, private');
        }

        return response()->json(['iban' => $iban->readable($employee)])
            ->header('Cache-Control', 'no-store, private');
    }

    public function updateIban(Request $request, Employee $employee, EmployeeIbanGuard $iban)
    {
        $user = Auth::user();
        if (! $this->canReachEmployeeFile($user, $employee)) {
            abort(404);
        }

        try {
            $result = $iban->replace($user, $employee, $request->input('iban'));
        } catch (ValidationException $exception) {
            return response()->json([
                'message' => $exception->errors()['iban'][0] ?? 'El IBAN no es válido.',
                'errors' => $exception->errors(),
            ], 422)->header('Cache-Control', 'no-store, private');
        }

        $payload = ['message' => 'IBAN actualizado correctamente'];
        if (is_string($result['mask'])) {
            $payload['mask'] = $result['mask'];
        }

        return response()->json($payload)->header('Cache-Control', 'no-store, private');
    }

    public function destroyIban(Request $request, Employee $employee, EmployeeIbanGuard $iban)
    {
        $user = Auth::user();
        if (! $this->canReachEmployeeFile($user, $employee)) {
            abort(404);
        }

        try {
            $iban->remove($user, $employee, $request->input('confirm_iban_removal') === '1');
        } catch (ValidationException $e) {
            return redirect()->back()->withErrors($e->errors());
        }

        return redirect()->route('employees.edit', $employee)->with('success', 'IBAN eliminado.');
    }

    private function redactIban(string $message, Request $request, ?Employee $employee = null): string
    {
        $secrets = [];
        $raw = $request->input('iban');
        if (is_string($raw) && $raw !== '') {
            $secrets[] = $raw;
            $compact = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $raw));
            if ($compact !== '') {
                $secrets[] = $compact;
            }
        }
        $stored = $employee?->getAttribute('iban');
        if (is_string($stored) && $stored !== '') {
            $secrets[] = $stored;
        }

        return $secrets === [] ? $message : str_replace($secrets, '[omitido]', $message);
    }

    private function canReachEmployeeFile(User $user, Employee $employee): bool
    {
        if ($user->isSuperAdmin() || $user->isAdmin()) {
            return true;
        }
        if ((int) $employee->user_id === (int) $user->id && $user->hasPermission('hr.employees.view_own')) {
            return true;
        }
        if (! $user->hasPermission('hr.employees.view_store') && ! $user->hasPermission('hr.employees.edit')) {
            return false;
        }
        $enforcedStoreId = $user->getEnforcedStoreId();
        if ($enforcedStoreId === null) {
            return true;
        }
        $employee->loadMissing('stores');

        return $employee->stores->contains('id', $enforcedStoreId);
    }

    public function assignContractProfile(Request $request, Employee $employee, ContractProfileService $profiles): RedirectResponse
    {
        $this->authorizeEmployeeAccess($employee);

        return $this->storeContractAssignment($request, $employee, $profiles);
    }

    /**
     * Ruta antigua de ajustes: redirige el flujo a la ficha del empleado.
     */
    public function assignContractProfileLegacy(Request $request, ContractProfileService $profiles): RedirectResponse
    {
        $companyId = (int) session('company_id');
        $data = $request->validate([
            'employee_id' => ['required', 'integer'],
            'contract_profile_id' => ['required', 'integer'],
            'valid_from' => ['required', 'date'],
            'valid_to' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'use_custom_hours' => ['nullable', 'boolean'],
            'weekly_hours_override' => ['nullable', 'numeric', 'min:0', 'max:80'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $employee = Employee::query()->where('company_id', $companyId)->findOrFail((int) $data['employee_id']);
        $this->authorizeEmployeeAccess($employee);

        return $this->storeContractAssignment($request, $employee, $profiles);
    }

    private function storeContractAssignment(Request $request, Employee $employee, ContractProfileService $profiles): RedirectResponse
    {
        $companyId = (int) (session('company_id') ?? $employee->company_id);
        abort_unless((int) $employee->company_id === $companyId, 404);

        $data = $request->validate([
            'contract_profile_id' => ['required', 'integer'],
            'valid_from' => ['required', 'date'],
            'valid_to' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'use_custom_hours' => ['nullable', 'boolean'],
            'weekly_hours_override' => ['nullable', 'numeric', 'min:0', 'max:80'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $profile = WorkforceContractProfile::query()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->findOrFail((int) $data['contract_profile_id']);

        $useCustom = $request->boolean('use_custom_hours')
            || ($request->filled('weekly_hours_override') && ! $request->has('use_custom_hours'));

        $payload = [
            'valid_from' => $data['valid_from'],
            'valid_to' => $data['valid_to'] ?? null,
            'notes' => $data['notes'] ?? null,
            'weekly_hours_override' => $useCustom ? ($data['weekly_hours_override'] ?? null) : null,
        ];

        $profiles->assignToEmployee($request->user(), $employee, $profile, $payload);

        return redirect()
            ->route('employees.show', $employee)
            ->with('status', 'Jornada contractual actualizada. El historial anterior se conserva.');
    }

    public function storeTemporaryContractChange(
        Request $request,
        Employee $employee,
        ContractProfileService $profiles,
    ): RedirectResponse {
        $this->authorizeEmployeeAccess($employee);
        $companyId = (int) (session('company_id') ?? $employee->company_id);
        abort_unless((int) $employee->company_id === $companyId, 404);

        $data = $request->validate([
            'temp_contract_profile_id' => ['nullable', 'integer'],
            'temp_weekly_hours' => ['nullable', 'numeric', 'min:0', 'max:80'],
            'temp_valid_from' => ['required', 'date'],
            'temp_valid_to' => ['required', 'date', 'after_or_equal:temp_valid_from'],
            'temp_reason' => ['nullable', 'string', 'max:500'],
        ]);

        if (empty($data['temp_contract_profile_id']) && ! isset($data['temp_weekly_hours'])) {
            throw ValidationException::withMessages([
                'temp_weekly_hours' => 'Elige un tipo de jornada o indica las horas semanales temporales.',
            ]);
        }

        $result = $profiles->assignTemporaryChange($request->user(), $employee, [
            'contract_profile_id' => $data['temp_contract_profile_id'] ?? null,
            'weekly_hours' => $data['temp_weekly_hours'] ?? null,
            'valid_from' => $data['temp_valid_from'],
            'valid_to' => $data['temp_valid_to'],
            'reason' => $data['temp_reason'] ?? null,
        ]);

        $temp = $result['temporary'];
        $ret = $result['return'];

        return redirect()
            ->route('employees.edit', $employee)
            ->with(
                'status',
                'Cambio temporal registrado: '
                .$temp->valid_from->format('d/m/Y').'–'.$temp->valid_to->format('d/m/Y')
                .'. Retorno automático el '.$ret->valid_from->format('d/m/Y').'.'
            );
    }

    public function cancelTemporaryContractChange(
        Request $request,
        Employee $employee,
        WorkforceEmployeeContractAssignment $assignment,
        ContractProfileService $profiles,
    ): RedirectResponse {
        $this->authorizeEmployeeAccess($employee);
        abort_unless((int) $assignment->employee_id === (int) $employee->id, 404);
        abort_unless((int) $assignment->company_id === (int) $employee->company_id, 404);

        $profiles->cancelTemporaryChange($request->user(), $assignment);

        return redirect()
            ->route('employees.edit', $employee)
            ->with('status', 'Cambio temporal cancelado. Se restaura la jornada habitual.');
    }

    public function rescheduleTemporaryContractChange(
        Request $request,
        Employee $employee,
        WorkforceEmployeeContractAssignment $assignment,
        ContractProfileService $profiles,
    ): RedirectResponse {
        $this->authorizeEmployeeAccess($employee);
        abort_unless((int) $assignment->employee_id === (int) $employee->id, 404);
        abort_unless((int) $assignment->company_id === (int) $employee->company_id, 404);

        $data = $request->validate([
            'temp_valid_from' => ['required', 'date'],
            'temp_valid_to' => ['required', 'date', 'after_or_equal:temp_valid_from'],
        ]);

        $profiles->rescheduleTemporaryChange($request->user(), $assignment, [
            'valid_from' => $data['temp_valid_from'],
            'valid_to' => $data['temp_valid_to'],
        ]);

        return redirect()
            ->route('employees.edit', $employee)
            ->with('status', 'Periodo temporal actualizado.');
    }

    private function authorizeEmployeeAccess(Employee $employee): void
    {
        $user = Auth::user();
        $canViewStore = $user->hasPermission('hr.employees.view_store');
        $canViewOwn = $user->hasPermission('hr.employees.view_own');
        $isOwn = (int) $employee->user_id === (int) $user->id;

        if ($user->isSuperAdmin() || $user->isAdmin()) {
            return;
        }
        if ($isOwn && $canViewOwn) {
            return;
        }
        if ($canViewStore) {
            $employee->loadMissing('stores');
            $enforcedStoreId = $user->getEnforcedStoreId();
            if ($enforcedStoreId === null || ! $employee->stores->contains('id', $enforcedStoreId)) {
                abort(403, 'No tienes acceso a los datos de este empleado.');
            }

            return;
        }

        abort(403, 'No tienes acceso a este empleado.');
    }

    /**
     * Precedencia de horas semanales:
     * 1) Personalización de la asignación vigente
     * 2) Horas del perfil contractual
     * 3) Campo employees.hours (ficha / transición)
     *
     * @return array{
     *     contractFeatureEnabled: bool,
     *     canAssignContract: bool,
     *     contractProfiles: \Illuminate\Support\Collection,
     *     currentContract: ?WorkforceEmployeeContractAssignment,
     *     contractHistory: \Illuminate\Support\Collection,
     *     effectiveWeeklyHours: ?float,
     *     hoursOrigin: string
     * }
     */
    private function contractFormContext(?Employee $employee = null): array
    {
        $empty = [
            'contractFeatureEnabled' => false,
            'canAssignContract' => false,
            'contractProfiles' => collect(),
            'currentContract' => null,
            'contractHistory' => collect(),
            'effectiveWeeklyHours' => $employee?->hours !== null ? (float) $employee->hours : null,
            'hoursOrigin' => 'ficha',
        ];

        if (! Schema::hasTable('workforce_contract_profiles')
            || ! Schema::hasTable('workforce_employee_contract_assignments')) {
            return $empty;
        }

        $user = Auth::user();
        $companyId = (int) (session('company_id') ?? $employee?->company_id ?? 0);
        if ($companyId <= 0) {
            return $empty;
        }

        $canAssign = $user?->hasPermission('settings.workforce_contract_profiles.edit') ?? false;
        $canView = $canAssign
            || ($user?->hasPermission('settings.workforce_contract_profiles.view') ?? false);

        $profiles = WorkforceContractProfile::query()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        if ($employee) {
            $employee->loadMissing('stores');
            $storeIds = $employee->stores->pluck('id')->map(fn ($id) => (int) $id)->all();
            $profiles = $profiles->filter(function (WorkforceContractProfile $profile) use ($storeIds) {
                return $profile->store_id === null || in_array((int) $profile->store_id, $storeIds, true);
            })->values();
        }

        $svc = app(ContractProfileService::class);
        $current = $employee ? $svc->resolveForEmployee($employee) : null;
        $history = $employee
            ? WorkforceEmployeeContractAssignment::query()
                ->with(['profile', 'creator'])
                ->where('employee_id', $employee->id)
                ->orderByDesc('valid_from')
                ->limit(25)
                ->get()
            : collect();

        $effective = $employee ? $svc->weeklyHoursFor($employee) : null;
        $origin = 'ficha';
        if ($current?->weekly_hours_override !== null) {
            $origin = 'personalizadas';
        } elseif ($current?->profile?->weekly_hours !== null) {
            $origin = 'perfil';
        }

        return [
            'contractFeatureEnabled' => $canView || $profiles->isNotEmpty() || $current !== null,
            'canAssignContract' => $canAssign,
            'contractProfiles' => $profiles,
            'currentContract' => $current,
            'contractHistory' => $history,
            'effectiveWeeklyHours' => $effective,
            'hoursOrigin' => $origin,
        ];
    }

    /**
     * Una cuenta puede tener una ficha por empresa. Cuenta también las fichas archivadas.
     *
     * @return array<int, mixed>
     */
    private function linkedUserRules(mixed $companyId, ?int $ignoreEmployeeId = null): array
    {
        $companyId = $companyId === null || $companyId === '' ? null : (int) $companyId;
        $unique = Rule::unique('employees', 'user_id')
            ->where(fn ($q) => $companyId === null ? $q->whereNull('company_id') : $q->where('company_id', $companyId));
        if ($ignoreEmployeeId !== null) {
            $unique->ignore($ignoreEmployeeId);
        }

        return ['nullable', 'exists:users,id', $unique];
    }

    /**
     * @return array<string, mixed>
     */
    private function contractAssignmentRules(): array
    {
        if (! Schema::hasTable('workforce_contract_profiles')) {
            return [];
        }

        return [
            'contract_profile_id' => ['nullable', 'integer'],
            'contract_valid_from' => ['nullable', 'date'],
            'use_custom_hours' => ['nullable', 'boolean'],
            'weekly_hours_override' => ['nullable', 'numeric', 'min:0', 'max:80'],
            'contract_touched' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array{
     *     touched: bool,
     *     contract_profile_id: ?int,
     *     valid_from: ?string,
     *     use_custom_hours: bool,
     *     hours: ?float
     * }
     */
    private function extractContractPayload(array $validated, Request $request): array
    {
        $profileId = ! empty($validated['contract_profile_id'])
            ? (int) $validated['contract_profile_id']
            : null;

        return [
            // create: touched por defecto; edit: solo si el usuario modificó la jornada
            'touched' => $request->boolean('contract_touched', ! $request->routeIs('employees.update')),
            'contract_profile_id' => $profileId,
            'valid_from' => $validated['contract_valid_from'] ?? null,
            'use_custom_hours' => $request->boolean('use_custom_hours'),
            'hours' => isset($validated['hours']) ? (float) $validated['hours'] : null,
        ];
    }

    /**
     * Compatibilidad employees.hours (sin sincronización silenciosa desde el perfil):
     * - Jornada manual o excepción explícita → se escribe el valor del formulario.
     * - Perfil sin excepción / sin cambio de jornada → se conserva el valor existente.
     * Workforce usa ContractProfileService::weeklyHoursFor() como fuente efectiva.
     *
     * @param  array{touched: bool, contract_profile_id: ?int, valid_from: ?string, use_custom_hours: bool, hours: ?float}  $payload
     */
    private function legacyHoursForSave(?Employee $employee, array $payload, ?float $formHours): float
    {
        $existing = (float) ($employee?->hours ?? 0);

        if (! ($payload['touched'] ?? false)) {
            return $employee?->hours !== null ? $existing : ($formHours ?? 0);
        }

        $profileId = $payload['contract_profile_id'] ?? null;
        $useCustom = (bool) ($payload['use_custom_hours'] ?? false);

        // Manual o excepción: el usuario ha introducido las horas expresamente.
        if (! $profileId || $useCustom) {
            return $formHours ?? $existing;
        }

        // Perfil sin excepción: no reescribir employees.hours en silencio.
        return $employee?->hours !== null ? $existing : ($formHours ?? 0);
    }

    /**
     * @param  array{touched: bool, contract_profile_id: ?int, valid_from: ?string, use_custom_hours: bool, hours: ?float}  $payload
     */
    private function applyContractAssignmentIfNeeded(User $actor, Employee $employee, array $payload): void
    {
        if (! ($payload['touched'] ?? false)) {
            return;
        }

        if (! Schema::hasTable('workforce_contract_profiles')
            || ! Schema::hasTable('workforce_employee_contract_assignments')) {
            return;
        }

        if (! $actor->hasPermission('settings.workforce_contract_profiles.edit')) {
            return;
        }

        $svc = app(ContractProfileService::class);
        $current = $svc->resolveForEmployee($employee);
        $profileId = $payload['contract_profile_id'] ?? null;
        $validFrom = $payload['valid_from'] ?? null;
        $useCustom = (bool) ($payload['use_custom_hours'] ?? false);
        $customHours = $useCustom ? ($payload['hours'] ?? null) : null;

        // Paso a jornada manual: cerrar asignación vigente sin crear perfil.
        if (! $profileId) {
            if (! $current) {
                return;
            }
            if (! $validFrom) {
                throw ValidationException::withMessages([
                    'contract_valid_from' => 'Indica la fecha de aplicación del cambio a jornada manual.',
                ]);
            }
            $from = \Carbon\CarbonImmutable::parse($validFrom)->startOfDay();
            if ($current->valid_from && $from->lte(\Carbon\CarbonImmutable::parse($current->valid_from->toDateString()))) {
                throw ValidationException::withMessages([
                    'contract_valid_from' => 'La fecha de aplicación debe ser posterior al inicio de la jornada actual.',
                ]);
            }
            $current->valid_to = $from->subDay()->toDateString();
            $current->save();

            return;
        }

        if (! $validFrom) {
            throw ValidationException::withMessages([
                'contract_valid_from' => 'Indica la fecha de aplicación de esta jornada.',
            ]);
        }

        $profile = WorkforceContractProfile::query()
            ->where('company_id', $employee->company_id)
            ->where('is_active', true)
            ->findOrFail($profileId);

        $sameProfile = $current
            && (int) $current->contract_profile_id === (int) $profile->id
            && $current->valid_from?->toDateString() === $validFrom
            && (
                ($useCustom && $current->weekly_hours_override !== null
                    && abs((float) $current->weekly_hours_override - (float) $customHours) < 0.001)
                || (! $useCustom && $current->weekly_hours_override === null)
            );

        if ($sameProfile) {
            return;
        }

        $svc->assignToEmployee($actor, $employee, $profile, [
            'valid_from' => $validFrom,
            'weekly_hours_override' => $customHours,
        ]);
    }

    public function edit(Employee $employee, EmployeeIbanGuard $iban)
    {
        $user = Auth::user();
        if (! $user->hasPermission('hr.employees.edit')) {
            abort(403, 'No tienes permiso para editar empleados.');
        }
        if (! $user->isSuperAdmin() && ! $user->isAdmin()) {
            $enforcedStoreId = $user->getEnforcedStoreId();
            if ($enforcedStoreId !== null && ! $employee->stores->contains('id', $enforcedStoreId)) {
                abort(403, 'No tienes acceso a los datos de este empleado.');
            }
        }

        $this->syncStoresFromBusinesses();
        $stores = $this->storesForCurrentUser();
        $users = User::with('role')->get();
        $roles = $this->rolesAllowedForNewUser();
        $employee->load('stores');
        $jobPositions = JobPosition::orderBy('sort_order')->orderBy('name')->get();
        $contractCtx = $this->contractFormContext($employee);
        $canViewIban = $iban->canView($user, $employee);
        $canEditIban = $iban->canEdit($user, $employee);
        $ibanMask = $canViewIban ? $iban->mask($employee) : null;
        $ibanPresent = is_string($employee->iban) && trim($employee->iban) !== '';

        return response()->view('employees.edit', array_merge(
            compact('employee', 'stores', 'users', 'roles', 'jobPositions', 'canViewIban', 'canEditIban', 'ibanMask', 'ibanPresent'),
            $contractCtx
        ))->header('Cache-Control', 'no-store, private');
    }

    public function update(Request $request, Employee $employee, EmployeeIbanGuard $iban)
    {
        $user = Auth::user();
        if (! $user->hasPermission('hr.employees.edit')) {
            abort(403, 'No tienes permiso para editar empleados.');
        }
        if (! $user->isSuperAdmin() && ! $user->isAdmin()) {
            $enforcedStoreId = $user->getEnforcedStoreId();
            if ($enforcedStoreId !== null && ! $employee->stores->contains('id', $enforcedStoreId)) {
                abort(403, 'No tienes acceso a los datos de este empleado.');
            }
        }

        // Sincronizar stores antes de validar
        $this->syncStoresFromBusinesses();

        try {
            $this->prepareNameFields($request);
            $hasJobCatalog = JobPosition::count() > 0;
            $rules = [
                'first_name' => 'nullable|string|max:120',
                'last_name' => 'nullable|string|max:120',
                'dni' => 'required|string|max:255',
                'phone' => 'nullable|string|max:255',
                'email' => 'nullable|email|max:255',
                'street' => 'nullable|string|max:255',
                'postal_code' => 'nullable|string|max:10',
                'city' => 'nullable|string|max:255',
                'hours' => 'required|numeric|min:0',
                'start_date' => 'required|date',
                'end_date' => 'nullable|date|after:start_date',
                'birth_date' => 'nullable|date|before_or_equal:today|after:1900-01-01',
                'social_security' => 'nullable|string|max:255',
                'iban' => 'nullable|string|max:255',
                'gross_salary' => 'nullable|numeric|min:0',
                'net_salary' => 'nullable|numeric|min:0',
                'additional_hour_rate' => 'nullable|numeric|min:0.01',
                'shirt_size' => 'nullable|string|max:50',
                'blazer_size' => 'nullable|string|max:50',
                'pants_size' => 'nullable|string|max:50',
                'user_id' => $this->linkedUserRules($employee->company_id, $employee->id),
                'store_ids' => 'required|array|min:1',
                'store_ids.*' => 'exists:stores,id',
            ] + $this->contractAssignmentRules();
            if ($hasJobCatalog) {
                $rules['job_position_id'] = [
                    'required',
                    'integer',
                    Rule::exists('job_positions', 'id')->where(fn ($q) => $q->where('company_id', session('company_id'))),
                ];
            } else {
                $rules['position'] = 'required|string|max:255';
            }
            $validated = $request->validate($rules, [
                'user_id.unique' => 'Esa cuenta ya está vinculada a otra ficha de esta empresa.',
                'birth_date.date' => 'La fecha de nacimiento no es válida.',
                'birth_date.before_or_equal' => 'La fecha de nacimiento no puede ser posterior a hoy.',
                'birth_date.after' => 'La fecha de nacimiento no es válida.',
                'dni.required' => 'El DNI es obligatorio.',
                'job_position_id.required' => 'Selecciona un puesto.',
                'position.required' => 'El puesto es obligatorio.',
                'hours.required' => 'Las horas contratadas son obligatorias.',
                'start_date.required' => 'La fecha de inicio es obligatoria.',
                'store_ids.required' => 'Debe seleccionar al menos una tienda.',
                'store_ids.min' => 'Debe seleccionar al menos una tienda.',
                'store_ids.*.exists' => 'Una o más tiendas seleccionadas no existen. Por favor, recarga la página e intenta de nuevo.',
                'contract_valid_from.required_with' => 'Indica desde cuándo aplica el perfil de jornada.',
            ]);
            $this->rejectIncompleteNameChange(
                $employee,
                $validated['first_name'] ?? null,
                $validated['last_name'] ?? null
            );

            unset($validated['full_name']);
            $validated = array_merge($validated, Employee::officialNameAttributes(
                $validated['first_name'] ?? null,
                $validated['last_name'] ?? null
            ));

            // Convertir user_id vacío a null
            if (empty($validated['user_id'])) {
                $validated['user_id'] = null;
            }

            // Convertir end_date vacío a null para que quede vacío si no se rellena
            if (empty($validated['end_date'])) {
                $validated['end_date'] = null;
            }

            // MySQL no acepta '' en columnas decimal: convertir vacíos a null
            foreach (['gross_salary', 'net_salary', 'additional_hour_rate'] as $key) {
                if (isset($validated[$key]) && $validated[$key] === '') {
                    $validated[$key] = null;
                }
            }
            if (isset($validated['hours']) && $validated['hours'] === '') {
                $validated['hours'] = 0;
            }

            if ($hasJobCatalog) {
                $jp = JobPosition::findOrFail($validated['job_position_id']);
                $validated['position'] = $jp->name;
            } else {
                $validated['job_position_id'] = null;
            }

            $user = Auth::user();
            if (! $user->isSuperAdmin() && ! $user->isAdmin()) {
                $enforcedStoreId = $user->getEnforcedStoreId();
                if ($enforcedStoreId !== null) {
                    $validated['store_ids'] = array_values(array_filter($validated['store_ids'], fn ($id) => (int) $id === $enforcedStoreId));
                    if (empty($validated['store_ids'])) {
                        $validated['store_ids'] = [$enforcedStoreId];
                    }
                }
            }

            // Solo permitir actualizar salarios: view_salary_store (todos) o view_salary_own (solo su ficha)
            $user = Auth::user();
            $canSetSalary = $user->hasPermission('hr.employees.view_salary_store')
                || ($user->hasPermission('hr.employees.view_salary_own') && $employee->user_id === $user->id);
            if (! $canSetSalary) {
                unset($validated['gross_salary'], $validated['net_salary'], $validated['additional_hour_rate']);
            }

            $ibanWrite = $iban->consume(
                $request,
                $user,
                $employee,
                (int) $employee->company_id,
                $employee->stores->pluck('id')->all()
            );
            unset($validated['iban']);
            if ($ibanWrite['write']) {
                $validated['iban'] = $ibanWrite['value'];
            }

            $storeIds = $validated['store_ids'];
            unset($validated['store_ids']);
            $contractPayload = $this->extractContractPayload($validated, $request);
            unset(
                $validated['contract_profile_id'],
                $validated['contract_valid_from'],
                $validated['use_custom_hours'],
                $validated['weekly_hours_override'],
                $validated['contract_touched']
            );

            DB::transaction(function () use ($employee, $validated, $storeIds, $contractPayload, $request) {
                $formHours = isset($validated['hours']) ? (float) $validated['hours'] : null;
                $validated['hours'] = $this->legacyHoursForSave($employee, $contractPayload, $formHours);

                $employee->update($validated);
                app(\App\Services\Workforce\PinService::class)->syncAssignments(
                    $employee,
                    $storeIds,
                    $request->boolean('confirm_pin_regeneration'),
                    $request->user()?->id,
                );
                $this->applyContractAssignmentIfNeeded($request->user(), $employee->fresh(), $contractPayload);
            });

            $returnTab = $request->input('return_tab');
            $allowedTabs = ['personales', 'laborales', 'banco', 'documentos', 'acceso'];
            $showUrl = route('employees.show', $employee);
            if (is_string($returnTab) && in_array($returnTab, $allowedTabs, true)) {
                $showUrl .= '?tab='.$returnTab;
            }

            return redirect()->to($showUrl)->with('success', 'Empleado actualizado correctamente.');
        } catch (ValidationException $e) {
            return redirect()->back()
                ->withErrors($e->errors())
                ->withInput($request->except('iban'));
        } catch (\Exception $e) {
            return redirect()->back()
                ->withErrors(['error' => 'Error al actualizar el empleado: '.$this->redactIban($e->getMessage(), $request, $employee)])
                ->withInput($request->except('iban'));
        }
    }

    /**
     * Crear un usuario nuevo desde el formulario de empleado (AJAX).
     * Devuelve JSON con id, name y role_name para añadirlo al select.
     */
    public function storeQuickUser(Request $request)
    {
        return response()->json([
            'message' => 'La cuenta del empleado se crea desde la ficha guardada y se activa por correo. No se puede elegir un rol desde aquí.',
        ], 422);
    }

    public function destroy(Employee $employee)
    {
        $user = Auth::user();
        if ($user->isEmployee()) {
            abort(403, 'No tienes permiso para eliminar empleados.');
        }
        if (! $user->isSuperAdmin() && ! $user->isAdmin()) {
            $enforcedStoreId = $user->getEnforcedStoreId();
            if ($enforcedStoreId !== null && ! $employee->stores->contains('id', $enforcedStoreId)) {
                abort(403, 'No tienes acceso a los datos de este empleado.');
            }
        }
        $account = app(LinkedAccountGuard::class)->archive($employee);

        $employee->delete();

        $message = 'Empleado archivado correctamente. Puedes verlo y restaurarlo en la lista de archivados.';
        if ($account === 'kept') {
            $message .= ' Su cuenta de acceso se mantiene activa porque sigue autorizada fuera de esta ficha.';
        }

        return redirect()->route('employees.index')->with('success', $message);
    }

    public function restore(int|string $id)
    {
        $user = Auth::user();
        $employee = Employee::onlyTrashed()->findOrFail($id);
        if (! $user->isSuperAdmin() && ! $user->isAdmin()) {
            $enforcedStoreId = $user->getEnforcedStoreId();
            if ($enforcedStoreId !== null && ! $employee->stores->contains('id', $enforcedStoreId)) {
                abort(403, 'No tienes acceso a este empleado.');
            }
        }
        $employee->restore();

        app(LinkedAccountGuard::class)->restore($employee);

        return redirect()->route('employees.index', ['archived' => 1])->with('success', 'Empleado restaurado correctamente.');
    }

    /**
     * Borrado definitivo (solo empleados archivados).
     */
    public function forceDestroy(int|string $id)
    {
        $user = Auth::user();
        $employee = Employee::onlyTrashed()->findOrFail($id);

        if (! $user->isSuperAdmin() && ! $user->isAdmin()) {
            $enforcedStoreId = $user->getEnforcedStoreId();
            if ($enforcedStoreId !== null && ! $employee->stores->contains('id', $enforcedStoreId)) {
                abort(403, 'No tienes acceso a este empleado.');
            }
        }

        if (Schema::hasTable('workforce_hour_settlements')
            && WorkforceHourSettlement::withoutGlobalScopes()->where('employee_id', $employee->id)->exists()) {
            return redirect()
                ->route('employees.index', ['archived' => 1])
                ->with('error', 'No se puede eliminar definitivamente: esta empleada tiene liquidaciones de horas. El historial de pago se conserva.');
        }

        app(LinkedAccountGuard::class)->sealExclusiveAccount($employee);

        if ($employee->user_id) {
            $employee->user_id = null;
            $employee->saveQuietly();
        }

        $paths = [];
        foreach ($employee->documents()->get() as $doc) {
            if (is_string($doc->file_path) && $doc->file_path !== '') {
                $paths[] = $doc->file_path;
            }
        }
        foreach ($employee->payrolls()->withTrashed()->get() as $payroll) {
            if (is_string($payroll->file_path) && $payroll->file_path !== '') {
                $paths[] = $payroll->file_path;
            }
        }

        $employee->forceDelete();

        foreach (array_unique($paths) as $path) {
            PrivateDocumentStorage::deleteIfUnreferenced($path);
        }

        return redirect()->route('employees.index', ['archived' => 1])->with('success', 'Empleado eliminado definitivamente.');
    }

    public function storeDocument(Request $request, Employee $employee)
    {
        $user = Auth::user();
        if (! $user->isSuperAdmin() && ! $user->isAdmin()) {
            $enforcedStoreId = $user->getEnforcedStoreId();
            if ($enforcedStoreId !== null && ! $employee->stores->contains('id', $enforcedStoreId)) {
                abort(403, 'No tienes acceso a este empleado.');
            }
        }
        $validated = $request->validate([
            'type' => 'required|in:contrato,anexo,DNI,certificado,otros',
            'title' => 'required|string|max:255',
            'document_date' => 'required|date',
            'file' => 'required|file|mimes:pdf|max:20480',
        ]);
        $file = $request->file('file');
        $bytes = file_get_contents($file->getRealPath());
        try {
            $path = PrivateDocumentStorage::storeContents(
                'employee_documents/'.$employee->id,
                is_string($bytes) ? $bytes : '',
                'pdf'
            );
            $employee->documents()->create([
                'type' => $validated['type'],
                'title' => $validated['title'],
                'document_date' => $validated['document_date'],
                'file_path' => $path,
                'uploaded_by' => $user->id,
            ]);
        } catch (PrivateDocumentStorageException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            if (isset($path)) {
                PrivateDocumentStorage::deleteIfUnreferenced($path);
            }
            report($e);

            return back()->withInput()->with('error', 'No se ha podido guardar el documento.');
        }

        return redirect()->route('employees.show', $employee)->with('success', 'Documento subido correctamente.');
    }

    public function updateDocument(Request $request, Employee $employee, EmployeeDocument $document)
    {
        if ($document->employee_id !== $employee->id) {
            abort(404);
        }
        $user = Auth::user();
        if (! $user->isSuperAdmin() && ! $user->isAdmin()) {
            $enforcedStoreId = $user->getEnforcedStoreId();
            if ($enforcedStoreId !== null && ! $employee->stores->contains('id', $enforcedStoreId)) {
                abort(403, 'No tienes acceso a este empleado.');
            }
        }

        $validated = $request->validate([
            'type' => 'required|in:contrato,anexo,DNI,certificado,otros',
            'title' => 'required|string|max:255',
            'document_date' => 'required|date',
            'file' => 'nullable|file|mimes:pdf|max:20480',
        ]);

        $data = [
            'type' => $validated['type'],
            'title' => $validated['title'],
            'document_date' => $validated['document_date'],
        ];

        $previousPath = $document->file_path;
        $newPath = null;
        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $bytes = file_get_contents($file->getRealPath());
            try {
                $newPath = PrivateDocumentStorage::storeContents(
                    'employee_documents/'.$employee->id,
                    is_string($bytes) ? $bytes : '',
                    'pdf'
                );
            } catch (PrivateDocumentStorageException $e) {
                return back()->withInput()->with('error', $e->getMessage());
            }
            $data['file_path'] = $newPath;
        }

        try {
            $document->update($data);
        } catch (\Throwable $e) {
            if (is_string($newPath)) {
                PrivateDocumentStorage::deleteIfUnreferenced($newPath);
            }
            report($e);

            return back()->withInput()->with('error', 'No se ha podido guardar el documento.');
        }

        if (is_string($newPath) && is_string($previousPath) && $previousPath !== '' && $previousPath !== $newPath) {
            PrivateDocumentStorage::deleteIfUnreferenced($previousPath);
        }

        return redirect()->route('employees.show', $employee)->with('success', 'Documento actualizado correctamente.');
    }

    public function destroyDocument(Employee $employee, EmployeeDocument $document)
    {
        if ($document->employee_id !== $employee->id) {
            abort(404);
        }
        $user = Auth::user();
        if (! $user->isSuperAdmin() && ! $user->isAdmin()) {
            $enforcedStoreId = $user->getEnforcedStoreId();
            if ($enforcedStoreId !== null && ! $employee->stores->contains('id', $enforcedStoreId)) {
                abort(403, 'No tienes acceso a este empleado.');
            }
        }
        $storedPath = $document->file_path;
        $document->delete();
        if (is_string($storedPath) && $storedPath !== '') {
            PrivateDocumentStorage::deleteIfUnreferenced($storedPath);
        }

        return redirect()->route('employees.show', $employee)->with('success', 'Documento eliminado.');
    }

    public function downloadDocument(Employee $employee, EmployeeDocument $document)
    {
        if ($document->employee_id !== $employee->id) {
            abort(404);
        }
        $user = Auth::user();
        if (! $user->hasPermission('hr.documents.view') && ! $user->hasPermission('hr.documents.download')) {
            abort(403);
        }
        if (! $user->isSuperAdmin() && ! $user->isAdmin()) {
            $enforcedStoreId = $user->getEnforcedStoreId();
            if ($enforcedStoreId !== null && ! $employee->stores->contains('id', $enforcedStoreId)) {
                abort(403, 'No tienes acceso a este empleado.');
            }
        }
        $pdf = $document->file_path ? PrivateDocumentStorage::get($document->file_path) : null;
        if (! is_string($pdf) || ! str_starts_with($pdf, '%PDF')) {
            abort(404, 'Archivo no encontrado.');
        }

        $fileName = trim(str_replace(['/', '\\'], '', (string) $document->title));
        if ($fileName === '') {
            $fileName = 'documento';
        }
        if (! str_ends_with(strtolower($fileName), '.pdf')) {
            $fileName .= '.pdf';
        }

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$fileName.'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function uploadPayroll(Request $request, Employee $employee)
    {
        $user = Auth::user();
        if (! $user->hasPermission('hr.payroll.upload') && ! $user->hasPermission('hr.employees.configure')) {
            abort(403, 'No tienes permiso para subir nóminas.');
        }

        $request->validate([
            'payrolls' => 'required|array',
            'payrolls.*' => 'file|mimes:pdf|max:10240',
        ]);

        $uploadId = uniqid('payroll_', true);
        $pending = [];
        $errors = [];
        $index = 0;
        foreach ($request->file('payrolls') as $file) {
            $pdfData = $this->processPayrollPDF($file);
            $date = $pdfData['date'] ?? now();
            $month = (int) $date->month;
            $year = (int) $date->year;
            $originalBase = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
            $fileName = $this->suggestedPayrollFileName($originalBase, $employee->full_name);
            $dir = 'temp_payrolls/'.$uploadId;
            $tempPath = $file->storeAs($dir, $index.'.pdf', 'local');
            if (! $tempPath) {
                $errors[] = 'No se pudo guardar temporalmente el archivo.';

                continue;
            }
            $pending[$index] = [
                'temp_path' => $tempPath,
                'employee_id' => $employee->id,
                'file_name' => $fileName,
                'original_base' => $originalBase,
                'month' => $month,
                'year' => $year,
                'date' => $date->format('Y-m-d'),
            ];
            $index++;
        }

        if (empty($pending)) {
            return back()->with('error', empty($errors) ? 'No se pudo procesar ningún archivo.' : implode(' ', $errors));
        }
        $request->session()->put('pending_payroll_uploads', $pending);
        $request->session()->put('pending_payroll_upload_id', $uploadId);
        if (! empty($errors)) {
            $request->session()->flash('warning', implode(' ', $errors));
        }
        $request->session()->flash('success', ($index - (int) array_key_first($pending)).' nómina(s) listas para enviar. Revisa y pulsa Guardar y enviar.');

        return redirect()->route('payroll.pending-send');
    }

    public function uploadPayrollAuto(Request $request)
    {
        $user = Auth::user();
        if (! $user->hasPermission('hr.payroll.upload') && ! $user->hasPermission('hr.employees.configure')) {
            abort(403, 'No tienes permiso para subir nóminas.');
        }

        $request->validate([
            'payroll' => 'required|file|mimes:pdf|max:51200', // 50 MB para PDFs con muchas nóminas
        ]);

        set_time_limit(300); // 5 minutos: todo se procesa en esta petición (no hace falta queue:work)
        if (ini_get('memory_limit') !== '-1') {
            @ini_set('memory_limit', '512M');
        }

        $file = $request->file('payroll');
        $originalFileName = $file->getClientOriginalName();
        $companyId = (int) (session('company_id') ?? Auth::user()?->company_id ?? 0);
        if ($companyId <= 0) {
            return back()->withErrors(['payroll' => 'No se pudo determinar la empresa.']);
        }

        $token = uniqid('pdf_', true);
        $storagePath = 'temp_payroll_uploads/'.$token.'.pdf';
        $file->storeAs('temp_payroll_uploads', $token.'.pdf', 'local');

        $processor = app(\App\Services\PayrollPdfProcessor::class);
        $result = $processor->processMultiPage($storagePath, $originalFileName, $companyId);

        if (Storage::disk('local')->exists($storagePath)) {
            Storage::disk('local')->delete($storagePath);
        }

        if (isset($result['error'])) {
            return back()->withErrors(['payroll' => $result['error']]);
        }

        // Guardar en caché para que "Guardar y enviar" funcione aunque la sesión no persista (varios servidores)
        \Illuminate\Support\Facades\Cache::put('payroll_result_'.$token, [
            'pending' => $result['pending'],
            'upload_id' => $result['upload_id'],
            'message' => $result['message'] ?? '',
        ], 600);

        $request->session()->put('pending_payroll_uploads', $result['pending']);
        $request->session()->put('pending_payroll_upload_id', $result['upload_id']);

        return redirect()->route('payroll.pending-send', ['token' => $token])->with('success', $result['message'] ?? '');
    }

    /**
     * Una ficha antigua puede tener solo una parte del nombre.
     * Guardar el IBAN u otros datos no exige completarla.
     * Introducir una parte nueva sin la otra sí se rechaza, para no reescribir el nombre oficial a medias.
     */
    private function rejectIncompleteNameChange(Employee $employee, ?string $firstName, ?string $lastName): void
    {
        $firstName = $this->nullableName($firstName);
        $lastName = $this->nullableName($lastName);
        $storedFirst = $this->nullableName($employee->first_name);
        $storedLast = $this->nullableName($employee->last_name);
        $oneSideMissing = ($firstName === null) !== ($lastName === null);
        $unchanged = $firstName === $storedFirst && $lastName === $storedLast;
        if (! $oneSideMissing || $unchanged) {
            return;
        }

        throw ValidationException::withMessages([
            $firstName === null ? 'first_name' : 'last_name' => $firstName === null
                ? 'Indica también el nombre.'
                : 'Indica también los apellidos.',
        ]);
    }

    private function prepareNameFields(Request $request): void
    {
        $request->merge([
            'first_name' => $this->nullableName($request->input('first_name')),
            'last_name' => $this->nullableName($request->input('last_name')),
        ]);
    }

    private function nullableName(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function findEmployeeByFile($fileName, $pdfText = '')
    {
        $fileNameLower = mb_strtolower($fileName);
        $allText = mb_strtolower($fileName.' '.$pdfText);

        $employees = Employee::all();

        foreach ($employees as $employee) {
            // Buscar por DNI
            if ($employee->dni) {
                $dniNormalized = preg_replace('/[-\s]/', '', mb_strtoupper($employee->dni));
                $dniLower = mb_strtolower($dniNormalized);
                if (mb_strpos($allText, $dniLower) !== false) {
                    return $employee;
                }
            }

            // Buscar por número de seguridad social
            if ($employee->social_security) {
                $ssNormalized = preg_replace('/[-\s]/', '', $employee->social_security);
                $ssLower = mb_strtolower($ssNormalized);
                if (mb_strpos($allText, $ssLower) !== false) {
                    return $employee;
                }
            }

            // Buscar por nombre (al menos 2 partes del nombre)
            if ($employee->full_name) {
                $nameParts = array_filter(explode(' ', mb_strtolower($employee->full_name)), function ($part) {
                    return mb_strlen(trim($part)) > 2;
                });

                $matches = 0;
                foreach ($nameParts as $part) {
                    $part = trim($part);
                    if (mb_strlen($part) > 2 && mb_strpos($allText, $part) !== false) {
                        $matches++;
                    }
                }

                if ($matches >= 2) {
                    return $employee;
                }
            }
        }

        return null;
    }

    /**
     * Devuelve el texto de cada página del PDF (índice 0 = página 1).
     */
    private function getPayrollPdfTextPerPage(string $path): array
    {
        $texts = [];
        try {
            if (! class_exists(PdfParser::class)) {
                return $texts;
            }
            $parser = new PdfParser;
            $document = $parser->parseFile($path);
            $pages = $document->getPages();
            foreach ($pages as $page) {
                $texts[] = $page->getText() ?? '';
            }
        } catch (\Exception $e) {
            Log::warning('Error extrayendo texto del PDF de nómina: '.$e->getMessage());
        }

        return $texts;
    }

    /**
     * Número de páginas del PDF usando FPDI.
     */
    private function getPdfPageCount(string $path): int
    {
        try {
            $fpdi = new Fpdi;

            return $fpdi->setSourceFile($path);
        } catch (\Exception $e) {
            Log::warning('Error leyendo número de páginas del PDF: '.$e->getMessage());

            return 0;
        }
    }

    /**
     * Extrae una sola página del PDF como contenido base64.
     */
    private function extractSinglePageAsBase64(string $path, int $pageNumber): ?string
    {
        try {
            $fpdi = new Fpdi;
            $fpdi->setSourceFile($path);
            $tplId = $fpdi->importPage($pageNumber);
            $fpdi->AddPage();
            $fpdi->useTemplate($tplId, 0, 0, null, null, true);
            $pdfString = $fpdi->Output('S', '');

            return base64_encode($pdfString);
        } catch (\Exception $e) {
            Log::warning('Error extrayendo página '.$pageNumber.' del PDF: '.$e->getMessage());

            return null;
        }
    }

    /**
     * Intenta extraer la fecha de nómina del texto de una página (periodo, nómina, etc.).
     */
    /** Meses en español para detectar "Periodo de liquidación del 01 de Febrero al 28 de Febrero de 2026" */
    private static function getSpanishMonthNamesForRegex(): array
    {
        return [
            'enero' => 1, 'febrero' => 2, 'marzo' => 3, 'abril' => 4, 'mayo' => 5, 'junio' => 6,
            'julio' => 7, 'agosto' => 8, 'septiembre' => 9, 'octubre' => 10, 'noviembre' => 11, 'diciembre' => 12,
        ];
    }

    /**
     * Extrae la fecha del periodo de liquidación de la nómina (mes de la nómina).
     * Prioridad: texto "Periodo de liquidación del XX de [Mes] al XX de [Mes] de [Año]" o fechas numéricas justo después.
     * No se usa la fecha de antigüedad ni otras fechas del documento.
     */
    private function extractDateFromPageText(string $text): ?\Carbon\Carbon
    {
        if (trim($text) === '') {
            return null;
        }
        $textNorm = preg_replace('/\s+/', ' ', $text);
        $monthsMap = self::getSpanishMonthNamesForRegex();

        // 1) Buscar "periodo de liquidación ... del 01 de Febrero al 28 de Febrero de 2026" (mes en español + año)
        if (preg_match('/periodo\s+de\s+liquidaci[oó]n\s+.*?\b(\d{1,2})\s+de\s+(enero|febrero|marzo|abril|mayo|junio|julio|agosto|septiembre|octubre|noviembre|diciembre)\s+al\s+\d{1,2}\s+de\s+\2\s+de\s+(\d{4})\b/iu', $textNorm, $m)) {
            $monthName = mb_strtolower($m[2]);
            if (isset($monthsMap[$monthName])) {
                $year = (int) $m[3];
                if ($year >= 2000 && $year <= 2100) {
                    return \Carbon\Carbon::createFromDate($year, $monthsMap[$monthName], 1);
                }
            }
        }

        // 2) "Periodo de liquidación" seguido de fechas numéricas (dd/mm/yyyy o dd-mm-yyyy)
        if (preg_match('/periodo\s+de\s+liquidaci[oó]n\s+.*?(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})/iu', $textNorm, $m)) {
            $day = (int) $m[1];
            $month = (int) $m[2];
            $year = (int) $m[3];
            if ($month >= 1 && $month <= 12 && $year >= 2000 && $year <= 2100) {
                return \Carbon\Carbon::createFromDate($year, $month, min($day, 28));
            }
        }

        // 3) "periodo" o "liquidación" con fecha numérica cercana (evitar antigüedad)
        if (preg_match('/periodo[\s:]*(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})/iu', $textNorm, $m)) {
            $month = (int) $m[2];
            $year = (int) $m[3];
            if ($month >= 1 && $month <= 12 && $year >= 2000 && $year <= 2100) {
                return \Carbon\Carbon::createFromDate($year, $month, 1);
            }
        }
        if (preg_match('/n[oó]mina[\s:]*(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})/iu', $textNorm, $m)) {
            $month = (int) $m[2];
            $year = (int) $m[3];
            if ($month >= 1 && $month <= 12 && $year >= 2000 && $year <= 2100) {
                return \Carbon\Carbon::createFromDate($year, $month, 1);
            }
        }

        // 4) No usar fechas genéricas que suelen ser antigüedad u otras; solo si no hay nada específico de periodo
        if (preg_match('/liquidaci[oó]n\s+.*?(\d{4})[\/\-](\d{1,2})[\/\-](\d{1,2})/iu', $textNorm, $m)) {
            $year = (int) $m[1];
            $month = (int) $m[2];
            if ($month >= 1 && $month <= 12 && $year >= 2000 && $year <= 2100) {
                return \Carbon\Carbon::createFromDate($year, $month, 1);
            }
        }

        return null;
    }

    private function processPayrollPDF($file)
    {
        try {
            $fileName = $file->getClientOriginalName();
            $text = '';
            if (class_exists(PdfParser::class)) {
                try {
                    $parser = new PdfParser;
                    $document = $parser->parseFile($file->getRealPath());
                    $text = $document->getText() ?? '';
                } catch (\Exception $e) {
                    // Ignorar
                }
            }
            // Prioridad: fecha extraída del contenido del PDF (periodo/nómina), luego del nombre del archivo
            $dateFromPdf = $this->extractDateFromPageText($text);
            $dateFromFileName = $this->extractDateFromFileName($fileName);
            $date = $dateFromPdf ?? $dateFromFileName;
            if (! $date instanceof \Carbon\Carbon) {
                $date = now()->copy()->startOfMonth();
            }

            return [
                'text' => $text,
                'date' => $date,
            ];
        } catch (\Exception $e) {
            return [
                'text' => '',
                'date' => now(),
            ];
        }
    }

    private function extractDateFromFileName($fileName)
    {
        $months = [
            'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio',
            'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre',
        ];

        $fileNameLower = mb_strtolower($fileName);

        foreach ($months as $index => $month) {
            if (mb_strpos($fileNameLower, $month) !== false) {
                // Buscar año en el nombre
                if (preg_match('/\b(20\d{2})\b/', $fileName, $matches)) {
                    $year = $matches[1];

                    return \Carbon\Carbon::createFromDate($year, $index + 1, 1);
                }
            }
        }

        // Buscar formato de fecha en el nombre (YYYY-MM, YYYY/MM, etc.)
        if (preg_match('/(\d{4})[\/\-](\d{1,2})/', $fileName, $matches)) {
            return \Carbon\Carbon::createFromDate($matches[1], $matches[2], 1);
        }

        return now();
    }

    /** Mes en español con primera letra en mayúscula (ej. Marzo) */
    private function getSpanishMonthName(int $month): string
    {
        $months = [
            1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo', 4 => 'Abril', 5 => 'Mayo', 6 => 'Junio',
            7 => 'Julio', 8 => 'Agosto', 9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre',
        ];

        return $months[$month] ?? 'Enero';
    }

    /** Nombre sugerido: nombre original del PDF + nombre del empleado (ej. "Nomina Febrero 2026 Lisa Zhu.pdf") */
    private function suggestedPayrollFileName(string $originalBase, string $employeeFullName): string
    {
        $base = trim(preg_replace('/[\\\\\/:*?"<>|]/', '', $originalBase));
        $name = trim(preg_replace('/\s+/', ' ', $employeeFullName));
        $fileName = $base.' '.$name.'.pdf';

        return trim(preg_replace('/\s+/', ' ', $fileName));
    }

    /** Nombre automático (legacy): Nomina {Nombre completo} {Mes texto} {Año}.pdf */
    private function generatePayrollFileName($employeeName, $date, $originalName = '')
    {
        $monthName = $this->getSpanishMonthName($date->month);
        $year = $date->year;
        $name = trim(preg_replace('/\s+/', ' ', $employeeName));

        return "Nomina {$name} {$monthName} {$year}.pdf";
    }

    private function matchEmployeeInPDF($pdfText, $employee)
    {
        if (empty($pdfText)) {
            return 'manual';
        }

        $normalizedText = mb_strtolower($pdfText);

        // Buscar por DNI
        if ($employee->dni) {
            $dniNormalized = preg_replace('/[-\s]/', '', mb_strtoupper($employee->dni));
            if (mb_strpos($normalizedText, mb_strtolower($dniNormalized)) !== false) {
                return 'dni';
            }
        }

        // Buscar por Seguridad Social
        if ($employee->social_security) {
            $ssNormalized = preg_replace('/[-\s]/', '', $employee->social_security);
            if (mb_strpos($normalizedText, mb_strtolower($ssNormalized)) !== false) {
                return 'social_security';
            }
        }

        // Buscar por nombre (al menos 2 partes del nombre)
        if ($employee->full_name) {
            $nameParts = array_filter(explode(' ', mb_strtolower($employee->full_name)), function ($part) {
                return mb_strlen(trim($part)) > 2;
            });

            $matches = 0;
            foreach ($nameParts as $part) {
                $part = trim($part);
                if (mb_strlen($part) > 2 && mb_strpos($normalizedText, $part) !== false) {
                    $matches++;
                }
            }

            if ($matches >= 2) {
                return 'name';
            }
        }

        return 'manual';
    }
}
