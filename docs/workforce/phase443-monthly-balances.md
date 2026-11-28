# Fase 4.4.3 — Balances mensuales, ausencias y cierre de períodos

Estado: **implementado** (motor + tablas + UI RR. HH. → Balance mensual).

## Objetivo

Consolidar por empleado y período (inicialmente mes natural):

- Obligación contractual (calendario / distribución; sin ×4).
- Horas planificadas, registradas, validadas y computables (separadas).
- Cobertura por ausencias (`included` / `excluded` / `neutral`).
- Diferencias **informativas** (no extras, no deudas).
- Cierre versionado y reapertura auditada.

## Tablas

- `workforce_labor_periods` — estado del período (open → pending_review → ready_to_close → closed / reopened).
- `workforce_monthly_labor_balances` — balance versionado por empresa + empleado + `period_key`.

## Reglas clave

1. Multi-tienda: una obligación contractual por empresa; desglose en `store_breakdown`.
2. Semanas que cruzan meses: solo días del período; distribución diaria si existe; si no, Mon–Vie del tramo (método `period`).
3. Método `calendar` sin distribución en cruce de mes → «Pendiente de revisión».
4. Solape ausencia/fichaje: reduce cobertura included; no doble conteo.
5. Cierre bloqueado con balances incompletos/desactualizados o diarios `needs_review`.
6. Recálculo diario marca el balance mensual como `outdated` (si el período no está cerrado).

## Fuera de alcance (cerrado en 4.4.4 / pendiente 4.5)

- 4.4.4: detección y autorización humana de horas adicionales → ver `phase444-additional-hours.md`.
- 4.5+: bolsa de horas, compensaciones, liquidaciones, gastos, `overtime_records`.
