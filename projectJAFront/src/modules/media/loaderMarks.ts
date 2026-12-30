import conquistadoresMark from '@/assets/brand/conquistadores-loader.webp'
import aventurerosMark from '@/assets/brand/aventureros-loader.webp'
import guiasMark from '@/assets/brand/guias-loader.webp'
import neutralMark from '@/assets/brand/neutral-loader.webp'
import { LOADER_KEYS, type ClubLoaderKey } from '@/modules/auth/clubLogin'
import type { LoaderPreset } from '@/modules/settings/types'

export const DEFAULT_LOADER_MARKS: Record<ClubLoaderKey, string> = {
  conquistadores: conquistadoresMark,
  aventureros: aventurerosMark,
  guias_mayores: guiasMark,
  neutral: neutralMark,
}

const CACHE_KEY = 'projectja_loader_logos'
const BRAND_FILE_MARK = '/api/v1/settings/brand/file/'
const PUBLIC_FILE_MARK = '/api/v1/files/'

function isInlineOrBundled(url: string): boolean {
  return (
    url.startsWith('blob:')
    || url.startsWith('data:')
    || url.startsWith('/src/')
    || url.includes('/assets/')
  )
}

function canRequestFastCopy(url: string): boolean {
  return url.includes(BRAND_FILE_MARK) || url.includes(PUBLIC_FILE_MARK)
}

export function fastLoaderLogoUrl(url: string): string {
  if (!url || isInlineOrBundled(url) || !canRequestFastCopy(url)) {
    return url
  }

  try {
    const origin = typeof window !== 'undefined' ? window.location.origin : 'http://localhost'
    const parsed = new URL(url, origin)
    parsed.searchParams.set('q', 'fast')
    return parsed.toString()
  } catch {
    return url
  }
}

export function resolveLoaderMarkSrc(variant: ClubLoaderKey, customUrl?: string | null): string {
  if (customUrl) {
    return fastLoaderLogoUrl(customUrl)
  }

  return DEFAULT_LOADER_MARKS[variant] ?? DEFAULT_LOADER_MARKS.neutral
}

function preloadUrl(url: string): void {
  if (!url || typeof Image === 'undefined') return
  const image = new Image()
  image.decoding = 'async'
  image.src = url
}

function readCachedLoaderLogos(): Partial<Record<ClubLoaderKey, string>> {
  try {
    const raw = localStorage.getItem(CACHE_KEY)
    if (!raw) return {}
    const parsed = JSON.parse(raw) as Partial<Record<ClubLoaderKey, string>>
    return parsed && typeof parsed === 'object' ? parsed : {}
  } catch {
    return {}
  }
}

export function rememberLoaderLogos(loaders: Record<ClubLoaderKey, LoaderPreset>): void {
  const next: Partial<Record<ClubLoaderKey, string>> = {}
  for (const key of LOADER_KEYS) {
    const url = loaders[key]?.logo_url
    if (url) next[key] = url
  }

  try {
    localStorage.setItem(CACHE_KEY, JSON.stringify(next))
  } catch {
    // ignore quota / private mode
  }

  for (const url of Object.values(next)) {
    if (url) preloadUrl(fastLoaderLogoUrl(url))
  }
}

export function preloadLoaderMarks(): void {
  const urls = new Set<string>(Object.values(DEFAULT_LOADER_MARKS))
  for (const url of Object.values(readCachedLoaderLogos())) {
    if (url) urls.add(fastLoaderLogoUrl(url))
  }
  urls.forEach((url) => preloadUrl(url))
}
