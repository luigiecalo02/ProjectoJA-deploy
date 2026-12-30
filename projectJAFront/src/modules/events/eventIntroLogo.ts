import { resolveAssetUrl } from '@/modules/settings/assetUrl'
import { withImageQuality } from '@/modules/media/progressiveImages'

const STORAGE_PREFIX = 'projectja_event_intro_'

export type EventIntroBrand = {
  name: string | null
  logoUrl: string | null
}

type EventIntroSource = {
  id: number
  name?: string | null
  image_url?: string | null
}

function storageKey(eventId: number): string {
  return `${STORAGE_PREFIX}${eventId}`
}

function emptyBrand(): EventIntroBrand {
  return { name: null, logoUrl: null }
}

export function readEventIntro(eventId: number): EventIntroBrand {
  if (!Number.isFinite(eventId) || eventId <= 0) return emptyBrand()
  try {
    const raw = sessionStorage.getItem(storageKey(eventId))
    if (!raw) return emptyBrand()
    const parsed = JSON.parse(raw) as Partial<EventIntroBrand>
    return {
      name: typeof parsed.name === 'string' ? parsed.name : null,
      logoUrl: typeof parsed.logoUrl === 'string' ? parsed.logoUrl : null,
    }
  } catch {
    return emptyBrand()
  }
}

export function rememberEventIntro(
  eventId: number,
  name?: string | null,
  logoUrl?: string | null,
): EventIntroBrand {
  const brand: EventIntroBrand = {
    name: name?.trim() || null,
    logoUrl: resolveAssetUrl(logoUrl) ?? null,
  }
  if (!Number.isFinite(eventId) || eventId <= 0) return brand

  try {
    sessionStorage.setItem(storageKey(eventId), JSON.stringify(brand))
  } catch {
    // ignore quota / private mode
  }

  if (brand.logoUrl) {
    void preloadEventIntroLogo(brand.logoUrl)
  }

  return brand
}

export function rememberEventIntros(events: EventIntroSource[]): void {
  for (const event of events) {
    rememberEventIntro(event.id, event.name, event.image_url)
  }
}

export function preloadEventIntroLogo(url: string): Promise<boolean> {
  if (!url || typeof Image === 'undefined') return Promise.resolve(false)
  const fast = withImageQuality(url, 'fast')

  return new Promise((resolve) => {
    const image = new Image()
    image.decoding = 'async'
    image.onload = () => resolve(true)
    image.onerror = () => resolve(false)
    image.src = fast
    if (image.complete && image.naturalWidth > 0) resolve(true)
  })
}
