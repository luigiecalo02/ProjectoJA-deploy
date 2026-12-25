import {
  normalizeStructureImageFit,
  structureImageFrame,
  type StructureImageFit,
} from '@/modules/terrenos/structureImageFit'

export type StructureImageOverlay = google.maps.OverlayView & {
  setPath(path: Array<{ lat: number; lng: number }>): void
  setImage(url: string, fit: StructureImageFit): void
  setAdjustable(on: boolean, onFit?: (fit: StructureImageFit) => void): void
}

export function createStructureImageOverlay(
  map: google.maps.Map,
  path: Array<{ lat: number; lng: number }>,
  url: string,
  fit: StructureImageFit,
): StructureImageOverlay {
  class ImageOverlay extends google.maps.OverlayView {
    private path = path
    private url = url
    private fit = normalizeStructureImageFit(fit)
    private adjustable = false
    private onFit: ((fit: StructureImageFit) => void) | null = null
    private drag: { x: number; y: number; fit: StructureImageFit } | null = null
    private readonly root = document.createElement('div')
    private readonly image = document.createElement('img')

    constructor() {
      super()
      this.root.className = 'estructura-image-overlay'
      this.image.alt = ''
      this.image.draggable = false
      this.image.addEventListener('load', () => this.applyFit())
      this.root.append(this.image)
      this.root.addEventListener('pointerdown', (event) => this.onPointerDown(event))
      this.root.addEventListener('pointermove', (event) => this.onPointerMove(event))
      this.root.addEventListener('pointerup', (event) => this.onPointerUp(event))
      this.root.addEventListener('pointercancel', (event) => this.onPointerUp(event))
      this.root.addEventListener('wheel', (event) => this.onWheel(event), { passive: false })
    }

    onAdd(): void {
      this.attachPane()
    }

    draw(): void {
      const projection = this.getProjection()
      if (!projection || this.path.length < 3) {
        this.root.hidden = true
        return
      }

      const pixels = this.path
        .map((point) => projection.fromLatLngToDivPixel(new google.maps.LatLng(point.lat, point.lng)))
        .filter((pixel): pixel is google.maps.Point => Boolean(pixel))
      if (pixels.length < 3) {
        this.root.hidden = true
        return
      }

      const xs = pixels.map((pixel) => pixel.x)
      const ys = pixels.map((pixel) => pixel.y)
      const minX = Math.min(...xs)
      const minY = Math.min(...ys)
      const width = Math.max(1, Math.max(...xs) - minX)
      const height = Math.max(1, Math.max(...ys) - minY)
      const clip = pixels
        .map((pixel) => `${((pixel.x - minX) / width) * 100}% ${((pixel.y - minY) / height) * 100}%`)
        .join(', ')

      this.root.hidden = false
      this.root.style.left = `${minX}px`
      this.root.style.top = `${minY}px`
      this.root.style.width = `${width}px`
      this.root.style.height = `${height}px`
      this.root.style.clipPath = `polygon(${clip})`
      this.applyFit()
    }

    onRemove(): void {
      this.root.remove()
    }

    setPath(nextPath: Array<{ lat: number; lng: number }>): void {
      this.path = nextPath
      this.draw()
    }

    setImage(nextUrl: string, nextFit: StructureImageFit): void {
      this.url = nextUrl
      if (!this.drag) this.fit = normalizeStructureImageFit(nextFit)
      this.applyFit()
    }

    setAdjustable(on: boolean, onFit?: (fit: StructureImageFit) => void): void {
      this.adjustable = on
      this.onFit = onFit ?? null
      this.root.classList.toggle('is-adjustable', on)
      this.root.style.pointerEvents = on ? 'auto' : 'none'
      this.attachPane()
    }

    private attachPane(): void {
      const panes = this.getPanes()
      if (!panes) return
      const pane = this.adjustable ? panes.overlayMouseTarget : panes.overlayLayer
      pane.appendChild(this.root)
    }

    private applyFit(): void {
      if (this.image.getAttribute('src') !== this.url) {
        this.image.src = this.url
      }
      const frame = structureImageFrame(
        { width: this.root.clientWidth, height: this.root.clientHeight },
        { width: this.image.naturalWidth, height: this.image.naturalHeight },
        this.fit,
      )
      if (!frame) return
      this.image.style.width = `${frame.width}px`
      this.image.style.height = `${frame.height}px`
      this.image.style.left = `${frame.left}px`
      this.image.style.top = `${frame.top}px`
      this.image.style.transformOrigin = `${this.root.clientWidth / 2 - frame.left}px ${this.root.clientHeight / 2 - frame.top}px`
      this.image.style.transform = `rotate(${this.fit.rotation}deg)`
    }

    private onPointerDown(event: PointerEvent): void {
      if (!this.adjustable) return
      event.preventDefault()
      event.stopPropagation()
      this.root.setPointerCapture(event.pointerId)
      this.drag = { x: event.clientX, y: event.clientY, fit: { ...this.fit } }
    }

    private onPointerMove(event: PointerEvent): void {
      if (!this.drag) return
      event.preventDefault()
      event.stopPropagation()
      const frame = structureImageFrame(
        { width: this.root.clientWidth, height: this.root.clientHeight },
        { width: this.image.naturalWidth, height: this.image.naturalHeight },
        { ...this.drag.fit, x: 0, y: 0 },
      )
      if (!frame) return
      const overflowX = Math.max(0, frame.width - this.root.clientWidth)
      const overflowY = Math.max(0, frame.height - this.root.clientHeight)
      this.fit = normalizeStructureImageFit({
        ...this.drag.fit,
        x: overflowX > 0 ? this.drag.fit.x - ((event.clientX - this.drag.x) / overflowX) * 100 : this.drag.fit.x,
        y: overflowY > 0 ? this.drag.fit.y - ((event.clientY - this.drag.y) / overflowY) * 100 : this.drag.fit.y,
      })
      this.applyFit()
      this.onFit?.(this.fit)
    }

    private onPointerUp(event: PointerEvent): void {
      if (!this.drag) return
      event.preventDefault()
      event.stopPropagation()
      this.drag = null
      this.onFit?.(this.fit)
    }

    private onWheel(event: WheelEvent): void {
      if (!this.adjustable) return
      event.preventDefault()
      event.stopPropagation()
      const nextZoom = this.fit.zoom + (event.deltaY < 0 ? 0.08 : -0.08)
      this.fit = normalizeStructureImageFit({ ...this.fit, zoom: nextZoom })
      this.applyFit()
      this.onFit?.(this.fit)
    }
  }

  const overlay = new ImageOverlay()
  overlay.setMap(map)
  overlay.setImage(url, fit)
  return overlay
}
