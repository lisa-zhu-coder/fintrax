@extends('layouts.app')

@section('title', 'Aprobar solicitud')

@section('content')
<div class="mx-auto max-w-2xl space-y-6">
    <a href="{{ route('employees.changes.show', $change) }}" class="text-sm font-semibold text-brand-700">Volver</a>
    <section class="rounded-2xl bg-white p-4 shadow-soft ring-1 ring-slate-100">
        <h1 class="text-lg font-semibold">Aprobar solicitud</h1>
        <p class="mt-3 text-sm text-slate-600">Vas a aplicar el cambio de {{ $label }} en la ficha de {{ $employee }}. Esta acción usa el dato ya revisado y no se puede deshacer desde aquí.</p>
        <form method="POST" action="{{ route('employees.changes.approve', $change) }}" class="mt-6">
            @csrf
            <button type="submit" class="rounded-xl bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">Confirmar aprobación</button>
        </form>
    </section>
</div>
@endsection
