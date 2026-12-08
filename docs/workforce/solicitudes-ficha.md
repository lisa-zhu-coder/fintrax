# Solicitudes de cambio de ficha

Una empleada propone un dato. La ficha oficial no cambia hasta que otra persona, con el permiso concreto y el alcance que le corresponda, aprueba la solicitud. La revisión está en Fintrax Web, en Solicitudes de empleados, y en Workforce Móvil, en Mi perfil, para quien tiene ficha y el permiso concreto. Ambas pantallas usan el mismo servicio.

## Claves

Hay dos claves de 32 bytes, independientes de `APP_KEY` y de las claves del PIN:

- `EMPLOYEE_CHANGE_CIPHER_KEY` cifra la propuesta, el valor oficial de ese momento y el motivo de rechazo con AES-256-GCM. El valor anterior usa el tipo `baseline` y la propuesta el tipo `value`: no se pueden intercambiar.
- `EMPLOYEE_CHANGE_LOOKUP_KEY` solo calcula la huella HMAC del valor oficial en el momento de pedir el cambio. Esa huella sigue sirviendo para detectar conflictos y no sustituye al valor cifrado.
- `EMPLOYEE_CHANGE_KEY_VERSION` numera la pareja vigente.

```bash
php -r "echo 'base64:'.base64_encode(random_bytes(32)), PHP_EOL;"
```

En desarrollo se escriben en `.env`, que no se versiona. En Laravel Cloud se definen como variables del entorno, con otros valores. Una clave de desarrollo no sirve como clave de producción.

Si falta o no mide 32 bytes alguna de las dos claves vigentes, no se crea, aprueba, rechaza ni recifra ninguna solicitud. La ficha no se modifica.

`key_version` dice con qué clave está cifrada la propuesta. `baseline_key_version` dice con qué clave se calculó la huella del valor oficial. Al rotar se actualiza el cifrado, no esa huella: la comprobación de conflicto sigue usando la clave con la que se creó la solicitud.

## Rotación

1. Copia la pareja vigente a las variables anteriores y anota su versión:
   - `EMPLOYEE_CHANGE_CIPHER_KEY_PREVIOUS`
   - `EMPLOYEE_CHANGE_LOOKUP_KEY_PREVIOUS`
   - `EMPLOYEE_CHANGE_KEY_VERSION_PREVIOUS`
2. Genera una pareja nueva, súbela a las variables vigentes e incrementa `EMPLOYEE_CHANGE_KEY_VERSION`.
3. Ejecuta `php artisan employee-changes:rekey`.

El comando vuelve a cifrar propuestas, el valor anterior cuando existe y los motivos. No imprime valores. Las filas que no se pueden leer se cuentan y se dejan como están. La huella de referencia no se recalcula, así que las claves anteriores tienen que seguir disponibles mientras quede una solicitud cuya `baseline_key_version` apunte a ellas. Cuando ya no quede ninguna, se pueden retirar.

`baseline_encrypted` guarda el valor oficial cifrado en el momento de crear la solicitud. Si está vacío, el historial muestra «Valor anterior no disponible»: las solicitudes creadas antes de esa columna no se rellenan. Un dato que ya estaba vacío se guarda cifrado y se muestra como «Sin dato».

## Recuperación

Aprobar o rechazar necesita dos cosas: la clave de cifrado de `key_version`, para leer la propuesta, y la clave HMAC de `baseline_key_version`, para comprobar que la ficha no cambió. `employee-changes:rekey` solo vuelve a cifrar. No toca `baseline_hmac` ni `baseline_key_version`.

Antes de borrar las variables anteriores, comprueba que no queda ninguna fila con esa versión:

```sql
select key_version, count(*) from employee_change_requests group by key_version;
select baseline_key_version, count(*) from employee_change_requests where status = 'pending' group by baseline_key_version;
```

Si la clave de cifrado o la HMAC de una versión se pierde y no está guardada como anterior:

- Esas solicitudes no se pueden aprobar ni rechazar. La ficha no cambia.
- `employee-changes:rekey` las cuenta como ilegibles y las deja como están. No las borra ni las sustituye.
- Cancelar no descifra nada, así que la empleada puede cancelar y, cuando exista una clave vigente, enviar otra solicitud.
- No se recupera el texto de una propuesta cuya clave ya no existe. No hay una clave maestra en `APP_KEY` ni en las claves del PIN.

## Permisos

Las claves están en el catálogo de roles y no se conceden solas. Tampoco las enciende el permiso genérico de editar empleados ni el atajo de administración. Hay que marcarlas en la pantalla de roles.

- `hr.employee_changes_personal.review` y `.company`
- `hr.employee_changes_bank.review` y `.company`
- `hr.employee_changes_uniform.review` y `.company`
- `hr.employee_bank.view`, `.edit` y `.company` para la ficha, no para aprobar solicitudes

Sin la clave `.company`, el alcance son solo los establecimientos asignados a esa persona. Nadie aprueba su propia solicitud.

## IBAN en la ficha

La ficha de oficina ya no muestra ni guarda `employees.iban` con `hr.employees.edit`. La lectura exige `hr.employee_bank.view` y la escritura directa exige `hr.employee_bank.edit`. Ninguna incluye a la otra. El alcance es `hr.employee_bank.company` o los establecimientos asignados a esa persona. Administradores y superadministradores no reciben estas claves por su rol. La revisión de solicitudes (`hr.employee_changes_bank.review`) sigue en la bandeja y no autoriza a editar el IBAN.

Sin lectura, el IBAN no entra en el HTML. Con lectura se muestra enmascarado y se revela con una petición aparte. Dejar el campo vacío conserva el IBAN. Borrarlo exige la acción separada «Eliminar IBAN», con `hr.employee_bank.edit`, alcance y confirmación. En el alta solo se acepta si el servidor confirma la empresa de la sesión y todas las tiendas propuestas. El empleado sigue viendo el suyo en Workforce Móvil.

## Unicidad

`pending_slot` vale 1 si la solicitud está pendiente y NULL en cualquier otro estado. El índice único es `(employee_id, field_key, pending_slot)`. MySQL 8.4 no tiene índices parciales; varios NULL caben en un único, así que el historial no choca y solo puede haber una pendiente. SQLite se comporta igual. Dos altas a la vez las resuelve el índice, no una comprobación previa.
