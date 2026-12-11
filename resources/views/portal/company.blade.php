@extends('portal.guest')

@section('title', 'Elegir empresa · Fintrax Workforce')

@section('content')
    <p class="mb-4 text-center text-sm text-slate-600 dark:text-slate-300">Elige la empresa que quieres consultar.</p>

    @if($errors->any())
        <div class="mb-4 rounded-xl bg-rose-50 p-3 text-sm text-rose-800 ring-1 ring-rose-100 dark:bg-rose-900/30 dark:text-rose-200 dark:ring-rose-800/50">
            {{ $errors->first() }}
        </div>
    @endif

    <div class="space-y-3">
        @foreach($companies as $company)
            <form method="POST" action="{{ route('portal.company.store') }}">
                @csrf
                <input type="hidden" name="company_id" value="{{ $company['id'] }}">
                <button type="submit" class="w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-left text-sm font-semibold text-slate-900 shadow-sm hover:border-[#25AD9F] hover:bg-slate-50 focus:outline-none focus:ring-4 focus:ring-brand-200 dark:border-slate-600 dark:bg-slate-700 dark:text-slate-100 dark:hover:bg-slate-600">
                    <span class="block">{{ $company['name'] }}</span>
                    @if($currentCompanyId === $company['id'])
                        <span class="mt-0.5 block text-xs font-medium text-[#25AD9F]">Empresa actual</span>
                    @endif
                </button>
            </form>
        @endforeach
    </div>

    <div class="mt-6 space-y-3">
        @if($currentCompanyId)
            <a href="{{ route('portal.home') }}" class="block text-center text-sm font-semibold text-[#224D5F] hover:text-[#25AD9F] dark:text-slate-200">Volver</a>
        @endif
        <form method="POST" action="{{ route('portal.logout') }}">
            @csrf
            <button type="submit" class="w-full rounded-xl px-4 py-2 text-sm font-semibold text-slate-600 hover:text-slate-900 dark:text-slate-300 dark:hover:text-white">
                Cerrar sesión
            </button>
        </form>
    </div>
@endsection
