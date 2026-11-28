# Fase 4.5.1 — Diseño: Bolsa de horas

Estado: **aprobado e implementado** (ver `phase451-hour-bank.md`).

Fuente de entrada: decisiones de **4.4.4** (`workforce_additional_hour_decisions` con `authorized_seconds > 0`).  
No reutiliza ni sustituye el módulo legacy `overtime_records`.

---

## 1. Objetivo

Gestionar horas autorizadas que, tras **clasificación y aptitud para compensación**, pueden:

1. Entrar en una bolsa por empleado/empresa.
2. Reservarse para un descanso compensatorio.
3. Consumirse al disfrutar el descanso (o liquidarse económicamente en subfases posteriores).
4. Auditarse de forma inmutable.

Fuera de 4.5.1 (subfases posteriores): liquidación a gasto/nómina, UI completa de pago, retirada del menú «Horas extras».

---

## 2. Reglas de producto (no negociables)

| # | Regla |
|---|--------|
| R1 | Autorizar en 4.4.4 **no** ingresa automáticamente en bolsa. |
| R2 | Hace falta clasificación laboral + marca explícita «apto para compensación». |
| R3 | Diferencias contractuales negativas **nunca** crean deuda automática en bolsa. |
| R4 | Programar un descanso en Horarios **no** descuenta saldo; solo **reserva** o no toca la bolsa hasta confirmación. |
| R5 | Las mismas horas no pueden usarse dos veces (idempotencia por origen + ledger). |
| R6 | No mutar fichajes originales ni balances de períodos cerrados. |
| R7 | Movimientos append-only; rectificaciones = nuevo movimiento compensatorio, no UPDATE. |
| R8 | Aislamiento estricto por `company_id` (empresa empleadora). |

---

## 3. Arquitectura propuesta

### 3.1 Tablas

```
workforce_hour_bank_accounts
  id, uuid, company_id, employee_id
  currency_unit = 'seconds'
  status: open | frozen | closed
  lock_version
  unique(company_id, employee_id)

workforce_hour_bank_movements   (ledger inmutable)
  id, uuid, company_id, employee_id, account_id
  direction: credit | debit | reserve | release | adjust
  movement_type:  (ver §3.2)
  seconds           -- siempre > 0; el signo lo da direction
  available_delta_seconds  -- efecto neto sobre saldo disponible
  reserved_delta_seconds   -- efecto neto sobre saldo reservado
  effective_on      -- fecha laboral de referencia
  source_type, source_id   -- polimórfico (decision, compensation, settlement…)
  source_fingerprint
  idempotency_key   unique(company_id, idempotency_key)
  reason, actor_user_id, recorded_at
  labor_period_id nullable
  snapshot JSON     -- copy de origen al registrar
  -- SIN updates de negocio; solo insert

workforce_hour_bank_balances_cache  (opcional, derivable)
  account_id
  available_seconds   -- sum(available_delta)
  reserved_seconds    -- sum(reserved_delta)
  as_of_movement_id
  recalculated_at
```

**Saldo disponible** = Σ `available_delta_seconds`  
**Saldo reservado** = Σ `reserved_delta_seconds`  
**Saldo total comprometible** = available + reserved (informativo)

No almacenar saldo mutable como fuente de verdad: el ledger manda; el cache se reconstruye.

### 3.2 Tipos de movimiento

| movement_type | direction | Efecto |
|---------------|-----------|--------|
| `credit_from_authorization` | credit | +available (entrada tras clasificación apta) |
| `reserve_for_compensation` | reserve | −available, +reserved |
| `release_reservation` | release | +available, −reserved (cancelar plan) |
| `consume_compensation` | debit | −reserved (disfrute confirmado) |
| `settle_to_payroll` / `settle_to_expense` | debit | −available (4.5.x) |
| `adjust_credit` / `adjust_debit` | adjust | rectificación auditada (motivo obligatorio) |
| `expire` / `forfeit` | debit | caducidad / renuncia (si política lo exige) |

### 3.3 Puente desde 4.4.4

```
AdditionalHourDecision (authorize | authorize_partial)
  → ClassificationService (humano + reglas policy)
       classification ∈ {overtime, complementary, irregular_distribution, other}
       compensation_eligible ∈ {true, false}
  → si eligible: HourBankCreditService::creditFromDecision(decision)
       idempotency_key = "credit:decision:{id}"
       source_fingerprint = decision.source_fingerprint
       seconds ≤ decision.authorized_seconds − ya_acreditados
```

Campos a añadir en decisión o tabla puente (aprobar en producto):

- `classification` (ya existe, hoy siempre `pending`)
- `compensation_eligible` (bool nullable hasta clasificar)
- `hour_bank_credited_seconds` (denormalizado) **o** consulta al ledger por `source_id`

### 3.4 Reservas y consumo (descansos compensatorios)

```
workforce_compensatory_rest_requests   (borrador 4.5.1 / 4.5.2)
  company_id, employee_id, store_id?
  requested_seconds, status: draft|reserved|enjoyed|cancelled|expired
  plan_absence_id / schedule link nullable
  hour_bank_reserve_movement_id
  hour_bank_consume_movement_id
```

Flujo:

1. RR.HH. o empleado solicita N horas de descanso compensatorio.
2. Sistema comprueba `available >= N`, crea movimiento `reserve`.
3. En Horarios se puede **enlazar** la reserva a una ausencia/bloque (no descuenta de nuevo).
4. Al **confirmar disfrute** (validación / cierre de jornada de descanso): `consume` sobre la reserva.
5. Si se cancela el plan antes de disfrutar: `release_reservation`.

**R4:** publicar un turno «descanso» sin reserva vinculada **no** mueve la bolsa.

### 3.5 Concurrencia y duplicados

- `accounts.lock_version` + `SELECT … FOR UPDATE` en crédito/reserva/consumo.
- `idempotency_key` único por empresa.
- Crédito acotado: no superar `authorized_seconds` de la decisión origen.
- Fingerprint: si la decisión queda obsoleta / caso `outdated`, no nuevos créditos; créditos ya hechos permanecen (ajustes solo con movimiento `adjust_*`).

### 3.6 Cierre de período

- Período cerrado: no nuevos créditos desde decisiones de ese período (salvo política explícita post-cierre — decisión de producto).
- Snapshot de cierre 4.4.4 ya incluye cases; 4.5.1 añadirá en snapshot `hour_bank` saldos/movimientos del período.
- Reapertura: **no** borra movimientos; marca cuentas/movimientos afectados como revisables si la política lo exige.

### 3.7 Integración futura

| Destino | Mecanismo |
|---------|-----------|
| Nóminas | movimiento `settle_to_payroll` + referencia a línea de nómina (sin escribir overtime_records) |
| Gastos | `settle_to_expense` + `expenses.id` |
| Horarios | FK opcional desde compensatory request → ausencia publicada |
| Legacy overtime | solo lectura histórica; migración opcional documentada, nunca silent merge |

### 3.8 Permisos propuestos

```
hr.workforce_hour_bank.view
hr.workforce_hour_bank.credit      # clasificar + ingresar
hr.workforce_hour_bank.reserve
hr.workforce_hour_bank.consume
hr.workforce_hour_bank.adjust      # rectificaciones
hr.workforce_hour_bank.settle      # 4.5.x liquidación
```

Alcance tienda: mismo criterio que 4.4.4 (acceso a tiendas implicadas del empleado/caso).

### 3.9 UI (borrador)

Menú RR.HH. → Horas y compensaciones → **Bolsa de horas** (separado de «Horas extras» y de «Horas adicionales»).

1. Listado saldos por empleado (disponible / reservado / total).
2. Detalle ledger + filtros.
3. Acción «Clasificar e ingresar» desde detalle de horas adicionales autorizadas.
4. Flujo «Reservar compensación» / historial de solicitudes.
5. Sin cards de pago en 4.5.1.

---

## 4. Ejemplos prácticos

### Ejemplo A — Entrada selectiva
- Ana: +6h autorizadas (4.4.4).
- RR.HH. clasifica 4h como `complementary` + aptas compensación → crédito 4h.
- 2h residuales quedan autorizadas pero **fuera** de bolsa (liquidación o rechazo a bolsa).

### Ejemplo B — Reserva y disfrute
- Saldo disponible 4h.
- Reserva 2h para el 15/12 → available 2h, reserved 2h.
- Se publica ausencia enlazada el 15/12 (bolsa sin cambio extra).
- Tras confirmar disfrute → reserved 0, available 2h, consume 2h en ledger.

### Ejemplo C — Cancelación de plan
- Reserva 2h; el turno se cancela antes → `release` → available recupera 2h.

### Ejemplo D — Sin doble uso
- Intento de segundo crédito con la misma `decision_id` → misma `idempotency_key` → no-op o 409.

### Ejemplo E — Diferencia negativa
- Balance −10h: caso 4.4.4 en «Sin horas adicionales»; **cero** movimientos de bolsa.

---

## 5. Decisiones de producto pendientes de aprobación

1. ¿La clasificación se hace en la misma pantalla de autorización 4.4.4 o en un paso posterior exclusivo de bolsa?
2. ¿Qué clasificaciones son aptas por defecto (`complementary` sí / `overtime` no / configurable por `LaborPolicy`)?
3. ¿Caducidad de saldo (meses, año natural, sin caducidad)?
4. ¿Se permiten saldos negativos alguna vez? (recomendación diseño: **no**).
5. ¿Quién puede reservar: solo RR.HH., también manager de tienda, empleado?
6. ¿El consumo exige jornada validada / ausencia aprobada / ambos?
7. ¿Créditos permitidos tras cierre de período laboral del mes origen?
8. ¿Factor de conversión descanso (1:1, 1.5:1) por convenio/policy?
9. ¿Migración opcional de `overtime_records` históricos a bolsa o coexistencia indefinida?
10. Naming UI: «Bolsa de horas» vs «Banco de horas» vs «Horas compensables».

---

## 6. Riesgos y dependencias

| Riesgo / dependencia | Mitigación |
|----------------------|------------|
| Doble pago (bolsa + overtime manual) | Bloquear/avisar si existe overtime en mismo período; no escribir overtime desde bolsa |
| Consumo por mera planificación | R4 + exigir confirmación de disfrute |
| Carreras en saldo | lock_version + FOR UPDATE + idempotency |
| Reapertura de período | movimientos inmutables; ajustes explícitos |
| Políticas laborales heterogéneas | `compensation_eligible` gobernado por `LaborPolicy` |
| Dependencia 4.4.4 | Solo decisiones `authorized` / `partially_authorized` con seconds > 0 |
| Dependencia Horarios / ausencias | Enlace opcional; bolsa usable sin plan si RR.HH. registra disfrute manual |
| Nóminas / gastos | Diferir a 4.5.2+; dejar `movement_type` preparado |
| Complejidad UI | Empezar por saldo + ledger + crédito desde 4.4.4 |

---

## 7. Plan de implementación sugerido (tras aprobación)

1. Migraciones cuentas + movimientos (+ cache opcional).
2. `HourBankLedgerService` (credit/reserve/release/consume/adjust) + tests.
3. UI clasificación/aptitud + crédito desde caso 4.4.4.
4. UI saldo/ledger.
5. Compensatory requests + enlace Horarios (4.5.2).
6. Liquidaciones (4.5.3).

**No implementar hasta aprobación explícita de este diseño.**
