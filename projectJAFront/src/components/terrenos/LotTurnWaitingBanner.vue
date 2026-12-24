<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { formatDateTimeOnly } from '@/modules/events/dateUtils'

const props = defineProps<{
  position: number
  currentPosition: number
  nextClub?: string | null
  paymentAt?: string | null
  currentPaymentAt?: string | null
  showMap?: boolean
}>()

defineEmits<{
  viewMap: []
}>()

const { t } = useI18n()

const placesLeft = computed(() => Math.max(0, props.position - props.currentPosition))
const paymentLabel = computed(() =>
  props.paymentAt ? t('terrenos.lotPaymentDate', { when: formatDateTimeOnly(props.paymentAt) }) : '',
)
const currentPaymentLabel = computed(() =>
  props.currentPaymentAt
    ? t('terrenos.lotPaymentDate', { when: formatDateTimeOnly(props.currentPaymentAt) })
    : '',
)
</script>

<template>
  <div class="lot-turn">
    <div class="lot-turn__main">
      <span class="lot-turn__bubble"><i class="pi pi-users" /></span>
      <span>
        <small>{{ t('terrenos.lotSelectTitle') }}</small>
        <strong>
          {{ t('terrenos.lotYourPosition') }}
          <em>#{{ position }}</em>
        </strong>
        <span>{{ t('terrenos.lotNotSelected') }}</span>
        <span v-if="paymentLabel">{{ paymentLabel }}</span>
      </span>
    </div>
    <div class="lot-turn__side">
      <span class="lot-turn__bubble"><i class="pi pi-clock" /></span>
      <span>
        <small v-if="nextClub">{{ t('terrenos.lotNextClub') }}</small>
        <strong v-if="nextClub" class="lot-turn__club">
          {{ nextClub }}
          <em>#{{ currentPosition }}</em>
        </strong>
        <strong v-else>
          {{ t('terrenos.lotCurrentPosition') }}
          <em>#{{ currentPosition }}</em>
        </strong>
        <span>
          {{
            placesLeft === 1
              ? t('terrenos.lotPositionLeft')
              : t('terrenos.lotPositionsLeft', { count: placesLeft })
          }}
        </span>
        <span v-if="currentPaymentLabel">{{ currentPaymentLabel }}</span>
      </span>
    </div>
    <button v-if="showMap" type="button" class="lot-turn__map" @click="$emit('viewMap')">
      <i class="pi pi-map-marker" />
      {{ t('terrenos.lotViewMap') }}
    </button>
  </div>
</template>

<style scoped>
.lot-turn {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
  align-items: center;
  gap: 0.75rem;
  padding: 0.75rem 0.85rem;
  border: 1px solid #d5e4fb;
  border-radius: 18px;
  background: #f4f8ff;
  color: #071e48;
}

.lot-turn__main,
.lot-turn__side {
  display: flex;
  align-items: center;
  gap: 0.7rem;
  min-width: 0;
}

.lot-turn__side {
  padding-left: 0.75rem;
  border-left: 1px solid #d7e3f0;
}

.lot-turn__bubble {
  display: grid;
  flex: 0 0 auto;
  width: 2.6rem;
  height: 2.6rem;
  place-items: center;
  border-radius: 999px;
  background: #e7f0ff;
  color: #2563eb;
  font-size: 1.05rem;
}

.lot-turn small {
  display: block;
  color: #5b6b82;
  font-size: 0.72rem;
  font-weight: 700;
}

.lot-turn strong {
  display: block;
  margin-top: 0.08rem;
  color: #0b2f6b;
  font-size: 1.02rem;
  font-weight: 800;
  line-height: 1.2;
}

.lot-turn__club {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  column-gap: 0.35rem;
  overflow-wrap: anywhere;
}

.lot-turn__main > span > span,
.lot-turn__side > span > span {
  display: block;
  margin-top: 0.12rem;
  color: #5b6b82;
  font-size: 0.78rem;
  font-weight: 600;
}

.lot-turn em {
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

.lot-turn__club em {
  margin-left: 0;
}

.lot-turn__map {
  grid-column: 1 / -1;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 0.35rem;
  padding: 0.6rem 0.8rem;
  border: 0;
  border-radius: 999px;
  background: #1d4ed8;
  color: #fff;
  cursor: pointer;
  font: inherit;
  font-weight: 800;
}

@media (max-width: 480px) {
  .lot-turn {
    grid-template-columns: 1fr;
  }

  .lot-turn__side {
    padding-top: 0.65rem;
    padding-left: 0;
    border-top: 1px solid #d7e3f0;
    border-left: 0;
  }
}
</style>
