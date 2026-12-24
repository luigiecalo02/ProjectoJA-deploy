<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import Dialog from 'primevue/dialog'
import ComprobanteComments from '@/components/events/ComprobanteComments.vue'
import { buildMovementResumen } from '@/modules/events/movementResumen'
import { resolveFileUrl } from '@/services/api'
import type {
  EventoComprobanteEstado,
  EventoInscripcionComprobante,
  EventoInscripcionComprobanteComentario,
  EventoInscripcionMovimiento,
} from '@/modules/events/types'

const props = defineProps<{
  movement: EventoInscripcionMovimiento
  movements?: EventoInscripcionMovimiento[]
  saving?: boolean
}>()

const emit = defineEmits<{
  review: [comprobante: EventoInscripcionComprobante, estado: EventoComprobanteEstado]
  commentAdded: [comprobanteId: number, comment: EventoInscripcionComprobanteComentario]
}>()

const { t } = useI18n()
const receiptPreview = ref<EventoInscripcionComprobante | null>(null)
const commentPanels = new Map<number, { open: () => void }>()

const resumen = computed(() => buildMovementResumen(props.movement, props.movements ?? []))
const receiptPreviewUrl = computed(
  () => resolveFileUrl(receiptPreview.value?.archivo_url) || receiptPreview.value?.archivo_url || '',
)

function money(value: number | string | null | undefined): string {
  return Number(value ?? 0).toLocaleString('es-CO', {
    style: 'currency',
    currency: 'COP',
    maximumFractionDigits: 0,
  })
}

function participantTypeLabel(type?: string): string {
  const key = {
    miembro: 'enrollTypeMember',
    directiva: 'enrollTypeDirective',
    acompanante: 'enrollTypeCompanion',
    acompanante_menor: 'enrollTypeMinorCompanion',
    visitante_pasadia: 'enrollTypeDayVisitor',
  }[type || 'miembro'] ?? 'enrollTypeMember'
  return t(`events.${key}`)
}

function movementChangeLabel(change: string): string {
  if (change === 'nuevo') return t('events.enrollSummaryNew')
  if (change === 'retirado') return t('events.enrollSummaryRemoved')
  if (change === 'modificado') return t('events.enrollSummaryModified')
  return ''
}

function comprobanteEstadoLabel(estado: string): string {
  return t(`events.comprobanteEstado.${estado}`, estado)
}

function receiptIsPdf(receipt: EventoInscripcionComprobante): boolean {
  const mime = (receipt.mime_type || '').toLowerCase()
  const name = (receipt.archivo_nombre || receipt.archivo_url || '').toLowerCase()
  return mime.includes('pdf') || name.endsWith('.pdf')
}

function receiptAccountLabel(receipt: EventoInscripcionComprobante): string {
  const cuenta = receipt.cuenta_bancaria
  if (!cuenta) return ''
  return [cuenta.nombre, cuenta.banco, cuenta.numero_cuenta].filter(Boolean).join(' · ')
}

function openReceipt(receipt: EventoInscripcionComprobante): void {
  if (!receipt.archivo_url) return
  receiptPreview.value = receipt
}

function setCommentPanel(id: number, element: unknown): void {
  if (element && typeof element === 'object' && 'open' in element) {
    commentPanels.set(id, element as { open: () => void })
    return
  }
  commentPanels.delete(id)
}

function requestComment(id: number): void {
  commentPanels.get(id)?.open()
}
</script>

<template>
  <div class="movement-review-panel">
    <div class="summary-table-wrap">
      <table class="summary-table">
        <thead>
          <tr>
            <th>{{ t('events.enrollParticipant') }}</th>
            <th>{{ t('events.enrollmentValue') }}</th>
            <th>{{ t('events.insuranceTitle') }}</th>
            <th>{{ t('events.servicesTitle') }}</th>
            <th>{{ t('events.enrollNewValueToPay') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in resumen.filas" :key="`${movement.id}-${row.ref}-${row.cambio}`">
            <td :data-label="t('events.enrollParticipant')">
              <strong>{{ row.nombre }}</strong>
              <span>{{ participantTypeLabel(row.tipo) }}</span>
              <small v-if="movementChangeLabel(row.cambio)" class="summary-change-label">
                {{ movementChangeLabel(row.cambio) }}
              </small>
            </td>
            <td :data-label="t('events.enrollmentValue')" :class="{ 'is-negative': row.valor_inscripcion < 0 }">
              {{ money(row.valor_inscripcion) }}
            </td>
            <td :data-label="t('events.insuranceTitle')" :class="{ 'is-negative': row.valor_seguro < 0 }">
              {{ money(row.valor_seguro) }}
            </td>
            <td :data-label="t('events.servicesTitle')" :class="{ 'is-negative': row.servicios < 0 }">
              {{ money(row.servicios) }}
            </td>
            <td :data-label="t('events.enrollNewValueToPay')" class="summary-row-total" :class="{ 'is-negative': row.total < 0 }">
              {{ money(row.total) }}
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <div class="summary-totals">
      <div class="summary-total">
        <span>{{ t('events.enrollConsignedValue') }}</span>
        <strong>{{ money(movement.total_consignado) }}</strong>
      </div>
    </div>

    <div class="movement-receipts">
      <h4>
        <i class="pi pi-receipt" />
        {{ t('events.revisionMovementReceipts') }}
      </h4>
      <p v-if="!(movement.comprobantes || []).length" class="receipt-empty">
        {{ t('events.comprobantesEmpty') }}
      </p>
      <article
        v-for="receipt in movement.comprobantes || []"
        :key="receipt.id"
        class="comprobante-review"
      >
        <div class="comprobante-review__info">
          <span>
            <strong>{{ money(receipt.valor) }}</strong>
            <small>{{ receipt.archivo_nombre || '—' }}</small>
            <small v-if="receiptAccountLabel(receipt)">
              {{ t('events.comprobantesAccount') }}: {{ receiptAccountLabel(receipt) }}
            </small>
          </span>
          <span class="status-pill" :data-state="receipt.estado">{{ comprobanteEstadoLabel(receipt.estado) }}</span>
        </div>
        <div class="comprobante-review__actions">
          <Button
            type="button"
            icon="pi pi-eye"
            :label="t('events.comprobantesView')"
            size="small"
            outlined
            :disabled="!receipt.archivo_url"
            @click="openReceipt(receipt)"
          />
          <Button
            type="button"
            icon="pi pi-check"
            :label="t('events.comprobantesApprove')"
            size="small"
            severity="success"
            :disabled="receipt.estado === 'aprobado' || saving"
            @click="emit('review', receipt, 'aprobado')"
          />
          <Button
            type="button"
            icon="pi pi-times"
            :label="t('events.comprobantesReject')"
            size="small"
            severity="danger"
            outlined
            :disabled="receipt.estado === 'rechazado' || saving"
            @click="emit('review', receipt, 'rechazado')"
          />
          <Button
            type="button"
            icon="pi pi-comment"
            :label="t('events.comprobantesCommentAction')"
            size="small"
            outlined
            @click="requestComment(receipt.id)"
          />
        </div>
        <ComprobanteComments
          :ref="(element) => setCommentPanel(receipt.id, element)"
          class="comprobante-review__comments"
          :comprobante-id="receipt.id"
          :comentarios="receipt.comentarios ?? []"
          @added="emit('commentAdded', receipt.id, $event)"
        />
      </article>
    </div>

    <Dialog
      :visible="Boolean(receiptPreview)"
      modal
      :header="receiptPreview?.archivo_nombre || t('events.comprobantesTitle')"
      :style="{ width: 'min(40rem, 96vw)' }"
      @update:visible="(open: boolean) => { if (!open) receiptPreview = null }"
    >
      <p v-if="receiptPreview" class="status-pill" :data-state="receiptPreview.estado">
        {{ comprobanteEstadoLabel(receiptPreview.estado) }}
        · {{ money(receiptPreview.valor) }}
      </p>
      <div v-if="receiptPreviewUrl && receiptPreview" class="receipt-preview">
        <iframe
          v-if="receiptIsPdf(receiptPreview)"
          :src="receiptPreviewUrl"
          :title="receiptPreview.archivo_nombre || t('events.comprobantesView')"
        />
        <img
          v-else
          :src="receiptPreviewUrl"
          :alt="receiptPreview.archivo_nombre || t('events.comprobantesView')"
        />
      </div>
    </Dialog>
  </div>
</template>

<style scoped>
.summary-table-wrap {
  overflow-x: auto;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  background: #fff;
}

.summary-table {
  width: 100%;
  min-width: 36rem;
  border-collapse: collapse;
  color: #071e48;
  font-size: 0.84rem;
}

.summary-table th {
  padding: 0.7rem 0.75rem;
  background: #f4f7fb;
  color: #5b6b82;
  text-align: left;
  font-size: 0.72rem;
  text-transform: uppercase;
}

.summary-table td {
  padding: 0.75rem;
  border-top: 1px solid #e2e8f0;
  color: #071e48;
  vertical-align: top;
}

.summary-table td:first-child strong,
.summary-table td:first-child span,
.summary-table td:first-child small {
  display: block;
}

.summary-table td:first-child span {
  margin-top: 0.15rem;
  color: #5b6b82;
  font-size: 0.76rem;
}

.summary-change-label {
  width: fit-content;
  margin-top: 0.3rem;
  padding: 0.12rem 0.4rem;
  border-radius: 999px;
  background: #eef5ff;
  color: #071e48;
  font-weight: 700;
}

.summary-row-total {
  font-weight: 700;
}

.is-negative {
  color: #b91c1c;
}

.summary-totals {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 0.65rem;
  margin-top: 0.85rem;
}

.summary-total {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 1rem;
  min-width: min(100%, 16rem);
  padding: 0.85rem 1rem;
  border-radius: 12px;
  background: #f4f7fb;
  color: #071e48;
}

.summary-total span {
  font-weight: 700;
}

.summary-total strong {
  font-size: 1.15rem;
}

.movement-receipts {
  margin-top: 1rem;
  padding-top: 0.75rem;
  border-top: 1px dashed #e2e8f0;
}

.movement-receipts h4 {
  display: flex;
  align-items: center;
  gap: 0.4rem;
  margin: 0 0 0.65rem;
  color: #071e48;
  font-size: 0.9rem;
}

.receipt-empty {
  margin: 0;
  color: #5b6b82;
}

.comprobante-review {
  display: grid;
  gap: 0.65rem;
  margin-bottom: 0.65rem;
  padding: 0.75rem;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  background: #fff;
  color: #071e48;
}

.comprobante-review__info {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.6rem;
}

.comprobante-review__info > span:first-child {
  display: flex;
  flex-direction: column;
  min-width: 0;
}

.comprobante-review__info small {
  color: #5b6b82;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.comprobante-review__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.4rem;
}

.comprobante-review__actions :deep(.p-button) {
  color: #071e48;
}

.comprobante-review__actions :deep(.p-button.p-button-success) {
  color: #fff;
}

.comprobante-review__actions :deep(.p-button.p-button-danger) {
  color: #b91c1c;
}

.status-pill {
  width: fit-content;
  padding: 0.15rem 0.5rem;
  border-radius: 999px;
  background: #eef5ff;
  color: #071e48;
  font-size: 0.72rem;
  font-weight: 700;
}

.status-pill[data-state='aprobado'] {
  background: #ecfdf3;
  color: #166534;
}

.status-pill[data-state='rechazado'] {
  background: #fef2f2;
  color: #b91c1c;
}

.receipt-preview {
  display: grid;
  place-items: center;
  min-height: 12rem;
  margin-top: 0.75rem;
}

.receipt-preview img,
.receipt-preview iframe {
  width: 100%;
  max-height: 70vh;
  border: 0;
  border-radius: 12px;
  background: #f8fafc;
}

.receipt-preview img {
  object-fit: contain;
}

.receipt-preview iframe {
  height: 70vh;
}

@media (max-width: 720px) {
  .summary-table-wrap {
    overflow: visible;
    border: 0;
    background: transparent;
  }

  .summary-table {
    display: grid;
    min-width: 0;
  }

  .summary-table thead {
    display: none;
  }

  .summary-table tbody {
    display: grid;
    gap: 0.65rem;
  }

  .summary-table tr {
    display: grid;
    gap: 0.15rem;
    padding: 0.8rem;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    background: #fff;
  }

  .summary-table td {
    display: flex;
    justify-content: space-between;
    gap: 0.75rem;
    padding: 0.35rem 0;
    border: 0;
  }

  .summary-table td::before {
    content: attr(data-label);
    flex: 0 1 48%;
    color: #5b6b82;
    font-size: 0.7rem;
    font-weight: 700;
    text-transform: uppercase;
  }

  .summary-table td:first-child {
    flex-direction: column;
    padding-bottom: 0.55rem;
    margin-bottom: 0.15rem;
    border-bottom: 1px solid #e2e8f0;
  }

  .summary-table td:first-child::before {
    display: none;
  }

  .summary-totals {
    justify-content: stretch;
  }

  .summary-total {
    flex: 1 1 12rem;
  }
}
</style>
