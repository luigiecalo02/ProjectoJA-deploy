<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { formatDateTimeOnly } from '@/modules/events/dateUtils'
import {
  parseDeadlineMs,
  remainingDeadlineParts,
  visibleDeadlineUnits,
  type DeadlineUnitKey,
} from '@/modules/events/deadlineCountdown'

const props = withDefaults(
  defineProps<{
    endIso: string | null | undefined
    label: string
    closedLabel: string
    variant?: 'evidence' | 'enroll'
    now?: number
  }>(),
  {
    variant: 'evidence',
  },
)

const { t } = useI18n()
const localNow = ref(Date.now())
let timer: ReturnType<typeof setInterval> | null = null

function tick(): void {
  localNow.value = Date.now()
}

onMounted(() => {
  if (props.now == null) {
    timer = setInterval(tick, 1000)
  }
})

watch(
  () => props.now,
  (value) => {
    if (value == null && !timer) {
      timer = setInterval(tick, 1000)
      return
    }
    if (value != null && timer) {
      clearInterval(timer)
      timer = null
    }
  },
)

onBeforeUnmount(() => {
  if (timer) clearInterval(timer)
})

const nowMs = computed(() => props.now ?? localNow.value)
const endMs = computed(() => parseDeadlineMs(props.endIso))
const parts = computed(() => {
  if (endMs.value == null) return null
  return remainingDeadlineParts(endMs.value, nowMs.value)
})
const units = computed(() => (parts.value ? visibleDeadlineUnits(parts.value) : []))
const expired = computed(() => Boolean(parts.value?.expired))
const closedOn = computed(() => (props.endIso ? formatDateTimeOnly(props.endIso) : null))

function unitLabel(key: DeadlineUnitKey): string {
  const labels: Record<DeadlineUnitKey, string> = {
    months: t('events.evidenceDeadlineMonths'),
    days: t('events.evidenceDeadlineDays'),
    hours: t('events.evidenceDeadlineHours'),
    minutes: t('events.evidenceDeadlineMins'),
    seconds: t('events.evidenceDeadlineSecs'),
  }
  return labels[key]
}
</script>

<template>
  <div
    v-if="parts"
    class="deadline-box"
    :class="{
      'deadline-box--expired': expired,
      'deadline-box--enroll': variant === 'enroll' && !expired,
    }"
  >
    <span class="deadline-box__label"><i class="pi pi-calendar" /> {{ label }}</span>
    <template v-if="expired">
      <strong class="deadline-box__expired-text">{{ closedLabel }}</strong>
      <small v-if="closedOn" class="deadline-box__date">{{ closedOn }}</small>
    </template>
    <div v-else class="deadline-box__digits">
      <span v-for="unit in units" :key="unit.key">
        <strong>{{ unit.padded }}</strong>
        <small>{{ unitLabel(unit.key) }}</small>
      </span>
    </div>
  </div>
</template>

<style scoped>
.deadline-box {
  flex: 1 1 0;
  align-self: stretch;
  min-width: 0;
  height: auto;
  padding: 0.4rem 0.55rem;
  border-radius: 10px;
  text-align: center;
  background: color-mix(in srgb, #ea580c 8%, transparent);
  border: 1px solid color-mix(in srgb, #ea580c 28%, transparent);
  color: #c2410c;
}

.deadline-box__label {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 0.35rem;
  margin-bottom: 0.12rem;
  font-size: 0.72rem;
  font-weight: 700;
}

.deadline-box__label i {
  font-size: 0.85rem;
}

.deadline-box__digits {
  display: flex;
  justify-content: center;
  flex-wrap: wrap;
  gap: 0.28rem;
}

.deadline-box__digits span {
  display: flex;
  flex-direction: column;
  align-items: center;
  min-width: 1.25rem;
}

.deadline-box__digits strong {
  font-size: 0.88rem;
  font-variant-numeric: tabular-nums;
  line-height: 1.1;
}

.deadline-box__digits small {
  font-size: 0.55rem;
  font-weight: 650;
  opacity: 0.85;
}

.deadline-box__expired-text {
  display: block;
  font-size: 0.78rem;
}

.deadline-box__date {
  display: block;
  margin-top: 0.12rem;
  font-size: 0.68rem;
  font-weight: 700;
}

.deadline-box--expired {
  background: color-mix(in srgb, #dc2626 10%, transparent);
  border-color: color-mix(in srgb, #dc2626 30%, transparent);
  color: #b91c1c;
}

.deadline-box--enroll {
  background: color-mix(in srgb, #2563eb 8%, transparent);
  border-color: color-mix(in srgb, #2563eb 28%, transparent);
  color: #1d4ed8;
}
</style>
