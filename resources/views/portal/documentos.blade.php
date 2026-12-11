@extends('portal.layout')

@section('title', 'Mis documentos · Fintrax Workforce')

@section('content')
<div class="profile">
    <a class="back" href="{{ route('portal.perfil') }}">Mi perfil</a>
    <h1>Mis documentos</h1>

    <section class="block" aria-labelledby="payrolls-heading">
        <h2 id="payrolls-heading">Nóminas</h2>
        @forelse($payrollYears as $year)
            <h3 class="doc-year">{{ $year['label'] }}</h3>
            <ul class="doc-list">
                @foreach($year['items'] as $payroll)
                    <li>
                        <p class="doc-name">{{ $payroll['name'] }}</p>
                        <p class="doc-meta">{{ $payroll['period'] }}</p>
                        <div class="doc-actions">
                            <a href="{{ route('portal.perfil.nominas.ver', $payroll['id']) }}" target="_blank" rel="noopener">Ver</a>
                            <a href="{{ route('portal.perfil.nominas.descargar', $payroll['id']) }}">Descargar</a>
                        </div>
                    </li>
                @endforeach
            </ul>
        @empty
            <p class="doc-empty">Todavía no hay nóminas disponibles.</p>
        @endforelse
    </section>

    <section class="block" aria-labelledby="documents-heading">
        <h2 id="documents-heading">Documentos personales</h2>
        @if($documents === [])
            <p class="doc-empty">Todavía no hay documentos personales disponibles.</p>
        @else
            <ul class="doc-list">
                @foreach($documents as $document)
                    <li>
                        <p class="doc-name">{{ $document['title'] }}</p>
                        <p class="doc-meta">{{ collect([$document['type'], $document['date']])->filter()->implode(' · ') }}</p>
                        <div class="doc-actions">
                            <a href="{{ route('portal.perfil.documentos.ver', $document['id']) }}" target="_blank" rel="noopener">Ver</a>
                            <a href="{{ route('portal.perfil.documentos.descargar', $document['id']) }}">Descargar</a>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
</div>
@endsection
