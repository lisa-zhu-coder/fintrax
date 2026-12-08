@extends('portal.layout')

@section('title', 'Revisar solicitud · Fintrax Workforce')

@section('content')
<div class="profile">
    <a class="back" href="{{ route('portal.changes.create', $field) }}">Volver a editar</a>
    <h1>Revisar solicitud</h1>
    <section class="block review-card">
        <h2>{{ $label }}</h2>
        <dl>
            <div>
                <dt>Valor actual</dt>
                <dd>{{ $current }}</dd>
            </div>
            <div>
                <dt>Nuevo valor</dt>
                <dd>{{ $proposed }}</dd>
            </div>
        </dl>
        <p class="review-note">El cambio se aplicará cuando una persona autorizada lo apruebe.</p>
        <form method="POST" action="{{ route('portal.changes.store') }}">
            @csrf
            <button class="btn" type="submit">Enviar solicitud</button>
        </form>
    </section>
</div>
@endsection
