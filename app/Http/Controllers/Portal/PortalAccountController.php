<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\PortalAccessToken;
use App\Portal\PortalAccessService;
use App\Portal\PortalCompanyChoiceRequired;
use App\Portal\PortalIdentity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class PortalAccountController extends Controller
{
    public function __construct(
        private PortalAccessService $access,
        private PortalIdentity $identity,
    ) {}

    public function showInvitation(string $token)
    {
        return view('portal.invitation', [
            'token' => $token,
            'purpose' => 'invite',
        ]);
    }

    public function acceptInvitation(Request $request, string $token)
    {
        $data = $request->validate([
            'password' => PortalAccessService::passwordRules(),
        ]);

        $user = $this->access->acceptLink($token, PortalAccessToken::PURPOSE_INVITE, $data['password']);

        return view('portal.activated', [
            'username' => $user->username,
            'loginUrl' => route('portal.login'),
        ]);
    }

    public function recoveryForm()
    {
        return view('portal.recovery-request');
    }

    public function sendRecovery(Request $request)
    {
        $data = $request->validate([
            'email' => 'required|string|max:255',
        ]);

        try {
            $this->access->sendRecovery($data['email']);
        } catch (\Throwable $e) {
            return back()->withErrors([
                'email' => 'No se ha podido completar la solicitud. Inténtalo de nuevo.',
            ]);
        }

        return back()->with('status', 'Si el correo pertenece a una cuenta vinculada, enviaremos un enlace para elegir una contraseña nueva.');
    }

    public function showRecovery(string $token)
    {
        return view('portal.invitation', [
            'token' => $token,
            'purpose' => 'recovery',
        ]);
    }

    public function acceptRecovery(Request $request, string $token)
    {
        $data = $request->validate([
            'password' => PortalAccessService::passwordRules(),
        ]);

        $user = $this->access->acceptLink($token, PortalAccessToken::PURPOSE_RECOVERY, $data['password']);

        return $this->loginAccepted($request, $user);
    }

    public function editPassword(Request $request)
    {
        return view('portal.password', [
            'forced' => (bool) $request->user()->must_change_password,
        ]);
    }

    public function updatePassword(Request $request)
    {
        $forced = (bool) $request->user()->must_change_password;
        $data = $request->validate(
            PortalAccessService::passwordChangeRules(),
            PortalAccessService::passwordChangeMessages(),
        );

        $this->access->changePassword($request->user(), $data['current_password'], $data['password']);
        $request->session()->regenerate();
        \App\Http\Middleware\AuthenticatePasswordSession::storeCurrent($request);

        $target = $forced ? route('portal.home') : route('portal.password.edit');

        return redirect()->to($target)->with('status', PortalAccessService::PASSWORD_UPDATED);
    }

    private function loginAccepted(Request $request, $user)
    {
        Auth::login($user, false);
        $request->session()->regenerate();
        \App\Http\Middleware\AuthenticatePasswordSession::storeCurrent($request);
        try {
            $employee = $this->identity->resolve($user);
        } catch (PortalCompanyChoiceRequired) {
            return redirect()->route('portal.company');
        }
        $this->identity->remember($user, $employee);

        return redirect()->route('portal.home');
    }
}
