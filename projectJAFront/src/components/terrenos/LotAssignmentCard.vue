<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { LotAssignmentCardData } from '@/modules/terrenos/types'

const props = defineProps<{
  card: LotAssignmentCardData
  celebrate?: boolean
}>()

const { t } = useI18n()

const initials = computed(() => {
  const parts = props.card.club.trim().split(/\s+/).filter(Boolean)
  const letters = parts.slice(0, 2).map((part) => part.charAt(0).toUpperCase())
  return letters.join('') || 'CL'
})

const places = computed(() => [
  { label: t('terrenos.lotCardZone'), value: props.card.zona },
  { label: t('terrenos.lotCardDistrict'), value: props.card.distrito },
  { label: t('terrenos.lotCardChurch'), value: props.card.iglesia },
].filter((place) => !!place.value))
</script>

<template>
  <article class="lot-card" :class="{ 'lot-card--celebrate': celebrate }">
    <header class="lot-card__lot">
      <span>
        <small>{{ t('terrenos.lotAssignedTitle') }}</small>
        <strong>{{ t('terrenos.lotAssignedCode', { code: card.codigo }) }}</strong>
      </span>
      <em v-if="card.puesto != null">#{{ card.puesto }}</em>
    </header>
    <div class="lot-card__club">
      <img v-if="card.logoUrl" :src="card.logoUrl" :alt="card.club" />
      <span v-else class="lot-card__fallback" aria-hidden="true">{{ initials }}</span>
      <strong>{{ card.club }}</strong>
    </div>
    <dl v-if="places.length" class="lot-card__places">
      <div v-for="place in places" :key="place.label">
        <dt>{{ place.label }}</dt>
        <dd>{{ place.value }}</dd>
      </div>
    </dl>
  </article>
</template>

<style scoped>
.lot-card {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
  padding: 0.85rem;
  border: 1px solid #d7e3f0;
  border-radius: 16px;
  background: #fff;
  color: #071e48;
}

.lot-card--celebrate {
  animation: lot-card-in 520ms 160ms cubic-bezier(0.2, 0.8, 0.2, 1) both;
}

.lot-card__lot,
.lot-card__club {
  display: flex;
  align-items: center;
  gap: 0.7rem;
  min-width: 0;
}

.lot-card__lot {
  justify-content: space-between;
}

.lot-card__lot small,
.lot-card__places dt {
  display: block;
  color: #5b6b82;
  font-size: 0.72rem;
  font-weight: 700;
}

.lot-card__lot strong {
  display: block;
  margin-top: 0.1rem;
  color: #071e48;
  font-size: 1.15rem;
  font-weight: 800;
  line-height: 1.15;
}

.lot-card em {
  display: inline-flex;
  align-items: center;
  padding: 0.15rem 0.55rem;
  border-radius: 999px;
  background: #f5c518;
  color: #1f2937;
  font-style: normal;
  font-size: 0.9rem;
  font-weight: 800;
}

.lot-card__club img,
.lot-card__fallback {
  flex: 0 0 auto;
  width: 52px;
  height: 52px;
  border-radius: 50%;
  background: #fff;
  box-shadow: 0 0 0 2px #e7eef8;
}

.lot-card__club img {
  display: block;
  object-fit: cover;
  object-position: center;
}

.lot-card__fallback {
  display: grid;
  place-items: center;
  color: #1d4ed8;
  font-size: 0.95rem;
  font-weight: 800;
}

.lot-card__club strong {
  min-width: 0;
  color: #071e48;
  font-size: 1.02rem;
  font-weight: 800;
  line-height: 1.2;
  overflow-wrap: anywhere;
}

.lot-card__places {
  display: grid;
  gap: 0.35rem;
  margin: 0;
  padding-top: 0.7rem;
  border-top: 1px solid #e7eef8;
}

.lot-card__places div {
  display: flex;
  justify-content: space-between;
  gap: 0.75rem;
}

.lot-card__places dd {
  margin: 0;
  color: #071e48;
  font-size: 0.88rem;
  font-weight: 700;
  text-align: right;
  overflow-wrap: anywhere;
}

@keyframes lot-card-in {
  from {
    opacity: 0;
    transform: translateY(14px) scale(0.96);
  }

  to {
    opacity: 1;
    transform: none;
  }
}
</style>
