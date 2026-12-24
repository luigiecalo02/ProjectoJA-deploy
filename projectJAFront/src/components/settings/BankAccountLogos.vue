<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import Dialog from 'primevue/dialog'
import Message from 'primevue/message'
import { resolveFileUrl } from '@/services/api'

export type BankAccountLogoItem = {
  id: number
  nombre: string
  banco?: string | null
  tipo_cuenta?: string | null
  numero_cuenta?: string | null
  titular?: string | null
  identificacion_titular?: string | null
  qr_url?: string | null
  logo_url?: string | null
  logo_forma?: string | null
}

const props = withDefaults(
  defineProps<{
    accounts: BankAccountLogoItem[]
    modelValue?: number | null
    disabled?: boolean
    title?: string
    hint?: string
    emptyText?: string
  }>(),
  {
    accounts: () => [],
    modelValue: null,
    disabled: false,
  },
)

const emit = defineEmits<{
  'update:modelValue': [value: number | null]
}>()

const { t } = useI18n()
const detail = ref<BankAccountLogoItem | null>(null)
const detailVisible = computed({
  get: () => Boolean(detail.value),
  set: (visible: boolean) => {
    if (!visible) detail.value = null
  },
})

const heading = computed(() => props.title || t('events.enrollBankAccountTitle'))
const hintText = computed(() => props.hint || t('settings.bankAccounts.logosHint'))
const emptyLabel = computed(() => props.emptyText || t('events.enrollBankAccountEmpty'))

function fileUrl(path?: string | null): string | null {
  return resolveFileUrl(path) || path || null
}

function logoUrl(account: BankAccountLogoItem): string | null {
  return fileUrl(account.logo_url)
}

function qrUrl(account: BankAccountLogoItem): string | null {
  return fileUrl(account.qr_url)
}

function isRect(account: BankAccountLogoItem): boolean {
  return account.logo_forma === 'rectangular'
}

function initials(account: BankAccountLogoItem): string {
  const source = (account.banco || account.nombre || '?').trim()
  const parts = source.split(/\s+/).filter(Boolean)
  if (parts.length >= 2) {
    return `${parts[0][0] ?? ''}${parts[1][0] ?? ''}`.toUpperCase()
  }
  return source.slice(0, 2).toUpperCase()
}

function tipoLabel(tipo?: string | null): string {
  if (!tipo) return '—'
  const key = `settings.bankAccounts.tipos.${tipo}`
  const label = t(key)
  return label === key ? tipo : label
}

function openAccount(account: BankAccountLogoItem): void {
  if (!props.disabled) {
    emit('update:modelValue', account.id)
  }
  detail.value = account
}

function useAccount(): void {
  if (!detail.value || props.disabled) return
  emit('update:modelValue', detail.value.id)
  detail.value = null
}
</script>

<template>
  <aside class="bank-logos">
    <h4 v-if="heading">{{ heading }}</h4>
    <p v-if="accounts.length" class="bank-logos__hint">{{ hintText }}</p>
    <div v-if="accounts.length" class="bank-logos__grid">
      <button
        v-for="account in accounts"
        :key="account.id"
        type="button"
        class="bank-logo"
        :class="{ 'is-selected': modelValue === account.id, 'is-rect': isRect(account) }"
        :aria-pressed="modelValue === account.id"
        :aria-label="account.nombre"
        @click="openAccount(account)"
      >
        <span class="bank-logo__mark">
          <img v-if="logoUrl(account)" :src="logoUrl(account)!" :alt="account.nombre" />
          <span v-else>{{ initials(account) }}</span>
        </span>
        <span class="bank-logo__name">{{ account.banco || account.nombre }}</span>
      </button>
    </div>
    <Message v-else severity="warn" :closable="false">{{ emptyLabel }}</Message>
  </aside>

  <Dialog
    v-model:visible="detailVisible"
    modal
    :header="detail?.nombre || t('settings.bankAccounts.detailTitle')"
    :style="{ width: 'min(34rem, 94vw)' }"
    :dismissable-mask="true"
  >
    <article v-if="detail" class="bank-detail">
      <header class="bank-detail__head">
        <span class="bank-logo__mark bank-logo__mark--lg" :class="{ 'is-rect': isRect(detail) }">
          <img v-if="logoUrl(detail)" :src="logoUrl(detail)!" :alt="detail.nombre" />
          <span v-else>{{ initials(detail) }}</span>
        </span>
        <div>
          <strong>{{ detail.nombre }}</strong>
          <small v-if="detail.banco">{{ detail.banco }}</small>
        </div>
      </header>
      <div class="bank-detail__body">
        <dl>
          <div>
            <dt>{{ t('settings.bankAccounts.tipo') }}</dt>
            <dd>{{ tipoLabel(detail.tipo_cuenta) }}</dd>
          </div>
          <div>
            <dt>{{ t('settings.bankAccounts.numero') }}</dt>
            <dd>{{ detail.numero_cuenta || '—' }}</dd>
          </div>
          <div v-if="detail.titular">
            <dt>{{ t('settings.bankAccounts.titular') }}</dt>
            <dd>{{ detail.titular }}</dd>
          </div>
          <div v-if="detail.identificacion_titular">
            <dt>{{ t('settings.bankAccounts.identificacion') }}</dt>
            <dd>{{ detail.identificacion_titular }}</dd>
          </div>
        </dl>
        <figure v-if="qrUrl(detail)" class="bank-detail__qr">
          <img :src="qrUrl(detail)!" :alt="t('settings.bankAccounts.qr')" />
          <figcaption>{{ t('settings.bankAccounts.qr') }}</figcaption>
        </figure>
      </div>
    </article>
    <template #footer>
      <Button :label="t('common.close')" text @click="detailVisible = false" />
      <Button
        v-if="!disabled && detail"
        :label="t('settings.bankAccounts.useAccount')"
        @click="useAccount"
      />
    </template>
  </Dialog>
</template>

<style scoped>
.bank-logos {
  display: grid;
  gap: 0.7rem;
}

.bank-logos h4 {
  margin: 0;
  font-size: 0.95rem;
  color: #071e48;
}

.bank-logos__hint {
  margin: 0;
  font-size: 0.82rem;
  color: #5b6b82;
}

.bank-logos__grid {
  display: flex;
  flex-wrap: wrap;
  gap: 0.75rem;
}

.bank-logo {
  display: grid;
  justify-items: center;
  gap: 0.4rem;
  width: 6.4rem;
  padding: 0.55rem 0.4rem 0.5rem;
  border: 1px solid var(--pj-border);
  border-radius: 14px;
  background: #fff;
  cursor: pointer;
  color: #071e48;
}

.bank-logo.is-selected {
  border-color: var(--p-primary-color);
  box-shadow: 0 0 0 2px color-mix(in srgb, var(--p-primary-color) 35%, transparent);
}

.bank-logo.is-rect {
  width: 8.2rem;
}

.bank-logo__mark {
  width: 4.4rem;
  height: 4.4rem;
  display: grid;
  place-items: center;
  overflow: hidden;
  border-radius: 12px;
  background: #f3f6fb;
  border: 1px solid var(--pj-border);
  font-weight: 800;
  letter-spacing: 0.04em;
  color: #071e48;
}

.bank-logo__mark img {
  width: 100%;
  height: 100%;
  object-fit: contain;
  background: #fff;
}

.bank-logo__mark--lg {
  width: 4.6rem;
  height: 4.6rem;
}

.bank-logo.is-rect .bank-logo__mark,
.bank-logo__mark.is-rect {
  width: 7.2rem;
  height: 4.05rem;
}

.bank-logo__name {
  font-size: 0.72rem;
  font-weight: 700;
  text-align: center;
  line-height: 1.2;
  max-width: 100%;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.bank-detail {
  display: grid;
  gap: 1rem;
}

.bank-detail__head {
  display: flex;
  align-items: center;
  gap: 0.85rem;
  color: #071e48;
}

.bank-detail__head strong {
  display: block;
  font-size: 1.05rem;
}

.bank-detail__head small {
  display: block;
  margin-top: 0.15rem;
  color: #5b6b82;
}

.bank-detail__body {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  gap: 1rem;
  align-items: start;
}

.bank-detail dl {
  display: grid;
  gap: 0.55rem;
  margin: 0;
}

.bank-detail dt {
  font-size: 0.72rem;
  text-transform: uppercase;
  letter-spacing: 0.03em;
  color: #5b6b82;
}

.bank-detail dd {
  margin: 0.12rem 0 0;
  font-weight: 700;
  color: #071e48;
  word-break: break-word;
}

.bank-detail__qr {
  margin: 0;
  display: grid;
  justify-items: center;
  gap: 0.35rem;
  padding: 0.65rem;
  border: 1px solid var(--pj-border);
  border-radius: 14px;
  background: #fff;
}

.bank-detail__qr img {
  width: 10.5rem;
  height: 10.5rem;
  object-fit: contain;
}

.bank-detail__qr figcaption {
  font-size: 0.72rem;
  color: #5b6b82;
}

@media (max-width: 560px) {
  .bank-detail__body {
    grid-template-columns: 1fr;
  }

  .bank-detail__qr {
    justify-self: start;
  }
}
</style>
