import type { RouteLocationRaw } from 'vue-router'
import { useAuthStore } from '@/stores/auth'

export function eventListLocation(from?: unknown): RouteLocationRaw {
  const origin = Array.isArray(from) ? from[0] : from
  if (origin === 'campamentos') {
    return { name: 'campamentos' }
  }

  const auth = useAuthStore()
  if (!auth.hasPermission('events.view') && auth.hasPermission('campamentos.view')) {
    return { name: 'campamentos' }
  }

  return { name: 'events' }
}
