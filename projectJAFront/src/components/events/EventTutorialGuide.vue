<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'

const props = defineProps<{
  visible: boolean
  variant: 'evidence' | 'enroll'
}>()

const emit = defineEmits<{
  close: []
}>()

const { t } = useI18n()
const STEP_COUNT = 4
const STEP_MS = 5200
const step = ref(0)
let timer: number | null = null

const steps = computed(() =>
  props.variant === 'evidence'
    ? [
        { title: t('events.evidenceGuideStep1Title'), text: t('events.evidenceGuideStep1Text') },
        { title: t('events.evidenceGuideStep2Title'), text: t('events.evidenceGuideStep2Text') },
        { title: t('events.evidenceGuideStep3Title'), text: t('events.evidenceGuideStep3Text') },
        { title: t('events.evidenceGuideStep4Title'), text: t('events.evidenceGuideStep4Text') },
      ]
    : [
        { title: t('events.enrollGuideStep1Title'), text: t('events.enrollGuideStep1Text') },
        { title: t('events.enrollGuideStep2Title'), text: t('events.enrollGuideStep2Text') },
        { title: t('events.enrollGuideStep3Title'), text: t('events.enrollGuideStep3Text') },
        { title: t('events.enrollGuideStep4Title'), text: t('events.enrollGuideStep4Text') },
      ],
)

const current = computed(() => steps.value[step.value] ?? steps.value[0])
const isLast = computed(() => step.value === STEP_COUNT - 1)
const title = computed(() =>
  props.variant === 'evidence' ? t('events.evidenceGuideTitle') : t('events.enrollGuideTitle'),
)

function stopTimer(): void {
  if (timer !== null) {
    window.clearTimeout(timer)
    timer = null
  }
}

function schedule(): void {
  stopTimer()
  if (!props.visible || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return
  timer = window.setTimeout(() => {
    if (step.value < STEP_COUNT - 1) go(step.value + 1)
  }, STEP_MS)
}

function go(next: number): void {
  step.value = Math.min(STEP_COUNT - 1, Math.max(0, next))
  schedule()
}

function close(): void {
  stopTimer()
  emit('close')
}

watch(
  () => props.visible,
  (visible) => {
    if (!visible) {
      stopTimer()
      return
    }
    step.value = 0
    schedule()
  },
)

onBeforeUnmount(stopTimer)
</script>

<template>
  <Teleport to="body">
    <div v-if="visible" class="event-guide" role="dialog" aria-modal="true" :aria-label="title">
      <button type="button" class="event-guide__scrim" :aria-label="t('events.tutorialSkip')" @click="close" />
      <article class="event-guide__card">
        <header class="event-guide__head">
          <strong>{{ title }}</strong>
          <span>{{ t('events.tutorialStep', { current: step + 1, total: STEP_COUNT }) }}</span>
        </header>

        <div class="event-guide__stage" :data-step="step" :data-variant="variant" aria-hidden="true">
          <div v-if="variant === 'evidence' && step === 0" class="scene">
            <div class="tree">
              <span class="tree__root">{{ t('events.evidenceGuideDemoEvent') }}</span>
              <span class="tree__node">{{ t('events.evidenceGuideDemoSubA') }}</span>
              <span class="tree__node is-on">{{ t('events.evidenceGuideDemoSubB') }}</span>
              <span class="tree__node">{{ t('events.evidenceGuideDemoSubC') }}</span>
            </div>
            <svg class="pointer pointer--tree" viewBox="0 0 24 24">
              <path d="M5 2.5 19 12l-7.2 1.2L8.2 21.5 6.4 14 5 2.5Z" />
            </svg>
          </div>

          <div v-else-if="variant === 'evidence' && step === 1" class="scene">
            <p class="scene__label">{{ t('events.evidenceGuideDemoType') }}</p>
            <div class="chips">
              <span class="is-on"><i class="pi pi-image" /> {{ t('events.evidenceGuideDemoPhoto') }}</span>
              <span><i class="pi pi-video" /> {{ t('events.evidenceGuideDemoVideo') }}</span>
              <span><i class="pi pi-link" /> {{ t('events.evidenceGuideDemoLink') }}</span>
            </div>
            <svg class="pointer pointer--chip" viewBox="0 0 24 24">
              <path d="M5 2.5 19 12l-7.2 1.2L8.2 21.5 6.4 14 5 2.5Z" />
            </svg>
          </div>

          <div v-else-if="variant === 'evidence' && step === 2" class="scene">
            <div class="drop">
              <i class="pi pi-cloud-upload" />
              <strong>{{ t('events.evidenceGuideDemoUpload') }}</strong>
              <em class="drop__file">{{ t('events.evidenceGuideDemoFile') }}</em>
            </div>
            <svg class="pointer pointer--drop" viewBox="0 0 24 24">
              <path d="M5 2.5 19 12l-7.2 1.2L8.2 21.5 6.4 14 5 2.5Z" />
            </svg>
          </div>

          <div v-else-if="variant === 'evidence'" class="scene">
            <div class="saved">
              <i class="pi pi-check-circle" />
              <strong>{{ t('events.evidenceGuideDemoSaved') }}</strong>
              <em>{{ t('events.evidenceGuideDemoFile') }}</em>
            </div>
            <span class="fake-btn">{{ t('events.saveEvidence') }}</span>
          </div>

          <div v-else-if="step === 0" class="scene">
            <div class="members">
              <span class="is-on"><i class="pi pi-check" /> {{ t('events.enrollGuideDemoMemberA') }}</span>
              <span class="is-on"><i class="pi pi-check" /> {{ t('events.enrollGuideDemoMemberB') }}</span>
              <span><i class="pi pi-plus" /> {{ t('events.enrollGuideDemoMemberC') }}</span>
            </div>
            <svg class="pointer pointer--member" viewBox="0 0 24 24">
              <path d="M5 2.5 19 12l-7.2 1.2L8.2 21.5 6.4 14 5 2.5Z" />
            </svg>
          </div>

          <div v-else-if="step === 1" class="scene">
            <div class="summary">
              <span>{{ t('events.enrollGuideDemoCount') }}</span>
              <strong>12</strong>
              <em>{{ t('events.enrollGuideDemoTotal') }}</em>
            </div>
            <span class="fake-btn">{{ t('events.enrollContinueSummary') }}</span>
          </div>

          <div v-else-if="step === 2" class="scene">
            <div class="drop">
              <i class="pi pi-receipt" />
              <strong>{{ t('events.enrollGuideDemoPay') }}</strong>
              <em class="drop__file">{{ t('events.enrollGuideDemoReceipt') }}</em>
            </div>
            <svg class="pointer pointer--drop" viewBox="0 0 24 24">
              <path d="M5 2.5 19 12l-7.2 1.2L8.2 21.5 6.4 14 5 2.5Z" />
            </svg>
          </div>

          <div v-else class="scene">
            <div class="saved">
              <i class="pi pi-send" />
              <strong>{{ t('events.enrollGuideDemoSent') }}</strong>
              <em>{{ t('events.enrollGuideDemoSentHint') }}</em>
            </div>
            <span class="fake-btn">{{ t('events.enrollWizardSubmit') }}</span>
          </div>
        </div>

        <h2>{{ current.title }}</h2>
        <p>{{ current.text }}</p>

        <div class="event-guide__dots">
          <button
            v-for="index in STEP_COUNT"
            :key="index"
            type="button"
            :class="{ 'is-on': index - 1 === step }"
            :aria-label="t('events.tutorialStep', { current: index, total: STEP_COUNT })"
            @click="go(index - 1)"
          />
        </div>

        <footer class="event-guide__actions">
          <Button :label="t('events.tutorialSkip')" text @click="close" />
          <span>
            <Button
              v-if="step > 0"
              :label="t('events.tutorialBack')"
              severity="secondary"
              outlined
              @click="go(step - 1)"
            />
            <Button
              :label="isLast ? t('events.tutorialDone') : t('events.tutorialNext')"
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
.event-guide {
  position: fixed;
  inset: 0;
  z-index: 1600;
  display: grid;
  place-items: center;
  padding: 1rem;
}

.event-guide__scrim {
  position: absolute;
  inset: 0;
  border: 0;
  background: rgb(7 30 72 / 46%);
  cursor: pointer;
}

.event-guide__card {
  position: relative;
  width: min(460px, 100%);
  padding: 1rem 1rem 0.85rem;
  border-radius: 16px;
  background: #fff;
  color: #071e48;
  box-shadow: 0 18px 50px rgb(7 30 72 / 28%);
}

.event-guide__head {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: 0.75rem;
  margin-bottom: 0.75rem;
}

.event-guide__head span {
  color: #5b6b82;
  font-size: 0.75rem;
  font-weight: 700;
}

.event-guide__head strong {
  color: #071e48;
  font-size: 0.95rem;
}

.event-guide__stage {
  position: relative;
  min-height: 168px;
  margin-bottom: 0.85rem;
  overflow: hidden;
  border: 1px solid #d7e0ee;
  border-radius: 12px;
  background: linear-gradient(180deg, #f4f7fc, #fff);
}

.scene {
  position: relative;
  min-height: 168px;
  padding: 0.85rem;
}

.event-guide h2 {
  margin: 0 0 0.35rem;
  color: #071e48;
  font-size: 1.05rem;
}

.event-guide p {
  margin: 0;
  color: #5b6b82;
  font-size: 0.88rem;
  line-height: 1.4;
}

.event-guide__dots {
  display: flex;
  justify-content: center;
  gap: 0.4rem;
  margin: 0.85rem 0 0.7rem;
}

.event-guide__dots button {
  width: 0.55rem;
  height: 0.55rem;
  padding: 0;
  border: 0;
  border-radius: 999px;
  background: #c5d0e0;
  cursor: pointer;
}

.event-guide__dots button.is-on {
  width: 1.15rem;
  background: #0b2f6b;
}

.event-guide__actions {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
}

.event-guide__actions span {
  display: flex;
  gap: 0.4rem;
}

.tree,
.members,
.chips {
  display: grid;
  gap: 0.4rem;
}

.tree__root,
.tree__node,
.members span,
.chips span,
.summary,
.drop,
.saved {
  display: flex;
  align-items: center;
  gap: 0.4rem;
  padding: 0.45rem 0.6rem;
  border-radius: 8px;
  background: #fff;
  color: #071e48;
  box-shadow: 0 1px 0 #e4ebf5;
  font-size: 0.82rem;
  font-weight: 700;
}

.tree__node {
  margin-left: 1rem;
  color: #5b6b82;
}

.tree__node.is-on,
.members span.is-on,
.chips span.is-on {
  background: #0b2f6b;
  color: #fff;
  animation: pulse 1.4s ease-in-out infinite;
}

.chips {
  grid-template-columns: repeat(3, minmax(0, 1fr));
}

.chips span {
  justify-content: center;
  font-size: 0.72rem;
}

.scene__label {
  margin: 0 0 0.55rem !important;
  color: #071e48 !important;
  font-weight: 800;
}

.drop,
.saved,
.summary {
  min-height: 92px;
  flex-direction: column;
  justify-content: center;
  text-align: center;
}

.drop i,
.saved i {
  color: #0b2f6b;
  font-size: 1.4rem;
}

.drop__file {
  color: #0b2f6b;
  font-style: normal;
  opacity: 0;
  animation: appear 0.6s ease 1.1s forwards;
}

.saved i {
  color: #1f7a3a;
}

.summary strong {
  font-size: 1.5rem;
}

.summary em,
.saved em {
  color: #5b6b82;
  font-style: normal;
  font-weight: 600;
}

.fake-btn {
  display: inline-flex;
  margin-top: 0.55rem;
  padding: 0.4rem 0.7rem;
  border-radius: 8px;
  background: #0b2f6b;
  color: #fff;
  font-size: 0.78rem;
  font-weight: 800;
  animation: pulse 1.4s ease-in-out infinite;
}

.pointer {
  position: absolute;
  width: 28px;
  height: 28px;
  fill: #071e48;
  filter: drop-shadow(0 2px 2px rgb(7 30 72 / 25%));
}

.pointer--tree {
  animation: point-tree 2.4s ease-in-out infinite;
}

.pointer--chip {
  animation: point-chip 2.2s ease-in-out infinite;
}

.pointer--drop {
  animation: point-drop 2.2s ease-in-out infinite;
}

.pointer--member {
  animation: point-member 2.4s ease-in-out infinite;
}

@keyframes pulse {
  50% {
    transform: scale(1.03);
  }
}

@keyframes appear {
  to {
    opacity: 1;
  }
}

@keyframes point-tree {
  0%,
  100% {
    top: 78px;
    left: 210px;
  }
  50% {
    top: 86px;
    left: 188px;
  }
}

@keyframes point-chip {
  0%,
  100% {
    top: 78px;
    left: 70px;
  }
  50% {
    top: 86px;
    left: 52px;
  }
}

@keyframes point-drop {
  0%,
  100% {
    top: 96px;
    left: 230px;
  }
  50% {
    top: 104px;
    left: 208px;
  }
}

@keyframes point-member {
  0%,
  100% {
    top: 108px;
    left: 220px;
  }
  50% {
    top: 116px;
    left: 198px;
  }
}

@media (prefers-reduced-motion: reduce) {
  .pointer,
  .tree__node.is-on,
  .members span.is-on,
  .chips span.is-on,
  .fake-btn,
  .drop__file {
    animation: none;
  }

  .drop__file {
    opacity: 1;
  }
}
</style>
