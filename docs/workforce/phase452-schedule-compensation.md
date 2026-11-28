# Fase 4.5.2 — Compensación automática desde Horarios

Estado: **implementada** (propuesta → reserva al publicar → consumo tras disfrute). Sin liquidaciones económicas (4.5.3).

## Objetivo

Preparar horarios con normalidad. Si una empleada tiene saldo compensable y está planificada por debajo de su obligación contractual, Fintrax propone cubrir el déficit con la bolsa, reserva al publicar y consume solo cuando hay evidencia de disfrute.

## Arquitectura

```
Horarios (borrador)
  → ScheduleCoverageService (déficit planificado)
  → ScheduleCompensationService.propose*
       · saldo bolsa disponible
       · ambigüedad (vacaciones, baja, festivo, cambio contractual, jornada irregular)
  → UI calendario (mensaje discreto) + modal Publicar horarios (aceptar/descartar)

Publicar (SchedulePublishService.publishMany, TX única)
  → applyOnPublish
       · libera reservas schedule previas de la semana
       · crea decisión accept|discard
       · HourBankService.reserve(source=schedule_publish) si accept
  → si falla una reserva necesaria → rollback de todo el lote

Tras conciliar jornadas (WorkdayValidationService.reconcile)
  → tryConsumeAfterValidation
       · no consume por publicar
       · no consume por confirmación sin fichajes (exige confirmación humana)
       · no consume si trabajó más de lo planificado
       · consume → movimiento inmutable CONSUME_COMPENSATION

Balance mensual
  → inputs_snapshot.compensated_bank_seconds
  → entra en cobertura contractual informativa (no como horas trabajadas)
```

## Modelos y migraciones

- Migración `2026_11_27_180000_add_schedule_compensation_to_hour_bank.php`
  - columnas en `workforce_hour_bank_reservations`: `source`, `plan_version_id`, `week_start`, `publish_batch_id`, `proposal_snapshot`
  - tabla `workforce_schedule_compensation_decisions`
- Modelos: `WorkforceScheduleCompensationDecision`, ampliación de `WorkforceHourBankReservation`
- Enum: `ScheduleCompensationProposalStatus` (`none|ready|needs_review|insufficient|blocked`)

## Flujo UX

1. Vista semanal: junto al empleado se muestra contrato / planificado / saldo y, si aplica, la propuesta.
2. **Publicar horarios** → revisión conjunta de compensaciones (checkbox Aceptar).
3. Solo al confirmar publicación se reservan horas (no en borrador).
4. Bolsa de horas permanece como consulta; las reservas de origen «Horarios» aparecen en el historial.

## Ejemplo Karen (40 h)

| Semana | Planificado | Bolsa | Acción |
|--------|-------------|-------|--------|
| S1 (previa) | 42 h autorizadas | +2 h crédito | (4.5.1) |
| S2 borrador | 38 h | 2 h disponibles | Propuesta READY 2 h |
| S2 publicar (aceptar) | — | 0 disponible / 2 reservadas | Reserva `schedule_publish` |
| S2 disfrute validado | ~38 h reconciliadas | 0 / 0 / 2 consumidas | Consumo ledger |

## Tests

`tests/Feature/Workforce/ScheduleCompensationPhase452Test.php` (+ suite Workforce completa).

## Capturas

- `docs/workforce/captures-452/01-calendario-propuesta.png` — propuesta automática en la vista semanal
- `docs/workforce/captures-452/02-publicar-compensaciones.png` — revisión accept/discard al publicar
- `docs/workforce/captures-452/03-reserva-tras-publicar.png` — reserva `schedule_publish` en Bolsa
- `docs/workforce/captures-452/04-consumo-tras-validacion.png` — consumo tras evidencia de disfrute

## Limitaciones pendientes

- Festivos de calendario de empresa aún no tienen calendario dedicado; se detectan vía ausencias / permisos tipados.
- Consumo inequívoco exige casi todos los laborables reconciliados; casos mixtos quedan en confirmación humana (UI Bolsa o `forceHumanConfirm`).
- Cancelación de publicación completa (despublicar lote) no existe como acción de producto: la liberación ocurre al republicar la semana.
- 4.5.3 (liquidación económica) no iniciada.
- Migración no ejecutada en producción (solo local / tests / SQLite de captura).
