# Fase 4.4.2 — Motor de cálculo diario (preparación)

Estado: **implementado** (motor + tabla `workforce_daily_labor_results` + UI en Control horario). Este documento describe entradas y distinciones; el código vive en `DailyLaborCalculationService`.

## Objetivo

Calcular, por empleado y día, las diferencias informativas entre:

1. Jornada contractual vigente en esa fecha.
2. Horario publicado (planificado).
3. Tiempo fichado efectivo (con correcciones aplicadas).

Sin generar deudas, autorizaciones, movimientos de bolsa, gastos ni liquidaciones.

## Entradas

| Entrada | Fuente | Notas |
|---------|--------|-------|
| Jornada contractual por fecha | `ContractProfileService::weeklyHoursFor($employee, $on)` | Precedencia: override asignación → perfil → `employees.hours` (fallback). Respeta `temporary` / `return`. |
| Horarios publicados | `workforce_schedule_*` + versión `published` | Solo turnos/ausencias de la versión vigente para el día. |
| Fichajes efectivos | `EffectiveWorkdayService` + eventos accepted/pending | Originales inmutables; capa efectiva 4.2. |
| Descansos | Intervalos break del fichaje efectivo + política `breaks` | Política versionada (`LaborPolicyService`); 4.4.2 decide qué resta del tiempo computable. |
| Correcciones | `workforce_punch_corrections` aprobadas | Ya aplicadas en la capa efectiva. |
| Validaciones | `workforce_workday_validations` | Snapshot planificado / fichado / validado; no sustituye el cálculo diario, lo contextualiza. |
| Políticas laborales | `workforce_labor_policies` versionadas | `comparisons.vs_contractual` / `vs_planned`, tolerancias informativas, `contractual_balance.method`. |

## Distinciones obligatorias

- **Tiempo registrado:** bruto fichado (entrada→salida) según capa efectiva.
- **Tiempo computable:** registrado tras aplicar reglas de pausas (política), sin redondeos de liquidación.
- **Pausas:** restadas solo si la política lo indica; no confundir con tolerancias de propuesta Validado (`TimeControlRulesService`).
- **Diferencias informativas:** `computable − contractual_día` y `planificado − contractual_día` (y opcionalmente vs planificado). Solo informe; sin clasificar como extras pagables.

## Consolidación

Las diferencias se consolidan por el **período aplicable** (por defecto mes calendario en política `period.type`), no se convierten automáticamente un exceso de un día en horas extras.

## Fuera de alcance 4.4.2

- Bolsa de horas / ledger.
- Autorización humana de horas adicionales.
- Compensaciones desde horarios.
- Liquidaciones y gastos.
- Escritura en `overtime_records`.
- Mutación de fichajes originales o nóminas.

## Dependencias ya cerradas en 4.4.1

- Perfiles contractuales + asignaciones con vigencia.
- Cambios temporales con retorno automático.
- Políticas laborales versionadas.
- Contadores de ausencia (`counter_group`).
- Navegación Ajustes RR. HH. y permisos asociados.
