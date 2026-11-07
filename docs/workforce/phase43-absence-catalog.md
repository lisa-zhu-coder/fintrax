# Fase 4.3 — Catálogo de ausencias y clasificación laboral

Documento de clasificación **prudente**. No codifica automáticamente derechos de remuneración ni duración: el convenio aplicable y la Fase 4.4 validan el cálculo definitivo.

## Fuentes oficiales de referencia (sin sustituir al convenio)

- Estatuto de los Trabajadores (BOE): permisos retribuidos (art. 37), vacaciones (art. 38), jornada y descansos.
- LGSS / Seguridad Social: incapacidad temporal y prestaciones asociadas.
- Normativa de nacimiento y cuidado de menor / adopción (permisos y suspensiones).
- Derecho de huelga y efectos en la relación laboral (revisión caso a caso).

## Metadatos del tipo (base para 4.4, sin cálculo automático aún)

| Campo / alias | Uso en 4.3 |
|---|---|
| `covers_scheduled_obligation` (= counts_as_planned_time) | Si la ausencia cubre obligación contractual planificada |
| `is_justified` | Justificada / no justificada |
| `is_paid_by_employer` (= is_paid) | Orientativo; no genera nómina |
| `requires_documentation` | Flag para revisión / adjuntos futuros |
| `default_coverage_mode` | `day` / `half` / `custom` — valor por defecto del editor |

## Principio fundamental

No confundir:

| Concepto | Significado en Fintrax 4.3 |
|----------|----------------------------|
| Horas efectivamente trabajadas / fichadas | Eventos de terminal / capa efectiva 4.2 |
| Horas planificadas | Slots de turno en el calendario |
| Horas justificadas | Ausencia con `is_justified=true` |
| Horas que cubren obligación | `covers_scheduled_obligation=true` |
| Horas retribuidas por empresa | `is_paid_by_employer=true` (orientativo; no paga nómina) |
| Trabajo efectivo en planificación | `counts_as_effective_work=true` (formación, reunión, etc.) |

## Grupos

### 1. Bloques de ausencia (siempre gris en calendario)

`is_absence_block=true`. Color UI fijo gris; se diferencian por nombre/icono.

Incluye: IT/baja, accidente laboral, enfermedad profesional, injustificada, autorizadas, asuntos propios, duelo, matrimonio, fuerza mayor, deber público, nacimiento/cuidado, adopción, cuidadores, hospitalización, mudanza, pruebas médicas, permiso sin sueldo, vacaciones, descansos, festivos, reducción de jornada, huelga, excedencia, suspensión, funciones sindicales, etc.

### 2. Actividades laborales (no gris de ausencia)

`is_absence_block=false`, `counts_as_effective_work=true`: formación, reunión, teletrabajo, guardia (cuando sea trabajo). Preferible modelarlas como turno o evento laboral, no como “falta”.

### 3. Situaciones administrativas

Requieren `requires_labor_review=true`: despido, finiquito, incapacidad permanente, cierre temporal. No generan cómputo automático de paga.

## Ejemplos de cobertura (ScheduleCoverageService)

### Baja médica (IT)

Empleado 40 h/sem (5×8). Trabaja L/M/V; IT miércoles–jueves:

- 24 h trabajo efectivo planificado (días con turno trabajable).
- 16 h cubiertas por IT (`covers_scheduled_obligation`, no `counts_as_effective_work`).
- 40 h obligación planificada cubierta.
- 0 h injustificadas.
- 0 h extras por la baja.
- Las 16 h **no** se añaden a fichajes reales.

### Ausencia injustificada

Jornada de 8 h el miércoles, no trabaja:

- 0 h efectivas.
- 0 h justificadas.
- 8 h no cubiertas + incidencia administrativa.
- Sin descuento automático de nómina.

### Descanso semanal / festivo

No inventar 8 h ficticias. El festivo retribuido afecta obligación según flags; evitar doble cómputo con vacaciones.

## Relación con vacaciones Fintrax

El módulo `employee_vacation_days` sigue siendo la fuente de vacaciones de RR.HH. El tipo `vacation` puede enlazar `vacation_day_id` y detectar conflictos; no duplica el CRUD de vacaciones.

## Versionado de reglas

`workforce_absence_type_rules` permite overrides por empresa y fechas de vigencia con `source_note` (BOE/SS/convenio). La política definitiva de trabajo efectivo se valida en Fase 4.4.
