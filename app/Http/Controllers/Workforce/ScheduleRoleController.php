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
        $this->middleware('permission:hr.workforce_schedules.edit');
    }

    public function index(): View
    {
        $roles = WorkforceScheduleRole::query()
            ->with('stores:id,name')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return view('workforce.admin.schedules.roles', [
            'roles' => $roles,
            'stores' => $this->storesForCurrentUser()->sortBy('name')->values(),
            'presetColors' => self::PRESET_COLORS,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => [
                'required', 'string', 'max:120',
                Rule::unique('workforce_schedule_roles', 'name')->where(fn ($q) => $q->where('company_id', session('company_id'))),
            ],
            'color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'store_ids' => ['nullable', 'array'],
            'store_ids.*' => ['integer'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $role = WorkforceScheduleRole::create([
            'company_id' => session('company_id'),
            'name' => $data['name'],
            'color' => strtoupper($data['color']),
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'is_active' => $request->boolean('is_active', true),
        ]);

        $storeIds = collect($data['store_ids'] ?? [])
            ->filter(fn ($id) => $request->user()->canAccessStore((int) $id))
            ->all();
        $role->stores()->sync($storeIds);

        return back()->with('status', 'Puesto de planificación creado.');
    }

    public function update(Request $request, int $role): RedirectResponse
    {
        $model = WorkforceScheduleRole::findOrFail($role);
        $data = $request->validate([
            'name' => [
                'required', 'string', 'max:120',
                Rule::unique('workforce_schedule_roles', 'name')
                    ->where(fn ($q) => $q->where('company_id', session('company_id')))
                    ->ignore($model->id),
            ],
            'color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'store_ids' => ['nullable', 'array'],
            'store_ids.*' => ['integer'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $model->update([
            'name' => $data['name'],
            'color' => strtoupper($data['color']),
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'is_active' => $request->boolean('is_active'),
        ]);

        $storeIds = collect($data['store_ids'] ?? [])
            ->filter(fn ($id) => $request->user()->canAccessStore((int) $id))
            ->all();
        $model->stores()->sync($storeIds);

        return back()->with('status', 'Puesto actualizado.');
    }

    public function destroy(int $role): RedirectResponse
    {
        $model = WorkforceScheduleRole::findOrFail($role);
        $model->delete();

        return back()->with('status', 'Puesto archivado.');
    }
}
