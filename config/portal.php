<?php

return [
    /*
    | La recuperación reutiliza la caducidad del broker de contraseñas (minutos).
    | La invitación dura más porque la empleada puede abrir el correo más tarde.
    */
    'recovery_expire_minutes' => 60,
    'invitation_expire_minutes' => 72 * 60,

    /*
    | Intentos fallidos al escribir la contraseña actual.
    | Un acierto reinicia el contador. No cuenta una contraseña nueva mal formada.
    */
    'password_attempt_limit' => 5,
    'password_attempt_decay_seconds' => 900,

    /*
    | El portal móvil recuerda el dispositivo 30 días desde la última visita.
    | La sesión corta del backoffice no cambia. Cada uso del portal renueva el plazo.
    */
    'device_session_minutes' => 30 * 24 * 60,
];
