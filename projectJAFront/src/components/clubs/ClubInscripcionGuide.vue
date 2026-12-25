<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import { DEFAULT_LOADER_LOGOS } from '@/modules/auth/clubLogin'

const props = defineProps<{
  visible: boolean
  formStep?: number
}>()

const emit = defineEmits<{
  close: []
}>()

const { t } = useI18n()
const step = ref(0)
const STEP_COUNT = 5
const STEP_MS = 6200
let timer: number | null = null

const steps = computed(() => [
  {
    title: t('clubInscripcion.guideStep1Title'),
    text: t('clubInscripcion.guideStep1Text'),
  },
  {
    title: t('clubInscripcion.guideStep2Title'),
    text: t('clubInscripcion.guideStep2Text'),
  },
  {
    title: t('clubInscripcion.guideStep3Title'),
    text: t('clubInscripcion.guideStep3Text'),
  },
  {
    title: t('clubInscripcion.guideStep4Title'),
    text: t('clubInscripcion.guideStep4Text'),
  },
  {
    title: t('clubInscripcion.guideStep5Title'),
    text: t('clubInscripcion.guideStep5Text'),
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

function startIndex(): number {
  if (props.formStep === 2) return 2
  if (props.formStep === 3) return 4
  return 0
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
    step.value = startIndex()
    schedule()
  },
  { immediate: true },
)

onBeforeUnmount(clearTimer)
</script>

<template>
  <Teleport to="body">
    <div v-if="visible" class="club-guide" role="dialog" aria-modal="true" :aria-label="t('clubInscripcion.guideTitle')">
      <button type="button" class="club-guide__scrim" :aria-label="t('clubInscripcion.guideSkip')" @click="close" />
      <article class="club-guide__card">
        <header class="club-guide__head">
          <span>{{ t('clubInscripcion.guideStep', { current: step + 1, total: STEP_COUNT }) }}</span>
          <strong>{{ t('clubInscripcion.guideTitle') }}</strong>
        </header>

        <div class="club-guide__stage" aria-hidden="true">
          <div v-if="step === 0" class="scene scene-location">
            <div class="fake-steps">
              <span class="is-on">1</span>
              <span>2</span>
              <span>3</span>
            </div>
            <label class="fake-field is-fill-1">
              <small>{{ t('clubInscripcion.asociacion') }}</small>
              <em>{{ t('clubInscripcion.guideDemoAsociacion') }}</em>
            </label>
            <label class="fake-field is-fill-2">
              <small>{{ t('clubInscripcion.zona') }}</small>
              <em>{{ t('clubInscripcion.guideDemoZona') }}</em>
            </label>
            <label class="fake-field is-fill-3">
              <small>{{ t('clubInscripcion.distrito') }}</small>
              <em>{{ t('clubInscripcion.guideDemoDistrito') }}</em>
            </label>
            <label class="fake-field is-fill-4">
              <small>{{ t('clubInscripcion.iglesia') }}</small>
              <em>{{ t('clubInscripcion.guideDemoIglesia') }}</em>
            </label>
            <svg class="pointer pointer--location" viewBox="0 0 24 24">
              <path d="M5 2.5 19 12l-7.2 1.2L8.2 21.5 6.4 14 5 2.5Z" />
            </svg>
          </div>

          <div v-else-if="step === 1" class="scene scene-church">
            <div class="fake-head">
              <small>{{ t('clubInscripcion.iglesia') }}</small>
              <b>{{ t('clubInscripcion.requestMissing') }}</b>
            </div>
            <div class="fake-select">{{ t('clubInscripcion.iglesiaPlaceholder') }}</div>
            <div class="fake-request">
              <em>{{ t('clubInscripcion.guideDemoIglesiaNueva') }}</em>
              <em>{{ t('clubInscripcion.guideDemoDireccion') }}</em>
            </div>
            <svg class="pointer pointer--church" viewBox="0 0 24 24">
              <path d="M5 2.5 19 12l-7.2 1.2L8.2 21.5 6.4 14 5 2.5Z" />
            </svg>
          </div>

          <div v-else-if="step === 2" class="scene scene-club">
            <div class="fake-steps">
              <span class="is-done">1</span>
              <span class="is-on">2</span>
              <span>3</span>
            </div>
            <label class="fake-field is-open">
              <small>{{ t('clubs.name') }}</small>
              <em>{{ t('clubInscripcion.clubPlaceholder') }}</em>
            </label>
            <div class="fake-options">
              <span>{{ t('clubInscripcion.guideDemoClubA') }}</span>
              <span class="is-pick">{{ t('clubInscripcion.guideDemoClubB') }}</span>
            </div>
            <svg class="pointer pointer--club" viewBox="0 0 24 24">
              <path d="M5 2.5 19 12l-7.2 1.2L8.2 21.5 6.4 14 5 2.5Z" />
            </svg>
          </div>

          <div v-else-if="step === 3" class="scene scene-new-club">
            <div class="fake-head">
              <small>{{ t('clubs.name') }}</small>
              <b>{{ t('clubInscripcion.requestClub') }}</b>
            </div>
            <div class="fake-request is-club">
              <em>{{ t('clubInscripcion.guideDemoClubNuevo') }}</em>
              <span class="fake-types">
                <i class="is-on">
                  <img :src="DEFAULT_LOADER_LOGOS.conquistadores" alt="" />
                  {{ t('clubs.typeConquistadores') }}
                </i>
                <i>
                  <img :src="DEFAULT_LOADER_LOGOS.aventureros" alt="" />
                  {{ t('clubs.typeAventureros') }}
                </i>
                <i>
                  <img :src="DEFAULT_LOADER_LOGOS.guias_mayores" alt="" />
                  {{ t('clubs.typeGuias') }}
                </i>
              </span>
            </div>
            <svg class="pointer pointer--new-club" viewBox="0 0 24 24">
              <path d="M5 2.5 19 12l-7.2 1.2L8.2 21.5 6.4 14 5 2.5Z" />
            </svg>
          </div>

          <div v-else class="scene scene-user">
            <div class="fake-steps">
              <span class="is-done">1</span>
              <span class="is-done">2</span>
              <span class="is-on">3</span>
            </div>
            <label class="fake-field is-fill-1">
              <small>{{ t('clubInscripcion.cargo') }}</small>
              <em>{{ t('clubs.boardDirector') }}</em>
            </label>
            <label class="fake-field is-fill-2">
              <small>{{ t('auth.email') }}</small>
              <em>{{ t('clubInscripcion.guideDemoEmail') }}</em>
            </label>
            <label class="fake-field is-fill-3">
              <small>{{ t('clubInscripcion.telefonoUsuario') }}</small>
              <em>{{ t('clubInscripcion.guideDemoTelefono') }}</em>
            </label>
            <em class="fake-submit">{{ t('clubInscripcion.submit') }}</em>
            <svg class="pointer pointer--user" viewBox="0 0 24 24">
              <path d="M5 2.5 19 12l-7.2 1.2L8.2 21.5 6.4 14 5 2.5Z" />
            </svg>
            <i class="pi pi-check-circle scene-user__ok" />
          </div>
        </div>

        <h2>{{ current.title }}</h2>
        <p>{{ current.text }}</p>

        <div class="club-guide__dots">
          <button
            v-for="index in STEP_COUNT"
            :key="index"
            type="button"
            :class="{ 'is-on': index - 1 === step }"
            :aria-label="t('clubInscripcion.guideStep', { current: index, total: STEP_COUNT })"
            @click="go(index - 1)"
          />
        </div>

        <footer class="club-guide__actions">
          <Button :label="t('clubInscripcion.guideSkip')" text @click="close" />
          <span>
            <Button
              v-if="step > 0"
              :label="t('clubInscripcion.guideBack')"
              severity="secondary"
              outlined
              @click="go(step - 1)"
            />
            <Button
              :label="isLast ? t('clubInscripcion.guideDone') : t('clubInscripcion.guideNext')"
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
.club-guide {
  position: fixed;
  inset: 0;
  z-index: 1400;
  display: grid;
  place-items: center;
  padding: 1rem;
}

.club-guide__scrim {
  position: absolute;
  inset: 0;
  border: 0;
  background: rgb(7 30 72 / 46%);
  cursor: pointer;
}

.club-guide__card {
  position: relative;
  width: min(460px, 100%);
  padding: 1rem 1rem 0.85rem;
  border-radius: 16px;
  background: #fff;
  color: #071e48;
  box-shadow: 0 18px 50px rgb(7 30 72 / 28%);
}

.club-guide__head {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: 0.75rem;
  margin-bottom: 0.75rem;
}

.club-guide__head span {
  color: #5b6b82;
  font-size: 0.75rem;
  font-weight: 700;
}

.club-guide__head strong {
  color: #071e48;
  font-size: 0.95rem;
}

.club-guide__stage {
  position: relative;
  height: 214px;
  margin-bottom: 0.85rem;
  overflow: hidden;
  border-radius: 12px;
  background: #f4f7fb;
}

.club-guide__card h2 {
  margin: 0;
  color: #071e48;
  font-size: 1.05rem;
}

.club-guide__card p {
  min-height: 3.2rem;
  margin: 0.35rem 0 0.85rem;
  color: #5b6b82;
  font-size: 0.92rem;
  line-height: 1.4;
}

.scene {
  position: absolute;
  inset: 0;
  padding: 0.7rem 0.8rem;
}

.fake-steps {
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  gap: 0.3rem;
  margin-bottom: 0.45rem;
}

.fake-steps span {
  padding: 0.22rem 0;
  border-radius: 6px;
  background: #e4ebf3;
  color: #5b6b82;
  font-size: 0.68rem;
  font-weight: 700;
  text-align: center;
}

.fake-steps span.is-on {
  background: #dbe7ff;
  color: #071e48;
}

.fake-steps span.is-done {
  color: #15803d;
}

.fake-field,
.fake-select,
.fake-request em,
.fake-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.4rem;
}

.fake-field,
.fake-select {
  min-height: 1.7rem;
  margin-top: 0.28rem;
  padding: 0.2rem 0.5rem;
  border: 1px solid #d5deea;
  border-radius: 8px;
  background: #fff;
}

.fake-field small,
.fake-head small,
.fake-select {
  color: #5b6b82;
  font-size: 0.68rem;
  font-weight: 700;
}

.fake-field em,
.fake-request em {
  color: #071e48;
  font-size: 0.72rem;
  font-style: normal;
  font-weight: 700;
}

.fake-field.is-fill-1 em { animation: fill-in 6s ease both; }
.fake-field.is-fill-2 em { animation: fill-in 6s ease 0.7s both; }
.fake-field.is-fill-3 em { animation: fill-in 6s ease 1.4s both; }
.fake-field.is-fill-4 em { animation: fill-in 6s ease 2.1s both; }

.fake-head b {
  color: #1d4ed8;
  font-size: 0.68rem;
  animation: press 2.2s ease-in-out infinite;
}

.fake-select {
  animation: hide-select 6s ease both;
}

.fake-request {
  display: flex;
  flex-direction: column;
  gap: 0.3rem;
  margin-top: 0.4rem;
}

.fake-request em {
  min-height: 1.7rem;
  padding: 0.2rem 0.5rem;
  border: 1px solid #d5deea;
  border-radius: 8px;
  background: #fff;
  animation: request-in 6s ease both;
}

.fake-request em:nth-child(2) {
  animation-delay: 0.45s;
}

.fake-options {
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
  margin-top: 0.35rem;
  padding: 0.3rem;
  border-radius: 8px;
  background: #fff;
  box-shadow: 0 8px 18px rgb(7 30 72 / 10%);
}

.fake-options span {
  padding: 0.28rem 0.45rem;
  border-radius: 6px;
  color: #071e48;
  font-size: 0.72rem;
  font-weight: 700;
}

.fake-options .is-pick {
  background: #dbe7ff;
  animation: press 2s ease-in-out infinite;
}

.fake-types {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 0.35rem;
}

.fake-types i {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0.2rem;
  padding: 0.35rem 0.2rem;
  border: 1px solid #d5deea;
  border-radius: 8px;
  background: #fff;
  color: #5b6b82;
  font-size: 0.58rem;
  font-style: normal;
  font-weight: 700;
  text-align: center;
}

.fake-types img {
  width: 1.7rem;
  height: 1.7rem;
  object-fit: contain;
}

.fake-types i.is-on {
  border-color: #0b2f6b;
  background: #f4f7fb;
  color: #071e48;
  animation: press 2s ease-in-out infinite;
}

.fake-submit {
  display: inline-flex;
  margin-top: 0.55rem;
  padding: 0.4rem 0.7rem;
  border-radius: 8px;
  background: #1d4ed8;
  color: #fff;
  font-size: 0.75rem;
  font-style: normal;
  font-weight: 700;
  animation: press 2s ease-in-out 1.4s infinite;
}

.pointer {
  position: absolute;
  width: 26px;
  height: 26px;
  fill: #071e48;
  filter: drop-shadow(0 2px 2px rgb(7 30 72 / 25%));
  pointer-events: none;
}

.pointer--location { animation: point-location 6s ease-in-out infinite; }
.pointer--church { animation: point-church 6s ease-in-out infinite; }
.pointer--club { animation: point-club 6s ease-in-out infinite; }
.pointer--new-club { animation: point-new-club 6s ease-in-out infinite; }
.pointer--user { animation: point-user 6s ease-in-out infinite; }

.scene-user__ok {
  position: absolute;
  top: 18px;
  right: 22px;
  color: #2e7d32;
  font-size: 1.3rem;
  animation: pop 6s ease-in-out infinite;
}

.club-guide__dots {
  display: flex;
  justify-content: center;
  gap: 0.4rem;
  margin-bottom: 0.75rem;
}

.club-guide__dots button {
  width: 8px;
  height: 8px;
  padding: 0;
  border: 0;
  border-radius: 50%;
  background: #c5d0de;
  cursor: pointer;
}

.club-guide__dots button.is-on {
  width: 18px;
  border-radius: 999px;
  background: #1d4ed8;
}

.club-guide__actions {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
}

.club-guide__actions > span {
  display: flex;
  gap: 0.4rem;
}

@keyframes fill-in {
  0%, 12% { opacity: 0; transform: translateY(4px); }
  22%, 100% { opacity: 1; transform: none; }
}

@keyframes request-in {
  0%, 38% { opacity: 0; transform: translateY(6px); }
  52%, 100% { opacity: 1; transform: none; }
}

@keyframes hide-select {
  0%, 32% { opacity: 1; }
  42%, 100% { opacity: 0.25; }
}

@keyframes press {
  0%, 40%, 100% { transform: none; }
  52% { transform: scale(0.94); }
}

@keyframes pop {
  0%, 62% { opacity: 0; transform: scale(0.6); }
  78%, 100% { opacity: 1; transform: scale(1); }
}

@keyframes point-location {
  0% { top: 52px; left: 250px; }
  18% { top: 52px; left: 300px; }
  36% { top: 86px; left: 300px; }
  54% { top: 120px; left: 300px; }
  72%, 100% { top: 154px; left: 300px; }
}

@keyframes point-church {
  0%, 18% { top: 28px; left: 300px; }
  28% { top: 28px; left: 300px; transform: scale(0.82); }
  48%, 100% { top: 118px; left: 280px; }
}

@keyframes point-club {
  0%, 20% { top: 58px; left: 300px; }
  48%, 100% { top: 128px; left: 250px; }
}

@keyframes point-new-club {
  0%, 16% { top: 28px; left: 292px; }
  26% { transform: scale(0.82); }
  50%, 100% { top: 118px; left: 168px; }
}

@keyframes point-user {
  0%, 18% { top: 52px; left: 300px; }
  42% { top: 86px; left: 300px; }
  68%, 100% { top: 148px; left: 168px; }
}

@media (prefers-reduced-motion: reduce) {
  .fake-field em,
  .fake-head b,
  .fake-select,
  .fake-request em,
  .fake-options .is-pick,
  .fake-types i.is-on,
  .fake-submit,
  .pointer,
  .scene-user__ok {
    animation: none;
  }
}
</style>
