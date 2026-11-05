# Workforce PWA — Diseño IndexedDB (Offline First)

**Versión de esquema local:** `1`  
**Motor:** IndexedDB (no `localStorage` para fichajes)  
**Compatibilidad objetivo:** Safari / iPadOS PWA

## Object stores

| Store | Clave | Contenido |
|---|---|---|
| `meta` | string | `schema_version`, `device_uuid`, `store_id`, `theme`, `last_server_time`, `last_sync_at`, `device_sequence` |
| `auth` | `device` | token opaco (o en almacenamiento del sistema si se usa Credential Management; nunca en logs) |
| `offline_credentials` | bundle_id | paquete PIN offline (solo si flag aprobado), `expires_at` |
| `workday_state` | `employee_id` | `{ status, workday_uuid_local, updated_at }` |
| `pending_events` | `uuid` | eventos no confirmados por servidor |
| `confirmed_events` | `uuid` | eco de aceptados (retención limitada) |
| `conflicts` | `uuid` | rechazados / pending_review para UI admin local |
| `sync_meta` | `last` | cursor, reintentos, backoff |

## Evento pendiente (estructura)

```json
{
  "uuid": "…",
  "idempotency_key": "…",
  "device_sequence": 42,
  "employee_id": 7,
  "type": "clock_in",
  "origin_recorded_at": "2026-11-05T22:15:01.123+01:00",
  "origin_timezone": "Europe/Madrid",
  "origin_utc_offset_minutes": 60,
  "trusted_server_anchor_at": "2026-11-05T21:00:00Z",
  "sync_status": "pending",
  "attempts": 0,
  "last_error": null,
  "created_at_local": "…"
}
```

## Transacciones

1. Fichaje offline: transacción única que escribe `pending_events` + actualiza `workday_state` + incrementa `device_sequence`.
2. Solo tras `tx.oncomplete` → UI “guardado localmente, pendiente de sincronización”.
3. Si `QuotaExceededError` / abort → UI “Error al guardar el fichaje” (sin éxito).

## Persistencia

```js
const persisted = await navigator.storage?.persist?.();
// registrar resultado en meta; no asumir true
```

## Sync

- Un lote a la vez (`sync_in_progress` local + lock servidor por device).
- Orden: `device_sequence` ASC.
- POST `/api/workforce/sync`.
- Aplicar resultados por `uuid`/`idempotency_key`; no borrar conflictos.
- Triggers: online event, interval mientras abierta, al bootstrap, botón manual admin.

## Reloj

Guardar siempre `origin_recorded_at` original. Nunca sobrescribir con `server_received_at`. Anomalías → `clock_anomaly` en servidor.
