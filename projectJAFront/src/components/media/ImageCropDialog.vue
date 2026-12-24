<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Dialog from 'primevue/dialog'
import Button from 'primevue/button'

const CIRCLE_VIEW = 280
const RECT_VIEW_W = 360
const OUTPUT = 512
const RECT_MAX_EDGE = 1600
const MIN_ZOOM = 1
const MAX_ZOOM = 4

const props = withDefaults(
  defineProps<{
    visible: boolean
    file: File | null
    aspectRatio?: number
    shape?: 'circle' | 'rect'
    hint?: string
  }>(),
  { aspectRatio: 1, shape: 'circle' },
)

const emit = defineEmits<{
  'update:visible': [value: boolean]
  confirm: [file: File]
}>()

const { t } = useI18n()
const url = ref<string | null>(null)
const naturalW = ref(0)
const naturalH = ref(0)
const zoom = ref(MIN_ZOOM)
const offsetX = ref(0)
const offsetY = ref(0)
const ready = ref(false)
const exporting = ref(false)
const imageEl = ref<HTMLImageElement | null>(null)
const stageEl = ref<HTMLElement | null>(null)
const viewW = ref(CIRCLE_VIEW)
const viewH = ref(CIRCLE_VIEW)

let drag: { x: number; y: number; ox: number; oy: number } | null = null
let resizeObserver: ResizeObserver | null = null

const isRect = computed(() => props.shape === 'rect')
const aspect = computed(() => (props.aspectRatio > 0 ? props.aspectRatio : 1))
const isSquare = computed(() => aspect.value === 1)
const preferredW = computed(() => (isRect.value && !isSquare.value ? RECT_VIEW_W : CIRCLE_VIEW))

const coverScale = computed(() => {
  if (!naturalW.value || !naturalH.value) return 1
  return Math.max(viewW.value / naturalW.value, viewH.value / naturalH.value)
})

const displayW = computed(() => naturalW.value * coverScale.value * zoom.value)
const displayH = computed(() => naturalH.value * coverScale.value * zoom.value)

const imageStyle = computed(() => ({
  width: `${displayW.value}px`,
  height: `${displayH.value}px`,
  transform: `translate(${offsetX.value}px, ${offsetY.value}px)`,
}))

const stageStyle = computed(() => ({
  height: `${viewH.value}px`,
}))

function syncViewSize(): void {
  const measured = stageEl.value ? Math.round(stageEl.value.clientWidth) : 0
  const nextW = measured > 0 ? Math.min(preferredW.value, measured) : preferredW.value
  const nextH = Math.max(1, Math.round(nextW / aspect.value))
  const changed = nextW !== viewW.value || nextH !== viewH.value
  viewW.value = nextW
  viewH.value = nextH
  if (changed && ready.value) center()
}

async function bindStage(): Promise<void> {
  resizeObserver?.disconnect()
  await nextTick()
  if (!stageEl.value) await nextTick()
  const el = stageEl.value
  if (!el) return
  resizeObserver = new ResizeObserver(() => syncViewSize())
  resizeObserver.observe(el)
  syncViewSize()
}

const dialogStyle = computed(() => ({
  width: isRect.value && !isSquare.value ? 'min(520px, 96vw)' : 'min(420px, 96vw)',
}))

function clamp(): void {
  offsetX.value = Math.min(0, Math.max(viewW.value - displayW.value, offsetX.value))
  offsetY.value = Math.min(0, Math.max(viewH.value - displayH.value, offsetY.value))
}

function center(): void {
  offsetX.value = (viewW.value - displayW.value) / 2
  offsetY.value = (viewH.value - displayH.value) / 2
  clamp()
}

watch(zoom, (next, prev) => {
  if (!ready.value || !prev || next === prev) return
  const ratio = next / prev
  const anchorX = viewW.value / 2
  const anchorY = viewH.value / 2
  offsetX.value = anchorX - (anchorX - offsetX.value) * ratio
  offsetY.value = anchorY - (anchorY - offsetY.value) * ratio
  clamp()
})

watch(
  () => props.file,
  (file) => {
    if (url.value) URL.revokeObjectURL(url.value)
    url.value = file ? URL.createObjectURL(file) : null
    ready.value = false
    zoom.value = MIN_ZOOM
    naturalW.value = 0
    naturalH.value = 0
  },
)

function onLoad(): void {
  const img = imageEl.value
  if (!img) return
  naturalW.value = img.naturalWidth
  naturalH.value = img.naturalHeight
  ready.value = true
  void bindStage()
  syncViewSize()
  center()
}

function onPointerDown(event: PointerEvent): void {
  drag = { x: event.clientX, y: event.clientY, ox: offsetX.value, oy: offsetY.value }
  try {
    ;(event.currentTarget as HTMLElement).setPointerCapture(event.pointerId)
  } catch {
    // El arrastre continúa con los eventos del recuadro.
  }
}

function onPointerMove(event: PointerEvent): void {
  if (!drag) return
  offsetX.value = drag.ox + (event.clientX - drag.x)
  offsetY.value = drag.oy + (event.clientY - drag.y)
  clamp()
}

function onPointerUp(): void {
  drag = null
}

function onWheel(event: WheelEvent): void {
  const delta = event.deltaY > 0 ? -0.08 : 0.08
  zoom.value = Math.min(MAX_ZOOM, Math.max(MIN_ZOOM, Math.round((zoom.value + delta) * 100) / 100))
}

async function apply(): Promise<void> {
  const img = imageEl.value
  const file = props.file
  if (!img || !file || !ready.value) return
  exporting.value = true
  try {
    const scale = coverScale.value * zoom.value
    const sx = -offsetX.value / scale
    const sy = -offsetY.value / scale
    const sourceW = viewW.value / scale
    const sourceH = viewH.value / scale
    const maxEdge = isRect.value ? RECT_MAX_EDGE : OUTPUT
    const fit = Math.min(1, maxEdge / Math.max(sourceW, sourceH))
    const outW = Math.max(1, Math.round(sourceW * fit))
    const outH = Math.max(1, Math.round(sourceH * fit))
    const canvas = document.createElement('canvas')
    canvas.width = outW
    canvas.height = outH
    const context = canvas.getContext('2d')
    if (!context) return
    context.drawImage(img, sx, sy, sourceW, sourceH, 0, 0, outW, outH)
    const type = file.type === 'image/png' || file.type === 'image/webp' ? file.type : 'image/jpeg'
    const blob = await new Promise<Blob | null>((resolve) => {
      canvas.toBlob(resolve, type, 0.92)
    })
    if (!blob) return
    const base = file.name.replace(/\.[^.]+$/, '') || 'imagen'
    const ext = type === 'image/png' ? 'png' : type === 'image/webp' ? 'webp' : 'jpg'
    emit('confirm', new File([blob], `${base}.${ext}`, { type, lastModified: Date.now() }))
    emit('update:visible', false)
  } finally {
    exporting.value = false
  }
}

function close(): void {
  emit('update:visible', false)
}

watch(
  () => [props.visible, props.shape, props.aspectRatio] as const,
  async ([visible]) => {
    if (!visible) {
      resizeObserver?.disconnect()
      return
    }
    await bindStage()
  },
)

onBeforeUnmount(() => {
  resizeObserver?.disconnect()
  if (url.value) URL.revokeObjectURL(url.value)
})
</script>

<template>
  <Dialog
    :visible="visible"
    modal
    append-to="body"
    :base-z-index="1400"
    :header="t('media.cropTitle')"
    :style="dialogStyle"
    :closable="!exporting"
    :close-on-escape="!exporting"
    @update:visible="emit('update:visible', $event)"
  >
    <p class="crop-hint">{{ hint || t('media.cropHint') }}</p>
    <div
      ref="stageEl"
      class="stage"
      :class="{ 'is-rect': isRect, 'is-square': isSquare }"
      :style="stageStyle"
      @pointerdown="onPointerDown"
      @pointermove="onPointerMove"
      @pointerup="onPointerUp"
      @pointercancel="onPointerUp"
      @wheel.prevent="onWheel"
    >
      <img
        v-if="url"
        ref="imageEl"
        :src="url"
        alt=""
        draggable="false"
        :style="imageStyle"
        @load="onLoad"
      />
      <div class="stage__ring" :class="{ 'is-rect': isRect, 'is-square': isSquare }" />
    </div>
    <label class="zoom">
      <span>{{ t('media.cropZoom') }}</span>
      <input
        v-model.number="zoom"
        type="range"
        :min="MIN_ZOOM"
        :max="MAX_ZOOM"
        step="0.01"
        :disabled="!ready || exporting"
        :aria-label="t('media.cropZoom')"
      />
    </label>
    <template #footer>
      <Button :label="t('common.cancel')" severity="secondary" text :disabled="exporting" @click="close" />
      <Button :label="t('media.cropApply')" icon="pi pi-check" :loading="exporting" :disabled="!ready" @click="apply" />
    </template>
  </Dialog>
</template>

<style scoped>
.crop-hint {
  margin: 0 0 0.75rem;
  color: var(--pj-muted, #5b6b82);
  font-size: 0.88rem;
}

.stage {
  position: relative;
  width: 100%;
  max-width: 280px;
  margin: 0 auto;
  overflow: hidden;
  border-radius: 12px;
  background: #0b1b33;
  touch-action: none;
  cursor: grab;
}

.stage.is-rect {
  max-width: 360px;
}
.stage.is-square {
  max-width: 280px;
}

.stage:active {
  cursor: grabbing;
}

.stage img {
  position: absolute;
  top: 0;
  left: 0;
  max-width: none;
  transform-origin: 0 0;
  user-select: none;
  pointer-events: none;
}

.stage__ring {
  position: absolute;
  inset: 0;
  border-radius: 50%;
  box-shadow: 0 0 0 999px rgb(7 30 72 / 55%);
  border: 2px solid #fff;
  pointer-events: none;
}

.stage__ring.is-rect {
  border-radius: 10px;
  box-shadow: none;
}
.stage__ring.is-square {
  border-radius: 12px;
}

.zoom {
  display: grid;
  gap: 0.35rem;
  margin-top: 0.85rem;
  color: #071e48;
  font-size: 0.82rem;
  font-weight: 700;
}

.zoom input {
  width: 100%;
  accent-color: #071e48;
}
</style>
