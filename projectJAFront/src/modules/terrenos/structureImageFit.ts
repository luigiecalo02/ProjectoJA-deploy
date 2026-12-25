export type StructureImageFit = {
  x: number
  y: number
  zoom: number
  rotation: number
}

export const DEFAULT_STRUCTURE_IMAGE_FIT: StructureImageFit = {
  x: 50,
  y: 50,
  zoom: 1,
  rotation: 0,
}

export function normalizeStructureImageFit(fit?: Partial<StructureImageFit> | null): StructureImageFit {
  return {
    x: clamp(Number(fit?.x ?? DEFAULT_STRUCTURE_IMAGE_FIT.x), 0, 100),
    y: clamp(Number(fit?.y ?? DEFAULT_STRUCTURE_IMAGE_FIT.y), 0, 100),
    zoom: clamp(Number(fit?.zoom ?? DEFAULT_STRUCTURE_IMAGE_FIT.zoom), 0.5, 4),
    rotation: clamp(Number(fit?.rotation ?? DEFAULT_STRUCTURE_IMAGE_FIT.rotation), -180, 180),
  }
}

export type StructureImageFrame = {
  width: number
  height: number
  left: number
  top: number
}

export function structureImageFrame(
  box: { width: number; height: number },
  natural: { width: number; height: number },
  fit: StructureImageFit,
): StructureImageFrame | null {
  if (box.width <= 0 || box.height <= 0 || natural.width <= 0 || natural.height <= 0) return null
  const normalized = normalizeStructureImageFit(fit)
  const cover = Math.max(box.width / natural.width, box.height / natural.height)
  const width = natural.width * cover * normalized.zoom
  const height = natural.height * cover * normalized.zoom
  return {
    width,
    height,
    left: -Math.max(0, width - box.width) * (normalized.x / 100),
    top: -Math.max(0, height - box.height) * (normalized.y / 100),
  }
}

function clamp(value: number, min: number, max: number): number {
  if (!Number.isFinite(value)) return min
  return Math.max(min, Math.min(max, value))
}
