# Fintrax Workforce — Arquitectura de fichajes Offline (revisión previa a PWA)

**Estado:** arquitectura **aprobada** para guiar la Fase 3 (2026-11-05).  
**Commit base:** `feat(workforce): add core models and attendance foundations`  
**Restricciones de producto:** PIN de 4 dígitos, diseño Fintrax, único backend Laravel.

### Decisiones de producto aprobadas

1. **PIN:** exactamente 4 dígitos (ceros iniciales permitidos). Offline con riesgo residual documentado, solo en iPads autorizados por establecimiento.
2. **Bundle offline (cuando se habilite):** TTL máximo **12 h**, renovación con conexión, 5 intentos → bloqueo 15 min + límites acumulativos; sin PIN en claro. Los límites del navegador **no** se presentan como defensa ante datos extraídos.
3. **Feature flag:** verificación PIN offline **desactivada** hasta pruebas de seguridad + aprobación expresa de producción.
4. **Piloto:** **todos** los eventos `source=offline` → `pending_review`. Post-piloto: aceptación automática solo sin anomalías y tras validaciones/pruebas.
5. **`pending_review` también** ante: reloj sospechoso, conflictos de jornada, auth, estado, duplicados contradictorios, revocaciones, otras anomalías. Conservar siempre el origen offline.
6. **Empleado desactivado en desconexión:** no descartar automáticamente; conservar para revisión.
7. **Sync:** al abrir, al recuperar conexión real, periódico en foreground, acción manual protegida. Laravel = autoridad. Idempotencia + secuencia.
8. **iPad:** activación por establecimiento, sesión persistente, UI Fintrax día/noche, Llegada/Salida/PIN/descanso, indicadores online y pendientes. Si falla almacenamiento o caduca autorización → incidencia clara + instrucciones de registro manual.
9. **Producción:** no desplegar hasta batería de pruebas físicas iPad + revisión de extracción de credenciales.

---

## Principio rector

| Capa | Rol |
|---|---|
| iPad / PWA | Captura, cola local, UX; **provisional** |
| Laravel | Autoridad definitiva: auth dispositivo, transiciones, aceptación/rechazo/revisión |

Un evento offline **nunca** se muestra como “sincronizado definitivo” hasta `sync_status ∈ {accepted, pending_review}` emitido por Laravel. `pending_review` = aceptado por máquina de estados pero no cerrado administrativamente.

---

## A. Identificación offline con PIN de 4 dígitos

### A.1 Estrategia recomendada (mitigada, no “secreta”)

Mantener PIN online como hoy: hash irreversible en `workforce_employee_pins`, unicidad por establecimiento entre activos.

Para offline (cuando se apruebe activar el flag):

1. En cada sync online, Laravel entrega un **bundle de corta vida** (p. ej. 8–12 h) cifrado/autenticado con material derivado del **token del dispositivo** (no una clave global en el JS).
2. Por empleado activo del `store_id` del device:
   - `employee_id`
   - `salt` aleatorio por empleado
   - `verifier = PBKDF2-SHA256(PIN, salt, ≥200_000 iteraciones)` (Web Crypto en Safari)
3. El terminal, al introducir el PIN, calcula el verifier localmente y busca coincidencia **solo** en el bundle vigente del establecimiento.
4. Rate-limit local: 5 fallos → bloqueo 15 min en ese iPad; contador persistido en IndexedDB.
5. El evento offline lleva `employee_id` resuelto + metadatos; **no** lleva el PIN ni el verifier.

**No hacer:** descargar bcrypt de Laravel, listas PIN→empleado, HMAC con clave embebida en el bundle JS público.

### A.2 Extracción de IndexedDB y fuerza bruta

Amenaza real: Web Inspector, backup, robo del iPad desbloqueado. El atacante obtiene el bundle y prueba 10 000 PIN. Con PBKDF2 a 200k, el coste sube pero **sigue siendo asequible en paralelo**.

Conclusión: el PIN de 4 dígitos **no autentica de forma fuerte offline**. Solo demuestra “alguien en un terminal autorizado conoció un PIN del último bundle”.

### A.3 Límites y caducidad

| Control | Valor propuesto |
|---|---|
| TTL del bundle | 8–12 h; renovar en cada bootstrap/sync |
| Intentos locales | 5 → lock 15 min (por device) |
| Intentos servidor (online) | ya en `PinService` / device lock |
| Empleados en bundle | solo activos + asignados a `employee_store` de esa tienda |
| Rotación PIN | invalidar entrada en próximo bundle; eventos previos quedan |

### A.4 Revocación de PIN durante desconexión

Escenario: admin rota/revoca PIN mientras el iPad está offline.

- Eventos ya encolados con el `employee_id` antiguo **no se borran**.
- Al sync, Laravel **no revalida el PIN** (imposible sin el secreto); valida device + máquina de estados + asignación empleado–tienda **actual**.
- Si el empleado ya no está asignado / PIN revocado / empleado archivado → evento a `rejected` o `pending_review` con código `employee_no_longer_authorized`, conservado para auditoría.
- No hay forma de “empujar” la revocación al iPad sin red: el residual es ventana TTL del bundle.

### A.5 Riesgos que una PWA **no puede eliminar**

1. Fuerza bruta offline del espacio de 10k PIN si hay verifier en el cliente.  
2. Extracción del token de dispositivo y del bundle.  
3. Manipulación del reloj del sistema.  
4. Pérdida de IndexedDB bajo presión de almacenamiento / borrado de datos del sitio.  
5. Cliente JS manipulado (jailbreak / proxy) que invente `employee_id`.

**Alternativas** (si el residual no es aceptable): PIN ≥ 6 dígitos; verificación online obligatoria + cola solo tras “warm auth”; NFC/QR personal + PIN corto online.

---

## B. Protección de fichajes offline

### B.1 IndexedDB + transacciones

- Object store `pending_events` (clave = `uuid`).
- Alta de fichaje = **una** transacción: insert evento + update `workday_state` + incrementar `device_sequence`.
- UI de éxito local **solo** en `tx.oncomplete`.
- `QuotaExceededError` / abort → mensaje “Error al guardar el fichaje” (sin éxito).
- No usar `localStorage` para la cola.

### B.2 Persistencia tras cerrar / abrir

- Abrir DB al arrancar; rehidratar pendientes e indicador de cola.
- Solicitar `navigator.storage.persist()` y registrar el resultado (puede ser `false` en iPadOS).
- Nunca borrar `pending`/`conflicts` automáticamente tras fallos de sync.

### B.3 Cifrado local y limitaciones

Cifrar la cola con Web Crypto usando clave derivada del token del device **no aporta** frente a quien ya tiene el token en el mismo origen. Sirve como ofuscación leve frente a dumps casuales, no como control de seguridad fuerte. Priorizar integridad (HMAC del evento con token) sobre confidencialidad del payload laboral.

### B.4 Reloj

Campos obligatorios por evento:

- `origin_recorded_at` (declarado, inmutable)
- `trusted_server_anchor_at` (última hora servidor conocida)
- offset TZ

Laravel calcula `clock_skew_seconds`; umbrales → warning / `clock_anomaly` → `pending_review`.  
**No** sustituir la hora de origen por la de recepción.

### B.5 Fallos de sync y definitividad

- Reintentos con backoff; un lote a la vez por device.
- Respuestas por evento; aceptados → `confirmed_events`; rechazados/conflictos → `conflicts` (visibles).
- UX: “guardado localmente, pendiente…” vs “registrado y sincronizado” solo tras aceptación servidor.

---

## C. Seguridad de sincronización

### C.1 Duplicados e idempotencia

- Cliente: `uuid` + `idempotency_key` + `device_sequence` monotónico.
- Servidor: unique en ambos; reenvío → eco `duplicated: true` sin mutar.

### C.2 Secuencia

- Ordenar lote por `device_sequence` (luego `origin_recorded_at`).
- Lock por `device_id` (un sync concurrente).
- No mezclar varios lotes del mismo device en paralelo.

### C.3 Identidad device / store / company

- Bearer = token hasheado de `workforce_devices`.
- Revocado → 401; no sync.
- `company_id` / `store_id` **siempre** del device autenticado, **nunca** del body del cliente.

### C.4 No confiar ciegamente en el navegador

| Campo cliente | Tratamiento servidor |
|---|---|
| `employee_id` | Comprobar asignación a `store_id` del device; si falla → reject/review |
| `type` / estado | Reaplicar `PunchStateMachine` sobre jornada abierta real en BD |
| `origin_recorded_at` | Conservar + medir skew; no usar como única verdad temporal |
| `workday_uuid` local | Ignorar como autoridad; enlazar a workday servidor |

### C.5 Impedir atribución a otro empleado (cliente manipulado)

Amenaza: JS alterado envía `employee_id` de un compañero sin saber su PIN.

Mitigaciones en capas:

1. **Online:** PIN verificado en servidor → `employee_id` sale de `PinService`, no del cliente.  
2. **Offline (cuando exista bundle):** el cliente “demuestra” conocimiento del PIN vía verifier; un atacante sin bundle/PIN no elige empleados arbitrarios con facilidad… salvo que **extraiga el bundle y brute-forcee** o manipule el código para saltarse la UI y fabricar eventos.  
3. **Servidor:** eventos offline con `employee_id` no perteneciente al store → `rejected`.  
4. **Política:** marcar **todos** los offline como `pending_review` opcionalmente (configurable) hasta que un manager confirme, o solo si falta warm-auth / hay anomalía.  
5. **No hay prueba criptográfica de PIN** en el POST offline sin enviar material derivable del PIN; cualquier esquema “proof” en el cliente es reproducible tras extracción.

Recomendación de producto: para el residual de 4 dígitos, tratar offline como **provisional** (`pending_review` por defecto o muestreo + revisión de anomalías) y limitar el bundle al mínimo de empleados activos del turno.

### C.6 Conflictos con online y correcciones admin

- Misma jornada: máquina de estados + `lockForUpdate` en workday abierta.
- Dos devices: el segundo evento inválido → `rejected` o `pending_review`, **sin borrar**.
- Correcciones admin: tabla `workforce_punch_corrections` sin sobrescribir el evento original.
- UI admin: cola de conflictos / pending_review.

---

## D. Compatibilidad iPadOS / Safari PWA

| Tema | Realidad | Diseño |
|---|---|---|
| IndexedDB | Disponible en PWA | Motor principal de cola |
| `storage.persist()` | Puede denegarse | Comprobar; avisar si no persistente |
| Reinicio iPad | Suele conservar origen; no garantizado | Rehidratar al abrir; no asumir Background Sync |
| Background Sync API | Poco fiable en Safari | Sync al abrir, al `online`, intervalo en foreground, botón manual |
| Cuota | Eviction posible | Contador pendientes + alerta; nunca silencio ante fallo de write |
| Service Worker | Cache de assets OK; no sustituye IndexedDB | Separar app shell de cola de eventos |
| Vuelta de red | `online` + probe real a `/bootstrap` | Evitar fiarse solo de `navigator.onLine` |

---

## Arquitectura recomendada (resumen de flujo)

```
[Admin Fintrax] → crea device + PIN (online)
[iPad] activate → guarda token (no secretos de servidor)
[Online] PIN → Laravel PinService → PunchIngest → accepted
[Offline] PIN local (futuro bundle) → tx IndexedDB → pending
        → sync lote ordenado → PunchSyncService
        → accepted | rejected | pending_review
[Laravel] autoridad; originales inmutables; correcciones auditadas
```

---

## Pruebas de aceptación (previas a implementar PWA / PIN offline)

### Identidad y PIN
- [ ] PIN `0123` online OK; PIN incorrecto mensaje genérico.
- [ ] Unicidad PIN por establecimiento entre activos.
- [ ] Lockout device tras N fallos.
- [ ] (Futuro) Bundle caduca; tras TTL no identifica offline.
- [ ] (Futuro) Revocación PIN: eventos offline posteriores → review/reject; no se pierden.

### Cola local
- [ ] Evento solo “guardado local” tras commit IndexedDB.
- [ ] Fallo de cuota → error visible, sin falso éxito.
- [ ] Cerrar PWA y reabrir → pendientes intactos.
- [ ] Indicador de nº pendientes correcto.

### Sync
- [ ] Reenvío mismo UUID/idempotency → duplicated, un solo registro.
- [ ] Orden por `device_sequence` respeta transiciones.
- [ ] Device revocado → 401, cola local conservada.
- [ ] `company_id`/`store_id` del body ignorados / no escalan privilegio.
- [ ] Evento con `employee_id` de otra tienda → rejected/review.
- [ ] Offline + anomalía reloj → `pending_review`, `origin_recorded_at` intacto.

### iPadOS
- [ ] Instalar PWA, reiniciar iPad, comprobar cola.
- [ ] Modo avión: fichar, aterrizar, sync automático al recuperar.
- [ ] Sin Background Sync: sync al volver a primer plano funciona.
- [ ] `persist()` denegado: app sigue operando con aviso.

### UX / diseño Fintrax
- [ ] Temas light/dark/system del device.
- [ ] Mensajes diferenciados pendiente vs sincronizado.
- [ ] Colores brand `#25AD9F` / `#224D5F`.

---

## Decisión pendiente (aprobación)

1. ¿Aceptar residual del PIN 4 dígitos offline con bundle mitigado + `pending_review`?  
2. ¿O exigir warm-auth / PIN más largo / factor físico antes de permitir identificación offline?  
3. ¿Marcar **todos** los offline como `pending_review` o solo anomalías?

**No implementar** verificación PIN offline ni PWA completa hasta respuesta explícita.
