<?php

namespace App\Http\Controllers\Workforce;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Services\Workforce\PinService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class PinAdminController extends Controller
{
    public function __construct(
        private readonly PinService $pins,
    ) {
        $this->middleware('permission:hr.workforce_pins.manage');
    }

    public function store(Request $request, Employee $employee): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'store_id' => 'required|exists:stores,id',
            'pin' => 'required|string',
        ]);

        $this->pins->assign(
            $employee,
            (int) $validated['store_id'],
            $validated['pin'],
            Auth::id(),
        );

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'ok' => true,
                'message' => 'PIN actualizado. El valor no se vuelve a mostrar.',
            ], 201);
        }

        return redirect()->back()->with('success', 'PIN Workforce actualizado.');
    }
}
