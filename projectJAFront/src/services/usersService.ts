import { api } from '@/services/api'
import type { ApiEnvelope, PaginationMeta } from '@/types/api'
import type { User } from '@/modules/auth/types'
import type { RoleOption, UserFormPayload, UserListParams } from '@/modules/users/types'

export interface UsersPage {
  items: User[]
  pagination: PaginationMeta | null
}

export const usersService = {
  async exportExcel(params: UserListParams = {}): Promise<void> {
    try {
      const response = await api.get<Blob>('/api/v1/users/export', {
        params: {
          q: params.search || undefined,
          is_active: params.is_active === null ? undefined : params.is_active,
          organizacion_id: params.organizacion_id || undefined,
          tipo_club: params.tipo_club || undefined,
          role: params.role || undefined,
        },
        responseType: 'blob',
        timeout: 120000,
        headers: { Accept: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' },
      })
      const header = String(response.headers['content-disposition'] ?? '')
      const utfName = header.match(/filename\*=UTF-8''([^;]+)/i)?.[1]
      const asciiName = header.match(/filename="?([^"]+)"?/i)?.[1]
      const filename = decodeURIComponent(utfName || asciiName || 'usuarios.xlsx')
      const url = URL.createObjectURL(response.data)
      const link = document.createElement('a')
      link.href = url
      link.download = filename
      link.click()
      URL.revokeObjectURL(url)
    } catch (error) {
      if (error && typeof error === 'object' && 'response' in error) {
        const response = (error as { response?: { data?: unknown } }).response
        if (response?.data instanceof Blob) {
          try {
            response.data = JSON.parse(await response.data.text())
          } catch {
            /* keep blob if the error body is not JSON */
          }
        }
      }
      throw error
    }
  },

  async list(params: UserListParams = {}): Promise<UsersPage> {
    const { data } = await api.get<ApiEnvelope<User[]>>('/api/v1/users', {
      params: {
        page: params.page,
        per_page: params.per_page,
        q: params.search || undefined,
        is_active: params.is_active === null ? undefined : params.is_active,
        organizacion_id: params.organizacion_id || undefined,
        tipo_club: params.tipo_club || undefined,
        role: params.role || undefined,
      },
    })
    return {
      items: data.data ?? [],
      pagination: data.pagination,
    }
  },

  async get(id: number): Promise<User> {
    const { data } = await api.get<ApiEnvelope<User>>(`/api/v1/users/${id}`)
    return data.data
  },

  async create(payload: UserFormPayload): Promise<User> {
    const { data } = await api.post<ApiEnvelope<User>>('/api/v1/users', payload)
    return data.data
  },

  async update(id: number, payload: UserFormPayload): Promise<User> {
    const { data } = await api.patch<ApiEnvelope<User>>(`/api/v1/users/${id}`, payload)
    return data.data
  },

  async remove(id: number): Promise<void> {
    await api.delete<ApiEnvelope<null>>(`/api/v1/users/${id}`)
  },

  async toggleActive(id: number, isActive: boolean): Promise<User> {
    const { data } = await api.patch<ApiEnvelope<User>>(`/api/v1/users/${id}/status`, {
      is_active: isActive,
    })
    return data.data
  },

  async roles(): Promise<RoleOption[]> {
    const { data } = await api.get<ApiEnvelope<Array<{ id: number; name: string; display_name?: string }>>>('/api/v1/roles/catalog')
    return (data.data ?? []).map((role) => ({
      id: role.id,
      name: role.name,
      label: role.display_name || role.name,
    }))
  },
}
