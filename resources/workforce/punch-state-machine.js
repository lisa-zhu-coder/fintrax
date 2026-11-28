/**
 * Motor de estados Workforce (espejo de App\Services\Workforce\PunchStateMachine).
 * Contrato: docs/workforce/state-machine-contract.json
 * Uso futuro en la PWA; Laravel sigue siendo la autoridad definitiva.
 */
export const WorkdayStatus = Object.freeze({
  NONE: 'none',
  WORKING: 'working',
  ON_BREAK: 'on_break',
  CLOSED: 'closed',
});

export const PunchIntent = Object.freeze({
  ARRIVAL: 'arrival',
  DEPARTURE: 'departure',
  DEPARTURE_BREAK: 'departure_break',
  DEPARTURE_END: 'departure_end',
});

export const PunchType = Object.freeze({
  CLOCK_IN: 'clock_in',
  BREAK_START: 'break_start',
  BREAK_END: 'break_end',
  CLOCK_OUT: 'clock_out',
});

function accept(eventType, nextStatus, extras = {}) {
  return { ok: true, event_type: eventType, next_status: nextStatus, opens_new_workday: false, closes_workday: false, ...extras };
}

function reject(errorCode, errorMessage = '') {
  return { ok: false, error_code: errorCode, error_message: errorMessage, requires_choice: false };
}

function choice(allowedIntents, errorMessage) {
  return { ok: false, error_code: 'choice_required', error_message: errorMessage, requires_choice: true, allowed_intents: allowedIntents };
}

export function resolve(currentStatus, intent) {
  const status = currentStatus || WorkdayStatus.NONE;

  if (intent === PunchIntent.ARRIVAL) {
    if (status === WorkdayStatus.NONE || status === WorkdayStatus.CLOSED) {
      return accept(PunchType.CLOCK_IN, WorkdayStatus.WORKING, { opens_new_workday: true });
    }
    if (status === WorkdayStatus.WORKING) return reject('duplicate_clock_in', 'Entrada ya registrada.');
    if (status === WorkdayStatus.ON_BREAK) return accept(PunchType.BREAK_END, WorkdayStatus.WORKING);
    return reject('invalid_state');
  }

  if (intent === PunchIntent.DEPARTURE) {
    if (status === WorkdayStatus.NONE || status === WorkdayStatus.CLOSED) {
      return reject('clock_out_without_open', 'Salida sin entrada previa.');
    }
    if (status === WorkdayStatus.WORKING) {
      return choice([PunchIntent.DEPARTURE_BREAK, PunchIntent.DEPARTURE_END], '¿Descanso o fin de turno?');
    }
    if (status === WorkdayStatus.ON_BREAK) return reject('must_return_from_break', 'Debes regresar del descanso.');
    return reject('invalid_state');
  }

  if (intent === PunchIntent.DEPARTURE_BREAK) {
    if (status === WorkdayStatus.WORKING) return accept(PunchType.BREAK_START, WorkdayStatus.ON_BREAK);
    return reject('invalid_break_start');
  }

  if (intent === PunchIntent.DEPARTURE_END) {
    if (status === WorkdayStatus.WORKING) {
      return accept(PunchType.CLOCK_OUT, WorkdayStatus.CLOSED, { closes_workday: true });
    }
    if (status === WorkdayStatus.ON_BREAK) return reject('must_return_from_break', 'Debes regresar del descanso.');
    return reject('clock_out_without_open', 'Salida sin entrada previa.');
  }

  return reject('invalid_intent');
}

export function applyEvent(currentStatus, eventType) {
  const status = currentStatus || WorkdayStatus.NONE;
  if (eventType === PunchType.CLOCK_IN) {
    if (status === WorkdayStatus.NONE || status === WorkdayStatus.CLOSED) {
      return accept(PunchType.CLOCK_IN, WorkdayStatus.WORKING, { opens_new_workday: true });
    }
    return reject('duplicate_clock_in', 'Entrada ya registrada.');
  }
  if (eventType === PunchType.BREAK_START) {
    return status === WorkdayStatus.WORKING
      ? accept(PunchType.BREAK_START, WorkdayStatus.ON_BREAK)
      : reject('invalid_break_start');
  }
  if (eventType === PunchType.BREAK_END) {
    return status === WorkdayStatus.ON_BREAK
      ? accept(PunchType.BREAK_END, WorkdayStatus.WORKING)
      : reject('invalid_break_end');
  }
  if (eventType === PunchType.CLOCK_OUT) {
    if (status === WorkdayStatus.WORKING) {
      return accept(PunchType.CLOCK_OUT, WorkdayStatus.CLOSED, { closes_workday: true });
    }
    if (status === WorkdayStatus.ON_BREAK) return reject('must_return_from_break', 'Debes regresar del descanso.');
    return reject('clock_out_without_open', 'Salida sin entrada previa.');
  }
  return reject('invalid_event_type');
}
