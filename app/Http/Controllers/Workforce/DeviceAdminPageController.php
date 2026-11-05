<?php

namespace App\Http\Controllers\Workforce;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Models\WorkforceDevice;
use App\Services\Workforce\DeviceAuthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class DeviceAdminPageController extends Controller
{
    public function __construct(
        private readonly DeviceAuthService $devices,
    ) {
        $this->middleware('permission:hr.workforce_devices.manage');
    }

    public function index(): View
    {
        $devices = WorkforceDevice::with('store')
            ->orderByDesc('id')
            ->limit(100)
            ->get();
        $stores = Store::orderBy('name')->get(['id', 'name']);

        return view('workforce.admin.devices', compact('devices', 'stores'));
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'store_id' => 'required|exists:stores,id',
            'name' => 'required|string|max:120',
            'theme' => 'nullable|in:light,dark,system',
        ]);

        $store = Store::findOrFail($validated['store_id']);
        $user = Auth::user();
        if (! $user->canAccessStore((int) $store->id) && ! $user->isAdmin() && ! $user->isSuperAdmin()) {
            abort(403);
        }

        $result = $this->devices->createPendingDevice(
            $store,
            $validated['name'],
            $validated['theme'] ?? 'system',
            $user->id,
        );

        return redirect()
            ->route('workforce.admin.devices')
            ->with('success', 'Terminal creado.')
            ->with('activation_code', $result['activation_code'])
            ->with('activation_device', $result['device']->name);
    }

    public function revoke(int $device): RedirectResponse
    {
        $model = WorkforceDevice::withoutGlobalScopes()->findOrFail($device);
        $user = Auth::user();
        if (! $user->canAccessStore((int) $model->store_id) && ! $user->isAdmin() && ! $user->isSuperAdmin()) {
            abort(403);
        }
        $this->devices->revoke($model, $user->id);

        return redirect()->route('workforce.admin.devices')->with('success', 'Dispositivo revocado.');
    }
}
