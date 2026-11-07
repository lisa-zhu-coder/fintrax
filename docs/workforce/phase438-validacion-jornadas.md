# Fase 4.3.8 — Validación de jornadas

## Objetivo

Comparar **Planificado** (versión publicada/archivada), **Fichado** (originales) y **Validado** (propuesta + conciliación), sin mutar `workforce_punch_events`.

## Matching

`WorkdayShiftMatchingService` asocia jornada ↔ `workforce_schedule_shifts` por empleado + tienda + solape temporal sobre una `plan_version` histórica. **No usa `workday.shift_id`.** Si hay varias coincidencias → `ambiguous` (revisión manual). La confirmación del responsable se guarda en `confirmed_schedule_shift_ids`.

## Snapshot histórico

Al proponer se congela `plan_version_id` + `planned_snapshot` (franjas/breaks/ausencias). Las versiones `published`/`archived` conservan sus slots; un republish reabre conciliaciones afectadas sin reescribir el snapshot.

## Correcciones 4.2

Si la propuesta difiere del efectivo → `PunchCorrectionService::request` + estado `correction_pending`. Aprobar una corrección reabre conciliaciones previas.

## Permisos

`hr.workforce_validations.view|propose|reconcile|reopen`

## Ruta

`/workforce/validations`

## Prueba local

1. `php artisan migrate` (local)
2. Publicar la semana en Horarios (hace falta versión `published` para ver Planificado)
3. Abrir Validación de jornadas, clic en horas Planificado/Fichado → Validado
4. Guardar propuesta / Conciliar / masivo

## Capturas

- `docs/workforce/validacion-jornadas-dia.png`
- `docs/workforce/validacion-jornadas-noche.png`
