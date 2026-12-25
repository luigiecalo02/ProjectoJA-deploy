import {
  DEFAULT_LOGIN_HERO_FIT,
  normalizeLoginHeroFit,
  type LoginHeroFit,
} from '@/modules/settings/loginHeroFit'

export type LoginHeroDevice = 'desktop' | 'mobile'

export interface LoginHeroFeature {
  icon: string
  title: string
  desc: string
  x: number
  y: number
  size: number
}

export interface LoginHeroVariant {
  line1: string
  line2: string
  subtitle: string
  features: LoginHeroFeature[]
  fit: LoginHeroFit
  copyX: number
  copyY: number
  copySize: number
  featuresX: number
  featuresY: number
  featuresSize: number
}

export interface LoginHeroCopy {
  desktop: LoginHeroVariant
  mobile: LoginHeroVariant
}

export const LOGIN_HERO_ICONS = [
  'pi pi-users',
  'pi pi-shield',
  'pi pi-heart',
  'pi pi-flag',
  'pi pi-star',
  'pi pi-book',
  'pi pi-globe',
  'pi pi-home',
  'pi pi-map',
  'pi pi-compass',
  'pi pi-building',
  'pi pi-calendar',
  'pi pi-check-circle',
  'pi pi-sun',
  'pi pi-bolt',
  'pi pi-comments',
  'pi pi-verified',
  'pi pi-trophy',
  'pi pi-sparkles',
  'pi pi-sitemap',
] as const

const DEFAULT_FEATURE_COPY: Array<Pick<LoginHeroFeature, 'icon' | 'title' | 'desc'>> = [
  {
    icon: 'pi pi-users',
    title: 'Gestión de Clubes',
    desc: 'Organiza y administra tus clubes de forma eficiente.',
  },
  {
    icon: 'pi pi-shield',
    title: 'Crecimiento Espiritual',
    desc: 'Herramientas para el desarrollo espiritual y personal.',
  },
  {
    icon: 'pi pi-heart',
    title: 'Servicio y Amistad',
    desc: 'Juntos para hacer la diferencia en nuestra comunidad.',
  },
]

export const DEFAULT_LOGIN_HERO_COPY_POS: Record<LoginHeroDevice, { copyX: number; copyY: number }> = {
  desktop: { copyX: 6, copyY: 18 },
  mobile: { copyX: 5, copyY: 34 },
}

export const DEFAULT_LOGIN_HERO_FEATURES_POS: Record<LoginHeroDevice, { featuresX: number; featuresY: number }> = {
  desktop: { featuresX: 5, featuresY: 78 },
  mobile: { featuresX: 4, featuresY: 62 },
}

export const LOGIN_HERO_COPY_SIZE_MIN = 0.7
export const LOGIN_HERO_COPY_SIZE_MAX = 1.8
export const LOGIN_HERO_FEATURES_SIZE_MIN = 0.7
export const LOGIN_HERO_FEATURES_SIZE_MAX = 1.6

function clampCopyPos(value: unknown, fallback: number): number {
  const numeric = Number(value)
  if (!Number.isFinite(numeric)) return fallback
  return Math.min(100, Math.max(0, Number(numeric.toFixed(2))))
}

function clampSize(value: unknown, fallback: number, min: number, max: number): number {
  const numeric = Number(value)
  if (!Number.isFinite(numeric)) return fallback
  return Math.min(max, Math.max(min, Number(numeric.toFixed(2))))
}

export function defaultLoginHeroFeatureLayout(
  device: LoginHeroDevice,
  index: number,
  groupX = DEFAULT_LOGIN_HERO_FEATURES_POS[device].featuresX,
  groupY = DEFAULT_LOGIN_HERO_FEATURES_POS[device].featuresY,
): { x: number; y: number } {
  if (device === 'desktop') {
    return {
      x: clampCopyPos(groupX + index * 29, groupX),
      y: clampCopyPos(groupY, DEFAULT_LOGIN_HERO_FEATURES_POS.desktop.featuresY),
    }
  }
  return {
    x: clampCopyPos(groupX, DEFAULT_LOGIN_HERO_FEATURES_POS.mobile.featuresX),
    y: clampCopyPos(groupY + index * 11, groupY),
  }
}

function defaultFeature(device: LoginHeroDevice, index: number): LoginHeroFeature {
  const copy = DEFAULT_FEATURE_COPY[index] ?? DEFAULT_FEATURE_COPY[0]
  const layout = defaultLoginHeroFeatureLayout(device, index)
  return {
    ...copy,
    x: layout.x,
    y: layout.y,
    size: 1,
  }
}

function defaultVariant(device: LoginHeroDevice = 'desktop'): LoginHeroVariant {
  const pos = DEFAULT_LOGIN_HERO_COPY_POS[device]
  const featuresPos = DEFAULT_LOGIN_HERO_FEATURES_POS[device]
  return {
    line1: 'Unidos para',
    line2: 'Servir y Salvar',
    subtitle:
      'Plataforma oficial para la gestión de clubes de Conquistadores, Aventureros y Jóvenes Adventistas.',
    features: [0, 1, 2].map((index) => defaultFeature(device, index)),
    fit: { ...DEFAULT_LOGIN_HERO_FIT },
    copyX: pos.copyX,
    copyY: pos.copyY,
    copySize: 1,
    featuresX: featuresPos.featuresX,
    featuresY: featuresPos.featuresY,
    featuresSize: 1,
  }
}

export function defaultLoginHeroCopy(): LoginHeroCopy {
  return {
    desktop: defaultVariant('desktop'),
    mobile: defaultVariant('mobile'),
  }
}

export function loginHeroCopyVars(
  variant: Pick<LoginHeroVariant, 'copyX' | 'copyY' | 'copySize' | 'featuresX' | 'featuresY' | 'featuresSize' | 'features'>,
): Record<string, string> {
  const vars: Record<string, string> = {
    '--hero-copy-x': `${clampCopyPos(variant.copyX, 6)}%`,
    '--hero-copy-y': `${clampCopyPos(variant.copyY, 18)}%`,
    '--hero-copy-size': String(clampSize(variant.copySize, 1, LOGIN_HERO_COPY_SIZE_MIN, LOGIN_HERO_COPY_SIZE_MAX)),
    '--hero-features-x': `${clampCopyPos(variant.featuresX, 5)}%`,
    '--hero-features-y': `${clampCopyPos(variant.featuresY, 78)}%`,
    '--hero-features-size': String(
      clampSize(variant.featuresSize, 1, LOGIN_HERO_FEATURES_SIZE_MIN, LOGIN_HERO_FEATURES_SIZE_MAX),
    ),
  }
  variant.features.forEach((feature, index) => {
    vars[`--hero-feature-${index}-x`] = `${clampCopyPos(feature.x, 5)}%`
    vars[`--hero-feature-${index}-y`] = `${clampCopyPos(feature.y, 78)}%`
    vars[`--hero-feature-${index}-size`] = String(
      clampSize(feature.size, 1, LOGIN_HERO_FEATURES_SIZE_MIN, LOGIN_HERO_FEATURES_SIZE_MAX),
    )
  })
  return vars
}

function hasOwnNumber(item: Partial<LoginHeroFeature> | null | undefined, key: 'x' | 'y' | 'size'): boolean {
  return item != null && item[key] !== undefined && item[key] !== null && Number.isFinite(Number(item[key]))
}

function normalizeFeature(
  item: Partial<LoginHeroFeature> | null | undefined,
  index: number,
  device: LoginHeroDevice,
  groupX: number,
  groupY: number,
  groupSize: number,
): LoginHeroFeature {
  const fallback = defaultFeature(device, index)
  const layout = defaultLoginHeroFeatureLayout(device, index, groupX, groupY)
  const icon = String(item?.icon ?? fallback.icon)
  return {
    icon: (LOGIN_HERO_ICONS as readonly string[]).includes(icon) ? icon : fallback.icon,
    title: String(item?.title ?? fallback.title).slice(0, 60),
    desc: String(item?.desc ?? fallback.desc).slice(0, 160),
    x: clampCopyPos(hasOwnNumber(item, 'x') ? item?.x : layout.x, layout.x),
    y: clampCopyPos(hasOwnNumber(item, 'y') ? item?.y : layout.y, layout.y),
    size: clampSize(
      hasOwnNumber(item, 'size') ? item?.size : groupSize,
      groupSize,
      LOGIN_HERO_FEATURES_SIZE_MIN,
      LOGIN_HERO_FEATURES_SIZE_MAX,
    ),
  }
}

export function normalizeLoginHeroVariant(
  value?: Partial<LoginHeroVariant> | null,
  device: LoginHeroDevice = 'desktop',
): LoginHeroVariant {
  const defaults = defaultVariant(device)
  const features = Array.isArray(value?.features) ? value.features : []
  const featuresX = clampCopyPos(value?.featuresX, defaults.featuresX)
  const featuresY = clampCopyPos(value?.featuresY, defaults.featuresY)
  const featuresSize = clampSize(
    value?.featuresSize,
    defaults.featuresSize,
    LOGIN_HERO_FEATURES_SIZE_MIN,
    LOGIN_HERO_FEATURES_SIZE_MAX,
  )
  const normalizedFeatures = [0, 1, 2].map((index) =>
    normalizeFeature(features[index], index, device, featuresX, featuresY, featuresSize),
  )
  return {
    line1: String(value?.line1 ?? defaults.line1).slice(0, 80),
    line2: String(value?.line2 ?? defaults.line2).slice(0, 80),
    subtitle: String(value?.subtitle ?? defaults.subtitle).slice(0, 240),
    features: normalizedFeatures,
    fit: normalizeLoginHeroFit(value?.fit),
    copyX: clampCopyPos(value?.copyX, defaults.copyX),
    copyY: clampCopyPos(value?.copyY, defaults.copyY),
    copySize: clampSize(value?.copySize, defaults.copySize, LOGIN_HERO_COPY_SIZE_MIN, LOGIN_HERO_COPY_SIZE_MAX),
    featuresX: normalizedFeatures[0]?.x ?? featuresX,
    featuresY: normalizedFeatures[0]?.y ?? featuresY,
    featuresSize: normalizedFeatures[0]?.size ?? featuresSize,
  }
}

export function normalizeLoginHeroCopy(value?: Partial<LoginHeroCopy> | null): LoginHeroCopy {
  return {
    desktop: normalizeLoginHeroVariant(value?.desktop, 'desktop'),
    mobile: normalizeLoginHeroVariant(value?.mobile, 'mobile'),
  }
}
