@extends('portal.layout')

@section('title', 'Mis horas · Fintrax Workforce')

@section('content')
    <h1>Mis horas</h1>
    <p class="who">{{ $employee->full_name }}</p>
    <section class="empty">
        <strong>Fichajes y bolsa</strong>
        <p>Aquí verás tus jornadas, el estado de validación y tu saldo. Esta primera entrega todavía no consulta esos datos.</p>
    </section>
@endsection
