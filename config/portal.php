<?php

return [
    /*
    | La recuperación reutiliza la caducidad del broker de contraseñas (minutos).
    | La invitación dura más porque la empleada puede abrir el correo más tarde.
    */
    'recovery_expire_minutes' => 60,
    'invitation_expire_minutes' => 72 * 60,
];
