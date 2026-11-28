<?php

namespace App\Http\Controllers;

use App\Models\Role;
use App\Models\User;
use App\Portal\PortalIdentity;
use App\Portal\PortalIdentityException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function showRegisterForm()
    {
        if (Auth::check()) {
            return redirect()->route('dashboard');
        }

        return view('auth.register');
    }

    public function register(Request $request)
    {
        $validated = $request->validate([
            'username' => 'required|string|max:255|unique:users',
            'name' => 'required|string|max:255',
            'email' => 'nullable|email|max:255',
            'password' => 'required|string|min:6|confirmed',
        ], [
            'username.unique' => 'Ese nombre de usuario ya está en uso.',
            'password.confirmed' => 'Las contraseñas no coinciden.',
        ]);

        $isFirstUser = User::count() === 0;
        $roleKey = $isFirstUser ? 'super_admin' : 'viewer';
        $role = $this->ensureRoleExists($roleKey);

        if (! $role) {
            return redirect()->back()
                ->withInput()
                ->withErrors(['error' => 'No se pudo completar el registro. Contacta con el administrador.']);
        }

        try {
            User::create([
                'username' => $validated['username'],
                'name' => $validated['name'],
                'email' => $validated['email'] ?? null,
                'password' => $validated['password'], // el modelo User tiene cast 'hashed'
                'role_id' => $role->id,
                'company_id' => null,
                'store_id' => null,
            ]);
        } catch (\Throwable $e) {
            return redirect()->back()
                ->withInput()
                ->withErrors(['error' => 'No se pudo crear la cuenta. '.($e->getMessage())]);
        }

        $message = $isFirstUser
            ? 'Cuenta de superadministrador creada. Ya puedes iniciar sesión.'
            : 'Cuenta creada correctamente. Un administrador asignará tu empresa y tienda para activar el acceso.';

        return redirect()->route('login')->with('success', $message);
    }

    /**
     * Asegura que el rol exista en la BD; si no, lo crea (sin depender de Artisan en web).
     */
    private function ensureRoleExists(string $key): ?Role
    {
        $role = Role::where('key', $key)->first();
        if ($role) {
            return $role;
        }

        $rolesDefinition = [
            'super_admin' => [
                'name' => 'Super Administrador',
                'description' => 'Acceso total a todas las empresas.',
                'level' => 0,
                'permissions' => [
                    'view' => true, 'create' => true, 'edit' => true, 'delete' => true,
                    'export' => true, 'settings' => true, 'manageUsers' => true, 'manageCompanies' => true,
                    'createTypes' => ['daily_close' => true, 'expense' => true, 'income' => true, 'expense_refund' => true],
                ],
            ],
            'viewer' => [
                'name' => 'Visualizador',
                'description' => 'Solo visualizar datos.',
                'level' => 4,
                'permissions' => [
                    'view' => true, 'create' => false, 'edit' => false, 'delete' => false,
                    'export' => false, 'settings' => false, 'manageUsers' => false,
                    'createTypes' => ['daily_close' => false, 'expense' => false, 'income' => false, 'expense_refund' => false],
                ],
            ],
        ];

        $data = $rolesDefinition[$key] ?? null;
        if (! $data) {
            return null;
        }

        try {
            return Role::create([
                'key' => $key,
                'name' => $data['name'],
                'description' => $data['description'],
                'level' => $data['level'],
                'permissions' => $data['permissions'],
            ]);
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function showLoginForm()
    {
        if (Auth::check()) {
            $user = Auth::user();

            // Si es super_admin sin empresa seleccionada, ir a selección
            if ($user->isPortalEmployee()) {
                return redirect()->route($user->must_change_password ? 'portal.password.edit' : 'portal.home');
            }

            if ($user->isSuperAdmin() && ! session()->has('company_id')) {
                return redirect()->route('company.select');
            }

            return redirect()->route('dashboard');
        }

        return view('auth.login');
    }

    public function login(Request $request)
    {
        $request->validate([
            'username' => 'required|string',
            'password' => 'required|string',
        ]);

        // Si el usuario es 'admin' y no existe, crearlo automáticamente
        if ($request->username === 'admin' && $request->password === 'admin123') {
            $user = User::where('username', 'admin')->first();

            if (! $user) {
                // Buscar o crear el rol admin
                $adminRole = \App\Models\Role::where('key', 'admin')->first();

                if (! $adminRole) {
                    // Si no existe el rol, crear roles básicos
                    $adminRole = \App\Models\Role::create([
                        'key' => 'admin',
                        'name' => 'Administrador',
                        'description' => 'Acceso completo a todas las funciones.',
                        'level' => 1,
                        'permissions' => [
                            'view' => true,
                            'create' => true,
                            'createTypes' => [
                                'daily_close' => true,
                                'expense' => true,
                                'income' => true,
                                'expense_refund' => true,
                            ],
                            'edit' => true,
                            'delete' => true,
                            'export' => true,
                            'settings' => true,
                            'manageUsers' => true,
                        ],
                    ]);
                }

                // Crear el usuario admin
                $user = User::create([
                    'username' => 'admin',
                    'name' => 'Administrador',
                    'email' => 'admin@miramira.com',
                    'password' => 'admin123',
                    'role_id' => $adminRole->id,
                    'store_id' => null,
                ]);
            }
        } else {
            $user = User::where('username', $request->username)->first();
        }

        if (! $user) {
            throw ValidationException::withMessages([
                'username' => ['Las credenciales proporcionadas son incorrectas.'],
            ]);
        }

        // Obtener el password hash directamente de la base de datos
        $passwordHash = $user->getOriginal('password') ?? $user->password;

        if (! Hash::check($request->password, $passwordHash)) {
            throw ValidationException::withMessages([
                'username' => ['Las credenciales proporcionadas son incorrectas.'],
            ]);
        }

        if (! $user->isActiveAccount()) {
            throw ValidationException::withMessages([
                'username' => ['Esta cuenta está desactivada. Contacta con un administrador.'],
            ]);
        }

        Auth::login($user, $request->boolean('remember'));

        if ($user->isPortalEmployee()) {
            try {
                $employee = app(PortalIdentity::class)->resolve($user);
            } catch (PortalIdentityException $e) {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                throw ValidationException::withMessages([
                    'username' => [$e->getMessage()],
                ]);
            }

            session(['company_id' => (int) $employee->company_id]);

            return redirect()->to($user->must_change_password
                ? route('portal.password.edit')
                : route('portal.home'));
        }

        // Si es super_admin, redirigir a selección de empresa
        if ($user->isSuperAdmin()) {
            return redirect()->route('company.select');
        }

        // Para usuarios normales, establecer company_id en sesión
        if ($user->company_id) {
            session(['company_id' => $user->company_id]);
        }

        // Redirigir según permisos: si no tiene acceso al dashboard, ir a cierres de caja
        if ($user->hasPermission('dashboard.main.view')) {
            return redirect()->intended(route('dashboard'));
        } else {
            return redirect()->intended(route('financial.daily-closes'));
        }
    }

    public function logout(Request $request)
    {
        $toPortal = $request->user()?->isPortalEmployee() === true;
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route($toPortal ? 'portal.login' : 'login');
    }
}
