# Workforce · Fase 4 — Roadmap administrativo

Documento de dependencias entre etapas. **Fases 4.1, 4.2 y 4.3 implementadas.**

## Estado

| Fase | Alcance | Estado |
|------|---------|--------|
| 4.1 | Panel fichajes y jornadas (consulta) | Implementada |
| 4.2 | Incidencias y correcciones auditadas | Implementada (capa efectiva; originales inmutables) |
| 4.3 | Calendario de horarios y turnos | Implementada (planificación, puestos, ausencias, edición rápida) |
| 4.3.8 | Validación / conciliación de jornadas | Implementada (Planificado vs Fichado vs Validado; matching determinista; snapshot `plan_version`; reopen tras corrección/republish) |
| 4.4.1–4.4.3 | Políticas, cálculo diario y balances mensuales | Implementada |
| 4.4.4 | Detección y autorización humana de horas adicionales | Validada (cierre local 2026-11-27; ver `phase444-validation-report.md`) |
| 4.5.1 | Bolsa de horas (ledger + UI) | Implementada (`phase451-hour-bank.md`) |
| 4.5.2 | Compensación desde horarios | Implementada (`phase452-schedule-compensation.md`) |
| 4.5.3 | Pago de horas en Sueldos | Implementada; la migración queda pendiente en la base habitual |
| 4.5 | Bolsa, compensaciones y liquidaciones | Implementada en local |

## Estructuras ya preparadas (sin UI/CRUD)

- `workforce_punch_corrections` → 4.2 activa (insert/amend/void/accept_pending/reject_pending + capa efectiva).
- `workforce_shifts` → capa operativa materializada al publicar (4.3).
- Planificación 4.3: `workforce_schedule_*`, `workforce_absence_types`, roles de color.
- Catálogo: `docs/workforce/phase43-absence-catalog.md`.
- `workforce_audit_logs` → auditoría (correcciones + planificación).
- Permisos en `config/permissions.php`:
  - `hr.workforce_punches.view|correct`
  - `hr.workforce_schedules.view|edit`
  - `hr.workforce_validations.view|propose|reconcile|reopen`
  - `hr.workforce_reports.export`

## Regla provisional de horas (4.1 + capa efectiva 4.2)

`WorkdaySummaryService` calcula horas en **solo lectura**:

1. Eventos `accepted` + `pending_review` (excluye `rejected`).
2. Bruto = entrada → salida (o “ahora” si la jornada sigue abierta).
3. Resta intervalos `break_start`→`break_end` cerrados.
4. No clasifica horas extras / complementarias.
5. No escribe en `overtime_records`.

`EffectiveWorkdayService` aplica correcciones aprobadas sin mutar `workforce_punch_events`. Las horas se marcan *consolidadas* solo si la secuencia es válida y no quedan incidencias ni correcciones pendientes.

La política de si un descanso computa como tiempo efectivo se define en 4.4.

## Integración con módulo antiguo de horas extras

Durante 4.1–4.4:

- **No** ocultar menú «Horas extras».
- **No** borrar `overtime_records` / `overtime_types` / `overtime_settings`.
- **No** alterar nóminas.
- Workforce es fuente de **consulta de fichajes**; overtime sigue siendo entrada manual histórica.

Estrategia 4.5 (borrador):

1. Mantener históricos overtime intactos.
2. Evitar doble conteo: un periodo validado en Workforce no debe reintroducirse a mano en overtime sin marca de origen.
3. Retirar el menú antiguo solo cuando:
   - Clasificación de horas adicionales esté validada en producción.
   - Informes/export sustituyan los del módulo viejo.
   - Nóminas no dependan de overtime (hoy ya no consumen esas tablas).

## Fuera de alcance hasta aprobación

- Mutaciones de fichajes / correcciones (4.2).
- CRUD turnos / plantillas / publicación (4.3).
- Reglas contractuales de pausas y horas previstas (4.4).
- Validación/pago de horas adicionales (4.5).
- Cambios en terminal PWA o PIN.
