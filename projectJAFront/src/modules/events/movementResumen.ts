import type {
  EventoInscripcionMovimiento,
  EventoInscripcionMovimientoParticipante,
  EventoInscripcionMovimientoResumen,
} from '@/modules/events/types'

function servicesTotal(participant: EventoInscripcionMovimientoParticipante): number {
  return (participant.servicios ?? []).reduce(
    (sum, service) => sum + Number(service.valor_total),
    0,
  )
}

function previousMovement(
  movement: EventoInscripcionMovimiento,
  movements: EventoInscripcionMovimiento[],
): EventoInscripcionMovimiento | null {
  const ordered = [...movements].sort((left, right) => left.numero - right.numero)
  const index = ordered.findIndex((item) => item.id === movement.id)
  return index > 0 ? ordered[index - 1] : null
}

export function buildMovementResumen(
  movement: EventoInscripcionMovimiento,
  movements: EventoInscripcionMovimiento[] = [],
): EventoInscripcionMovimientoResumen {
  const stored = movement.cambios?.resumen
  if (stored?.filas) return stored

  const previous = previousMovement(movement, movements)
  const before = new Map((previous?.snapshot?.participantes ?? []).map((person) => [person.ref, person]))
  const isModification = Boolean(previous)
  const filas: EventoInscripcionMovimientoResumen['filas'] = []

  for (const person of movement.snapshot?.participantes ?? []) {
    const old = before.get(person.ref)
    before.delete(person.ref)
    const registration = Number(person.valor_inscripcion) - Number(old?.valor_inscripcion ?? 0)
    const insurance = Number(person.valor_seguro) - Number(old?.valor_seguro ?? 0)
    const services = servicesTotal(person) - (old ? servicesTotal(old) : 0)
    const metadataChanged = Boolean(old) && (
      old?.tipo !== person.tipo
      || old?.cargo_directiva !== person.cargo_directiva
      || Number(old?.descuento_porcentaje ?? 0) !== Number(person.descuento_porcentaje ?? 0)
    )
    const changed = !old
      || Math.abs(registration) >= 0.01
      || Math.abs(insurance) >= 0.01
      || Math.abs(services) >= 0.01
      || metadataChanged
    if (isModification && !changed) continue
    filas.push({
      ref: person.ref,
      nombre: person.nombre || person.identificacion || person.ref,
      tipo: person.tipo,
      valor_inscripcion: registration,
      valor_seguro: insurance,
      servicios: services,
      total: registration + insurance + services,
      cambio: !isModification ? 'actual' : old ? 'modificado' : 'nuevo',
    })
  }

  if (isModification) {
    for (const old of before.values()) {
      const services = servicesTotal(old)
      const total = Number(old.valor_inscripcion) + Number(old.valor_seguro) + services
      filas.push({
        ref: old.ref,
        nombre: old.nombre || old.identificacion || old.ref,
        tipo: old.tipo,
        valor_inscripcion: -Number(old.valor_inscripcion),
        valor_seguro: -Number(old.valor_seguro),
        servicios: -services,
        total: -total,
        cambio: 'retirado',
      })
    }
  }

  return {
    filas,
    total: Math.max(0, filas.reduce((sum, row) => sum + row.total, 0)),
  }
}
