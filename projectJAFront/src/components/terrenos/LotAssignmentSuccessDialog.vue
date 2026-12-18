<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Dialog from 'primevue/dialog'
import Button from 'primevue/button'
import LotAssignmentCard from '@/components/terrenos/LotAssignmentCard.vue'
import type { LotAssignmentCardData } from '@/modules/terrenos/types'

const props = defineProps<{
  visible: boolean
  card: LotAssignmentCardData | null
}>()

const emit = defineEmits<{
  'update:visible': [value: boolean]
}>()

const { t } = useI18n()
const playKey = ref(0)

const open = computed({
  get: () => props.visible && !!props.card,
  set: (value: boolean) => emit('update:visible', value),
})

watch(
  () => props.visible,
  (value) => {
    if (value) playKey.value += 1
  },
)
</script>

<template>
  <Dialog
    v-model:visible="open"
    modal
    dismissable-mask
    :header="t('terrenos.lotSuccessTitle')"
    class="lot-success-dialog"
    :style="{ width: 'min(440px, 94vw)' }"
  >
    <div v-if="card" :key="playKey" class="lot-success">
      <div class="lot-success__burst" aria-hidden="true">
        <span v-for="index in 8" :key="index" class="lot-success__spark" :style="{ '--spark': `${(index - 1) * 45}deg` }" />
      </div>
      <span class="lot-success__check"><i class="pi pi-check" /></span>
      <p>{{ t('terrenos.lotSuccessHint') }}</p>
      <LotAssignmentCard :card="card" celebrate />
    </div>
    <template #footer>
      <Button :label="t('terrenos.lotSuccessClose')" icon="pi pi-check" @click="open = false" />
    </template>
  </Dialog>
</template>

<style scoped>
.lot-success {
  position: relative;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0.75rem;
  text-align: center;
}

.lot-success__burst {
  position: absolute;
  top: 0;
  left: 50%;
  width: 0;
  height: 0;
}

.lot-success__spark {
  position: absolute;
  width: 8px;
  height: 8px;
  margin: -4px;
  border-radius: 50%;
  background: #f5c518;
  opacity: 0;
  animation: lot-spark 720ms ease-out both;
}

.lot-success__spark:nth-child(odd) {
  background: #166534;
}

.lot-success__check {
  display: grid;
  width: 64px;
  height: 64px;
  place-items: center;
  border-radius: 50%;
  background: #166534;
  color: #fff;
  font-size: 1.6rem;
  box-shadow: 0 8px 18px rgb(22 101 52 / 28%);
  animation: lot-check 480ms cubic-bezier(0.2, 1.4, 0.4, 1) both;
}

.lot-success p {
  margin: 0;
  color: #5b6b82;
  font-size: 0.92rem;
  font-weight: 700;
}

.lot-success :deep(.lot-card) {
  width: 100%;
  text-align: initial;
}

@keyframes lot-check {
  from {
    opacity: 0;
    transform: scale(0.35);
  }

  to {
    opacity: 1;
    transform: scale(1);
  }
}

@keyframes lot-spark {
  0% {
    opacity: 1;
    transform: rotate(var(--spark)) translateY(8px) scale(0.6);
  }

  100% {
    opacity: 0;
    transform: rotate(var(--spark)) translateY(58px) scale(1);
  }
}
</style>
