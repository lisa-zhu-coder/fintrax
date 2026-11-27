# Validación final Fase 4.4.4 — Horas adicionales

Fecha: 2026-11-27 · Rama: `feature/workforce` · Sin commit/push/deploy.

## Resultado

**Fase 4.4.4 validada** en entorno aislado (SQLite + motor laboral real). Lista para cerrar y pasar a 4.5.

## 1. Archivos modificados / relevantes

| Archivo | Cambio |
|---------|--------|
| `app/Workforce/AdditionalHourCaseStatus.php` | Etiqueta `NONE` → **Sin horas adicionales** |
| `app/Services/Workforce/AdditionalHourAuthorizationService.php` | Snapshot con `residual_seconds` |
| `resources/views/workforce/admin/additional-hours/index.blade.php` | Establecimientos vacíos, residual parcial, motivo no listo |
| `resources/views/workforce/admin/additional-hours/show.blade.php` | Residual, diferencia informativa, motivos, enlaces Balance/Control |
| `tests/Feature/Workforce/AdditionalHoursPhase444Test.php` | Escenario 160/166/+6h + aserciones UI |
| `scripts/build_additional_hours_capture_db.php` | Escenario aislado vía motor (no inserts de balance) |
| `docs/workforce/captures-444/e2e-*.png` | Capturas E2E reales (DB aislada puerto 8013) |

## 2. Escenarios probados

| Escenario | Resultado |
|-----------|-----------|
| Detección 160h contractual / 166h computable / +6h candidatas | OK (motor) |
| Autorización completa 6h | OK (test) |
| Autorización parcial 4h + residual 2h explícito | OK (test + E2E) |
| Rechazo con motivo | OK (test) |
| Motivo obligatorio | OK |
| Doble autorización bloqueada | OK |
| Concurrencia / lock_version 409 | OK |
| Idempotencia + conflicto de clave | OK |
| Balance desactualizado bloquea | OK |
| Período cerrado bloquea; reapertura → outdated | OK |
| Permisos + alcance multi-tienda | OK |
| Empresas distintas no se mezclan | OK |
| Sin side-effects (overtime/expenses/payrolls/bolsa) | OK (0 filas) |
| Etiqueta «Sin horas adicionales» | OK (UI + test) |
| Establecimientos multi-tienda en listado | OK (Tienda Centro, Tienda Norte) |
| Jornadas provisionales no autorizables | OK |
| Contratos temporales / ausencias | OK (suite existente) |
| Decisiones históricas conservadas tras recálculo | OK (versionado) |

## 3–5. Resultados de autorización (escenario 160/166)

### Completa (test)
- Candidato: **6:00** · Autorizado: **6:00** · Residual: **0:00** · Estado: `authorized`

### Parcial (test + E2E real)
- Candidato: **6:00** · Autorizado: **4:00** · Residual: **2:00** · Estado: `partially_authorized`
- Decisión auditada: usuario, fecha, minutos, motivo
- Side-effects económicos: **0**

### Rechazo (test)
- Autorizado: **0:00** · Residual snapshot: **6:00** · Estado: `rejected`

## 6. Establecimientos

Listado y detalle muestran **Tienda Centro, Tienda Norte** cuando hay jornadas atribuibles. Si no hay tiendas: «Sin jornadas atribuibles».

## 7. Capturas

### E2E reales (DB aislada `storage/app/additional-hours-validation-444.sqlite`, `:8013`)

1. `docs/workforce/captures-444/e2e-01-lista-validacion-160-166.png` — listado +6h multi-tienda  
2. `docs/workforce/captures-444/e2e-02-detalle-validacion-160-166.png` — detalle 160/166  
3. `docs/workforce/captures-444/e2e-03-modal-parcial-4h.png` — modal parcial 240 min  
4. `docs/workforce/captures-444/e2e-04-parcial-residual-2h.png` — residual 2h + historial  

### Demos previas (no E2E de esta validación)

`01-lista-horas-adicionales.png` … `04-autorizacion-parcial.png` — capturas demo anteriores.

## 8. Suite Workforce

```
Tests: 254 deprecated (2363 assertions)
Failed: 0
```

Incluye `AdditionalHoursPhase444Test` (10 métodos). Las marcas «deprecated» son avisos PHP 8.5 de PDO, no fallos.

## 9. Limitaciones antes de 4.5

1. Las decisiones autorizadas **no** crean aún movimientos de bolsa, descansos compensatorios ni liquidaciones (correcto para 4.4.4; objetivo de 4.5).
2. Clasificación económica permanece en `pending` hasta 4.5.
3. Dashboard habitual puede fallar en la SQLite de captura (faltan tablas financieras); la UI de Horas adicionales funciona navegando a la ruta directa.
4. El entorno local habitual con empleados reales puede seguir mostrando diferencias negativas: no se modificó esa DB.
5. No se ejecutaron migraciones en producción.
