<?php

/*
| Claves propias de las solicitudes de ficha, distintas de APP_KEY y del PIN.
| En local se generan y se guardan solo en .env.
| En Laravel Cloud se definen como variables de entorno del proyecto.
| No uses estas claves de desarrollo como claves de producción.
| Rotación: docs/workforce/solicitudes-ficha.md
|
| El permiso bancario nuevo no cierra todavía el IBAN del formulario de empleados.
| Ese cierre es la Fase 4.3.5. Hasta entonces no se debe tratar este módulo
| como la única protección del IBAN en datos reales.
*/

return [
    'version' => (int) env('EMPLOYEE_CHANGE_KEY_VERSION', 1),
    'cipher_key' => env('EMPLOYEE_CHANGE_CIPHER_KEY'),
    'lookup_key' => env('EMPLOYEE_CHANGE_LOOKUP_KEY'),
    'previous_version' => env('EMPLOYEE_CHANGE_KEY_VERSION_PREVIOUS'),
    'previous_cipher_key' => env('EMPLOYEE_CHANGE_CIPHER_KEY_PREVIOUS'),
    'previous_lookup_key' => env('EMPLOYEE_CHANGE_LOOKUP_KEY_PREVIOUS'),
];
