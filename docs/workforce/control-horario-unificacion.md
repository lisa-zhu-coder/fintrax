# Unificación Control horario

Reorganización de la UI administrativa de fichajes bajo un único módulo **Control horario**, sin duplicar lógica de dominio (Fases 4.1, 4.2, 4.3.8).

## Menú RR.HH.

- **Horarios y turnos** (separado)
- **Control horario** (submenu):
  - Validación de jornadas
  - Registro de fichajes
  - Incidencias y correcciones
  - Tablets
- Horas extras / nóminas / vacaciones sin cambios

## Rutas

| Ruta | Uso |
|------|-----|
| `GET /workforce/time-control` | Entrada; redirige a la primera pestaña permitida (prioriza Validación) |
| `GET /workforce/validations` | Pestaña Validación (legacy conservada) |
| `GET /workforce/workdays` | Pestaña Registros (legacy) |
| `GET /workforce/corrections` | Pestaña Incidencias (legacy) |
| `GET /workforce/devices` | Tablets (config dentro del menú) |

## Permisos

Sin nuevo permiso global. Cada pestaña exige el permiso ya existente:

- Validación → `hr.workforce_validations.view` (+ propose/reconcile/reopen para acciones)
- Registros / Incidencias → `hr.workforce_punches.view` (+ `correct` para solicitar/aprobar)
- Tablets → `hr.workforce_devices.manage`

Abrir Control horario no concede corregir ni validar.

## Contexto Validación ↔ Correcciones

Desde una fila de validación con jornada: enlace **Incidencia / corrección** con `return_to=validation` + store/week/employee/workday. Tras aprobar/rechazar se redirige a la misma semana con `focus_workday`.

## Capturas

- `docs/workforce/control-horario-dia.png`
- `docs/workforce/control-horario-noche.png`
