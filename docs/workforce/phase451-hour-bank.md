# Fase 4.5.1 — Bolsa de horas (implementada)

Estado: **implementada** (ledger + clasificación + UI). Sin liquidaciones ni automatización de descansos.

Diseño de referencia: `phase451-hour-bank-design.md`.

## Qué hace

1. Clasifica autorizaciones 4.4.4 **después** de autorizar y **antes** de acreditar.
2. Acredita en bolsa solo si la clasificación es apta según política laboral.
3. Calcula saldos: acreditado / disponible / reservado / consumido.
4. Permite reservar, liberar y consumir (consumo manual con evidencia).
5. Rectifica con movimientos compensatorios (ledger inmutable).

## Qué no hace

- No acredita automáticamente al autorizar.
- Automatización de descansos desde Horarios: ver Fase 4.5.2 (`phase452-schedule-compensation.md`).
- No genera pagos, gastos ni nóminas (4.5.3).
- No migra ni sustituye «Horas extras» legacy.

## Tablas

- `workforce_hour_bank_accounts`
- `workforce_hour_bank_movements`
- `workforce_hour_bank_reservations`
- Campos de clasificación en `workforce_additional_hour_decisions`

## Permisos

`hr.workforce_hour_bank.view|credit|reserve|consume|adjust|settle`

## UI

RR.HH. → Horas y compensaciones → **Bolsa de horas**
