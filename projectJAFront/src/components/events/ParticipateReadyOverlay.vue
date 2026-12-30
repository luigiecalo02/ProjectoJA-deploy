<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { withImageQuality } from '@/modules/media/progressiveImages'

const INTRO_MS = 4200

const props = withDefaults(
  defineProps<{
    show?: boolean
    eventName?: string | null
    eventLogoUrl?: string | null
    variant?: 'participate' | 'enroll'
  }>(),
  {
    show: true,
    eventName: null,
    eventLogoUrl: null,
    variant: 'participate',
  },
)

const emit = defineEmits<{
  done: []
}>()

const { t } = useI18n()
const playId = ref(0)
const visible = ref(false)
const logoFailed = ref(false)
let timer: number | null = null

const particles = Array.from({ length: 16 }, (_, index) => index)
const fastLogoUrl = computed(() =>
  props.eventLogoUrl ? withImageQuality(props.eventLogoUrl, 'fast') : '',
)
const showLogo = computed(() => Boolean(fastLogoUrl.value) && !logoFailed.value)
const isEnroll = computed(() => props.variant === 'enroll')
const ariaLabel = computed(() => t(isEnroll.value ? 'events.enrollReady' : 'events.participateReady'))
const leadLabel = computed(() => t(isEnroll.value ? 'events.enrollReadyLead' : 'events.participateReadyLead'))
const titleLabel = computed(() => t(isEnroll.value ? 'events.enrollReady' : 'events.participateReady'))
const campLabel = computed(() => t(isEnroll.value ? 'events.enrollReadyCamp' : 'events.participateReadyCamp'))

function clearTimer(): void {
  if (timer == null) return
  window.clearTimeout(timer)
  timer = null
}

function finish(): void {
  if (!visible.value) return
  clearTimer()
  visible.value = false
  emit('done')
}

function start(): void {
  clearTimer()
  if (!props.show) {
    visible.value = false
    return
  }
  if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
    visible.value = false
    emit('done')
    return
  }
  logoFailed.value = false
  playId.value += 1
  visible.value = true
  timer = window.setTimeout(finish, INTRO_MS)
}

watch(
  () => props.show,
  (show) => {
    if (show) start()
    else {
      clearTimer()
      visible.value = false
    }
  },
)

watch(fastLogoUrl, () => {
  logoFailed.value = false
})

onMounted(() => {
  if (props.show) start()
})

onBeforeUnmount(() => {
  clearTimer()
})
</script>

<template>
  <Teleport to="body">
    <Transition name="participate-ready">
      <div
        v-if="visible"
        :key="playId"
        class="participate-ready"
        role="dialog"
        aria-modal="true"
        :aria-label="ariaLabel"
        @click="finish"
      >
        <div class="participate-ready__rays" aria-hidden="true" />
        <div class="participate-ready__glow" aria-hidden="true" />
        <span
          v-for="particle in particles"
          :key="particle"
          class="participate-ready__spark"
          :style="{ '--i': particle }"
          aria-hidden="true"
        />

        <div class="participate-ready__stage">
          <p class="participate-ready__kicker">{{ t('events.participateReadyKicker') }}</p>

          <div class="participate-ready__badge">
            <span class="participate-ready__ring" aria-hidden="true" />
            <span class="participate-ready__disc">
              <img
                v-if="showLogo"
                class="participate-ready__logo"
                :src="fastLogoUrl"
                :alt="eventName || ariaLabel"
                decoding="async"
                fetchpriority="high"
                @error="logoFailed = true"
              />
              <i
                v-else
                class="participate-ready__flag"
                :class="isEnroll ? 'pi pi-users' : 'pi pi-flag'"
                aria-hidden="true"
              />
            </span>
          </div>

          <h2 class="participate-ready__title">
            <span>{{ leadLabel }}</span>
            <strong>{{ titleLabel }}</strong>
          </h2>

          <p class="participate-ready__camp">{{ campLabel }}</p>
          <p v-if="eventName" class="participate-ready__event">{{ eventName }}</p>
          <div class="participate-ready__notice">
            <strong>{{ isEnroll ? t('events.enrollReadyHint') : t('events.participateReadyNotEnroll') }}</strong>
            <span v-if="!isEnroll">{{ t('events.participateReadyEnrollLater') }}</span>
          </div>
          <div class="participate-ready__progress" aria-hidden="true">
            <span />
          </div>
        </div>

        <button type="button" class="participate-ready__skip" @click.stop="finish">
          {{ t('events.participateReadySkip') }}
        </button>
      </div>
    </Transition>
  </Teleport>
</template>

<style scoped>
.participate-ready {
  position: fixed;
  inset: 0;
  z-index: 5000;
  display: grid;
  place-items: center;
  overflow: hidden;
  background:
    radial-gradient(circle at 50% 18%, rgba(255, 204, 0, 0.22), transparent 34%),
    radial-gradient(circle at 50% 100%, rgba(237, 28, 36, 0.18), transparent 36%),
    linear-gradient(180deg, #071e48 0%, #0b3a6e 48%, #0d3d28 100%);
  color: #fff;
}

.participate-ready__rays {
  position: absolute;
  inset: -20%;
  background: repeating-conic-gradient(
    from 0deg,
    rgba(255, 204, 0, 0.16) 0deg 8deg,
    transparent 8deg 22deg
  );
  animation: participate-ready-spin 14s linear infinite;
  mask-image: radial-gradient(circle, #000 0 28%, transparent 68%);
}

.participate-ready__glow {
  position: absolute;
  width: min(70vw, 28rem);
  height: min(70vw, 28rem);
  border-radius: 50%;
  background: radial-gradient(circle, rgba(255, 204, 0, 0.28), transparent 68%);
  animation: participate-ready-pulse 1.8s ease-in-out infinite;
}

.participate-ready__spark {
  position: absolute;
  left: calc(8% + (var(--i) * 5.6%));
  bottom: -8%;
  width: 0.45rem;
  height: 0.45rem;
  border-radius: 50%;
  background: #ffcc00;
  box-shadow: 0 0 12px rgba(255, 204, 0, 0.8);
  animation: participate-ready-rise 2.8s ease-in infinite;
  animation-delay: calc(var(--i) * 0.12s);
}

.participate-ready__spark:nth-child(3n) {
  background: #fff;
  width: 0.28rem;
  height: 0.28rem;
}

.participate-ready__spark:nth-child(4n) {
  background: #ed1c24;
}

.participate-ready__stage {
  position: relative;
  z-index: 1;
  display: grid;
  justify-items: center;
  gap: 0.7rem;
  width: min(92vw, 34rem);
  padding: 1.5rem 1rem 3.5rem;
  text-align: center;
}

.participate-ready__kicker {
  margin: 0;
  letter-spacing: 0.28em;
  text-transform: uppercase;
  font-size: 0.72rem;
  font-weight: 800;
  color: #ffcc00;
  animation: participate-ready-drop 0.55s 0.05s cubic-bezier(0.2, 0.9, 0.2, 1) both;
}

.participate-ready__badge {
  position: relative;
  display: grid;
  place-items: center;
  width: 11.2rem;
  height: 11.2rem;
  animation: participate-ready-pop 0.7s 0.12s cubic-bezier(0.18, 1.2, 0.3, 1) both;
}

.participate-ready__ring {
  position: absolute;
  inset: 0;
  border-radius: 50%;
  border: 3px solid rgba(255, 204, 0, 0.85);
  box-shadow:
    0 0 0 10px rgba(255, 204, 0, 0.12),
    0 16px 36px rgba(7, 30, 72, 0.35);
  animation: participate-ready-ring 1.6s 0.4s ease-out infinite;
}

.participate-ready__disc {
  position: relative;
  z-index: 1;
  display: grid;
  place-items: center;
  width: 8.7rem;
  height: 8.7rem;
  overflow: hidden;
  border-radius: 50%;
  background: transparent;
}

.participate-ready__logo,
.participate-ready__flag {
  width: 100%;
  height: 100%;
  object-fit: contain;
  background: transparent;
}

.participate-ready__flag {
  display: grid;
  place-items: center;
  font-size: 2.6rem;
  color: #ffcc00;
}

.participate-ready__title {
  display: grid;
  gap: 0.15rem;
  margin: 0.2rem 0 0;
  font-family: var(--pj-font-display, inherit);
  line-height: 0.95;
}

.participate-ready__title span,
.participate-ready__title strong {
  display: block;
}

.participate-ready__title span {
  font-size: clamp(1.15rem, 3.4vw, 1.55rem);
  font-weight: 700;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  animation: participate-ready-rise-in 0.55s 0.38s cubic-bezier(0.2, 0.9, 0.2, 1) both;
}

.participate-ready__title strong {
  font-size: clamp(2.1rem, 7vw, 3.4rem);
  font-weight: 800;
  letter-spacing: 0.02em;
  text-transform: uppercase;
  color: #ffcc00;
  text-shadow: 0 8px 24px rgba(7, 30, 72, 0.45);
  animation: participate-ready-slam 0.7s 0.52s cubic-bezier(0.16, 1.15, 0.3, 1) both;
}

.participate-ready__camp {
  margin: 0;
  padding: 0.38rem 0.95rem;
  border-radius: 999px;
  background: #ffcc00;
  color: #071e48;
  font-weight: 800;
  letter-spacing: 0.04em;
  text-transform: uppercase;
  animation: participate-ready-banner 0.55s 0.82s cubic-bezier(0.2, 0.9, 0.2, 1) both;
}

.participate-ready__event {
  margin: 0.15rem 0 0;
  max-width: 28rem;
  font-size: 1.05rem;
  font-weight: 800;
  letter-spacing: 0.04em;
  text-transform: uppercase;
  color: #fff;
  text-shadow: 0 2px 12px rgba(7, 30, 72, 0.55);
  animation: participate-ready-rise-in 0.45s 0.08s ease both;
}

.participate-ready__notice {
  display: grid;
  gap: 0.2rem;
  max-width: 26rem;
  margin-top: 0.25rem;
  padding: 0.7rem 0.95rem;
  border-radius: 0.9rem;
  background: rgba(7, 30, 72, 0.55);
  border: 1px solid rgba(255, 204, 0, 0.55);
  animation: participate-ready-rise-in 0.5s 1.15s ease both;
}

.participate-ready__notice strong {
  font-size: 0.95rem;
  color: #ffcc00;
}

.participate-ready__notice span {
  font-size: 0.86rem;
  color: rgba(255, 255, 255, 0.92);
}

.participate-ready__progress {
  width: min(16rem, 70vw);
  height: 0.28rem;
  margin-top: 0.85rem;
  overflow: hidden;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.16);
}

.participate-ready__progress span {
  display: block;
  height: 100%;
  width: 100%;
  transform-origin: left center;
  background: linear-gradient(90deg, #ffcc00, #fff);
  animation: participate-ready-progress 4.2s linear both;
}

.participate-ready__skip {
  position: absolute;
  right: 1rem;
  bottom: 1.7rem;
  border: 0;
  border-radius: 999px;
  padding: 0.45rem 0.9rem;
  background: rgba(255, 255, 255, 0.94);
  color: #071e48;
  font-weight: 700;
  cursor: pointer;
}

.participate-ready-enter-active,
.participate-ready-leave-active {
  transition: opacity 0.28s ease;
}

.participate-ready-enter-from,
.participate-ready-leave-to {
  opacity: 0;
}

@keyframes participate-ready-spin {
  to {
    transform: rotate(360deg);
  }
}

@keyframes participate-ready-pulse {
  50% {
    transform: scale(1.12);
    opacity: 0.7;
  }
}

@keyframes participate-ready-rise {
  from {
    transform: translateY(0) scale(0.6);
    opacity: 0;
  }
  18% {
    opacity: 1;
  }
  to {
    transform: translateY(-110vh) scale(1);
    opacity: 0;
  }
}

@keyframes participate-ready-drop {
  from {
    opacity: 0;
    transform: translateY(-16px);
  }
  to {
    opacity: 1;
    transform: translateY(0);
  }
}

@keyframes participate-ready-pop {
  from {
    opacity: 0;
    transform: scale(0.4) rotate(-12deg);
  }
  to {
    opacity: 1;
    transform: scale(1) rotate(0deg);
  }
}

@keyframes participate-ready-ring {
  0% {
    transform: scale(1);
    opacity: 1;
  }
  100% {
    transform: scale(1.28);
    opacity: 0;
  }
}

@keyframes participate-ready-rise-in {
  from {
    opacity: 0;
    transform: translateY(18px);
  }
  to {
    opacity: 1;
    transform: translateY(0);
  }
}

@keyframes participate-ready-slam {
  from {
    opacity: 0;
    transform: scale(1.35);
    filter: blur(6px);
  }
  to {
    opacity: 1;
    transform: scale(1);
    filter: blur(0);
  }
}

@keyframes participate-ready-banner {
  from {
    opacity: 0;
    transform: translateX(-28px) scaleX(0.7);
  }
  to {
    opacity: 1;
    transform: translateX(0) scaleX(1);
  }
}

@keyframes participate-ready-progress {
  from {
    transform: scaleX(0);
  }
  to {
    transform: scaleX(1);
  }
}

@media (max-width: 640px) {
  .participate-ready__badge {
    width: 9.2rem;
    height: 9.2rem;
  }

  .participate-ready__disc {
    width: 7.1rem;
    height: 7.1rem;
  }
}

@media (prefers-reduced-motion: reduce) {
  .participate-ready__rays,
  .participate-ready__glow,
  .participate-ready__spark,
  .participate-ready__badge,
  .participate-ready__ring,
  .participate-ready__kicker,
  .participate-ready__title span,
  .participate-ready__title strong,
  .participate-ready__camp,
  .participate-ready__event,
  .participate-ready__notice,
  .participate-ready__progress span {
    animation: none;
  }
}
</style>
