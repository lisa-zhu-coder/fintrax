#!/bin/bash
# La instalación inicial ya no usa una contraseña fija.
# En una base sin usuarios, y con los roles creados:
#   php artisan user:create-admin USUARIO --password='una contraseña elegida' --super
# Si el usuario ya existe, el comando se detiene y no modifica la cuenta.

echo "Este script ya no crea una cuenta ni muestra una contraseña."
echo "Usa php artisan user:create-admin con un usuario y una contraseña elegidos."
exit 1
