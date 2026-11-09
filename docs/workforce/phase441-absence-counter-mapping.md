# Fase 4.4.1 — Mapeo inicial `counter_group`

Migración aditiva `2026_11_08_141000_extend_workforce_absence_types_for_counter_groups`.

## Definición de contador

Cobertura de jornada (obligación), **no** fichaje real, trabajo efectivo automático ni nómina.

| Grupo | Efecto |
|-------|--------|
| `included` | Aporta minutos al contador (`covers_scheduled_obligation = true`) |
| `excluded` | No aporta; si no justificada puede generar diferencia |
| `neutral` | No suma ni genera deuda por sí sola (`covers_scheduled_obligation = false`) |

## Reglas de mapeo (sin inferir por nombre)

1. `covers_scheduled_obligation = true` → `included`, `review_status = ok`
2. Bloque de ausencia + no justificada → `excluded`, `ok`
3. `requires_labor_review` → `neutral`, `needs_review`
4. Resto → `neutral`, `needs_review`

`remuneration_treatment` inicial: `employer_paid` solo si `is_paid_by_employer`; si no, `unknown`.

## Compatibilidad

- `ScheduleCoverageService` prioriza `counter_group`.
- Neutral no reduce a un booleano único: se conserva el ternario.
- Publicar overrides en `workforce_absence_type_rules` no reescribe bloques históricos de planificación.
