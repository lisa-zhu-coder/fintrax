<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\AiConnection;
use App\Services\Ai\AiProviderProbe;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AiConnectionSettingsController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            if (! $request->user()?->isSuperAdmin()) {
                abort(403, 'No autorizado. Solo el superadministrador puede configurar la conexión de IA.');
            }

            return $next($request);
        });
    }

    public function edit(): View|RedirectResponse
    {
        $companyId = session('company_id');
        if (! $companyId) {
            return redirect()->route('company.select')
                ->with('warning', 'Selecciona una empresa para configurar la conexión de IA.');
        }

        $connection = AiConnection::query()->where('company_id', $companyId)->first();
        $maskedKey = $connection?->maskedKey();
        $connected = $connection !== null && $connection->is_enabled && $maskedKey !== null;
        $providerKey = $connection->provider ?? null;
        $modelKey = $connection->model ?? null;

        return view('settings.ai.connection', [
            'connection' => $connection,
            'maskedKey' => $maskedKey,
            'connected' => $connected,
            'providerLabel' => config('ai.providers.'.$providerKey.'.label'),
            'modelLabel' => config('ai.providers.'.$providerKey.'.models.'.$modelKey),
            'providers' => config('ai.providers'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $companyId = session('company_id');
        if (! $companyId) {
            return redirect()->route('company.select')
                ->with('warning', 'Selecciona una empresa para configurar la conexión de IA.');
        }

        $providers = config('ai.providers');
        $connection = AiConnection::query()->where('company_id', $companyId)->first();

        $validated = $request->validate([
            'provider' => ['required', Rule::in(array_keys($providers))],
            'model' => ['required', 'string', 'max:100'],
            'api_key' => ['nullable', 'string', 'max:400'],
        ], [
            'provider.required' => 'Elige un proveedor.',
            'model.required' => 'Elige un modelo.',
        ]);

        $models = $providers[$validated['provider']]['models'] ?? [];
        if (! array_key_exists($validated['model'], $models)) {
            return back()->withInput()->withErrors([
                'model' => 'Ese modelo no pertenece al proveedor elegido.',
            ]);
        }

        $apiKey = trim((string) ($validated['api_key'] ?? ''));
        $hasStoredKey = false;
        if ($connection !== null) {
            try {
                $hasStoredKey = is_string($connection->api_key) && $connection->api_key !== '';
            } catch (\Throwable) {
                $hasStoredKey = false;
            }
        }

        if ($apiKey === '' && ! $hasStoredKey) {
            return back()->withInput()->withErrors([
                'api_key' => 'Escribe la clave API.',
            ]);
        }

        $attributes = [
            'company_id' => $companyId,
            'provider' => $validated['provider'],
            'model' => $validated['model'],
            'is_enabled' => false,
        ];
        if ($apiKey !== '') {
            $attributes['api_key'] = $apiKey;
        }

        if ($connection === null) {
            $connection = AiConnection::create($attributes);
        } else {
            $connection->update($attributes);
            $connection->refresh();
        }

        try {
            $apiKey = $connection->api_key;
        } catch (\Throwable) {
            return redirect()
                ->route('settings.ai-connection.edit')
                ->with('warning', 'La clave se ha guardado, pero no se ha podido leer para comprobar la conexión.');
        }

        $check = app(AiProviderProbe::class)->authenticate(
            (string) $connection->provider,
            (string) $connection->model,
            is_string($apiKey) ? $apiKey : ''
        );

        $connection->update(['is_enabled' => $check['established']]);

        return redirect()
            ->route('settings.ai-connection.edit')
            ->with($check['established'] ? 'success' : 'warning', $check['detail']);
    }

    public function destroy(): RedirectResponse
    {
        $companyId = session('company_id');
        if (! $companyId) {
            return redirect()->route('company.select')
                ->with('warning', 'Selecciona una empresa para configurar la conexión de IA.');
        }

        $connection = AiConnection::query()->where('company_id', $companyId)->first();
        if ($connection !== null) {
            $connection->update([
                'api_key' => null,
                'is_enabled' => false,
            ]);
        }

        return redirect()
            ->route('settings.ai-connection.edit')
            ->with('success', 'Conexión desconectada. Ya puedes elegir otro proveedor, otro modelo y una clave nueva.');
    }
}
