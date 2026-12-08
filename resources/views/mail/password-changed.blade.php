<!doctype html>
<html lang="es">
<body style="font-family: Georgia, serif; color: #224D5F; line-height: 1.5;">
    <p>Hola {{ $accountName }},</p>
    <p>La contraseña de la cuenta <strong>{{ $username }}</strong> se ha modificado.</p>
    <p>Es la misma para Fintrax Web y para Workforce Móvil.</p>
    <p>Si no has hecho este cambio, pide ayuda desde <a href="{{ $recoveryUrl }}">la recuperación de acceso</a> o avisa a quien administra tu empresa.</p>
    <p>Este mensaje no incluye la contraseña nueva.</p>
</body>
</html>
