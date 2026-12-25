<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import InputText from 'primevue/inputtext'
import Textarea from 'primevue/textarea'
import Select from 'primevue/select'
import LoginHeroFitEditor from '@/components/settings/LoginHeroFitEditor.vue'
import {
  LOGIN_HERO_COPY_SIZE_MAX,
  LOGIN_HERO_COPY_SIZE_MIN,
  LOGIN_HERO_FEATURES_SIZE_MAX,
  LOGIN_HERO_FEATURES_SIZE_MIN,
  LOGIN_HERO_ICONS,
  loginHeroCopyVars,
  normalizeLoginHeroCopy,
  normalizeLoginHeroVariant,
  type LoginHeroCopy,
  type LoginHeroDevice,
  type LoginHeroVariant,
} from '@/modules/settings/loginHeroCopy'
import {
  DEFAULT_LOGIN_HERO_FIT,
  LOGIN_HERO_ZOOM_MAX,
  LOGIN_HERO_ZOOM_MIN,
  loginHeroFitVars,
} from '@/modules/settings/loginHeroFit'
import { brandConfig } from '@/config/brand'
import { useBrandStore } from '@/stores/brand'

const props = defineProps<{
  imageUrl: string
  copy: LoginHeroCopy
  canUpdate: boolean
  saving?: boolean
}>()

const emit = defineEmits<{
  save: [copy: LoginHeroCopy]
}>()

const { t } = useI18n()
const brand = useBrandStore()
const device = ref<LoginHeroDevice>('desktop')
const draft = reactive<LoginHeroCopy>(normalizeLoginHeroCopy(props.copy))
const heroRef = ref<HTMLElement | null>(null)
const copyRef = ref<HTMLElement | null>(null)
const featuresRef = ref<HTMLElement | null>(null)
const copyDragging = ref(false)
const featuresDragging = ref(false)
const copyDrag = reactive({ offsetX: 0, offsetY: 0 })
const featuresDrag = reactive({ offsetX: 0, offsetY: 0 })
const resizing = ref<'copy' | 'features' | null>(null)
const resizeHandleEl = ref<HTMLElement | null>(null)
const resizeDrag = reactive({ startSize: 1, startDist: 1, originX: 0, originY: 0 })
const heroBroken = ref(false)
const logosBroken = ref(false)
const previewHeroUrl = computed(() => (heroBroken.value ? brandConfig.loginHero : props.imageUrl))
const previewLogosUrl = computed(() => (logosBroken.value ? brandConfig.logos : brand.loginLogos))

watch(
  () => props.copy,
  (next) => Object.assign(draft, normalizeLoginHeroCopy(next)),
)

watch(
  () => props.imageUrl,
  () => {
    heroBroken.value = false
  },
)

const current = computed<LoginHeroVariant>(() => draft[device.value])
const previewStyle = computed(() => ({
  ...loginHeroFitVars(current.value.fit),
  ...loginHeroCopyVars(current.value),
}))
const zoomPercent = computed(() => Math.round(current.value.fit.zoom * 100))
const copySizePercent = computed(() => Math.round(current.value.copySize * 100))
const featuresSizePercent = computed(() => Math.round(current.value.featuresSize * 100))
const iconOptions = LOGIN_HERO_ICONS.map((icon) => ({
  value: icon,
  label: icon.replace('pi pi-', ''),
}))

function clamp(value: number, min: number, max: number): number {
  return Math.min(max, Math.max(min, value))
}

function setDevice(next: LoginHeroDevice): void {
  device.value = next
}

function copyFromOther(): void {
  const source = device.value === 'desktop' ? draft.mobile : draft.desktop
  draft[device.value] = normalizeLoginHeroVariant(source, device.value)
}

function save(): void {
  emit('save', normalizeLoginHeroCopy(draft))
}

function blockMetrics(block: HTMLElement | null): { width: number; height: number; blockW: number; blockH: number } | null {
  const hero = heroRef.value
  if (!hero || !block) return null
  const heroRect = hero.getBoundingClientRect()
  const blockRect = block.getBoundingClientRect()
  if (heroRect.width === 0 || heroRect.height === 0) return null
  return {
    width: heroRect.width,
    height: heroRect.height,
    blockW: (blockRect.width / heroRect.width) * 100,
    blockH: (blockRect.height / heroRect.height) * 100,
  }
}

function heroMetrics(): { width: number; height: number; blockW: number; blockH: number } | null {
  return blockMetrics(copyRef.value)
}

function applyBlockPosition(
  block: HTMLElement | null,
  x: number,
  y: number,
  assign: (nextX: number, nextY: number) => void,
): void {
  const metrics = blockMetrics(block)
  const maxX = metrics ? Math.max(0, 100 - metrics.blockW) : 100
  const maxY = metrics ? Math.max(0, 100 - metrics.blockH) : 100
  assign(Number(clamp(x, 0, maxX).toFixed(2)), Number(clamp(y, 0, maxY).toFixed(2)))
}

function applyCopyPosition(x: number, y: number): void {
  applyBlockPosition(copyRef.value, x, y, (nextX, nextY) => {
    draft[device.value].copyX = nextX
    draft[device.value].copyY = nextY
  })
}

function applyFeaturesPosition(x: number, y: number): void {
  applyBlockPosition(featuresRef.value, x, y, (nextX, nextY) => {
    draft[device.value].featuresX = nextX
    draft[device.value].featuresY = nextY
  })
}

async function placeFeaturesBottom(): Promise<void> {
  if (!props.canUpdate) return
  await nextTick()
  const metrics = blockMetrics(featuresRef.value)
  if (!metrics) return
  applyFeaturesPosition(device.value === 'desktop' ? 5 : 4, Math.max(8, 100 - metrics.blockH - 6))
}

async function placeCopy(kind: 'topLeft' | 'center' | 'bottom'): Promise<void> {
  if (!props.canUpdate) return
  await nextTick()
  const metrics = heroMetrics()
  if (!metrics) return
  if (kind === 'topLeft') {
    applyCopyPosition(6, 8)
    return
  }
  if (kind === 'center') {
    applyCopyPosition((100 - metrics.blockW) / 2, (100 - metrics.blockH) / 2)
    return
  }
  const features = featuresRef.value
  const hero = heroRef.value
  const featureH =
    features && hero
      ? (features.getBoundingClientRect().height / hero.getBoundingClientRect().height) * 100
      : 18
  applyCopyPosition(6, Math.max(8, 100 - featureH - metrics.blockH - 5))
}

function stopCopyDragListeners(): void {
  window.removeEventListener('pointermove', onCopyPointerMove)
  window.removeEventListener('pointerup', onCopyPointerUp)
  window.removeEventListener('pointercancel', onCopyPointerUp)
}

function stopFeaturesDragListeners(): void {
  window.removeEventListener('pointermove', onFeaturesPointerMove)
  window.removeEventListener('pointerup', onFeaturesPointerUp)
  window.removeEventListener('pointercancel', onFeaturesPointerUp)
}

function isResizeHandle(event: PointerEvent): boolean {
  return event.target instanceof HTMLElement && Boolean(event.target.closest('.hero-studio__resize'))
}

function stopResizeListeners(): void {
  window.removeEventListener('pointermove', onResizePointerMove)
  window.removeEventListener('pointerup', onResizePointerUp)
  window.removeEventListener('pointercancel', onResizePointerUp)
}

function startResize(kind: 'copy' | 'features', handle: HTMLElement, clientX: number, clientY: number): void {
  const block = kind === 'copy' ? copyRef.value : featuresRef.value
  if (!block) return
  const rect = block.getBoundingClientRect()
  resizeHandleEl.value = handle
  resizeDrag.originX = rect.left
  resizeDrag.originY = rect.top
  resizeDrag.startDist = Math.max(24, Math.hypot(clientX - rect.left, clientY - rect.top))
  resizeDrag.startSize = kind === 'copy' ? draft[device.value].copySize : draft[device.value].featuresSize
  resizing.value = kind
}

function applyResizeFromPoint(clientX: number, clientY: number): void {
  if (!resizing.value) return
  const dist = Math.hypot(clientX - resizeDrag.originX, clientY - resizeDrag.originY)
  const next = Number((resizeDrag.startSize * (dist / resizeDrag.startDist)).toFixed(2))
  if (resizing.value === 'copy') {
    draft[device.value].copySize = clamp(next, LOGIN_HERO_COPY_SIZE_MIN, LOGIN_HERO_COPY_SIZE_MAX)
    applyCopyPosition(draft[device.value].copyX, draft[device.value].copyY)
    return
  }
  draft[device.value].featuresSize = clamp(next, LOGIN_HERO_FEATURES_SIZE_MIN, LOGIN_HERO_FEATURES_SIZE_MAX)
  applyFeaturesPosition(draft[device.value].featuresX, draft[device.value].featuresY)
}

function onResizePointerDown(kind: 'copy' | 'features', event: PointerEvent): void {
  if (!props.canUpdate || event.button !== 0) return
  event.preventDefault()
  event.stopPropagation()
  const handle = event.currentTarget as HTMLElement
  try {
    handle.setPointerCapture(event.pointerId)
  } catch {
    /* el redimensionado sigue con listeners de ventana */
  }
  startResize(kind, handle, event.clientX, event.clientY)
  window.addEventListener('pointermove', onResizePointerMove)
  window.addEventListener('pointerup', onResizePointerUp)
  window.addEventListener('pointercancel', onResizePointerUp)
}

function onResizePointerMove(event: PointerEvent): void {
  applyResizeFromPoint(event.clientX, event.clientY)
}

function onResizeDragStart(kind: 'copy' | 'features', event: DragEvent): void {
  if (!props.canUpdate) return
  event.stopPropagation()
  const handle = event.currentTarget as HTMLElement
  startResize(kind, handle, event.clientX, event.clientY)
  window.addEventListener('dragover', onResizeDragOver)
  window.addEventListener('dragend', onResizeDragEnd)
}

function onResizeDragOver(event: DragEvent): void {
  if (!resizing.value) return
  event.preventDefault()
  if (event.clientX === 0 && event.clientY === 0) return
  applyResizeFromPoint(event.clientX, event.clientY)
}

function onResizeDragEnd(event: DragEvent): void {
  if (event.clientX !== 0 || event.clientY !== 0) {
    applyResizeFromPoint(event.clientX, event.clientY)
  }
  resizing.value = null
  resizeHandleEl.value = null
  window.removeEventListener('dragover', onResizeDragOver)
  window.removeEventListener('dragend', onResizeDragEnd)
}

function onResizePointerUp(event: PointerEvent): void {
  const handle = resizeHandleEl.value
  if (handle?.hasPointerCapture(event.pointerId)) {
    handle.releasePointerCapture(event.pointerId)
  }
  resizeHandleEl.value = null
  resizing.value = null
  stopResizeListeners()
}

function onCopyPointerDown(event: PointerEvent): void {
  if (!props.canUpdate || event.button !== 0 || isResizeHandle(event)) return
  const block = event.currentTarget as HTMLElement
  const hero = heroRef.value
  if (!hero) return
  event.preventDefault()
  event.stopPropagation()
  try {
    block.setPointerCapture(event.pointerId)
  } catch {
    /* el arrastre sigue con listeners de ventana */
  }
  const blockRect = block.getBoundingClientRect()
  copyDragging.value = true
  copyDrag.offsetX = event.clientX - blockRect.left
  copyDrag.offsetY = event.clientY - blockRect.top
  window.addEventListener('pointermove', onCopyPointerMove)
  window.addEventListener('pointerup', onCopyPointerUp)
  window.addEventListener('pointercancel', onCopyPointerUp)
}

function onCopyPointerMove(event: PointerEvent): void {
  if (!copyDragging.value) return
  const hero = heroRef.value
  if (!hero) return
  const heroRect = hero.getBoundingClientRect()
  if (heroRect.width === 0 || heroRect.height === 0) return
  const x = ((event.clientX - copyDrag.offsetX - heroRect.left) / heroRect.width) * 100
  const y = ((event.clientY - copyDrag.offsetY - heroRect.top) / heroRect.height) * 100
  applyCopyPosition(x, y)
}

function onCopyPointerUp(event: PointerEvent): void {
  const block = copyRef.value
  if (block?.hasPointerCapture(event.pointerId)) {
    block.releasePointerCapture(event.pointerId)
  }
  copyDragging.value = false
  stopCopyDragListeners()
}

function onFeaturesPointerDown(event: PointerEvent): void {
  if (!props.canUpdate || event.button !== 0 || isResizeHandle(event)) return
  const block = event.currentTarget as HTMLElement
  const hero = heroRef.value
  if (!hero) return
  event.preventDefault()
  event.stopPropagation()
  try {
    block.setPointerCapture(event.pointerId)
  } catch {
    /* el arrastre sigue con listeners de ventana */
  }
  const blockRect = block.getBoundingClientRect()
  featuresDragging.value = true
  featuresDrag.offsetX = event.clientX - blockRect.left
  featuresDrag.offsetY = event.clientY - blockRect.top
  window.addEventListener('pointermove', onFeaturesPointerMove)
  window.addEventListener('pointerup', onFeaturesPointerUp)
  window.addEventListener('pointercancel', onFeaturesPointerUp)
}

function onFeaturesPointerMove(event: PointerEvent): void {
  if (!featuresDragging.value) return
  const hero = heroRef.value
  if (!hero) return
  const heroRect = hero.getBoundingClientRect()
  if (heroRect.width === 0 || heroRect.height === 0) return
  const x = ((event.clientX - featuresDrag.offsetX - heroRect.left) / heroRect.width) * 100
  const y = ((event.clientY - featuresDrag.offsetY - heroRect.top) / heroRect.height) * 100
  applyFeaturesPosition(x, y)
}

function onFeaturesPointerUp(event: PointerEvent): void {
  const block = featuresRef.value
  if (block?.hasPointerCapture(event.pointerId)) {
    block.releasePointerCapture(event.pointerId)
  }
  featuresDragging.value = false
  stopFeaturesDragListeners()
}

onBeforeUnmount(() => {
  stopCopyDragListeners()
  stopFeaturesDragListeners()
  stopResizeListeners()
  window.removeEventListener('dragover', onResizeDragOver)
  window.removeEventListener('dragend', onResizeDragEnd)
})

function resetFrame(): void {
  draft[device.value].fit = { ...DEFAULT_LOGIN_HERO_FIT }
}
</script>

<template>
  <div class="hero-studio">
    <div class="hero-studio__tabs" role="tablist">
      <button
        type="button"
        class="hero-studio__tab"
        :class="{ 'is-active': device === 'desktop' }"
        @click="setDevice('desktop')"
      >
        <i class="pi pi-desktop" aria-hidden="true" />
        {{ t('settings.heroDeviceDesktop') }}
      </button>
      <button
        type="button"
        class="hero-studio__tab"
        :class="{ 'is-active': device === 'mobile' }"
        @click="setDevice('mobile')"
      >
        <i class="pi pi-mobile" aria-hidden="true" />
        {{ t('settings.heroDeviceMobile') }}
      </button>
    </div>

    <div class="hero-studio__preview" :class="`is-${device}`">
      <div class="hero-studio__shell" :style="previewStyle">
        <svg class="hero-studio__clip-defs" aria-hidden="true" focusable="false">
          <defs>
            <clipPath id="pj-studio-hero-clip-bottom" clipPathUnits="objectBoundingBox">
              <path
                d="M0,0 H1 V0.92
                   C0.88,0.95 0.78,0.89 0.70,0.92
                   C0.55,0.95 0.45,0.89 0.35,0.92
                   C0.22,0.95 0.10,0.89 0,0.92 Z"
              />
            </clipPath>
            <clipPath id="pj-studio-hero-clip-side" clipPathUnits="objectBoundingBox">
              <path
                d="M0,0 H0.925
                   C0.95,0.12 0.90,0.20 0.925,0.28
                   C0.95,0.40 0.90,0.48 0.925,0.56
                   C0.95,0.68 0.90,0.76 0.925,0.84
                   C0.95,0.92 0.91,0.97 0.925,1
                   H0 Z"
              />
            </clipPath>
          </defs>
        </svg>

        <div ref="heroRef" class="hero-studio__hero">
          <LoginHeroFitEditor
            :key="device"
            embedded
            :image-url="previewHeroUrl"
            :fit="draft[device].fit"
            :can-update="canUpdate"
            @update:fit="draft[device].fit = $event"
            @image-error="heroBroken = true"
          />
          <div class="hero-studio__layer">
            <div
              ref="copyRef"
              class="hero-studio__copy"
              :class="{ 'is-dragging': copyDragging, 'is-readonly': !canUpdate }"
              @pointerdown="onCopyPointerDown"
            >
              <h3>
                <span>{{ current.line1 }}</span>
                <em>{{ current.line2 }}</em>
              </h3>
              <p>{{ current.subtitle }}</p>
              <span
                v-if="canUpdate"
                class="hero-studio__resize"
                role="button"
                tabindex="0"
                draggable="true"
                :aria-label="t('settings.heroCopyResize')"
                @pointerdown="onResizePointerDown('copy', $event)"
                @dragstart="onResizeDragStart('copy', $event)"
              />
            </div>
            <ul
              ref="featuresRef"
              class="hero-studio__features"
              :class="{ 'is-dragging': featuresDragging, 'is-readonly': !canUpdate }"
              @pointerdown="onFeaturesPointerDown"
            >
              <li v-for="(item, index) in current.features" :key="index">
                <span class="hero-studio__icon"><i :class="item.icon" /></span>
                <div>
                  <strong>{{ item.title }}</strong>
                  <small>{{ item.desc }}</small>
                </div>
              </li>
              <span
                v-if="canUpdate"
                class="hero-studio__resize"
                role="button"
                tabindex="0"
                draggable="true"
                :aria-label="t('settings.heroFeaturesResize')"
                @pointerdown="onResizePointerDown('features', $event)"
                @dragstart="onResizeDragStart('features', $event)"
              />
            </ul>
          </div>
        </div>

        <div class="hero-studio__panel" aria-hidden="true">
          <div class="hero-studio__card">
            <img :src="previewLogosUrl" alt="" @error="logosBroken = true" />
            <strong>{{ t('auth.welcomeBack') }}</strong>
            <small>{{ t('auth.loginSubtitle') }}</small>
            <span class="hero-studio__fake-label">{{ t('auth.email') }}</span>
            <span class="hero-studio__fake-input">{{ t('auth.emailPlaceholder') }}</span>
            <span class="hero-studio__fake-label">{{ t('auth.password') }}</span>
            <span class="hero-studio__fake-input">••••••••</span>
            <span class="hero-studio__fake-btn">{{ t('auth.loginTitle') }}</span>
          </div>
        </div>
      </div>

      <div class="hero-studio__place">
        <span>{{ t('settings.heroCopyPlace') }}</span>
        <div class="hero-studio__place-actions">
          <Button
            type="button"
            size="small"
            outlined
            :label="t('settings.heroCopyTopLeft')"
            :disabled="!canUpdate"
            @click="placeCopy('topLeft')"
          />
          <Button
            type="button"
            size="small"
            outlined
            :label="t('settings.heroCopyCenter')"
            :disabled="!canUpdate"
            @click="placeCopy('center')"
          />
          <Button
            type="button"
            size="small"
            outlined
            :label="t('settings.heroCopyBottom')"
            :disabled="!canUpdate"
            @click="placeCopy('bottom')"
          />
        </div>
      </div>

      <div class="hero-studio__place">
        <span>{{ t('settings.heroFeaturesPlace') }}</span>
        <div class="hero-studio__place-actions">
          <Button
            type="button"
            size="small"
            outlined
            :label="t('settings.heroFeaturesBottom')"
            :disabled="!canUpdate"
            @click="placeFeaturesBottom"
          />
        </div>
      </div>

      <label class="hero-studio__zoom">
        <span>{{ t('settings.heroCopySize') }} · {{ copySizePercent }}%</span>
        <input
          v-model.number="draft[device].copySize"
          type="range"
          :min="LOGIN_HERO_COPY_SIZE_MIN"
          :max="LOGIN_HERO_COPY_SIZE_MAX"
          step="0.05"
          :disabled="!canUpdate"
        />
      </label>
      <label class="hero-studio__zoom">
        <span>{{ t('settings.heroFeaturesSize') }} · {{ featuresSizePercent }}%</span>
        <input
          v-model.number="draft[device].featuresSize"
          type="range"
          :min="LOGIN_HERO_FEATURES_SIZE_MIN"
          :max="LOGIN_HERO_FEATURES_SIZE_MAX"
          step="0.05"
          :disabled="!canUpdate"
        />
      </label>
      <label class="hero-studio__zoom">
        <span>{{ t('settings.heroFitZoom') }} · {{ zoomPercent }}%</span>
        <input
          v-model.number="draft[device].fit.zoom"
          type="range"
          :min="LOGIN_HERO_ZOOM_MIN"
          :max="LOGIN_HERO_ZOOM_MAX"
          step="0.05"
          :disabled="!canUpdate"
        />
      </label>
      <Button
        type="button"
        text
        :label="t('settings.heroFitReset')"
        :disabled="!canUpdate"
        @click="resetFrame"
      />
      <p class="hero-studio__hint">{{ t('settings.heroFitDrag') }}</p>
      <p class="hero-studio__hint">{{ t('settings.heroCopyDrag') }}</p>
    </div>

    <div class="hero-studio__fields">
      <label>
        <span>{{ t('settings.heroLine1') }}</span>
        <InputText v-model="draft[device].line1" fluid :disabled="!canUpdate" maxlength="80" />
      </label>
      <label>
        <span>{{ t('settings.heroLine2') }}</span>
        <InputText v-model="draft[device].line2" fluid :disabled="!canUpdate" maxlength="80" />
      </label>
      <label class="hero-studio__full">
        <span>{{ t('settings.heroSubtitle') }}</span>
        <Textarea v-model="draft[device].subtitle" fluid rows="3" :disabled="!canUpdate" maxlength="240" />
      </label>
    </div>

    <div class="hero-studio__features-edit">
      <article v-for="(item, index) in draft[device].features" :key="`${device}-${index}`" class="hero-studio__feature">
        <header>
          <strong>{{ t('settings.heroFeature', { n: index + 1 }) }}</strong>
          <span class="hero-studio__icon"><i :class="item.icon" /></span>
        </header>
        <label>
          <span>{{ t('settings.heroFeatureIcon') }}</span>
          <Select
            v-model="item.icon"
            :options="iconOptions"
            option-label="label"
            option-value="value"
            fluid
            :disabled="!canUpdate"
          >
            <template #value="slotProps">
              <span class="hero-studio__option">
                <i :class="slotProps.value" />
                {{ String(slotProps.value || '').replace('pi pi-', '') }}
              </span>
            </template>
            <template #option="slotProps">
              <span class="hero-studio__option">
                <i :class="slotProps.option.value" />
                {{ slotProps.option.label }}
              </span>
            </template>
          </Select>
        </label>
        <label>
          <span>{{ t('settings.heroFeatureTitle') }}</span>
          <InputText v-model="item.title" fluid :disabled="!canUpdate" maxlength="60" />
        </label>
        <label>
          <span>{{ t('settings.heroFeatureDesc') }}</span>
          <Textarea v-model="item.desc" fluid rows="2" :disabled="!canUpdate" maxlength="160" />
        </label>
      </article>
    </div>

    <div class="hero-studio__actions">
      <Button
        type="button"
        text
        :label="
          device === 'desktop' ? t('settings.heroCopyFromMobile') : t('settings.heroCopyFromDesktop')
        "
        :disabled="!canUpdate || saving"
        @click="copyFromOther"
      />
      <Button
        type="button"
        icon="pi pi-check"
        :label="t('settings.heroFitSave')"
        :loading="saving"
        :disabled="!canUpdate || saving"
        @click="save"
      />
    </div>
  </div>
</template>

<style scoped>
.hero-studio {
  display: flex;
  flex-direction: column;
  gap: 1rem;
}

.hero-studio__tabs {
  margin-bottom: 0.35rem;
}

.hero-studio__preview {
  display: grid;
  justify-items: stretch;
  gap: 0.55rem;
  padding: 0.4rem 0;
}

.hero-studio__shell {
  position: relative;
  display: grid;
  overflow: hidden;
  border-radius: 1rem;
  background-color: var(--pj-bg, #f4f7fb);
  background-image: var(--pj-pattern);
  background-repeat: repeat;
  background-size: 280px auto;
  min-height: 420px;
}

.hero-studio__preview.is-desktop .hero-studio__shell {
  grid-template-columns: minmax(0, 1.2fr) minmax(240px, 0.8fr);
  min-height: 460px;
  aspect-ratio: 16 / 9;
}

.hero-studio__preview.is-mobile .hero-studio__shell {
  width: min(100%, 390px);
  justify-self: center;
  grid-template-columns: 1fr;
  min-height: 640px;
}

.hero-studio__clip-defs {
  position: absolute;
  width: 0;
  height: 0;
  overflow: hidden;
  pointer-events: none;
}

.hero-studio__hero {
  position: relative;
  min-height: 280px;
  overflow: hidden;
  isolation: isolate;
  background: #07122a;
}

.hero-studio__preview.is-desktop .hero-studio__hero {
  -webkit-clip-path: url(#pj-studio-hero-clip-side);
  clip-path: url(#pj-studio-hero-clip-side);
}

.hero-studio__preview.is-mobile .hero-studio__hero {
  min-height: 360px;
  -webkit-clip-path: url(#pj-studio-hero-clip-bottom);
  clip-path: url(#pj-studio-hero-clip-bottom);
}

.hero-studio__hero :deep(.hero-fit),
.hero-studio__hero :deep(.hero-fit__stage) {
  height: 100%;
}

.hero-studio__layer {
  position: absolute;
  inset: 0;
  z-index: 3;
  pointer-events: none;
}

.hero-studio__copy {
  position: absolute;
  left: var(--hero-copy-x, 6%);
  top: var(--hero-copy-y, 18%);
  max-width: min(22rem, 78%);
  color: #fff;
  pointer-events: auto;
  cursor: grab;
  user-select: none;
  touch-action: none;
  padding: 0.2rem;
  border-radius: 0.45rem;
}

.hero-studio__copy.is-dragging {
  cursor: grabbing;
  outline: 1px dashed rgba(255, 255, 255, 0.7);
}

.hero-studio__copy.is-readonly {
  cursor: default;
}

.hero-studio__copy:hover,
.hero-studio__features:hover,
.hero-studio__copy.is-dragging,
.hero-studio__features.is-dragging {
  outline: 1px dashed rgba(255, 255, 255, 0.7);
}

.hero-studio__resize {
  position: absolute;
  right: -0.2rem;
  bottom: -0.2rem;
  z-index: 2;
  width: 0.95rem;
  height: 0.95rem;
  padding: 0;
  border: 2px solid #fff;
  border-radius: 0.15rem;
  background: var(--pj-gold, #ffcc00);
  box-shadow: 0 0 0 1px rgba(7, 18, 42, 0.45);
  cursor: nwse-resize;
  pointer-events: auto;
  touch-action: none;
}

.hero-studio__copy.is-readonly .hero-studio__resize,
.hero-studio__features.is-readonly .hero-studio__resize {
  display: none;
}

.hero-studio__copy h3 {
  margin: 0;
  display: flex;
  flex-direction: column;
  gap: 0.08rem;
  font-family: var(--pj-font-display);
  font-weight: 800;
  font-size: calc(clamp(1.15rem, 2.1vw, 1.85rem) * var(--hero-copy-size, 1));
  line-height: 1.05;
}

.hero-studio__copy em {
  font-family: var(--pj-font-display);
  font-style: normal;
  font-weight: 700;
  color: var(--pj-gold, #ffcc00);
  font-size: 1.28em;
  line-height: 1;
}

.hero-studio__copy p {
  margin: 0.55rem 0 0;
  max-width: 22rem;
  color: rgba(255, 255, 255, 0.9);
  font-size: calc(0.72rem * var(--hero-copy-size, 1));
  line-height: 1.45;
}

.hero-studio__features {
  position: absolute;
  left: var(--hero-features-x, 5%);
  top: var(--hero-features-y, 78%);
  width: min(90%, calc(100% - var(--hero-features-x, 5%) - 4%));
  margin: 0;
  padding: 0.2rem;
  list-style: none;
  display: grid;
  gap: calc(0.4rem * var(--hero-features-size, 1));
  color: #fff;
  pointer-events: auto;
  cursor: grab;
  user-select: none;
  touch-action: none;
  border-radius: 0.45rem;
}

.hero-studio__features.is-dragging {
  cursor: grabbing;
  outline: 1px dashed rgba(255, 255, 255, 0.7);
}

.hero-studio__features.is-readonly {
  cursor: default;
}

.hero-studio__preview.is-desktop .hero-studio__features {
  grid-template-columns: repeat(3, minmax(0, 1fr));
  width: min(88%, calc(100% - var(--hero-features-x, 5%) - 6%));
}

.hero-studio__preview.is-mobile .hero-studio__features {
  top: var(--hero-features-y, 62%);
}

.hero-studio__features li,
.hero-studio__option {
  display: flex;
  gap: 0.4rem;
  align-items: flex-start;
}

.hero-studio__icon {
  width: 1.55rem;
  height: 1.55rem;
  border-radius: 999px;
  border: 1px solid var(--pj-gold, #ffcc00);
  display: grid;
  place-items: center;
  color: var(--pj-gold, #ffcc00);
  flex-shrink: 0;
  font-size: 0.72rem;
}

.hero-studio__features .hero-studio__icon {
  width: calc(1.55rem * var(--hero-features-size, 1));
  height: calc(1.55rem * var(--hero-features-size, 1));
  font-size: calc(0.72rem * var(--hero-features-size, 1));
}

.hero-studio__features strong,
.hero-studio__features small {
  display: block;
}

.hero-studio__features strong {
  color: var(--pj-gold, #ffcc00);
  font-size: calc(0.68rem * var(--hero-features-size, 1));
}

.hero-studio__features small {
  color: rgba(255, 255, 255, 0.78);
  font-size: calc(0.62rem * var(--hero-features-size, 1));
  line-height: 1.3;
}

.hero-studio__panel {
  display: grid;
  place-items: center;
  padding: 1rem 0.85rem;
}

.hero-studio__card {
  width: min(100%, 240px);
  display: grid;
  gap: 0.35rem;
  padding: 1rem 0.9rem;
  border-radius: 1rem;
  background: #fff;
  color: #071e48;
  box-shadow: 0 18px 50px rgba(11, 31, 74, 0.12);
}

.hero-studio__card img {
  width: min(100%, 150px);
  justify-self: center;
}

.hero-studio__card strong {
  text-align: center;
  font-size: 0.95rem;
}

.hero-studio__card small {
  text-align: center;
  color: #5b6b82;
  margin-bottom: 0.35rem;
}

.hero-studio__fake-label {
  font-size: 0.68rem;
  font-weight: 700;
}

.hero-studio__fake-input {
  display: block;
  padding: 0.45rem 0.55rem;
  border: 1px solid #dbe3ef;
  border-radius: 0.55rem;
  color: #5b6b82;
  font-size: 0.7rem;
  background: #fff;
}

.hero-studio__fake-btn {
  margin-top: 0.35rem;
  display: grid;
  place-items: center;
  min-height: 2rem;
  border-radius: 0.55rem;
  background: #0b2a6b;
  color: #fff;
  font-size: 0.75rem;
  font-weight: 700;
}

.hero-studio__place {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
}

.hero-studio__place > span,
.hero-studio__zoom {
  font-size: 0.8rem;
  font-weight: 700;
  color: #334155;
}

.hero-studio__place-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.35rem;
}

.hero-studio__zoom {
  display: flex;
  flex-direction: column;
  gap: 0.3rem;
}

.hero-studio__hint {
  margin: 0;
  text-align: center;
  color: #64748b;
  font-size: 0.78rem;
  font-weight: 600;
}

.hero-studio__fields,
.hero-studio__feature {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 0.7rem;
}

.hero-studio__full,
.hero-studio__feature {
  grid-column: 1 / -1;
}

.hero-studio__feature {
  padding: 0.85rem;
  border: 1px solid #e2e8f0;
  border-radius: 0.85rem;
  background: #f8fafc;
}

.hero-studio__feature header {
  display: flex;
  justify-content: space-between;
  align-items: center;
}

.hero-studio__fields label,
.hero-studio__feature label {
  display: flex;
  flex-direction: column;
  gap: 0.3rem;
  font-size: 0.8rem;
  font-weight: 700;
  color: #334155;
}

.hero-studio__actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 0.45rem;
}

@media (max-width: 720px) {
  .hero-studio__fields,
  .hero-studio__feature {
    grid-template-columns: 1fr;
  }

  .hero-studio__preview.is-desktop .hero-studio__shell {
    grid-template-columns: 1fr;
    aspect-ratio: auto;
  }
}

html.dark .hero-studio__place > span,
html.dark .hero-studio__zoom,
html.dark .hero-studio__fields label,
html.dark .hero-studio__feature label {
  color: #e2e8f0;
}
</style>
