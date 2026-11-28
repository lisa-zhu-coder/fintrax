# Almacenamiento del token de dispositivo (IndexedDB)

**Contexto Fase 3.** El terminal guarda en IndexedDB (`auth` / id `device`) el token opaco emitido al activar el iPad, junto con metadatos no sensibles del device (uuid, nombre, tema, store).

## Qué se guarda
- Token de dispositivo (Bearer hacia `/api/workforce/*`)
- Datos de presentación del establecimiento/tema
- En terminales **pendientes**, copia cifrada del código de activación (`activation_code_encrypted`) para poder mostrarlo de nuevo en Fintrax; se borra al activar o revocar.

## Qué no se guarda
- PIN del empleado
- Credenciales de administradores Fintrax
- Verificadores PIN offline (flag `offline_pin.enabled=false`)
- Secretos de servidor Laravel

## Riesgos residuales
1. **Acceso físico al iPad desbloqueado** o Web Inspector: el token es extraíble y permite enviar fichajes en nombre de ese terminal hasta revocación.
2. **No es un secreto de alto valor de cuenta de usuario**, pero sí autorización de establecimiento: la mitigación operativa es **revocar el device** en Fintrax.
3. IndexedDB **no cifra** frente al origen de la PWA; cualquier script del mismo origen puede leerlo.
4. Persistencia en iPadOS **no está garantizada**; pérdida del token obliga a reactivar.

## Mitigaciones actuales
- Token hasheado en servidor (`token_hash`); revocación invalida al instante.
- Service Worker **no** cachea `/api/`.
- Rate-limit y validación de estados en Laravel.
- Sin PIN offline descargado en piloto.
- Si `/terminal/bootstrap` o `/sync` responde **401**, la PWA borra IndexedDB (`auth` + bootstrap) y vuelve a la pantalla de activación (no reutiliza la tienda en caché).
