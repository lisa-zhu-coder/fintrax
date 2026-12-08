# Primera cuenta de Fintrax

No hay una cuenta privilegiada por defecto y el seeder no crea ni modifica usuarios.

La primera cuenta se crea a mano, con un usuario y una contraseña elegidos, y solo si la tabla de usuarios está vacía:

```bash
php artisan user:create-admin USUARIO --password='una contraseña de al menos 8 caracteres' --name='Nombre visible' --super
```

El comando se detiene si el usuario ya existe, si la contraseña tiene menos de 8 caracteres o si ya hay usuarios y se pide `--super`. No muestra la contraseña otra vez y no reescribe una cuenta existente.

Sin `--super` crea un administrador, nunca el primero de una base que ya tiene gente:

```bash
php artisan user:create-admin USUARIO --password='una contraseña de al menos 8 caracteres' --name='Nombre visible'
```

Hace falta que el rol `super_admin` o `admin` ya exista. `php artisan db:seed` prepara roles y datos de ejemplo, no cuentas.

No uses este documento para conectar con producción. La base de producción se configura en el panel del alojamiento, no en el repositorio.
