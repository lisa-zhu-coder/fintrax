<?php

namespace App\Http\Controllers\Workforce;

use App\Http\Controllers\Concerns\EnforcesStoreScope;
use App\Http\Controllers\Controller;
use App\Models\WorkforceScheduleRole;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ScheduleRoleController extends Controller
{
    use EnforcesStoreScope;

    public const PRESET_COLORS = [
        '#25AD9F', '#224D5F', '#0EA5E9', '#6366F1', '#8B5CF6',
        '#EC4899', '#F43F5E', '#F97316', '#EAB308', '#22C55E',
        '#64748B', '#78716C',
    ];

    public function __construct()
    {
        $this->middleware('permission:settings.workforce_schedule_roles.manage');
    }

    public function index(): View
    {
        $roles = WorkforceScheduleRole::query()
            ->with('stores:id,name')
            ->withCount('shifts')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $storeCount = $this->storesForCurrentUser()->count();

        return view('workforce.admin.schedules.roles', [
            'roles' => $roles,
            'stores' => $this->storesForCurrentUser()->sortBy('name')->values(),
            'storeCount' => $storeCount,
            'presetColors' => self::PRESET_COLORS,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        $role = WorkforceScheduleRole::create([
            'company_id' => session('company_id'),
            'name' => $data['name'],
            'color' => strtoupper($data['color']),
            'default_break_minutes' => (int) ($data['default_break_minutes'] ?? 0),
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'is_active' => true,
        ]);

        $role->stores()->sync($this->authorizedStoreIds($request, $data['store_ids'] ?? []));

        return redirect()
            ->route('workforce.schedule-roles.index')
            ->with('status', 'Puesto de planificación creado.');
    }

    public function update(Request $request, int $role): RedirectResponse
    {
        $model = WorkforceScheduleRole::findOrFail($role);
        $data = $this->validated($request, $model->id);

        $model->update([
            'name' => $data['name'],
            'color' => strtoupper($data['color']),
            'default_break_minutes' => (int) ($data['default_break_minutes'] ?? 0),
            'sort_order' => (int) ($data['sort_order'] ?? $model->sort_order),
        ]);

        $model->stores()->sync($this->authorizedStoreIds($request, $data['store_ids'] ?? []));

        return redirect()
            ->route('workforce.schedule-roles.index')
            ->with('status', 'Puesto actualizado.');
    }

    public function destroy(Request $request, int $role): RedirectResponse
    {
        $model = WorkforceScheduleRole::withCount('shifts')->findOrFail($role);

        if ($model->shifts_count > 0 && ! $request->boolean('confirmed')) {
            return redirect()
                ->route('workforce.schedule-roles.index')
                ->with('archive_confirm_id', $model->id)
                ->with('archive_confirm_name', $model->name)
                ->with('archive_confirm_shifts', $model->shifts_count)
                ->with('error', 'Este puesto está en uso. Confirma el archivado para continuar.');
        }

        // Soft delete: conserva historial y no altera turnos publicados.
        $model->delete();

        return redirect()
            ->route('workforce.schedule-roles.index')
            ->with('status', 'Puesto archivado. Los turnos publicados conservan su color e historial.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?int $ignoreId = null): array
    {
        return $request->validate([
            'name' => [
                'required', 'string', 'max:120',
                Rule::unique('workforce_schedule_roles', 'name')
                    ->where(fn ($q) => $q->where('company_id', session('company_id')))
                    ->ignore($ignoreId),
            ],
            'color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'default_break_minutes' => ['nullable', 'integer', 'min:0', 'max:480'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'store_ids' => ['nullable', 'array'],
            'store_ids.*' => ['integer'],
        ]);
    }

    /**
     * @param  list<mixed>  $storeIds
     * @return list<int>
     */
    private function authorizedStoreIds(Request $request, array $storeIds): array
    {
        return collect($storeIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0 && $request->user()->canAccessStore($id))
            ->values()
            ->all();
    }
}
