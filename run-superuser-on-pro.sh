#!/usr/bin/env bash
# Neutralizado. Antes cargaba un entorno de producción y ejecutaba un seeder.
# No lee archivos, no abre conexiones y no crea ni modifica cuentas.

echo "Este script ya no se ejecuta."
echo "No lee credenciales, no conecta con producción y no lanza seeders."
echo "La primera cuenta se crea con un usuario y una contraseña elegidos:"
echo "  php artisan user:create-admin USUARIO --password=... --super"
echo "Solo funciona si la tabla de usuarios está vacía y no modifica cuentas existentes."
exit 1
