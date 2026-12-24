export const SUBEVENT_ESTADO_PUBLICADO = 'publicado'
export const SUBEVENT_ESTADO_PREPARACION = 'borrador'
export const SUBEVENT_ESTADO_DESHABILITADO = 'deshabilitado'

export function isSubeventPreparation(estado?: string | null): boolean {
  return estado === SUBEVENT_ESTADO_PREPARACION
}

export function isSubeventHiddenFromClub(estado?: string | null): boolean {
  return estado === SUBEVENT_ESTADO_DESHABILITADO
}

export function subeventEstadoIsActive(estado?: string | null): boolean {
  return estado === SUBEVENT_ESTADO_PUBLICADO
}

export function subeventEstadoLabelKey(
  estado?: string | null,
): 'events.estadoPublicado' | 'events.estadoDeshabilitado' | 'events.estadoBorrador' {
  if (estado === SUBEVENT_ESTADO_PUBLICADO) return 'events.estadoPublicado'
  if (estado === SUBEVENT_ESTADO_DESHABILITADO) return 'events.estadoDeshabilitado'
  return 'events.estadoBorrador'
}

export function subeventEstadoPillClass(
  estado?: string | null,
): 'is-active' | 'is-disabled' | 'is-draft' {
  if (estado === SUBEVENT_ESTADO_PUBLICADO) return 'is-active'
  if (estado === SUBEVENT_ESTADO_DESHABILITADO) return 'is-disabled'
  return 'is-draft'
}
