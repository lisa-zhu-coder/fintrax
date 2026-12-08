@extends('portal.layout')

@section('title', $label.' · Fintrax Workforce')

@section('content')
<div class="profile">
    <a class="back" href="{{ $back }}">Volver</a>
    <h1>{{ $label }}</h1>
    @if($errors->any())
        <p class="alert">{{ $errors->first() }}</p>
    @endif
    <section class="block request-form">
        <p class="pin-kicker">Valor actual</p>
        <p class="request-current">{{ $current }}</p>
        <form method="POST" action="{{ route('portal.changes.review') }}">
            @csrf
            <input type="hidden" name="field" value="{{ $field }}">
            @if($field === 'address')
                <label for="street">Calle</label>
                <input id="street" name="street" type="text" maxlength="255" autocomplete="street-address" value="{{ is_array($old) ? ($old['street'] ?? '') : '' }}">
                <label for="postal_code">Código postal</label>
                <input id="postal_code" name="postal_code" type="text" maxlength="10" inputmode="numeric" autocomplete="postal-code" value="{{ is_array($old) ? ($old['postal_code'] ?? '') : '' }}">
                <label for="city">Ciudad</label>
                <input id="city" name="city" type="text" maxlength="255" autocomplete="address-level2" value="{{ is_array($old) ? ($old['city'] ?? '') : '' }}">
            @else
                <label for="value">Nuevo valor</label>
                <input id="value" name="value" type="{{ $inputType }}" maxlength="255" value="{{ is_string($old) ? $old : '' }}" @if($inputType === 'email') autocomplete="email" inputmode="email" @endif @if($field === 'phone') inputmode="tel" autocomplete="tel" @endif @if($field === 'iban') autocapitalize="characters" spellcheck="false" autocomplete="off" @endif @if($field === 'birth_date') max="{{ now('Europe/Madrid')->toDateString() }}" @endif>
            @endif
            <button class="btn" type="submit">Revisar solicitud</button>
        </form>
    </section>
</div>
@endsection
