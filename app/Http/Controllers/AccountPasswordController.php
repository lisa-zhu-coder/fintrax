<?php

namespace App\Http\Controllers;

use App\Portal\PortalAccessService;
use Illuminate\Http\Request;

class AccountPasswordController extends Controller
{
    public function __construct(private PortalAccessService $access) {}

    public function edit()
    {
        return view('account.password');
    }

    public function update(Request $request)
    {
        $data = $request->validate(
            PortalAccessService::passwordChangeRules(),
            PortalAccessService::passwordChangeMessages(),
        );

        $this->access->changePassword($request->user(), $data['current_password'], $data['password']);
        $request->session()->regenerate();
        \App\Http\Middleware\AuthenticatePasswordSession::storeCurrent($request);

        return redirect()
            ->route('account.password.edit')
            ->with('success', PortalAccessService::PASSWORD_UPDATED);
    }
}
