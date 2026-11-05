# Workforce — Evaluación de seguridad: PIN offline (4 dígitos)

**Estado:** análisis previo a implementación.  
**Flag:** `config('workforce.offline_pin.enabled') = false`  
**Conclusión:** con un PIN de solo 10.000 combinaciones y verificación 100 % en el cliente, **no es posible** alcanzar un nivel de secreto comparable a la verificación online. Se puede mitigar el riesgo residual, no eliminarlo.

---

## 1. Amenaza

Un iPad compartido es un dispositivo físico accesible a personal y a atacantes con acceso puntual. IndexedDB, Service Worker caches y el JavaScript de la PWA son **extraíbles** (Safari Web Inspector, backup, malware, robo del dispositivo desbloqueado).

Cualquier “secreto” descargado al navegador para verificar el PIN **deja de ser secreto**.

## 2. Enfoques rechazados

| Enfoque | Motivo del rechazo |
|---|---|
| Descargar `pin_hash` bcrypt/argon2 de Laravel a IndexedDB | El espacio es 10k; un atacante prueba los 10k hashes offline en segundos–minutos. |
| Lista `{pin → employee_id}` cifrada con clave embebida en JS | La clave es extraíble; equivale a texto claro. |
| HMAC(PIN, key) con `key` descargada al device | La key en el cliente no es secreta; fuerza bruta trivial. |
| “Cifrado” Web Crypto con clave derivada solo del device token | Quien tiene el token del dispositivo (persistido en el iPad) puede descifrar y brute-forcear. |

## 3. Estrategia viable (mitigada, no “segura”)

Si el negocio exige fichar sin red identificando al empleado por PIN:

1. **Paquete de corta vida** (p. ej. 8–12 h) firmado por el servidor, renovado en cada sync online.
2. Por empleado activo del establecimiento: `employee_id`, `salt` aleatorio, `verifier = PBKDF2-SHA256(PIN, salt, ≥200k iteraciones)` (o Argon2id si el cliente lo soporta de forma fiable).
3. **Rate-limit local** estricto (p. ej. 5 fallos → bloqueo 15 min en el terminal), además del bloqueo server-side al sincronizar.
4. Eventos offline van firmados por el **token de dispositivo** (no por el PIN) y Laravel:
   - comprueba dispositivo activo,
   - aplica máquina de estados,
   - **no re-verifica el PIN** (imposible sin el PIN),
   - marca `source=offline` y puede exigir `pending_review` si hay anomalía de reloj o revocación posterior.
5. Al volver online, si el empleado fue desactivado o el PIN rotado **después** del `trusted_server_anchor`, los eventos quedan en conflicto / revisión; **no se borran**.

### Riesgo residual (explícito)

Un atacante con acceso al iPad y al paquete vigente puede, offline, probar 10 000 PIN contra los verifiers. Con 200 k iteraciones PBKDF2, un ataque secuencial es lento pero **paralelo y asequible**. Por tanto:

- el PIN de 4 dígitos **no autentica de forma fuerte** en modo offline;
- solo demuestra “alguien en un terminal autorizado conocía un PIN vigente en el último bundle”.

## 4. Safari / iPadOS

- IndexedDB: disponible en Safari PWA; persistencia no garantizada bajo presión de almacenamiento.
- `navigator.storage.persist()`: puede denegarse; hay que comprobar el resultado.
- Background Sync: **no fiable** en Safari; no depender de él.
- Web Crypto: PBKDF2 sí; Argon2 nativo no.
- El modo privado / borrado de datos del sitio elimina la cola offline → hay que advertir en UI.

## 5. Alternativas más seguras

1. **Verificación online obligatoria del PIN** + cola offline solo si ya hubo un “check-in de identidad” reciente online (ventana corta). No cumple “PIN sin internet desde frío”.
2. **PIN ≥ 6 dígitos o alfanumérico** + mismo esquema mitigado (mejora el coste de fuerza bruta).
3. **Credencial física** (NFC/QR personal) + PIN corto como segundo factor online.
4. Aceptar el residual y tratar todos los fichajes offline como **provisionales** hasta revisión humana.

## 6. Decisión de esta fase

- Online PIN: **implementado** (hash irreversible en servidor, unicidad por establecimiento, lockouts).
- Offline PIN verification: **no implementada** (`enabled=false`).
- Próximo paso tras aprobación: implementar `OfflineCredentialPlanner::buildBundleForDevice` según la estrategia mitigada del §3, o elegir una alternativa del §5.
