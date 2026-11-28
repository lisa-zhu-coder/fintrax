<?php

namespace App\Http\Controllers\Workforce;

use App\Http\Controllers\Concerns\EnforcesStoreScope;
use App\Http\Controllers\Controller;
use App\Models\WorkforceWorkday;
use App\Services\Workforce\EffectiveWorkdayService;
use App\Support\Workforce\TimeControlNav;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class WorkdayAdminController extends Controller
{
    use EnforcesStoreScope;

    public function __construct(
        private readonly EffectiveWorkdayService $effective,
    ) {
        $this->middleware('permission:hr.workforce_punches.view');
    }

    /**
     * Compatibilidad: listado Registros → Jornada (sin pantalla paralela).
     */
    public function index(Request $request): RedirectResponse
    {
        $context = TimeControlNav::sharedContext($request, [
            'week' => $request->input('week', $request->input('date_from')),
        ]);

        return redirect()->to(TimeControlNav::urlForTab(TimeControlNav::TAB_JORNADA, $context));
    }

    public function show(int $workday): View
    {
        $model = WorkforceWorkday::query()
            ->with([
                'employee',
                'store',
                'device',
                'punchEvents' => fn ($q) => $q->orderBy('origin_recorded_at')->orderBy('id'),
                'corrections' => fn ($q) => $q->orderByDesc('id'),
                'corrections.requester:id,name',
                'corrections.reviewer:id,name',
            ])
            ->findOrFail($workday);

        $this->authorizeStoreAccess((int) $model->store_id);

        $resolved = $this->effective->resolve($model);

        return view('workforce.admin.workdays.show', [
            'workday' => $model,
            'summary' => $resolved['effective_summary'],
            'originalSummary' => $resolved['original_summary'],
            'resolved' => $resolved,
            'canCorrect' => auth()->user()?->hasPermission('hr.workforce_punches.correct') ?? false,
        ]);
    }
}
