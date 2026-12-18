type Translate = (key: string, params?: Record<string, unknown>) => string

export function lotTurnWaitingMessage(
  t: Translate,
  options: {
    waiting: boolean
    club?: string | null
    puesto?: number | null
    actual?: number | null
  },
): string | null {
  if (!options.waiting) return null
  if (options.club) return t('terrenos.lotTurnWaiting', { club: options.club })
  if (options.puesto && options.actual) {
    return t('terrenos.lotTurnWaitingPosition', {
      puesto: options.puesto,
      actual: options.actual,
    })
  }
  return t('terrenos.lotTurnWaitingGeneric')
}
