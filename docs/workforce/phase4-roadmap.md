# Workforce · Fase 4 — Roadmap administrativo

Documento de dependencias entre etapas. **Solo la Fase 4.1 está implementada.**

## Estado

| Fase | Alcance | Estado |
|------|---------|--------|
| 4.1 | Panel fichajes y jornadas (consulta) | Implementada |
| 4.2 | Incidencias y correcciones auditadas | Pendiente (tabla `workforce_punch_corrections` ya existe) |
| 4.3 | Calendario de horarios y turnos | Pendiente (tabla `workforce_shifts` ya existe, sin UI) |
| 4.4 | Cálculo automático horas (política laboral) | Pendiente |
| 4.5 | Horas adicionales + integración progresiva con overtime | Pendiente |

## Estructuras ya preparadas (sin UI/CRUD)

- `workforce_punch_corrections` → base para 4.2 (amend/void/restore + motivo + actores).
- `workforce_shifts` → base para 4.3 (turnos planificados por empleado/store).
- `workforce_audit_logs` → auditoría transversal.
- Permisos en `config/permissions.php`:
  - `hr.workforce_punches.view|correct`
  - `hr.workforce_schedules.view|edit`
  - `hr.workforce_reports.export`

## Regla provisional de horas (4.1)

`WorkdaySummaryService` calcula horas en **solo lectura**:

1. Eventos `accepted` + `pending_review` (excluye `rejected`).
2. Bruto = entrada → salida (o “ahora” si la jornada sigue abierta).
3. Resta intervalos `break_start`→`break_end` cerrados.
4. No clasifica horas extras / complementarias.
5. No escribe en `overtime_records`.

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
