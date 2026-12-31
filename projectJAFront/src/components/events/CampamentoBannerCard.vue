<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, toRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useEventCountdown, type EventCountdownState } from '@/composables/useEventCountdown'
import {
  remainingDeadlineParts,
  visibleDeadlineUnits,
  type DeadlineUnit,
  type DeadlineUnitKey,
} from '@/modules/events/deadlineCountdown'
import LotAssignmentCard from '@/components/terrenos/LotAssignmentCard.vue'
import LotTurnWaitingBanner from '@/components/terrenos/LotTurnWaitingBanner.vue'
import type { LotAssignmentCardData } from '@/modules/terrenos/types'

let clipSequence = 0

const props = defineProps<{
  name: string
  bannerUrl?: string | null
  logoUrl?: string | null
  statusLabel: string
  statusCss?: string
  tipoLabel: string
  tipoTone?: string
  placeLabel: string
  clubsCount: string
  participantsCount: string
  ownEnrolledCount?: string | null
  ownCompanionsCount?: string | null
  inscriptionLabel: string
  startsAt?: Date | string | null
  endsAt?: Date | string | null
  showEnroll?: boolean
  enrollLabel?: string
  showParticipate?: boolean
  participateLabel?: string
  showJudge?: boolean
  judgeLabel?: string
  showMyScores?: boolean
  myScoresLabel?: string
  showLotSelect?: boolean
  lotSelectLabel?: string
  lotOpensAt?: Date | string | null
  lotAssignedCode?: string | null
  lotAssignment?: LotAssignmentCardData | null
  lotPosition?: number | null
  lotCurrentPosition?: number | null
  lotNextClub?: string | null
  lotPaymentAt?: string | null
  lotCurrentPaymentAt?: string | null
  lotWaiting?: boolean
}>()

const clipId = `campamento-banner-clip-${++clipSequence}`
const mediaClip = `url(#${clipId})`
const mediaRef = ref<HTMLElement | null>(null)
const logoRef = ref<HTMLElement | null>(null)
const cardRef = ref<HTMLElement | null>(null)
const wavePath = ref(
  'M0,0 H1 V0.9 C0.78,0.98 0.55,0.98 0.22,0.82 C0.12,0.82 0.05,0.82 0,0.82 Z',
)

let waveObserver: ResizeObserver | undefined

function waveCoordinate(value: number): string {
  return value.toFixed(4)
}

function updateWave(): void {
  const media = mediaRef.value
  const logo = logoRef.value
  const card = cardRef.value
  if (!media || !logo || !card) return

  const logoCenter = logo.offsetTop + logo.offsetHeight / 2
  const dip = Math.max(32, logo.offsetHeight * 0.48)
  media.style.height = `${Math.max(logoCenter + dip, 168)}px`

  const height = media.offsetHeight
  const width = media.offsetWidth
  if (height <= 0 || width <= 0) return

  const yLogo = Math.min(0.9, Math.max(0.42, logoCenter / height))
  const yValley = Math.min(0.985, yLogo + dip / height)
  const yRight = yLogo + (yValley - yLogo) * 0.5
  const xLogo = (logo.offsetLeft + logo.offsetWidth / 2) / width
  const xAfterLogo = Math.min(0.62, (logo.offsetLeft + logo.offsetWidth) / width + 0.03)
  const overflow = Math.max(0, logo.offsetTop + logo.offsetHeight - height)
  card.style.setProperty('--campamento-logo-gap', `${overflow + 14}px`)

  wavePath.value = [
    `M0,0 H1 V${waveCoordinate(yRight)}`,
    `C0.82,${waveCoordinate(yValley)} 0.64,${waveCoordinate(yValley)} ${waveCoordinate(xAfterLogo)},${waveCoordinate(yLogo)}`,
    `C${waveCoordinate(xLogo)},${waveCoordinate(yLogo)} ${waveCoordinate(xLogo * 0.35)},${waveCoordinate(yLogo)} 0,${waveCoordinate(yLogo)} Z`,
  ].join(' ')
}

defineEmits<{
  enroll: []
  participate: []
  judge: []
  myScores: []
  selectLot: []
}>()

const showCardActions = computed(() =>
  Boolean(props.showEnroll || props.showParticipate || props.showJudge || props.showMyScores),
)

const { t } = useI18n()
const { state: countdown } = useEventCountdown(toRef(props, 'startsAt'), toRef(props, 'endsAt'))
const lotOpensAt = toRef(props, 'lotOpensAt')
const lotHasNoEnd = computed(() => null as string | null)
const { state: lotCountdown } = useEventCountdown(lotOpensAt, lotHasNoEnd)

const lotCountdownActive = computed(() => {
  const current = lotCountdown.value
  return !!props.lotOpensAt && !!current && !current.running && !current.expired
})

const showLotAssigned = computed(() => !!props.lotAssignedCode)

const showLotWaiting = computed(() =>
  !showLotAssigned.value
  && !!props.lotWaiting
  && props.lotPosition != null
  && props.lotCurrentPosition != null,
)

const showLotSelectNow = computed(
  () => !showLotAssigned.value && !showLotWaiting.value && !lotCountdownActive.value && (
    props.showLotSelect || (!!props.lotOpensAt && !!lotCountdown.value && !lotCountdownActive.value)
  ),
)

const datesLabel = computed(() => {
  if (!props.startsAt || !props.endsAt) return '—'
  const start = new Date(props.startsAt)
  const end = new Date(props.endsAt)
  if (Number.isNaN(start.getTime()) || Number.isNaN(end.getTime())) return '—'
  const opts: Intl.DateTimeFormatOptions = { day: 'numeric', month: 'short', year: 'numeric' }
  const startText = start.toLocaleDateString('es-ES', opts).replace(/\./g, '')
  const endText = end.toLocaleDateString('es-ES', opts).replace(/\./g, '')
  return `${startText} - ${endText}`
})

function clockUnitsUntil(
  target: Date | string | null | undefined,
  tick: EventCountdownState | null,
): DeadlineUnit[] {
  if (!target || !tick || tick.expired) return []
  void tick.seconds
  const end = new Date(target).getTime()
  if (Number.isNaN(end)) return []
  return visibleDeadlineUnits(remainingDeadlineParts(end, Date.now()))
}

function clockUnitLabel(key: DeadlineUnitKey, value = 0): string {
  if (key === 'months') return value === 1 ? t('events.evidenceDeadlineMonths') : 'meses'
  return {
    days: t('events.evidenceDeadlineDays'),
    hours: t('events.evidenceDeadlineHours'),
    minutes: t('events.evidenceDeadlineMins'),
    seconds: t('events.evidenceDeadlineSecs'),
  }[key]
}

const countdownUnits = computed(() => {
  const current = countdown.value
  if (!current || current.expired) return []
  return clockUnitsUntil(current.running ? props.endsAt : props.startsAt, current)
})

const lotCountdownUnits = computed(() => clockUnitsUntil(props.lotOpensAt, lotCountdown.value))

const countdownText = computed(() => {
  const current = countdown.value
  if (!current) return '—'
  if (current.expired) return t('events.countdownEnded')
  return countdownUnits.value
    .map((unit) => `${unit.padded} ${clockUnitLabel(unit.key, unit.value)}`)
    .join(' ')
})

onMounted(() => {
  void nextTick(updateWave)
  if (typeof ResizeObserver === 'undefined') return
  waveObserver = new ResizeObserver(() => updateWave())
  if (cardRef.value) waveObserver.observe(cardRef.value)
  if (logoRef.value) waveObserver.observe(logoRef.value)
})

watch(() => props.logoUrl, () => {
  void nextTick(updateWave)
})

onBeforeUnmount(() => {
  waveObserver?.disconnect()
})
</script>

<template>
  <article ref="cardRef" class="campamento-card">
    <svg class="campamento-card__clip-defs" aria-hidden="true" focusable="false">
      <defs>
        <clipPath :id="clipId" clipPathUnits="objectBoundingBox">
          <path :d="wavePath" />
        </clipPath>
      </defs>
    </svg>
    <div ref="mediaRef" class="campamento-card__media" :style="{ clipPath: mediaClip, WebkitClipPath: mediaClip }">
      <img v-if="bannerUrl" :src="bannerUrl" :alt="name" />
      <div v-else class="campamento-card__placeholder">
        <i class="pi pi-image" />
      </div>
      <div class="campamento-card__status">
        <slot name="status">
          <span class="campamento-card__pill" :class="statusCss">
            <i />
            {{ statusLabel }}
          </span>
        </slot>
      </div>
      <div class="campamento-card__menu">
        <slot name="menu" />
      </div>
    </div>
    <div ref="logoRef" class="campamento-card__logo-wrap">
      <img v-if="logoUrl" class="campamento-card__logo" :src="logoUrl" :alt="name" />
      <div v-else class="campamento-card__logo campamento-card__logo--empty" aria-hidden="true">
        <i class="pi pi-shield" />
      </div>
      <span class="campamento-card__tipo" :class="tipoTone">{{ tipoLabel }}</span>
    </div>

    <div class="campamento-card__body">
      <h3>{{ name }}</h3>
      <div class="campamento-card__facts">
        <span>
          <i class="pi pi-calendar" />
          {{ datesLabel }}
        </span>
        <span>
          <i class="pi pi-map-marker" />
          {{ placeLabel }}
        </span>
      </div>

      <div class="campamento-card__time">
        <span class="campamento-card__time-label">
          <i class="pi pi-clock" />
          {{ t('campamentos.timeLeft') }}
        </span>
        <strong v-if="!countdown || countdown.expired">{{ countdownText }}</strong>
        <div v-else class="campamento-card__clock">
          <span v-for="unit in countdownUnits" :key="unit.key">
            <b>{{ unit.padded }}</b><small>{{ clockUnitLabel(unit.key, unit.value) }}</small>
          </span>
        </div>
      </div>

      <div class="campamento-card__stats">
        <div class="campamento-card__tile campamento-card__tile--plain campamento-card__tile--price">
          <span class="campamento-card__ico campamento-card__ico--price"><i class="pi pi-wallet" /></span>
          <span>
            <small>{{ t('events.enrollmentValue') }}</small>
            <strong>{{ inscriptionLabel }}</strong>
          </span>
        </div>
        <div class="campamento-card__tile campamento-card__tile--plain">
          <span class="campamento-card__ico campamento-card__ico--clubs"><i class="pi pi-users" /></span>
          <span>
            <small>{{ t('campamentos.clubsEnrolled') }}</small>
            <strong>{{ clubsCount }}</strong>
          </span>
        </div>
        <div class="campamento-card__tile campamento-card__tile--plain">
          <span class="campamento-card__ico campamento-card__ico--people"><i class="pi pi-user" /></span>
          <span>
            <small>{{ t('campamentos.participants') }}</small>
            <strong>{{ participantsCount }}</strong>
          </span>
        </div>
      </div>
      <div v-if="ownEnrolledCount != null" class="campamento-card__stats campamento-card__stats--club">
        <div class="campamento-card__tile campamento-card__tile--plain">
          <span class="campamento-card__ico campamento-card__ico--own"><i class="pi pi-id-card" /></span>
          <span>
            <small>{{ t('campamentos.ownEnrolled') }}</small>
            <strong>{{ ownEnrolledCount }}</strong>
          </span>
        </div>
        <div class="campamento-card__tile campamento-card__tile--plain">
          <span class="campamento-card__ico campamento-card__ico--companions"><i class="pi pi-users" /></span>
          <span>
            <small>{{ t('campamentos.ownCompanions') }}</small>
            <strong>{{ ownCompanionsCount ?? '0' }}</strong>
          </span>
        </div>
      </div>

      <div v-if="$slots.extra" class="campamento-card__extra">
        <slot name="extra" />
      </div>

      <div v-if="showLotAssigned" class="lot-banner lot-banner--assigned">
        <LotAssignmentCard
          v-if="lotAssignment"
          class="lot-banner__card"
          :card="lotAssignment"
        />
        <div v-else class="lot-banner__main">
          <span class="lot-banner__bubble"><i class="pi pi-map" /></span>
          <span>
            <small>{{ t('terrenos.lotAssignedTitle') }}</small>
            <strong>
              {{
                lotPosition
                  ? t('terrenos.lotAssignedLine', { code: lotAssignedCode, puesto: lotPosition })
                  : t('terrenos.lotAssignedCode', { code: lotAssignedCode })
              }}
            </strong>
          </span>
        </div>
        <div v-if="!lotAssignment" class="lot-banner__side">
          <span class="lot-banner__bubble lot-banner__bubble--check"><i class="pi pi-check" /></span>
          <strong>{{ t('terrenos.lotAssignedDone') }}</strong>
        </div>
        <button type="button" class="lot-banner__map" @click="$emit('selectLot')">
          <i class="pi pi-map-marker" />
          {{ t('terrenos.lotViewMap') }}
        </button>
      </div>
      <LotTurnWaitingBanner
        v-else-if="showLotWaiting && lotPosition != null && lotCurrentPosition != null"
        :position="lotPosition"
        :current-position="lotCurrentPosition"
        :next-club="lotNextClub"
        :payment-at="lotPaymentAt"
        :current-payment-at="lotCurrentPaymentAt"
        show-map
        @view-map="$emit('selectLot')"
      />
      <div v-else-if="showLotSelectNow" class="lot-banner lot-banner--ready">
        <div class="lot-banner__main">
          <span class="lot-banner__bubble"><i class="pi pi-calendar" /></span>
          <span>
            <small>{{ t('terrenos.lotSelectTitle') }}</small>
            <strong>{{ t('terrenos.lotNotSelectedTitle') }}</strong>
            <span>{{ t('terrenos.lotSelectHint') }}</span>
          </span>
        </div>
        <button type="button" class="lot-banner__go" @click="$emit('selectLot')">
          {{ lotSelectLabel || t('terrenos.seleccionarLote') }}
          <i class="pi pi-angle-right" />
        </button>
      </div>
      <div v-else-if="lotCountdownActive && lotCountdown" class="campamento-card__lot-wait">
        <span>
          <i class="pi pi-clock" />
          {{ t('terrenos.lotSelectionCountdown') }}
        </span>
        <div class="campamento-card__clock">
          <span v-for="unit in lotCountdownUnits" :key="unit.key">
            <b>{{ unit.padded }}</b><small>{{ clockUnitLabel(unit.key, unit.value) }}</small>
          </span>
        </div>
      </div>

      <div v-if="showCardActions" class="campamento-card__actions">
        <button
          v-if="showEnroll"
          type="button"
          class="campamento-card__btn campamento-card__btn--outline"
          @click="$emit('enroll')"
        >
          <i class="pi pi-user-plus" />
          {{ enrollLabel }}
        </button>
        <button
          v-if="showParticipate"
          type="button"
          class="campamento-card__btn campamento-card__btn--solid"
          @click="$emit('participate')"
        >
          <i class="pi pi-play" />
          {{ participateLabel }}
        </button>
        <button
          v-if="showJudge"
          type="button"
          class="campamento-card__btn campamento-card__btn--solid"
          @click="$emit('judge')"
        >
          <i class="pi pi-star" />
          {{ judgeLabel }}
        </button>
        <button
          v-if="showMyScores"
          type="button"
          class="campamento-card__btn campamento-card__btn--outline"
          @click="$emit('myScores')"
        >
          <i class="pi pi-list" />
          {{ myScoresLabel }}
        </button>
      </div>
    </div>
  </article>
</template>

<style scoped>
.campamento-card {
  position: relative;
  overflow: hidden;
  display: flex;
  flex-direction: column;
  min-width: 0;
  border-radius: 28px;
  background: #fff;
  color: #071e48;
  border: none;
  box-shadow: none;
}

.campamento-card__clip-defs {
  position: absolute;
  width: 0;
  height: 0;
  overflow: hidden;
}

.campamento-card__media {
  position: relative;
  z-index: 1;
  height: 14.5rem;
  background: #0b2f6b;
}

.campamento-card__media > img:not(.campamento-card__logo),
.campamento-card__placeholder {
  width: 100%;
  height: 100%;
  object-fit: cover;
  display: block;
}

.campamento-card__placeholder {
  display: grid;
  place-items: center;
  color: #fff;
  font-size: 1.6rem;
  background: linear-gradient(160deg, #1d4ed8, #0b2f6b 55%, #f59e0b);
}

.campamento-card__status,
.campamento-card__menu {
  position: absolute;
  top: 0.75rem;
  z-index: 3;
}

.campamento-card__status {
  left: 0.75rem;
}

.campamento-card__menu {
  right: 0.75rem;
}

.campamento-card__pill {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  padding: 0.32rem 0.8rem 0.32rem 0.55rem;
  border-radius: 999px;
  background: #16a34a;
  color: #fff;
  font-size: 0.84rem;
  font-weight: 700;
  box-shadow: 0 6px 16px rgba(15, 23, 42, 0.18);
}

.campamento-card__pill i {
  width: 0.55rem;
  height: 0.55rem;
  border-radius: 50%;
  background: #fff;
}

.campamento-card__pill.status--en-proceso {
  background: #1d4ed8;
}

.campamento-card__pill.status--borrador {
  background: #d97706;
}

.campamento-card__pill.status--cerrado,
.campamento-card__pill.status--cancelado,
.campamento-card__pill.status--default {
  background: #475569;
}

.campamento-card__status :deep(.event-estado-select) {
  min-width: 0;
  border: none;
  border-radius: 999px;
  background: #16a34a;
  box-shadow: 0 6px 16px rgba(15, 23, 42, 0.18);
}

.campamento-card__status :deep(.event-estado-select .p-select-label),
.campamento-card__status :deep(.event-estado-select .p-select-dropdown) {
  color: #fff;
  font-weight: 700;
}

.campamento-card__status :deep(.event-estado-select.is-en_proceso) {
  background: #1d4ed8;
}

.campamento-card__status :deep(.event-estado-select.is-borrador) {
  background: #d97706;
}

.campamento-card__status :deep(.event-estado-select.is-cerrado),
.campamento-card__status :deep(.event-estado-select.is-cancelado) {
  background: #475569;
}

.campamento-card__menu :deep(.p-button) {
  width: 2.35rem;
  height: 2.35rem;
  border: none;
  border-radius: 999px;
  background: #1e293b;
  color: #fff;
  box-shadow: 0 6px 16px rgba(15, 23, 42, 0.28);
}

.campamento-card__menu :deep(.p-button .p-button-icon) {
  color: #fff;
  font-size: 0.95rem;
}

.campamento-card__logo-wrap {
  position: absolute;
  z-index: 2;
  top: 11rem;
  left: 1.15rem;
  width: 5.35rem;
  height: 5.35rem;
}

.campamento-card__logo {
  width: 100%;
  height: 100%;
  object-fit: cover;
  border-radius: 18px;
  border: 4px solid #fff;
  background: #fff;
  box-shadow: 0 10px 22px rgba(15, 23, 42, 0.22);
}

.campamento-card__logo--empty {
  display: grid;
  place-items: center;
  color: #0b2f6b;
  font-size: 1.7rem;
}

.campamento-card__body {
  position: relative;
  z-index: 1;
  display: flex;
  flex-direction: column;
  gap: 0.7rem;
  padding: var(--campamento-logo-gap, 2.85rem) 1.2rem 1.15rem;
  background: #fff;
}

.campamento-card__body h3 {
  position: relative;
  margin: 0;
  color: #0b2f6b;
  font-size: 1.28rem;
  font-weight: 800;
  line-height: 1.15;
  letter-spacing: -0.02em;
}

.campamento-card__tipo {
  position: absolute;
  z-index: 3;
  left: calc(100% + 4px);
  bottom: 0.15rem;
  display: inline-flex;
  align-items: center;
  gap: 0.3rem;
  max-width: 11rem;
  padding: 0.22rem 0.6rem;
  border-radius: 999px;
  background: #e7f0ff;
  color: #1d4ed8;
  font-size: 0.72rem;
  font-weight: 700;
  line-height: 1.1;
  white-space: nowrap;
  box-shadow: 0 4px 12px rgba(15, 23, 42, 0.12);
}

.campamento-card__tipo.is-conquistadores {
  background: #fee2e2;
  color: #dc2626;
}

.campamento-card__tipo.is-guias {
  background: #fff4cc;
  color: #a16207;
}

.campamento-card__tipo.is-libre {
  background: #eef2f7;
  color: #475569;
}

.campamento-card__facts {
  position: relative;
  display: flex;
  justify-content: space-between;
  gap: 0.65rem;
  color: #1e3a8a;
  font-size: 0.78rem;
  font-weight: 700;
}

.campamento-card__facts span {
  display: inline-flex;
  align-items: center;
  gap: 0.35rem;
  min-width: 0;
}

.campamento-card__facts span:last-child {
  justify-content: flex-end;
  text-align: right;
}

.campamento-card__facts i {
  color: #1d4ed8;
}

.campamento-card__time {
  position: relative;
  display: flex;
  flex-direction: column;
  gap: 0.55rem;
  padding: 0.75rem 0.85rem;
  border-radius: 16px;
  background: #f7f9fc;
  color: #0b2f6b;
}

.campamento-card__time-label {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  font-size: 0.78rem;
  font-weight: 700;
  color: #5b6b82;
}

.campamento-card__time-label i {
  color: #0b2f6b;
}

.campamento-card__time > strong {
  font-size: 1.05rem;
  font-weight: 800;
  color: #0b2f6b;
}

.campamento-card__clock {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(2.4rem, 1fr));
  gap: 0.45rem;
}

.campamento-card__clock span {
  display: flex;
  align-items: baseline;
  justify-content: center;
  gap: 0.2rem;
  min-width: 0;
  padding: 0.45rem 0.2rem;
  border-radius: 12px;
  background: #fff;
}

.campamento-card__clock b {
  font-size: 1.2rem;
  font-weight: 800;
  line-height: 1;
  color: #0b2f6b;
  font-variant-numeric: tabular-nums;
}

.campamento-card__clock small {
  font-size: 0.75rem;
  font-weight: 700;
  color: #5b6b82;
}

.campamento-card__stats {
  position: relative;
  display: grid;
  grid-template-columns: 1.35fr 1fr 1fr;
  gap: 0.65rem;
}

.campamento-card__stats--club {
  grid-template-columns: 1fr 1fr;
}

.campamento-card__tile {
  display: flex;
  align-items: center;
  gap: 0.45rem;
  min-width: 0;
  border-radius: 16px;
  padding: 0.55rem 0.55rem;
}

.campamento-card__tile > span:last-child {
  min-width: 0;
  max-width: 100%;
}

.campamento-card__tile small {
  display: block;
  font-size: 0.68rem;
  font-weight: 700;
  line-height: 1.2;
}

.campamento-card__tile strong {
  display: block;
  margin-top: 0.12rem;
  font-size: 0.92rem;
  font-weight: 800;
  line-height: 1.15;
  white-space: nowrap;
}

.campamento-card__tile--price strong {
  font-size: 1.2rem;
}

.campamento-card__tile--plain {
  background: linear-gradient(180deg, #fff, #f8fbff);
  border: 1px solid #e6eef8;
}

.campamento-card__tile--plain small {
  color: #5b6b82;
}

.campamento-card__tile--plain strong {
  color: #0b2f6b;
  font-size: 1.15rem;
}

.campamento-card__ico {
  flex: 0 0 auto;
  width: 2.15rem;
  height: 2.15rem;
  border-radius: 999px;
  display: grid;
  place-items: center;
  background: #fff;
  color: #0b2f6b;
  box-shadow: none;
}

.campamento-card__ico--price {
  border-radius: 12px;
  background: #eef3f8;
  color: #0b2f6b;
  box-shadow: none;
}

.campamento-card__ico--clubs {
  border-radius: 12px;
  background: #e8f1ff;
  color: #1d4ed8;
  box-shadow: none;
}

.campamento-card__ico--people {
  border-radius: 12px;
  background: #eef8f1;
  color: #15803d;
  box-shadow: none;
}

.campamento-card__ico--own {
  border-radius: 12px;
  background: #eef3f8;
  color: #0b2f6b;
  box-shadow: none;
}

.campamento-card__ico--companions {
  border-radius: 12px;
  background: #f3eef8;
  color: #5b3a8c;
  box-shadow: none;
}

.campamento-card__extra {
  position: relative;
  display: flex;
  flex-wrap: wrap;
  gap: 0.4rem;
}

.lot-banner {
  display: grid;
  grid-template-columns: minmax(0, 1.2fr) minmax(0, 1fr);
  align-items: center;
  gap: 0.75rem;
  padding: 0.75rem 0.85rem;
  border-radius: 18px;
  border: 1px solid transparent;
}

.lot-banner--assigned {
  background: #f3fbf6;
  border-color: #b7e7c9;
}

.lot-banner__card {
  grid-column: 1 / -1;
}

.lot-banner--wait {
  grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
  background: #f4f8ff;
  border-color: #d5e4fb;
}

.lot-banner--ready {
  grid-template-columns: minmax(0, 1fr) auto;
  background: #fff8e8;
  border-color: #f3d48a;
}

.lot-banner__main,
.lot-banner__side {
  display: flex;
  align-items: center;
  gap: 0.7rem;
  min-width: 0;
}

.lot-banner--wait .lot-banner__side,
.lot-banner--assigned .lot-banner__side {
  padding-left: 0.75rem;
  border-left: 1px solid #d7e3f0;
}

.lot-banner--assigned .lot-banner__side {
  border-left-color: #c9ead6;
}

.lot-banner__bubble {
  flex: 0 0 auto;
  width: 2.6rem;
  height: 2.6rem;
  border-radius: 999px;
  display: grid;
  place-items: center;
  background: #e7f8ee;
  color: #15803d;
  font-size: 1.05rem;
}

.lot-banner--wait .lot-banner__bubble {
  background: #e7f0ff;
  color: #2563eb;
}

.lot-banner--ready .lot-banner__bubble {
  background: #fff1cc;
  color: #b45309;
}

.lot-banner__bubble--check {
  width: 1.7rem;
  height: 1.7rem;
  font-size: 0.8rem;
  background: #22c55e;
  color: #fff;
}

.lot-banner small {
  display: block;
  color: #5b6b82;
  font-size: 0.72rem;
  font-weight: 700;
}

.lot-banner strong {
  display: block;
  margin-top: 0.08rem;
  color: #14532d;
  font-size: 1.02rem;
  font-weight: 800;
  line-height: 1.2;
}

.lot-banner--wait strong,
.lot-banner--ready strong {
  color: #0b2f6b;
}

.lot-banner__club {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  column-gap: 0.35rem;
  overflow-wrap: anywhere;
}

.lot-banner__club em {
  margin-left: 0;
}

.lot-banner span span,
.lot-banner__side > strong {
  color: #166534;
  font-size: 0.92rem;
  font-weight: 800;
}

.lot-banner--wait .lot-banner__main > span > span,
.lot-banner--wait .lot-banner__side > span > span,
.lot-banner--ready .lot-banner__main > span > span {
  display: block;
  margin-top: 0.12rem;
  color: #5b6b82;
  font-size: 0.78rem;
  font-weight: 600;
}

.lot-banner em {
  display: inline-flex;
  align-items: center;
  margin-left: 0.35rem;
  padding: 0.08rem 0.45rem;
  border-radius: 999px;
  background: #f5c518;
  color: #1f2937;
  font-style: normal;
  font-size: 0.82rem;
  font-weight: 800;
}

.lot-banner__map,
.lot-banner__go {
  border: 0;
  cursor: pointer;
  font: inherit;
  font-weight: 800;
}

.lot-banner__map {
  grid-column: 1 / -1;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 0.35rem;
  padding: 0.6rem 0.8rem;
  border-radius: 999px;
  background: #166534;
  color: #fff;
}

.lot-banner__go {
  display: inline-flex;
  align-items: center;
  gap: 0.45rem;
  padding: 0.7rem 1rem;
  border-radius: 999px;
  background: #f5b400;
  color: #1f2937;
  white-space: nowrap;
}

.campamento-card__lot-wait {
  display: grid;
  gap: 0.35rem;
  padding: 0.7rem 0.8rem;
  border-radius: 16px;
  background: #e8f6ee;
  border: 1px solid #c9ead6;
  color: #14532d;
}

.campamento-card__lot-wait > span {
  display: flex;
  align-items: center;
  gap: 0.4rem;
  font-size: 0.78rem;
  font-weight: 700;
  color: #166534;
}

.campamento-card__lot-wait .campamento-card__clock b {
  color: #166534;
}

.campamento-card__lot-wait .campamento-card__clock small {
  color: #3f7d57;
}

.campamento-card__actions {
  position: relative;
  z-index: 1;
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 0.6rem;
}

.campamento-card__actions:has(.campamento-card__btn:only-child) {
  grid-template-columns: 1fr;
}

.campamento-card__btn--wide {
  grid-column: 1 / -1;
}

.campamento-card__btn--lot {
  border: 1px solid #c9ead6;
  color: #166534;
  background: #e8f6ee;
  box-shadow: none;
}

.campamento-card__btn--lot:hover {
  background: #d7f0e1;
}

.campamento-card__btn {
  appearance: none;
  min-width: 0;
  min-height: 2.85rem;
  border-radius: 999px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 0.4rem;
  padding: 0.45rem 0.7rem;
  font: inherit;
  font-size: 0.95rem;
  font-weight: 800;
  line-height: 1.15;
  text-align: center;
  white-space: normal;
  cursor: pointer;
}

@media (max-width: 480px) {
  .campamento-card__body {
    padding-right: 0.75rem;
    padding-left: 0.75rem;
  }

  .campamento-card__stats {
    gap: 0.35rem;
  }

  .lot-banner,
  .lot-banner--wait,
  .lot-banner--ready {
    grid-template-columns: 1fr;
  }

  .lot-banner--wait .lot-banner__side,
  .lot-banner--assigned .lot-banner__side {
    padding-left: 0;
    border-left: 0;
    padding-top: 0.65rem;
    border-top: 1px solid #d7e3f0;
  }

  .campamento-card__tile {
    flex-direction: column;
    align-items: flex-start;
    gap: 0.3rem;
    padding: 0.45rem 0.4rem;
  }

  .campamento-card__tile > span:last-child {
    width: 100%;
  }

  .campamento-card__tile small {
    font-size: 0.64rem;
  }

  .campamento-card__tile--price strong {
    font-size: clamp(0.82rem, 4.2vw, 1.05rem);
  }

  .campamento-card__tile--plain strong {
    font-size: 1rem;
  }

  .campamento-card__ico {
    width: 1.65rem;
    height: 1.65rem;
  }

  .campamento-card__clock {
    gap: 0.25rem;
  }

  .campamento-card__clock b {
    font-size: 0.95rem;
  }

  .campamento-card__clock small {
    font-size: 0.65rem;
  }

  .campamento-card__btn {
    font-size: 0.78rem;
    padding: 0.4rem 0.4rem;
  }

  .campamento-card__tipo {
    max-width: calc(100vw - 8.2rem);
    overflow: hidden;
    text-overflow: ellipsis;
  }
}

.campamento-card__btn--outline {
  background: #fff;
  color: #0b2f6b;
  border: 1.5px solid #c5d4ea;
}

.campamento-card__btn--solid {
  border: none;
  color: #fff;
  background: var(--p-primary-color, #0b2f6b);
  box-shadow: none;
}

.campamento-card__btn--solid:hover {
  background: var(--p-primary-hover-color, #092654);
}

</style>
