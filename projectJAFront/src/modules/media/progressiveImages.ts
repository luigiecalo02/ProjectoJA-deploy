const FILE_MARK = '/api/v1/files/'
const RASTER_RE = /\.(jpe?g|png|webp)(\?|$)/i
const SKIP_RE = /\.(pdf|svg|gif|mp4|webm|mov)(\?|$)/i
const CSS_VARS = ['--hero-image', '--switcher-image', '--club-hero-art']

type NetworkInfo = {
  saveData?: boolean
  effectiveType?: string
}

function connectionInfo(): NetworkInfo | null {
  return (navigator as Navigator & { connection?: NetworkInfo }).connection ?? null
}

export function connectionAllowsBetterImage(): boolean {
  const connection = connectionInfo()
  if (!connection) return true
  if (connection.saveData) return false
  return connection.effectiveType !== 'slow-2g' && connection.effectiveType !== '2g'
}

export function isProgressiveFileUrl(url: string): boolean {
  if (!url || url.startsWith('blob:') || url.startsWith('data:')) return false
  if (!url.includes(FILE_MARK) || SKIP_RE.test(url)) return false
  return RASTER_RE.test(url)
}

export function withImageQuality(url: string, quality: 'fast' | 'better'): string {
  if (!isProgressiveFileUrl(url)) return url
  try {
    const origin = typeof window !== 'undefined' ? window.location.origin : 'http://localhost'
    const parsed = new URL(url, origin)
    if (quality === 'fast') parsed.searchParams.set('q', 'fast')
    else parsed.searchParams.delete('q')
    return parsed.toString()
  } catch {
    return url
  }
}

function canonicalUrl(url: string): string {
  return withImageQuality(url, 'better')
}

function upgradeImage(img: HTMLImageElement, better: string): void {
  if (!connectionAllowsBetterImage()) return
  const loader = new Image()
  loader.onload = () => {
    if (img.dataset.pjBetterSrc === better) img.src = better
  }
  loader.src = better
}

function enhanceImage(img: HTMLImageElement): void {
  if (
    img.classList.contains('club-loader__mark')
    || img.classList.contains('participate-ready__logo')
    || img.classList.contains('pj-fast-img')
  ) return
  const current = img.getAttribute('src') || ''
  if (!isProgressiveFileUrl(current)) return

  const better = canonicalUrl(current)
  const fast = withImageQuality(better, 'fast')
  if (img.dataset.pjBetterSrc === better && (current === fast || current === better)) {
    return
  }

  img.dataset.pjBetterSrc = better
  if (current !== fast && current !== better) {
    img.src = fast
  } else if (current === better) {
    img.src = fast
  }

  const startUpgrade = () => upgradeImage(img, better)
  if (img.complete) startUpgrade()
  else img.addEventListener('load', startUpgrade, { once: true })
}

function replaceCssUrl(value: string, quality: 'fast' | 'better'): string {
  return value.replace(/url\((['"]?)(.*?)\1\)/g, (full, quote: string, raw: string) => {
    if (!isProgressiveFileUrl(raw)) return full
    return `url(${quote}${withImageQuality(raw, quality)}${quote})`
  })
}

function enhanceCssImages(root: ParentNode): void {
  const nodes = root instanceof Element ? [root, ...root.querySelectorAll<HTMLElement>('*')] : [...root.querySelectorAll<HTMLElement>('*')]
  for (const node of nodes) {
    const inline = node.getAttribute('style')
    if (inline?.includes(FILE_MARK)) {
      const better = replaceCssUrl(inline, 'better')
      const fast = replaceCssUrl(better, 'fast')
      if (inline !== fast && inline !== better) node.setAttribute('style', fast)
      if (connectionAllowsBetterImage() && node.getAttribute('style') !== better) {
        preloadCss(better, () => {
          const current = node.getAttribute('style')
          if (current === fast || current === inline) node.setAttribute('style', better)
        })
      }
      continue
    }

    for (const cssVar of CSS_VARS) {
      const value = node.style.getPropertyValue(cssVar)
      if (!value.includes(FILE_MARK)) continue
      const better = replaceCssUrl(value, 'better')
      const fast = replaceCssUrl(better, 'fast')
      if (value !== fast && value !== better) node.style.setProperty(cssVar, fast)
      if (!connectionAllowsBetterImage() || node.style.getPropertyValue(cssVar) === better) continue
      preloadCss(better, () => {
        const current = node.style.getPropertyValue(cssVar)
        if (current === fast || current === value) node.style.setProperty(cssVar, better)
      })
    }
  }
}

function preloadCss(cssValue: string, done: () => void): void {
  const match = cssValue.match(/url\((['"]?)(.*?)\1\)/)
  if (!match?.[2]) return
  const loader = new Image()
  loader.onload = done
  loader.src = match[2]
}

function enhanceTree(root: ParentNode): void {
  if (root instanceof HTMLImageElement) enhanceImage(root)
  root.querySelectorAll?.('img').forEach((img) => enhanceImage(img))
  enhanceCssImages(root)
}

export function installProgressiveImages(): void {
  if (typeof window === 'undefined' || typeof MutationObserver === 'undefined') return

  const start = () => {
    enhanceTree(document)
    const observer = new MutationObserver((mutations) => {
      for (const mutation of mutations) {
        if (mutation.type === 'attributes' && mutation.target instanceof HTMLImageElement) {
          enhanceImage(mutation.target)
          continue
        }
        if (mutation.type === 'attributes' && mutation.target instanceof HTMLElement) {
          enhanceCssImages(mutation.target)
        }
        mutation.addedNodes.forEach((node) => {
          if (node instanceof HTMLElement) enhanceTree(node)
        })
      }
    })
    observer.observe(document.documentElement, {
      subtree: true,
      childList: true,
      attributes: true,
      attributeFilter: ['src', 'style'],
    })

    const connection = connectionInfo() as (NetworkInfo & { addEventListener?: (type: string, listener: () => void) => void }) | null
    connection?.addEventListener?.('change', () => {
      if (!connectionAllowsBetterImage()) return
      document.querySelectorAll('img').forEach((img) => {
        const better = img.dataset.pjBetterSrc
        if (better) upgradeImage(img, better)
      })
      enhanceCssImages(document)
    })
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, { once: true })
  else start()
}
