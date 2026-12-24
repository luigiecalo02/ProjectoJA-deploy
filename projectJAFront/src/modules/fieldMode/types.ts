import type {
  ClubEvent,
  JudgeBoard,
  JudgeCalificacion,
  JudgeClub,
  JudgeSubevento,
} from '@/modules/events/types'

export type FieldOutboxStatus = 'pending' | 'syncing' | 'failed'

export interface FieldActivitySlice {
  actividad_id: number
  subevento_id: number
  subevento: JudgeSubevento
  actividad: JudgeSubevento
  clubes: JudgeClub[]
}

export interface FieldEventPack {
  event: ClubEvent
  board: JudgeBoard
  activities: FieldActivitySlice[]
  downloaded_at?: string | null
}

export interface FieldOfflinePack {
  downloaded_at: string
  events: FieldEventPack[]
}

export interface FieldPackRecord {
  userId: number
  downloadedAt: string
  pack: FieldOfflinePack
  deviceId?: string
  deviceLabel?: string
}

export interface FieldUploadLog {
  id: string
  userId: number
  rootEventId: number
  kind: 'score' | 'photo'
  uploadedAt: string
}

export interface FieldScorePayload {
  organizacion_id: number
  puntaje_obtenido?: number | null
  observaciones?: string | null
  criterios?: Array<{ criterio_evaluacion_id: number; puntos: number }>
  puesto_entrega?: string | null
  tiempo_entrega?: string | null
  resultado_obtenido?: number | null
  puntos_participacion?: number | null
  notificar?: boolean
}

export interface FieldOutboxItem {
  id: string
  userId: number
  rootEventId: number
  actividadId: number
  payload: FieldScorePayload
  status: FieldOutboxStatus
  error?: string | null
  createdAt: string
  updatedAt: string
}

export interface FieldOptimisticScore {
  calificacion: JudgeCalificacion
}

export type FieldPhotoStatus = 'pending' | 'syncing' | 'failed'

export interface FieldPhotoOutboxItem {
  id: string
  userId: number
  rootEventId: number
  actividadId: number
  organizacionId: number
  blob: Blob
  fileName: string
  mimeType: string
  titulo: string | null
  status: FieldPhotoStatus
  error?: string | null
  createdAt: string
  updatedAt: string
}
