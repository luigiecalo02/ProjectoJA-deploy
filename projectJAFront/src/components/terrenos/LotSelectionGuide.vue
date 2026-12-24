<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useMediaQuery } from '@vueuse/core'
import Button from 'primevue/button'

const props = defineProps<{
  visible: boolean
}>()

const emit = defineEmits<{
  close: []
}>()

const { t } = useI18n()
const isMobile = useMediaQuery('(max-width: 900px)')
const step = ref(0)
const STEP_COUNT = 4
const STEP_MS = 5600
let timer: number | null = null

const steps = computed(() => [
  {
    title: t('terrenos.lotGuideStep1Title'),
    text: t('terrenos.lotGuideStep1Text'),
  },
  {
    title: isMobile.value ? t('terrenos.lotGuideMobileStep2Title') : t('terrenos.lotGuideStep2Title'),
    text: isMobile.value ? t('terrenos.lotGuideMobileStep2Text') : t('terrenos.lotGuideStep2Text'),
  },
  {
    title: isMobile.value ? t('terrenos.lotGuideMobileStep3Title') : t('terrenos.lotGuideStep3Title'),
    text: isMobile.value ? t('terrenos.lotGuideMobileStep3Text') : t('terrenos.lotGuideStep3Text'),
  },
  {
    title: t('terrenos.lotGuideStep4Title'),
    text: t('terrenos.lotGuideStep4Text'),
  },
])

const current = computed(() => steps.value[step.value])
const isLast = computed(() => step.value === STEP_COUNT - 1)

function clearTimer(): void {
  if (timer === null) return
  window.clearTimeout(timer)
  timer = null
}

function prefersReducedMotion(): boolean {
  return window.matchMedia('(prefers-reduced-motion: reduce)').matches
}

function schedule(): void {
  clearTimer()
  if (!props.visible || isLast.value || prefersReducedMotion()) return
  timer = window.setTimeout(() => {
    if (step.value < STEP_COUNT - 1) step.value += 1
    schedule()
  }, STEP_MS)
}

function go(next: number): void {
  step.value = Math.min(STEP_COUNT - 1, Math.max(0, next))
  schedule()
}

function close(): void {
  clearTimer()
  emit('close')
}

watch(
  () => props.visible,
  (value) => {
    if (!value) {
      clearTimer()
      return
    }
    step.value = 0
    schedule()
  },
  { immediate: true },
)

onBeforeUnmount(clearTimer)
</script>

<template>
  <Teleport to="body">
    <div v-if="visible" class="lot-guide" role="dialog" aria-modal="true" :aria-label="t('terrenos.lotGuideTitle')">
      <button type="button" class="lot-guide__scrim" :aria-label="t('terrenos.lotGuideSkip')" @click="close" />
      <article class="lot-guide__card">
        <header class="lot-guide__head">
          <span>{{ t('terrenos.lotGuideStep', { current: step + 1, total: STEP_COUNT }) }}</span>
          <strong>{{ t('terrenos.lotGuideTitle') }}</strong>
        </header>

        <div class="lot-guide__stage" aria-hidden="true">
          <div v-if="step === 0" class="scene scene-colors">
            <span class="swatch is-free"><i />{{ t('terrenos.estado.disponible') }}</span>
            <span class="swatch is-taken"><i />{{ t('terrenos.estado.asignado') }}</span>
            <span class="swatch is-hold"><i />{{ t('terrenos.estado.reservado') }}</span>
            <span class="swatch is-blocked"><i />{{ t('terrenos.estado.no_disponible') }}</span>
          </div>

          <div v-else-if="step === 1" class="scene scene-map" :class="{ 'is-touch': isMobile }">
            <span class="plot is-taken">L1</span>
            <span class="plot is-free">L4</span>
            <span class="plot is-blocked">L9</span>
            <span class="plot is-hold">L6</span>
            <div v-if="isMobile" class="finger finger--hold">
              <span class="finger__ring" />
              <span class="finger__pad" />
            </div>
            <svg v-else class="pointer" viewBox="0 0 24 24">
              <path d="M5 2.5 19 12l-7.2 1.2L8.2 21.5 6.4 14 5 2.5Z" />
            </svg>
            <div v-if="isMobile" class="menu-pop">
              <small>L4</small>
              <em>{{ t('terrenos.elegirEsteLote') }}</em>
            </div>
          </div>

          <div v-else-if="step === 2" class="scene" :class="isMobile ? 'scene-menu' : 'scene-list'">
            <div v-if="isMobile" class="fake-menu">
              <small>L4</small>
              <em>{{ t('terrenos.elegirEsteLote') }}</em>
            </div>
            <div v-else class="fake-row">
              <span>
                <strong>L4</strong>
                <small>{{ t('terrenos.estado.disponible') }}</small>
              </span>
              <em>{{ t('terrenos.elegirEsteLote') }}</em>
            </div>
            <div v-if="isMobile" class="finger finger--button">
              <span class="finger__ring finger__ring--tap" />
              <span class="finger__pad" />
            </div>
            <svg v-else class="pointer" viewBox="0 0 24 24">
              <path d="M5 2.5 19 12l-7.2 1.2L8.2 21.5 6.4 14 5 2.5Z" />
            </svg>
          </div>

          <div v-else class="scene scene-confirm" :class="{ 'is-touch': isMobile }">
            <div class="fake-dialog">
              <strong>{{ t('terrenos.elegirLote') }}</strong>
              <span>L4</span>
              <em>{{ t('terrenos.confirmarLote') }}</em>
            </div>
            <div v-if="isMobile" class="finger finger--confirm">
              <span class="finger__ring finger__ring--tap" />
              <span class="finger__pad" />
            </div>
            <svg v-else class="pointer" viewBox="0 0 24 24">
              <path d="M5 2.5 19 12l-7.2 1.2L8.2 21.5 6.4 14 5 2.5Z" />
            </svg>
            <i class="pi pi-check-circle scene-confirm__ok" />
          </div>
        </div>

        <h2>{{ current.title }}</h2>
        <p>{{ current.text }}</p>

        <div class="lot-guide__dots">
          <button
            v-for="index in STEP_COUNT"
            :key="index"
            type="button"
            :class="{ 'is-on': index - 1 === step }"
            :aria-label="t('terrenos.lotGuideStep', { current: index, total: STEP_COUNT })"
            @click="go(index - 1)"
          />
        </div>

        <footer class="lot-guide__actions">
          <Button :label="t('terrenos.lotGuideSkip')" text @click="close" />
          <span>
            <Button v-if="step > 0" :label="t('terrenos.lotGuideBack')" severity="secondary" outlined @click="go(step - 1)" />
            <Button
              :label="isLast ? t('terrenos.lotGuideDone') : t('terrenos.lotGuideNext')"
              :icon="isLast ? 'pi pi-check' : 'pi pi-arrow-right'"
              icon-pos="right"
              @click="isLast ? close() : go(step + 1)"
            />
          </span>
        </footer>
      </article>
    </div>
  </Teleport>
</template>

<style scoped>
.lot-guide {
  position: fixed;
  inset: 0;
  z-index: 1400;
  display: grid;
  place-items: center;
  padding: 1rem;
}

.lot-guide__scrim {
  position: absolute;
  inset: 0;
  border: 0;
  background: rgb(7 30 72 / 46%);
  cursor: pointer;
}

.lot-guide__card {
  position: relative;
  width: min(440px, 100%);
  padding: 1rem 1rem 0.85rem;
  border-radius: 16px;
  background: #fff;
  color: #071e48;
  box-shadow: 0 18px 50px rgb(7 30 72 / 28%);
}

.lot-guide__head {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: 0.75rem;
  margin-bottom: 0.75rem;
}

.lot-guide__head span {
  color: #5b6b82;
  font-size: 0.75rem;
  font-weight: 700;
}

.lot-guide__head strong {
  color: #071e48;
  font-size: 0.95rem;
}

.lot-guide__stage {
  position: relative;
  height: 168px;
  margin-bottom: 0.85rem;
  overflow: hidden;
  border-radius: 12px;
  background: #f4f7fb;
}

.lot-guide__card h2 {
  margin: 0;
  color: #071e48;
  font-size: 1.05rem;
}

.lot-guide__card p {
  min-height: 3rem;
  margin: 0.35rem 0 0.85rem;
  color: #5b6b82;
  font-size: 0.92rem;
  line-height: 1.4;
}

.scene {
  position: absolute;
  inset: 0;
}

.scene-colors {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 0.55rem;
  padding: 0.85rem;
}

.swatch {
  display: flex;
  align-items: center;
  gap: 0.45rem;
  padding: 0.55rem 0.7rem;
  border-radius: 10px;
  background: #fff;
  color: #071e48;
  font-size: 0.82rem;
  font-weight: 700;
  animation: swatch-in 0.7s ease both;
}

.swatch:nth-child(2) { animation-delay: 0.15s; }
.swatch:nth-child(3) { animation-delay: 0.3s; }
.swatch:nth-child(4) { animation-delay: 0.45s; }

.swatch i {
  width: 0.7rem;
  height: 0.7rem;
  border-radius: 50%;
  animation: pulse 1.6s ease-in-out infinite;
}

.swatch.is-free i { background: #2e7d32; }
.swatch.is-taken i { background: #1565c0; }
.swatch.is-hold i { background: #f9a825; }
.swatch.is-blocked i { background: #c62828; }

.scene-map {
  background:
    linear-gradient(160deg, rgb(46 125 50 / 12%), transparent 40%),
    #e7eef6;
}

.plot {
  position: absolute;
  display: grid;
  place-items: center;
  width: 58px;
  height: 46px;
  border: 2px solid;
  border-radius: 8px;
  color: #071e48;
  font-size: 0.75rem;
  font-weight: 800;
  background: rgb(255 255 255 / 80%);
}

.plot.is-taken { top: 22px; left: 28px; border-color: #1565c0; }
.plot.is-free {
  top: 58px;
  left: 132px;
  border-color: #2e7d32;
  background: rgb(46 125 50 / 16%);
  animation: target 1.8s ease-in-out infinite;
}
.plot.is-blocked { top: 28px; right: 36px; border-color: #c62828; }
.plot.is-hold { bottom: 16px; left: 22px; border-color: #f9a825; }

.scene-list,
.scene-menu,
.scene-confirm {
  display: grid;
  place-items: center;
}

.fake-row,
.fake-dialog {
  width: min(280px, 86%);
  padding: 0.75rem;
  border-radius: 12px;
  background: #fff;
  box-shadow: 0 8px 20px rgb(7 30 72 / 10%);
}

.fake-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
}

.fake-row strong,
.fake-dialog strong,
.fake-dialog span {
  display: block;
  color: #071e48;
}

.fake-row small,
.fake-dialog span {
  color: #5b6b82;
  font-size: 0.75rem;
  font-weight: 600;
}

.fake-row em,
.fake-dialog em,
.fake-menu em,
.menu-pop em {
  display: inline-flex;
  align-items: center;
  padding: 0.4rem 0.65rem;
  border-radius: 8px;
  background: #1d4ed8;
  color: #fff;
  font-size: 0.75rem;
  font-style: normal;
  font-weight: 700;
  animation: press 1.8s ease-in-out infinite;
}

.fake-dialog {
  display: flex;
  flex-direction: column;
  gap: 0.45rem;
}

.fake-dialog em {
  justify-content: center;
}

.menu-pop,
.fake-menu {
  position: absolute;
  display: flex;
  flex-direction: column;
  gap: 0.35rem;
  min-width: 168px;
  padding: 0.45rem;
  border-radius: 10px;
  background: #fff;
  box-shadow: 0 8px 20px rgb(7 30 72 / 16%);
  color: #071e48;
}

.menu-pop {
  top: 28px;
  left: 168px;
  animation: menu-pop-in 2.4s ease-in-out infinite;
}

.fake-menu {
  position: relative;
  top: auto;
  left: auto;
}

.menu-pop small,
.fake-menu small {
  padding: 0 0.35rem;
  color: #5b6b82;
  font-size: 0.72rem;
  font-weight: 700;
}

.menu-pop em,
.fake-menu em {
  justify-content: flex-start;
}

.pointer,
.finger {
  position: absolute;
  pointer-events: none;
}

.pointer {
  width: 28px;
  height: 28px;
  fill: #071e48;
  filter: drop-shadow(0 2px 2px rgb(7 30 72 / 25%));
  animation: point-map 1.8s ease-in-out infinite;
}

.scene-list .pointer,
.scene-confirm .pointer {
  animation-name: point-button;
}

.finger {
  width: 42px;
  height: 52px;
}

.finger__pad {
  position: absolute;
  top: 10px;
  left: 8px;
  width: 26px;
  height: 34px;
  border-radius: 13px 13px 16px 16px;
  background: linear-gradient(180deg, #4a5d78 0%, #071e48 100%);
  box-shadow: 0 4px 10px rgb(7 30 72 / 35%);
}

.finger__ring {
  position: absolute;
  top: 4px;
  left: 2px;
  width: 38px;
  height: 38px;
  border: 3px solid #1d4ed8;
  border-radius: 50%;
  opacity: 0;
}

.finger--hold {
  animation: hold-map 2.4s ease-in-out infinite;
}

.finger--hold .finger__ring {
  animation: hold-ring 2.4s ease-in-out infinite;
}

.finger--hold .finger__pad {
  animation: hold-pad 2.4s ease-in-out infinite;
}

.finger--button {
  animation: tap-menu 1.8s ease-in-out infinite;
}

.finger--confirm {
  animation: tap-confirm 1.8s ease-in-out infinite;
}

.finger__ring--tap {
  animation: tap-ring 1.8s ease-in-out infinite;
}

.scene-confirm__ok {
  position: absolute;
  top: 18px;
  right: 28px;
  color: #2e7d32;
  font-size: 1.4rem;
  animation: pop 1.8s ease-in-out infinite;
}

.lot-guide__dots {
  display: flex;
  justify-content: center;
  gap: 0.4rem;
  margin-bottom: 0.75rem;
}

.lot-guide__dots button {
  width: 8px;
  height: 8px;
  padding: 0;
  border: 0;
  border-radius: 50%;
  background: #c5d0de;
  cursor: pointer;
}

.lot-guide__dots button.is-on {
  width: 18px;
  border-radius: 999px;
  background: #1d4ed8;
}

.lot-guide__actions {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
}

.lot-guide__actions > span {
  display: flex;
  gap: 0.4rem;
}

@keyframes swatch-in {
  from { opacity: 0; transform: translateY(8px); }
  to { opacity: 1; transform: none; }
}

@keyframes pulse {
  0%, 100% { transform: scale(1); }
  50% { transform: scale(1.35); }
}

@keyframes target {
  0%, 100% { box-shadow: 0 0 0 0 rgb(46 125 50 / 0%); }
  50% { box-shadow: 0 0 0 8px rgb(46 125 50 / 28%); }
}

@keyframes point-map {
  0%, 12% { top: 120px; left: 214px; }
  50%, 100% { top: 66px; left: 148px; }
  58% { transform: scale(0.82); }
}

@keyframes hold-map {
  0%, 12% { top: 118px; left: 206px; }
  38%, 100% { top: 64px; left: 144px; }
}

@keyframes hold-ring {
  0%, 38% { opacity: 0; transform: scale(0.4); }
  55% { opacity: 1; transform: scale(1.15); }
  78%, 100% { opacity: 0.25; transform: scale(1.7); }
}

@keyframes hold-pad {
  0%, 38% { transform: scale(1); }
  50%, 100% { transform: scale(0.86); }
}

@keyframes menu-pop-in {
  0%, 62% { opacity: 0; transform: translateY(8px); }
  76%, 100% { opacity: 1; transform: none; }
}

@keyframes tap-menu {
  0% { top: 118px; left: 36px; }
  42%, 100% { top: 86px; left: 196px; }
}

@keyframes tap-confirm {
  0% { top: 118px; left: 36px; }
  42%, 100% { top: 104px; left: 198px; }
}

@keyframes tap-ring {
  0%, 42% { opacity: 0; transform: scale(0.5); }
  58% { opacity: 1; transform: scale(1.1); }
  80%, 100% { opacity: 0; transform: scale(1.45); }
}

@keyframes point-button {
  0% { top: 108px; left: 40px; }
  42%, 100% { top: 78px; left: 230px; }
  52% { transform: scale(0.82); }
}

@keyframes press {
  0%, 40%, 100% { transform: none; }
  52% { transform: scale(0.94); }
}

@keyframes pop {
  0%, 55% { opacity: 0; transform: scale(0.6); }
  75%, 100% { opacity: 1; transform: scale(1); }
}

@media (prefers-reduced-motion: reduce) {
  .swatch,
  .swatch i,
  .plot.is-free,
  .fake-row em,
  .fake-dialog em,
  .fake-menu em,
  .menu-pop,
  .menu-pop em,
  .pointer,
  .finger,
  .finger__ring,
  .finger__pad,
  .scene-confirm__ok {
    animation: none;
  }
}
</style>
