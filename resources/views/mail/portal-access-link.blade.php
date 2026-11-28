<!doctype html>
<html lang="es">
<body style="font-family: Georgia, serif; color: #224D5F; line-height: 1.5;">
    <p>Hola {{ $employeeName }},</p>
    @if($purpose === 'recovery')
        <p>Has pedido un enlace para elegir una contraseña nueva en Fintrax Workforce.</p>
    @else
        <p>Tu empresa ha activado tu acceso personal a Fintrax Workforce.</p>
    @endif
    <p>Usuario: <strong>{{ $username }}</strong></p>
    <p><a href="{{ $url }}">Elegir contraseña</a></p>
    <p>El enlace caduca el {{ $expiresAtLabel }} y solo puede usarse una vez. El PIN del terminal de fichaje no es tu contraseña.</p>
    <p>Si no esperabas este mensaje, puedes ignorarlo.</p>
</body>
</html>
