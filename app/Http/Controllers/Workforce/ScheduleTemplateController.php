<?php

namespace App\Http\Controllers\Workforce;

use App\Http\Controllers\Concerns\EnforcesStoreScope;
use App\Http\Controllers\Controller;
use App\Models\WorkforceScheduleRole;
use App\Models\WorkforceScheduleTemplate;
use App\Services\Workforce\ScheduleTemplateService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ScheduleTemplateController extends Controller
{
    use EnforcesStoreScope;

    public function __construct(
        private readonly ScheduleTemplateService $templates,
    ) {
        $this->middleware('permission:hr.workforce_schedules.edit');
    }

    public function index(): View
    {
        $items = WorkforceScheduleTemplate::query()
            ->with(['slots', 'role', 'store'])
            ->orderBy('name')
            ->get();

        return view('workforce.admin.schedules.templates', [
            'templates' => $items,
            'stores' => $this->storesForCurrentUser()->sortBy('name')->values(),
            'roles' => WorkforceScheduleRole::query()->where('is_active', true)->orderBy('sort_order')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'store_id' => ['nullable', 'integer'],
            'schedule_role_id' => ['nullable', 'integer'],
            'planned_break_minutes' => ['nullable', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'slots' => ['required', 'array', 'min:1'],
            'slots.*.starts_at' => ['required'],
            'slots.*.ends_at' => ['required'],
            'slots.*.ends_next_day' => ['nullable', 'boolean'],
        ]);

        if (! empty($data['store_id'])) {
            $this->authorizeStoreAccess((int) $data['store_id']);
        }

        $data['company_id'] = session('company_id');
        $this->templates->createTemplate($data, $request->user());

        return back()->with('status', 'Plantilla creada.');
    }

    public function destroy(int $template): RedirectResponse
    {
        $model = WorkforceScheduleTemplate::findOrFail($template);
        $model->delete();

        return back()->with('status', 'Plantilla archivada.');
    }
}
