import { api } from '@/services/api'
import type { ApiEnvelope } from '@/types/api'
import type { PublicFormSettings } from '@/services/clubInscripcionService'

export const publicFormSettingsService = {
  async get(): Promise<PublicFormSettings> {
    const { data } = await api.get<ApiEnvelope<PublicFormSettings>>('/api/v1/settings/public-form')
    return data.data
  },

  async update(payload: PublicFormSettings): Promise<PublicFormSettings> {
    const { data } = await api.put<ApiEnvelope<PublicFormSettings>>('/api/v1/settings/public-form', payload)
    return data.data
  },
}
