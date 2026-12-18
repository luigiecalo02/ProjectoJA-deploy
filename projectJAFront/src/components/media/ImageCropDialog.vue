<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Dialog from 'primevue/dialog'
import Button from 'primevue/button'

const VIEW = 280
const OUTPUT = 512
const MIN_ZOOM = 1
const MAX_ZOOM = 4

const props = defineProps<{
  visible: boolean
  file: File | null
}>()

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

let drag: { x: number; y: number; ox: number; oy: number } | null = null

const coverScale = computed(() => {
  if (!naturalW.value || !naturalH.value) return 1
  return Math.max(VIEW / naturalW.value, VIEW / naturalH.value)
})

const displayW = computed(() => naturalW.value * coverScale.value * zoom.value)
const displayH = computed(() => naturalH.value * coverScale.value * zoom.value)

const imageStyle = computed(() => ({
  width: `${displayW.value}px`,
  height: `${displayH.value}px`,
  transform: `translate(${offsetX.value}px, ${offsetY.value}px)`,
}))

function clamp(): void {
  offsetX.value = Math.min(0, Math.max(VIEW - displayW.value, offsetX.value))
  offsetY.value = Math.min(0, Math.max(VIEW - displayH.value, offsetY.value))
}

function center(): void {
  offsetX.value = (VIEW - displayW.value) / 2
  offsetY.value = (VIEW - displayH.value) / 2
  clamp()
}

watch(zoom, (next, prev) => {
  if (!ready.value || !prev || next === prev) return
  const ratio = next / prev
  const anchor = VIEW / 2
  offsetX.value = anchor - (anchor - offsetX.value) * ratio
  offsetY.value = anchor - (anchor - offsetY.value) * ratio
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
    const sourceSize = VIEW / scale
    const out = Math.max(1, Math.min(OUTPUT, Math.round(sourceSize)))
    const canvas = document.createElement('canvas')
    canvas.width = out
    canvas.height = out
    const context = canvas.getContext('2d')
    if (!context) return
    context.drawImage(img, sx, sy, sourceSize, sourceSize, 0, 0, out, out)
    const type = file.type === 'image/png' || file.type === 'image/webp' ? file.type : 'image/jpeg'
    const blob = await new Promise<Blob | null>((resolve) => {
      canvas.toBlob(resolve, type, 0.92)
    })
    if (!blob) return
    const base = file.name.replace(/\.[^.]+$/, '') || 'logo'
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

onBeforeUnmount(() => {
  if (url.value) URL.revokeObjectURL(url.value)
})
</script>

<template>
  <Dialog
    :visible="visible"
    modal
    :header="t('media.cropTitle')"
    :style="{ width: 'min(420px, 96vw)' }"
    :closable="!exporting"
    :close-on-escape="!exporting"
    @update:visible="emit('update:visible', $event)"
  >
    <p class="crop-hint">{{ t('media.cropHint') }}</p>
    <div
      class="stage"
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
      <div class="stage__ring" />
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
  width: 280px;
  height: 280px;
  max-width: 100%;
  margin: 0 auto;
  overflow: hidden;
  border-radius: 12px;
  background: #0b1b33;
  touch-action: none;
  cursor: grab;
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

.zoom {
  display: grid;
  gap: 0.35rem;
  margin-top: 0.85rem;
  color: var(--pj-text);
  font-size: 0.82rem;
  font-weight: 700;
}

.zoom input {
  width: 100%;
  accent-color: #071e48;
}
</style>
