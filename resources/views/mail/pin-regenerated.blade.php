<!DOCTYPE html>
<html lang="es">
<body>
    <p>Hola {{ $accountName }},</p>
    <p>Tu PIN de fichaje ha cambiado. El anterior ya no vale en el terminal.</p>
    <p>Puedes consultarlo en Workforce Móvil, en Mi perfil → Seguridad y acceso:</p>
    <p><a href="{{ $portalUrl }}">{{ $portalUrl }}</a></p>
    <p>Este mensaje no incluye el PIN.</p>
</body>
</html>
