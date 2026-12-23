export type DirectorInfoVisibilityKey =
  | 'puntaje'
  | 'tipo_evento'
  | 'categoria'
  | 'fecha_fin'
  | 'jueces'
  | 'supervisores'

export type DirectorInfoVisibility = Record<DirectorInfoVisibilityKey, boolean>

export const DIRECTOR_INFO_VISIBILITY_KEYS: DirectorInfoVisibilityKey[] = [
  'puntaje',
  'tipo_evento',
  'categoria',
  'fecha_fin',
  'jueces',
  'supervisores',
]

export function defaultDirectorInfoVisibility(): DirectorInfoVisibility {
  return {
    puntaje: true,
    tipo_evento: true,
    categoria: true,
    fecha_fin: true,
    jueces: true,
    supervisores: true,
  }
}

export function normalizeDirectorInfoVisibility(
  raw?: Partial<DirectorInfoVisibility> | null,
): DirectorInfoVisibility {
  const defaults = defaultDirectorInfoVisibility()
  if (!raw) return defaults
  return {
    puntaje: raw.puntaje !== false,
    tipo_evento: raw.tipo_evento !== false,
    categoria: raw.categoria !== false,
    fecha_fin: raw.fecha_fin !== false,
    jueces: raw.jueces !== false,
    supervisores: raw.supervisores !== false,
  }
}

export function directorCanSee(
  visibility: Partial<DirectorInfoVisibility> | null | undefined,
  key: DirectorInfoVisibilityKey,
): boolean {
  return normalizeDirectorInfoVisibility(visibility)[key]
}

export function assignDirectorInfoVisibility(
  target: DirectorInfoVisibility,
  raw?: Partial<DirectorInfoVisibility> | null,
): void {
  const next = normalizeDirectorInfoVisibility(raw)
  target.puntaje = next.puntaje
  target.tipo_evento = next.tipo_evento
  target.categoria = next.categoria
  target.fecha_fin = next.fecha_fin
  target.jueces = next.jueces
  target.supervisores = next.supervisores
}
