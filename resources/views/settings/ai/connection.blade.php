@extends('layouts.app')

@section('title', 'Conexión IA')

@section('content')
@php
    $selectedProvider = old('provider', $connection->provider ?? 'openai');
    if (! isset($providers[$selectedProvider])) {
        $selectedProvider = 'openai';
    }
    $providerConfig = $providers[$selectedProvider];
    $selectedModel = old('model', $connection->model ?? $providerConfig['default_model']);
@endphp
<div class="space-y-6">
    <header class="rounded-2xl bg-white p-4 shadow-soft ring-1 ring-slate-100">
        @include('partials.settings-section-tabs', ['group' => 'ai'])
        <div>
            <h1 class="text-lg font-semibold">Conexión IA</h1>
            <p class="text-sm text-slate-500">{{ $connected ? 'Esta empresa ya tiene una inteligencia artificial conectada.' : 'Elige el proveedor y el modelo que leen las facturas al subirlas. La clave queda cifrada y solo se usa para la empresa en la que estás ahora.' }}</p>
        </div>
    </header>

    @if($errors->any())
        <div class="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-700">
            <ul class="list-disc list-inside space-y-1">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="rounded-2xl bg-white p-6 shadow-soft ring-1 ring-slate-100">
        @if($connected)
            <div class="flex flex-col gap-6 sm:flex-row sm:items-start sm:justify-between">
                <div class="space-y-4">
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-semibold text-emerald-800 ring-1 ring-emerald-200">
                        <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                        Conectado
                    </span>
                    <dl class="grid grid-cols-1 gap-3 text-sm sm:grid-cols-2">
                        <div>
                            <dt class="text-xs font-semibold text-slate-500">Proveedor</dt>
                            <dd class="mt-1 font-semibold text-slate-900">{{ $providerLabel }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs font-semibold text-slate-500">Modelo</dt>
                            <dd class="mt-1 font-semibold text-slate-900">{{ $modelLabel }}</dd>
                        </div>
                    </dl>
                    <p class="text-sm text-slate-500">Las facturas de esta empresa se leen con este modelo. Para cambiar de proveedor o de clave, desconecta primero.</p>
                </div>
                <form method="POST" action="{{ route('settings.ai-connection.destroy') }}" onsubmit="return confirm('Se desconectará la IA y podrás elegir otro proveedor.');">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="rounded-xl border border-rose-200 bg-white px-4 py-2 text-sm font-semibold text-rose-700 hover:bg-rose-50">
                        Desconectar
                    </button>
                </form>
            </div>
        @else
        <form method="POST" action="{{ route('settings.ai-connection.update') }}" class="space-y-5" autocomplete="off">
            @csrf
            @method('PUT')

            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <label class="block">
                    <span class="text-xs font-semibold text-slate-700">Proveedor</span>
                    <select name="provider" id="ai_provider" class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm outline-none ring-brand-200 focus:ring-4">
                        @foreach($providers as $key => $provider)
                            <option value="{{ $key }}" @selected($selectedProvider === $key)>{{ $provider['label'] }}</option>
                        @endforeach
                    </select>
                </label>

                <label class="block">
                    <span class="text-xs font-semibold text-slate-700">Modelo</span>
                    <select name="model" id="ai_model" class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm outline-none ring-brand-200 focus:ring-4">
                        @foreach($providerConfig['models'] as $id => $label)
                            <option value="{{ $id }}" @selected($selectedModel === $id)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
            </div>

            <label class="block">
                <span class="text-xs font-semibold text-slate-700">Clave API</span>
                <input type="text" name="api_key" value="{{ old('api_key') }}" autocomplete="off" spellcheck="false"
                    placeholder="{{ $maskedKey ? 'Deja el campo vacío para mantener la clave actual' : 'Pega la clave API' }}"
                    class="mt-1 w-full rounded-xl border {{ $errors->has('api_key') ? 'border-rose-400' : 'border-slate-200' }} bg-white px-3 py-2 font-mono text-sm outline-none ring-brand-200 focus:ring-4"/>
                @if($maskedKey)
                    <p class="mt-1 text-xs text-slate-500">La ves mientras la pegas. Clave guardada: {{ $maskedKey }}</p>
                @else
                    <p class="mt-1 text-xs text-slate-500">La ves mientras la pegas. Después de guardar solo se muestran los últimos cuatro caracteres.</p>
                @endif
            </label>

            <div class="flex items-center justify-end gap-2 border-t border-slate-200 pt-4">
                <button type="submit" class="rounded-xl bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">
                    Conectar
                </button>
            </div>
        </form>
        @endif
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const catalog = @json(collect($providers)->map(fn ($provider) => [
        'default_model' => $provider['default_model'],
        'models' => $provider['models'],
    ]));
    const providerSelect = document.getElementById('ai_provider');
    const modelSelect = document.getElementById('ai_model');
    if (!providerSelect || !modelSelect) {
        return;
    }

    providerSelect.addEventListener('change', function () {
        const provider = catalog[providerSelect.value];
        if (!provider) {
            return;
        }
        modelSelect.replaceChildren();
        Object.entries(provider.models).forEach(function (entry) {
            const id = entry[0];
            const label = entry[1];
            modelSelect.add(new Option(label, id, false, id === provider.default_model));
        });
    });
});
</script>
@endsection
