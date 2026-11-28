<?php

namespace App\Services\Workforce;

use App\Workforce\PunchIntent;
use App\Workforce\PunchType;
use App\Workforce\WorkdayStatus;

/**
 * Motor puro de transiciones. Misma lógica para online (Laravel) y offline (PWA).
 * Contrato de conformidad: docs/workforce/state-machine-contract.json
 */
final class PunchStateMachine
{
    public function resolve(string $currentStatus, string $intent): PunchTransitionResult
    {
        $status = $currentStatus !== '' ? $currentStatus : WorkdayStatus::NONE;

        return match ($intent) {
            PunchIntent::ARRIVAL => $this->onArrival($status),
            PunchIntent::DEPARTURE => $this->onDeparture($status),
            PunchIntent::DEPARTURE_BREAK => $this->onDepartureBreak($status),
            PunchIntent::DEPARTURE_END => $this->onDepartureEnd($status),
            default => PunchTransitionResult::reject('invalid_intent', 'Operación no reconocida.'),
        };
    }

    /**
     * Aplica un tipo de evento ya conocido (p. ej. sync offline con type fijado).
     */
    public function applyEvent(string $currentStatus, string $eventType): PunchTransitionResult
    {
        $status = $currentStatus !== '' ? $currentStatus : WorkdayStatus::NONE;

        return match ($eventType) {
            PunchType::CLOCK_IN => $status === WorkdayStatus::NONE || $status === WorkdayStatus::CLOSED
                ? PunchTransitionResult::accept(PunchType::CLOCK_IN, WorkdayStatus::WORKING, opensNewWorkday: true)
                : PunchTransitionResult::reject('duplicate_clock_in', 'Entrada ya registrada.'),
            PunchType::BREAK_START => $status === WorkdayStatus::WORKING
                ? PunchTransitionResult::accept(PunchType::BREAK_START, WorkdayStatus::ON_BREAK)
                : PunchTransitionResult::reject('invalid_break_start', 'No se puede iniciar descanso en este estado.'),
            PunchType::BREAK_END => $status === WorkdayStatus::ON_BREAK
                ? PunchTransitionResult::accept(PunchType::BREAK_END, WorkdayStatus::WORKING)
                : PunchTransitionResult::reject('invalid_break_end', 'No hay descanso activo.'),
            PunchType::CLOCK_OUT => $status === WorkdayStatus::WORKING
                ? PunchTransitionResult::accept(PunchType::CLOCK_OUT, WorkdayStatus::CLOSED, closesWorkday: true)
                : ($status === WorkdayStatus::ON_BREAK
                    ? PunchTransitionResult::reject('must_return_from_break', 'Debes regresar del descanso.')
                    : PunchTransitionResult::reject('clock_out_without_open', 'Salida sin entrada previa.')),
            default => PunchTransitionResult::reject('invalid_event_type', 'Tipo de evento no válido.'),
        };
    }

    private function onArrival(string $status): PunchTransitionResult
    {
        if ($status === WorkdayStatus::NONE || $status === WorkdayStatus::CLOSED) {
            // CLOSED: no reabre; abre UNA NUEVA jornada
            return PunchTransitionResult::accept(
                PunchType::CLOCK_IN,
                WorkdayStatus::WORKING,
                opensNewWorkday: true,
            );
        }

        if ($status === WorkdayStatus::WORKING) {
            return PunchTransitionResult::reject('duplicate_clock_in', 'Entrada ya registrada.');
        }

        if ($status === WorkdayStatus::ON_BREAK) {
            return PunchTransitionResult::accept(PunchType::BREAK_END, WorkdayStatus::WORKING);
        }

        return PunchTransitionResult::reject('invalid_state', 'Estado de jornada no válido.');
    }

    private function onDeparture(string $status): PunchTransitionResult
    {
        if ($status === WorkdayStatus::NONE || $status === WorkdayStatus::CLOSED) {
            return PunchTransitionResult::reject('clock_out_without_open', 'Salida sin entrada previa.');
        }

        if ($status === WorkdayStatus::WORKING) {
            return PunchTransitionResult::choice(
                [PunchIntent::DEPARTURE_BREAK, PunchIntent::DEPARTURE_END],
                '¿Descanso o fin de turno?'
            );
        }

        if ($status === WorkdayStatus::ON_BREAK) {
            return PunchTransitionResult::reject('must_return_from_break', 'Debes regresar del descanso.');
        }

        return PunchTransitionResult::reject('invalid_state', 'Estado de jornada no válido.');
    }

    private function onDepartureBreak(string $status): PunchTransitionResult
    {
        if ($status === WorkdayStatus::WORKING) {
            return PunchTransitionResult::accept(PunchType::BREAK_START, WorkdayStatus::ON_BREAK);
        }

        return PunchTransitionResult::reject('invalid_break_start', 'No se puede iniciar descanso en este estado.');
    }

    private function onDepartureEnd(string $status): PunchTransitionResult
    {
        if ($status === WorkdayStatus::WORKING) {
            return PunchTransitionResult::accept(
                PunchType::CLOCK_OUT,
                WorkdayStatus::CLOSED,
                closesWorkday: true,
            );
        }

        if ($status === WorkdayStatus::ON_BREAK) {
            return PunchTransitionResult::reject('must_return_from_break', 'Debes regresar del descanso.');
        }

        return PunchTransitionResult::reject('clock_out_without_open', 'Salida sin entrada previa.');
    }
}
