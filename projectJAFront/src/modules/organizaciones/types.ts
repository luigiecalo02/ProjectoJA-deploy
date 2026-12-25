export interface TipoOrganizacion {
  id: number
  tipo_organizacion_padre_id?: number | null
  nombre: string
  descripcion?: string | null
  estado?: boolean
}

export interface UbicacionRef {
  id: number
  nombre: string
}

export interface PaisOption {
  id: number
  codigo?: string | null
  nombre: string
  label?: string
}

export interface DepartamentoOption {
  id: number
  pais_id: number
  codigo?: string | null
  nombre: string
  label?: string
  pais_nombre?: string | null
}

export interface CiudadOption {
  id: number
  departamento_id: number
  codigo?: string | null
  nombre: string
  label?: string
  departamento_nombre?: string | null
}

export interface OrganizacionParentRef {
  id: number
  nombre: string
}

export interface Organizacion {
  id: number
  organizacion_padre_id: number | null
  tipo_organizacion_id: number
  pais_id: number | null
  departamento_id: number | null
  ciudad_id: number | null
  nombre: string
  codigo: string | null
  direccion: string | null
  telefono: string | null
  correo: string | null
  estado: boolean
  estado_aprobacion?: 'pendiente' | 'aprobada' | 'rechazada'
  revision_observacion?: string | null
  fecha_creacion?: string | null
  fecha_actualizacion?: string | null
  tipo?: { id: number; nombre: string } | null
  padre?: OrganizacionParentRef | null
  pais?: UbicacionRef | null
  departamento?: UbicacionRef | null
  ciudad?: UbicacionRef | null
  departamentos?: DepartamentoOption[]
  ciudades?: CiudadOption[]
  hijas?: OrganizacionParentRef[]
}

export interface OrganizacionTreeNode {
  id: number
  nombre: string
  codigo: string | null
  tipo_organizacion_id: number
  tipo_nombre?: string | null
  organizacion_padre_id: number | null
  estado: boolean
  estado_aprobacion?: 'pendiente' | 'aprobada' | 'rechazada'
  pais_nombre?: string | null
  departamento_nombre?: string | null
  ciudad_nombre?: string | null
  children: OrganizacionTreeNode[]
}

export interface OrganizacionParentOption {
  id: number
  nombre: string
  codigo: string | null
  tipo_organizacion_id: number
  tipo_nombre?: string | null
  organizacion_padre_id: number | null
  pais_id?: number | null
  departamento_id?: number | null
  ciudad_id?: number | null
  pais_nombre?: string | null
  departamento_nombre?: string | null
  ciudad_nombre?: string | null
  departamentos?: DepartamentoOption[]
  ciudades?: CiudadOption[]
}

export interface OrganizacionDeletePreviewPersona {
  id: number
  nombre: string
}

export interface OrganizacionDeletePreview {
  puede_eliminar: boolean
  tiene_hijas: boolean
  club: { id: number; nombre: string } | null
  eliminara_club: boolean
  integrantes: OrganizacionDeletePreviewPersona[]
  personas: OrganizacionDeletePreviewPersona[]
  usuarios: OrganizacionDeletePreviewPersona[]
  mensaje: string | null
}

export interface OrganizacionBulkDeleteItem extends OrganizacionDeletePreview {
  id: number
  nombre: string
  hijas: Array<{ id: number; nombre: string }>
}

export interface OrganizacionBulkDeletePreview {
  eliminables: OrganizacionBulkDeleteItem[]
  bloqueadas: OrganizacionBulkDeleteItem[]
}

export interface OrganizacionBulkDeleteResult {
  eliminadas: Array<{ id: number; nombre: string }>
  bloqueadas: OrganizacionBulkDeleteItem[]
}

export interface OrganizacionFormPayload {
  organizacion_padre_id?: number | null
  tipo_organizacion_id: number
  pais_id?: number | null
  pais_nombre?: string | null
  departamento_id?: number | null
  departamento_nombre?: string | null
  departamento_ids?: number[]
  departamento_nombres?: string[]
  ciudad_id?: number | null
  ciudad_ids?: number[]
  ciudad_nombre?: string | null
  nombre: string
  direccion?: string | null
  telefono?: string | null
  correo?: string | null
  estado?: boolean
}

/** IDs alineados con OrganizacionCatalogSeeder */
export const TIPO_UNION = 1
export const TIPO_ASOCIACION = 2
export const TIPO_DISTRITO = 3
export const TIPO_IGLESIA = 4
export const TIPO_CLUB = 5
/** IDs actuales en BD (pueden variar; el filtro de padre usa tipo_organizacion_padre_id). */
/** IDs históricos: ya no son tipos de catálogo; se conservan para audiencia de eventos. */
export const TIPO_AVENTUREROS = 6
export const TIPO_CONQUISTADORES = 7
export const TIPO_GUIAS_MAYORES = 8
export const TIPO_ZONA = 9

export const TIPOS_HIJO_CLUB = [TIPO_AVENTUREROS, TIPO_CONQUISTADORES, TIPO_GUIAS_MAYORES] as const

export function esTipoOrganizacionDeCatalogo(tipo: { id: number; nombre?: string | null }): boolean {
  if ((TIPOS_HIJO_CLUB as readonly number[]).includes(tipo.id)) return false
  const nombre = (tipo.nombre || '').toLowerCase()
  return !/(aventurer|conquistador|gu[ií]as?\s*mayor)/i.test(nombre)
}

/** Unión → Asociación → Zona → Distrito → Iglesia → Club */
export const ORDEN_TIPO_CATALOGO = [
  TIPO_UNION,
  TIPO_ASOCIACION,
  TIPO_ZONA,
  TIPO_DISTRITO,
  TIPO_IGLESIA,
  TIPO_CLUB,
] as const

export function ordenTipoCatalogo(tipoId: number): number {
  const index = (ORDEN_TIPO_CATALOGO as readonly number[]).indexOf(tipoId)
  return index === -1 ? 99 : index
}

export function ordenarTiposCatalogo<T extends { id: number }>(tipos: T[]): T[] {
  return [...tipos].sort((a, b) => ordenTipoCatalogo(a.id) - ordenTipoCatalogo(b.id))
}
export const TIPOS_HEREDAN_UBICACION = [
  TIPO_ASOCIACION,
  TIPO_ZONA,
  TIPO_DISTRITO,
  TIPO_IGLESIA,
  TIPO_CLUB,
  ...TIPOS_HIJO_CLUB,
] as const
export const TIPOS_HEREDAN_UBICACION_COMPLETA = [
  TIPO_CLUB,
  ...TIPOS_HIJO_CLUB,
] as const
