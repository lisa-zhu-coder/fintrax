# Karen Demo — Bolsa de horas y compensación (entorno aislado)

Demo local para experimentar el flujo completo de horas adicionales → bolsa → compensación desde Horarios, **sin tocar datos reales** ni `database/database.sqlite`.

## Arranque

```bash
# Regenerar SQLite aislado (stage ready = 2 h disponibles, semana 38 h planificada sin publicar)
php scripts/build_karen_demo_hour_bank.php --stage=ready

# Servir SOLO con variables de entorno (no modifica .env)
DB_CONNECTION=sqlite \
DB_DATABASE="$PWD/storage/app/karen-demo-hour-bank.sqlite" \
APP_ENV=local \
php artisan serve --host=127.0.0.1 --port=8016
```

Stages opcionales: `ready` | `published` | `consumed`.

## Acceso

| Campo | Valor |
|-------|-------|
| URL base | http://127.0.0.1:8016 |
| Usuario | `demo.karen.bolsa` |
| Contraseña | `demo-karen-bolsa` |
| Empresa | Empresa Demo Bolsa |
| Empleada | Karen Demo (id=1) |
| Establecimiento | Tienda Demo Compensaciones (id=1) |

**Importante:** no uses el `php artisan serve` habitual del puerto 8000 (apunta a la BD real). Solo el proceso con `DB_DATABASE=…/karen-demo-hour-bank.sqlite` en el puerto **8016**.

## Rutas útiles

1. Horas adicionales: http://127.0.0.1:8016/workforce/additional-hours/1  
2. Bolsa de horas: http://127.0.0.1:8016/workforce/hour-bank/employees/1  
3. Horarios (semana compensación): http://127.0.0.1:8016/workforce/schedules?store_id=1&week=2026-12-07  

El Dashboard puede fallar en este stub (faltan columnas financieras); usa las URLs de workforce anteriores.

## Pasos para reproducir

### A. Estado inicial (`--stage=ready`)

Tras el seed ya están hechos, vía servicios reales:

- Semana previa: 42 h validadas → diferencia +2 h → autorización → clasificación → acreditación en bolsa.
- Semana `2026-12-07`: plan 38 h (contrato 40 h), sin vacaciones que justifiquen la reducción.
- Saldo: **Disponible 2:00 · Reservado 0:00 · Consumido 0:00**.
- Gastos / nóminas / overtime = 0.

Comprobar en UI:

1. Horas adicionales → caso autorizado y acreditado.
2. Bolsa → disponible 2:00, movimiento de acreditación.
3. Horarios → propuesta de compensación de 2 h al publicar.

### B. Publicar y reservar

1. Abrir Horarios y turnos (semana 07/12/2026).
2. Publicación múltiple → aceptar propuesta de compensación 2 h.
3. Confirmar publicación.
4. Bolsa: **Disponible 0:00 · Reservado 2:00 · Consumido 0:00**.

Equivalente por script: `--stage=published`.

### C. Consumir (disfrute)

1. Bolsa → reserva «Horarios» → rellenar evidencia → **Consumir**.
2. Resultado: **Disponible 0:00 · Reservado 0:00 · Consumido 2:00**.
3. Historial conserva acreditación + reserva + consumo (ledger inmutable).
4. No se alteran fichajes originales.

Equivalente por script: `--stage=consumed`.

## Capturas reales (sesión de navegador)

Directorio: `docs/workforce/captures-karen-demo/`

| # | Archivo | Qué muestra |
|---|---------|-------------|
| 1 | `01-horas-adicionales.png` | Caso de horas adicionales de Karen Demo |
| 2 | `02-bolsa-disponible.png` | Bolsa con 2:00 disponibles |
| 3 | `03-horario-38h-propuesta.png` | Semana 38 h + propuesta de compensación |
| 4 | `04-publicar-propuesta.png` | Modal de publicación aceptando 2 h |
| 5 | `05-reserva-tras-publicar.png` | Disponible 0 / Reservado 2 |
| 6 | `06-consumo-historial.png` | Consumido 2 + historial completo |

Son capturas de la sesión en vivo sobre el SQLite aislado; no son mocks estáticos.

## Seguridad de esta demo

- Empleada y empresa 100 % ficticias (Karen Demo / Empresa Demo Bolsa).
- SQLite: `storage/app/karen-demo-hour-bank.sqlite` (el script aborta si se apunta a `database.sqlite`).
- Sin cambios permanentes a `.env`.
- Sin migraciones en producción.
- Sin gastos, nóminas ni pagos generados.
- Sin commit / push / deploy en este trabajo.

## Disponible vs pendiente

### Disponible (demostrable ahora)

- Detección / autorización / clasificación / acreditación vía servicios.
- UI Bolsa (saldos + ledger + liberar/consumir con evidencia).
- Propuesta de compensación al publicar desde Horarios.
- Reserva automática al aceptar y publicar.
- Consumo manual autorizado con evidencia (UI o servicio).
- Ledger inmutable (ajustes solo como movimientos nuevos).

### Pendiente / parcial

- **Automatización 4.5.2 de consumo tras disfrute** (p. ej. al conciliar/validar la semana sin fichajes faltantes): el consumo automático post-disfrute puede no estar cableado de extremo a extremo; hoy se demuestra el **consumo autorizado desde Bolsa** (y el stage `consumed` del script). No inventar automatización ausente.
- 4.5.3 (fuera de alcance de esta demo).
- Dashboard financiero en el stub demo (usar rutas workforce).
