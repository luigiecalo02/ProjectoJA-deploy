const RESTING_VIEWPORT = 'width=device-width, initial-scale=1.0, viewport-fit=cover'

export function releaseMobileZoom(): void {
  const scale = window.visualViewport?.scale ?? 1
  if (scale <= 1.01) return

  const active = document.activeElement
  if (active instanceof HTMLElement && active !== document.body) {
    active.blur()
  }

  const meta = document.querySelector('meta[name="viewport"]')
  if (!(meta instanceof HTMLMetaElement)) return

  meta.content = 'width=device-width, initial-scale=1, maximum-scale=1, viewport-fit=cover'
  window.setTimeout(() => {
    meta.content = RESTING_VIEWPORT
    window.scrollTo(0, 0)
  }, 60)
}
