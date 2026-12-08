# PIN de fichaje cifrado

El PIN de fichaje es un número de cuatro dígitos, el mismo en todos los establecimientos del empleado y distinto del de cualquier otro empleado activo de cada uno de esos establecimientos. El terminal sigue comprobando el hash bcrypt. La consulta desde Workforce Móvil descifra una copia. La unicidad usa una huella HMAC y, mientras queden PIN antiguos sin huella, una comparación bcrypt dentro del mismo bloqueo.

## Claves

Hay dos claves de 32 bytes, independientes de `APP_KEY`:

- `PIN_CIPHER_KEY` cifra y descifra con AES-256-GCM.
- `PIN_LOOKUP_KEY` solo calcula la huella HMAC-SHA256.
- `PIN_KEY_VERSION` numera la pareja vigente.

Formato: `base64:` seguido de 32 bytes aleatorios en base64. Se generan así:

```bash
php -r "echo 'base64:'.base64_encode(random_bytes(32)), PHP_EOL;"
```

En desarrollo se escriben en `.env`, que no se versiona. En Laravel Cloud se definen como variables de entorno del entorno de producción, con otros valores. Una clave usada en local no sirve como clave definitiva de producción.

Si falta o no mide 32 bytes alguna de las dos claves vigentes, no se generan ni se regeneran PIN. Los PIN ya guardados siguen validándose por bcrypt.

## Qué no se puede recuperar

Si se pierde la clave de cifrado de una versión y no queda copia en `PIN_CIPHER_KEY_PREVIOUS`, los PIN cifrados con esa versión no se pueden mostrar. No hay un procedimiento para calcularlos a partir del hash. El fichaje continúa. Para volver a tener un PIN consultable hay que regenerarlo: eso crea un PIN nuevo y el anterior deja de valer.

## Rotación

1. Copia la clave vigente a las variables anteriores y anota su versión:
   - `PIN_CIPHER_KEY_PREVIOUS`
   - `PIN_LOOKUP_KEY_PREVIOUS`
   - `PIN_KEY_VERSION_PREVIOUS`
2. Genera una pareja nueva, súbela a `PIN_CIPHER_KEY` y `PIN_LOOKUP_KEY`, e incrementa `PIN_KEY_VERSION`.
3. Ejecuta `php artisan workforce:rekey-pins`.

El comando descifra con la versión guardada en cada fila, vuelve a cifrar con la clave vigente y recalcula la huella. No imprime PIN. Las filas que no se pueden leer se cuentan y se dejan como están; el fichaje por hash sigue. Los PIN antiguos que nunca tuvieron copia cifrada no se tocan.

Hasta que el comando termina, la generación nueva sigue siendo segura: antes de guardar un PIN se compara con bcrypt contra todos los PIN activos del establecimiento, dentro del bloqueo de esas tiendas.

## Concurrencia

Toda escritura pasa por `PinService`. Las tiendas implicadas se bloquean en orden ascendente de id (`SELECT … FOR UPDATE` en MySQL). En SQLite ese bloqueo de fila no existe; la base serializa la escritura y el índice único `(store_id, pin_lookup)` impide dos PIN nuevos iguales. Los PIN heredados no tienen huella, así que no se copian a una tienda nueva: no se puede demostrar que sean únicos. Hace falta una regeneración confirmada, que crea un PIN nuevo conocido y lo comprueba contra los hash existentes.

## Asignación de establecimientos

Si el empleado ya tiene PIN y el cambio no puede dejar un PIN válido y único en la tienda nueva, la asignación no se guarda. El formulario explica que hay que confirmar la regeneración y no dice qué otra persona coincide. Con la confirmación, se genera un solo PIN para todas las tiendas resultantes y se avisa al empleado sin incluir el número. Si la operación falla, permanece el estado anterior.
