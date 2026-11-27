# Fase 4.4.4 — Detección y autorización de horas adicionales

Estado: **validado** (2026-11-27). Detección versionada + decisión humana + UI.
Informe: `docs/workforce/phase444-validation-report.md`.

## Objetivo

Detectar diferencias candidatas entre computables reconocidos, cobertura de ausencias y obligación contractual, y permitir que un responsable las revise, autorice (total/parcial) o rechace de forma auditable.

No genera bolsa de horas, descansos compensatorios, liquidaciones, gastos ni escribe en `overtime_records`.

## Modelo

- `workforce_additional_hour_cases` — identidad empresa + empleado + período.
- `workforce_additional_hour_proposals` — cálculo versionado e inmutable.
- `workforce_additional_hour_sources` — jornadas evidenciales (no autorizables).
- `workforce_additional_hour_decisions` — decisiones humanas append-only.

## Reglas clave

1. `candidate = min(computable, max(0, computable + absence_coverage - contractual))`.
2. Jornadas provisionales/ambiguas/pendientes → sin minutos autorizables.
3. Autorización mensual por empleado/empresa; evidencias diarias solo explican.
4. Decisiones solo con período no cerrado.
5. Cierre congela el snapshot; reapertura marca casos/propuestas como desactualizados.
6. Recálculo/outdated del balance nunca altera decisiones históricas: versiona y exige nueva revisión.
7. Permisos propios: `hr.workforce_additional_hours.view|review|authorize`.
8. Alcance: hace falta acceso a **todas** las tiendas del caso.

## UI

RR.HH. → Horas y compensaciones → **Horas adicionales** (separado del legacy «Horas extras»).

## Preparación 4.5

Las decisiones autorizadas conservan empleado, período, minutos, clasificación pendiente y fingerprint de origen para conectar la futura bolsa, sin crear movimientos todavía.
