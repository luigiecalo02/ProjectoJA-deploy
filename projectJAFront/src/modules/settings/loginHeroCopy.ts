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

const DEFAULT_FEATURES: LoginHeroFeature[] = [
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

function defaultVariant(device: LoginHeroDevice = 'desktop'): LoginHeroVariant {
  const pos = DEFAULT_LOGIN_HERO_COPY_POS[device]
  const featuresPos = DEFAULT_LOGIN_HERO_FEATURES_POS[device]
  return {
    line1: 'Unidos para',
    line2: 'Servir y Salvar',
    subtitle:
      'Plataforma oficial para la gestión de clubes de Conquistadores, Aventureros y Jóvenes Adventistas.',
    features: DEFAULT_FEATURES.map((item) => ({ ...item })),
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
  variant: Pick<LoginHeroVariant, 'copyX' | 'copyY' | 'copySize' | 'featuresX' | 'featuresY' | 'featuresSize'>,
): Record<string, string> {
  return {
    '--hero-copy-x': `${clampCopyPos(variant.copyX, 6)}%`,
    '--hero-copy-y': `${clampCopyPos(variant.copyY, 18)}%`,
    '--hero-copy-size': String(clampSize(variant.copySize, 1, LOGIN_HERO_COPY_SIZE_MIN, LOGIN_HERO_COPY_SIZE_MAX)),
    '--hero-features-x': `${clampCopyPos(variant.featuresX, 5)}%`,
    '--hero-features-y': `${clampCopyPos(variant.featuresY, 78)}%`,
    '--hero-features-size': String(
      clampSize(variant.featuresSize, 1, LOGIN_HERO_FEATURES_SIZE_MIN, LOGIN_HERO_FEATURES_SIZE_MAX),
    ),
  }
}

function normalizeFeature(item?: Partial<LoginHeroFeature> | null, index = 0): LoginHeroFeature {
  const fallback = DEFAULT_FEATURES[index] ?? DEFAULT_FEATURES[0]
  const icon = String(item?.icon ?? fallback.icon)
  return {
    icon: (LOGIN_HERO_ICONS as readonly string[]).includes(icon) ? icon : fallback.icon,
    title: String(item?.title ?? fallback.title).slice(0, 60),
    desc: String(item?.desc ?? fallback.desc).slice(0, 160),
  }
}

export function normalizeLoginHeroVariant(
  value?: Partial<LoginHeroVariant> | null,
  device: LoginHeroDevice = 'desktop',
): LoginHeroVariant {
  const defaults = defaultVariant(device)
  const features = Array.isArray(value?.features) ? value.features : []
  return {
    line1: String(value?.line1 ?? defaults.line1).slice(0, 80),
    line2: String(value?.line2 ?? defaults.line2).slice(0, 80),
    subtitle: String(value?.subtitle ?? defaults.subtitle).slice(0, 240),
    features: [0, 1, 2].map((index) => normalizeFeature(features[index], index)),
    fit: normalizeLoginHeroFit(value?.fit),
    copyX: clampCopyPos(value?.copyX, defaults.copyX),
    copyY: clampCopyPos(value?.copyY, defaults.copyY),
    copySize: clampSize(value?.copySize, defaults.copySize, LOGIN_HERO_COPY_SIZE_MIN, LOGIN_HERO_COPY_SIZE_MAX),
    featuresX: clampCopyPos(value?.featuresX, defaults.featuresX),
    featuresY: clampCopyPos(value?.featuresY, defaults.featuresY),
    featuresSize: clampSize(
      value?.featuresSize,
      defaults.featuresSize,
      LOGIN_HERO_FEATURES_SIZE_MIN,
      LOGIN_HERO_FEATURES_SIZE_MAX,
    ),
  }
}

export function normalizeLoginHeroCopy(value?: Partial<LoginHeroCopy> | null): LoginHeroCopy {
  return {
    desktop: normalizeLoginHeroVariant(value?.desktop, 'desktop'),
    mobile: normalizeLoginHeroVariant(value?.mobile, 'mobile'),
  }
}
