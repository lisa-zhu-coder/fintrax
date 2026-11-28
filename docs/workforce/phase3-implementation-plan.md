# Fase 3 — Plan de implementación: Terminal PWA Workforce

**Rama:** `feature/workforce`  
**Base:** fundaciones commit + arquitectura offline aprobada  
**Sin push / sin producción** hasta autorización explícita.

## Objetivo

Entregar un terminal PWA instalable en iPad, con look & feel Fintrax (día/noche), activación por establecimiento, fichaje online completo y cola IndexedDB. La **verificación PIN offline** permanece detrás de `workforce.offline_pin.enabled = false`.

## Alcance incluido

| Bloque | Contenido |
|---|---|
| PWA shell | `manifest.webmanifest`, iconos brand, meta apple-mobile-web-app, service worker de assets (no cola) |
| Activación | Pantalla código → `POST /api/workforce/devices/activate` → token en IndexedDB `auth` |
| Terminal UI | Establecimiento, fecha, reloj, Llegada/Salida, teclado 4 dígitos, choice descanso/fin, tema device |
| Online | PIN → `POST /api/workforce/punches`; mensajes sync vs error |
| Offline storage | IndexedDB tx atómicas; pendientes; indicadores; **sin** resolver PIN offline |
| Offline UX (sin PIN local) | Si no hay red: mensaje claro “sin conexión / autorización offline no habilitada” + instrucciones de registro manual; cola solo si hubo eventos ya tipados (p. ej. futuros) o modo degradado documentado |
| Sync | Al abrir, online probe, intervalo, botón manual protegido; lote idempotente |
| Server pilot | `offline_events_require_review=true` → todos offline a `pending_review` tras validar SM |
| Admin mínimo | Endpoints ya existentes; pantalla admin opcional ligera para crear device/código y asignar PIN (Blade Fintrax) |

## Fuera de alcance (Fase 3)

- Habilitar PIN offline en producción / flag `true`
- Calendario de horarios completo / portal empleado
- Deploy staging/producción
- Background Sync como dependencia

## Orden de trabajo propuesto

### 3.1 Configuración y política servidor (corto)
1. Aplicar `offline_events_require_review` en `PunchIngestService` (todo offline → `pending_review` en piloto).
2. Exponer en bootstrap: `offline_pin_enabled`, `offline_events_require_review`, TTL, mensajes de incidencia.
3. Tests feature: evento sync offline → `pending_review` con flag true.

### 3.2 Capa IndexedDB (JS)
1. Módulo `resources/workforce/db.js`: schema v1, tx helpers, `persist()` check.
2. Stores: `meta`, `auth`, `pending_events`, `confirmed_events`, `conflicts`, `workday_state`, `sync_meta`.
3. Tests unitarios JS o checklist manual documentada si aún no hay runner.

### 3.3 Sync client
1. `resources/workforce/sync.js`: orden por `device_sequence`, un lote, backoff, probe a bootstrap.
2. Triggers: load, `online`+probe, interval, botón admin/manual.

### 3.4 UI terminal Blade + JS
1. Layout `resources/views/workforce/terminal/*.blade.php` (sin sidebar admin).
2. Rutas web públicas del terminal (solo assets + SPA-like página; API sigue con device token).
3. Reloj, teclado PIN, Llegada/Salida, modal choice, banners online/offline/pendientes.
4. Temas light/dark/system según device + tokens Fintrax.

### 3.5 Flujo online E2E
1. Admin crea device + PIN (Blade o JSON ya existente).
2. iPad activa → bootstrap → fichaje online → accepted.
3. Pruebas Feature HTTP + checklist iPad.

### 3.6 Offline degradado (flag PIN off)
1. Sin red: no inventar empleado; mostrar incidencia + plantilla “anotar hora manualmente”.
2. Si más adelante se encolan eventos (flag on), UI “guardado local / pendiente revisión”.

### 3.7 Stub PIN offline (flag off)
1. Extender `OfflineCredentialPlanner` + endpoint bundle **sin** servir datos reales mientras `enabled=false` (404/403).
2. Documentar contrato del bundle para la evaluación de seguridad.

### 3.8 Criterios de salida Fase 3
- [ ] PWA instalable en iPad de prueba
- [ ] Activación + sesión persistente tras cerrar Safari/PWA
- [ ] Fichaje online completo (entrada, descanso, regreso, salida)
- [ ] IndexedDB: write atómico + rehidratación
- [ ] Sync idempotente y ordenado
- [ ] Offline PIN **no** usable (`enabled=false`)
- [ ] Piloto: offline sync → `pending_review`
- [ ] Incidencia clara si no hay almacenamiento o no hay auth offline
- [ ] Tests backend verdes; checklist física documentada
- [ ] Sin push/deploy salvo autorización

## Riesgos a vigilar en Fase 3

- Confundir “cola IndexedDB” con “PIN offline habilitado”.
- Presentar rate-limit del navegador como seguridad fuerte.
- Service Worker que cachee respuestas API de fichajes (evitar).
- Token de device en logs o UI.

## Aprobaciones necesarias después de Fase 3

1. Evaluación de seguridad del bundle PIN offline.  
2. Pruebas en iPad físico (reinicio, avión, reloj, revocación).  
3. Autorización expresa para `offline_pin.enabled=true` y/o deploy.
