<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Employee;
use App\Portal\PortalIdentity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class PortalCompanyController extends Controller
{
    public function __construct(private PortalIdentity $identity) {}

    public function create(Request $request)
    {
        $user = $request->user();
        $accessible = $this->identity->accessible($user);
        if ($accessible->isEmpty()) {
            return $this->deny($request);
        }
        if ($accessible->count() === 1) {
            $this->identity->remember($user, $accessible->first());

            return redirect()->route('portal.home');
        }

        $names = Company::withoutGlobalScopes()
            ->whereIn('id', $accessible->pluck('company_id'))
            ->pluck('name', 'id');
        $current = $accessible->first(
            fn (Employee $employee) => (int) $employee->id === (int) session(PortalIdentity::SESSION_EMPLOYEE, 0)
        );

        $companies = $accessible
            ->map(function (Employee $employee) use ($names) {
                $name = $names[$employee->company_id] ?? null;

                return [
                    'id' => (int) $employee->company_id,
                    'name' => is_string($name) && $name !== '' ? $name : 'Empresa',
                ];
            })
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        return view('portal.company', [
            'companies' => $companies,
            'currentCompanyId' => $current instanceof Employee ? (int) $current->company_id : null,
        ]);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'company_id' => 'required|integer|min:1',
        ]);

        $match = $this->identity->accessible($user)->first(
            fn (Employee $employee) => (int) $employee->company_id === (int) $data['company_id']
        );
        if (! $match instanceof Employee) {
            throw ValidationException::withMessages([
                'company_id' => 'Esa empresa no está disponible.',
            ]);
        }

        $this->identity->remember($user, $match);

        return redirect()->intended(route('portal.home'));
    }

    private function deny(Request $request)
    {
        $user = $request->user();
        $message = $this->identity->unavailableMessage($user);
        if ($user->isPortalEmployee()) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()
                ->route('portal.login')
                ->withErrors(['username' => $message]);
        }

        abort(403, 'Esta cuenta no tiene una ficha vinculada en el portal.');
    }
}
