<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { useMediaQuery } from '@vueuse/core'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { useToast } from 'primevue/usetoast'
import Button from 'primevue/button'
import DatePicker from 'primevue/datepicker'
import Dialog from 'primevue/dialog'
import Textarea from 'primevue/textarea'
import Select from 'primevue/select'
import PageLoader from '@/components/PageLoader.vue'
import AppSearchField from '@/components/AppSearchField.vue'
import AppStackDrawer from '@/components/drawers/AppStackDrawer.vue'
import MovementReviewPanel from '@/components/events/MovementReviewPanel.vue'
import { dateTimeOnly, formatDateTimeOnly, toApiDateTime } from '@/modules/events/dateUtils'
import { activityMailNoticeText } from '@/modules/events/activityMailNotice'
import { eventsService } from '@/services/eventsService'
import { getApiErrorMessage } from '@/services/api'
import { resolveAssetUrl, toCssImageUrl } from '@/modules/settings/assetUrl'
import { extractBannerHeroVars } from '@/utils/dominantColor'
import type {
  EventoInscripcion,
  EventoInscripcionComprobante,
  EventoInscripcionComprobanteComentario,
  EventoInscripcionEstado,
  EventoInscripcionMovimiento,
  EventoComprobanteEstado,
  RevisionEvento,
} from '@/modules/events/types'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const toast = useToast()

const isMobile = useMediaQuery('(max-width: 900px)')
const detailSheetVisible = ref(false)
const selectedMovement = ref<EventoInscripcionMovimiento | null>(null)
const movementDrawerVisible = computed({
  get: () => selectedMovement.value !== null,
  set: (value: boolean) => {
    if (!value) selectedMovement.value = null
  },
})

const loading = ref(true)
const saving = ref(false)
const confirmApproveVisible = ref(false)
const revisionEvent = ref<RevisionEvento | null>(null)
const inscripciones = ref<EventoInscripcion[]>([])
const selectedId = ref<number | null>(null)
const detail = ref<EventoInscripcion | null>(null)
const revisionObservacion = ref('')
const fechaAprobacion = ref<Date | null>(null)
const approvalPickerOpen = ref(false)
const clubSearch = ref('')
const listTab = ref<'review' | 'approved'>('review')
const activeTab = ref<'participants' | 'history' | 'decision'>('history')
const reviewTabsRef = ref<HTMLElement | null>(null)
const expandedParticipantIds = ref<Set<number>>(new Set())

watch([activeTab, detail], async () => {
  await nextTick()
  reviewTabsRef.value?.querySelector('.is-active')?.scrollIntoView({ inline: 'nearest', block: 'nearest' })
})

const eventId = computed(() => Number(route.params.id))
const bannerUrl = computed(() => resolveAssetUrl(revisionEvent.value?.banner_url))
const eventLogoUrl = computed(() => resolveAssetUrl(revisionEvent.value?.image_url))
const heroCoverUrl = computed(() => bannerUrl.value)
const showEventLogo = computed(() => Boolean(eventLogoUrl.value))
const heroTheme = ref<Record<string, string>>({})
let heroThemeSequence = 0
const heroStyle = computed(() => {
  const url = heroCoverUrl.value
  if (!url) return undefined
  return {
    '--hero-image': toCssImageUrl(url),
    ...heroTheme.value,
  }
})

watch(
  heroCoverUrl,
  async (url) => {
    heroTheme.value = {}
    if (!url) return
    const sequence = ++heroThemeSequence
    try {
      const vars = await extractBannerHeroVars(url)
      if (sequence !== heroThemeSequence) return
      heroTheme.value = vars
    } catch {
      if (sequence !== heroThemeSequence) return
      heroTheme.value = {}
    }
  },
  { immediate: true },
)
function inscriptionTitle(item: EventoInscripcion): string {
  if (item.tipo === 'individual') {
    return item.persona?.full_name
      || item.personas?.[0]?.nombre
      || t('publicEventos.revisionIndividual')
  }
  return item.organizacion?.nombre || (item.organizacion_id ? `#${item.organizacion_id}` : t('publicEventos.revisionIndividual'))
}

const filteredInscripciones = computed(() => {
  const term = clubSearch.value.trim().toLocaleLowerCase('es')
  if (!term) return inscripciones.value
  return inscripciones.value.filter((item) =>
    inscriptionTitle(item).toLocaleLowerCase('es').includes(term)
    || (item.persona?.identificacion || '').toLocaleLowerCase('es').includes(term),
  )
})

function approvalTime(item: EventoInscripcion): number {
  return dateTimeOnly(item.revisado_at)?.getTime() ?? Number.MAX_SAFE_INTEGER
}

const pendingInscripciones = computed(() =>
  filteredInscripciones.value.filter((item) => item.estado !== 'aprobada'),
)

const approvedInscripciones = computed(() =>
  filteredInscripciones.value
    .filter((item) => item.estado === 'aprobada')
    .sort((left, right) => approvalTime(left) - approvalTime(right) || left.id - right.id),
)

const visibleInscripciones = computed(() =>
  listTab.value === 'approved' ? approvedInscripciones.value : pendingInscripciones.value,
)

const inscripcionEstadoOptions = computed(() => [
  { label: t('events.revisionEstado.pendiente_revision'), value: 'pendiente_revision' },
  { label: t('events.revisionEstado.en_revision'), value: 'en_revision' },
  { label: t('events.revisionEstado.aprobada'), value: 'aprobada' },
  { label: t('events.revisionEstado.no_aprobada'), value: 'no_aprobada' },
])

const approvalRecipients = computed(() => detail.value?.aviso_destinos ?? [])

function estadoLabel(estado: string): string {
  return t(`events.revisionEstado.${estado}`, estado)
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

function boardRoleLabel(role?: string | null): string {
  const key = {
    director: 'enrollBoardDirector',
    subdirector: 'enrollBoardDeputyDirector',
    secretario: 'enrollBoardSecretary',
    tesorero: 'enrollBoardTreasurer',
  }[role || '']
  return key ? t(`events.${key}`) : ''
}

function initials(name?: string | null): string {
  return (name || '?')
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((part) => part.charAt(0).toUpperCase())
    .join('')
}

function participantServicesTotal(
  participant: NonNullable<EventoInscripcion['personas']>[number],
): number {
  return (participant.reservas || []).reduce(
    (sum, reservation) => sum + Number(reservation.valor_total),
    0,
  )
}

function participantTotal(participant: NonNullable<EventoInscripcion['personas']>[number]): number {
  return (
    Number(participant.valor_inscripcion ?? 0) +
    Number(participant.valor_seguro ?? 0) +
    participantServicesTotal(participant)
  )
}

const participantsGrandTotal = computed(() =>
  (detail.value?.personas ?? []).reduce((sum, participant) => sum + participantTotal(participant), 0),
)

function hasParticipantExtras(
  participant: NonNullable<EventoInscripcion['personas']>[number],
): boolean {
  return (
    Boolean(participant.descuento_nombre) ||
    Boolean(participant.parentesco) ||
    (participant.reservas || []).length > 0
  )
}

function isParticipantExpanded(participantId: number): boolean {
  return expandedParticipantIds.value.has(participantId)
}

function toggleParticipantExtras(participantId: number): void {
  const next = new Set(expandedParticipantIds.value)
  if (next.has(participantId)) {
    next.delete(participantId)
  } else {
    next.add(participantId)
  }
  expandedParticipantIds.value = next
}

function money(value: number | string | null | undefined): string {
  return Number(value ?? 0).toLocaleString('es-CO', {
    style: 'currency',
    currency: 'COP',
    maximumFractionDigits: 0,
  })
}

function movementChangeCount(movement: EventoInscripcionMovimiento): number {
  return Object.values(movement.cambios).reduce((sum, items) => sum + items.length, 0)
}

function openMovement(movement: EventoInscripcionMovimiento): void {
  selectedMovement.value = movement
}

async function loadList(): Promise<void> {
  loading.value = true
  try {
    const result = await eventsService.inscripcionesRevision(eventId.value)
    revisionEvent.value = result.evento
    inscripciones.value = result.items
    if (inscripciones.value.length && !selectedId.value && !isMobile.value) {
      await selectInscripcion(inscripciones.value[0].id)
    }
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
  } finally {
    loading.value = false
  }
}

function closeDetailSheet(): void {
  detailSheetVisible.value = false
}

async function selectInscripcion(id: number): Promise<void> {
  selectedId.value = id
  activeTab.value = 'history'
  if (isMobile.value) detailSheetVisible.value = true
  try {
    detail.value = await eventsService.getInscripcion(id)
    revisionObservacion.value = detail.value.observacion_revision ?? ''
    fechaAprobacion.value = detail.value.estado === 'aprobada'
      ? dateTimeOnly(detail.value.revisado_at) ?? new Date()
      : new Date()
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
  }
}

async function updateComprobante(
  comprobante: EventoInscripcionComprobante,
  estado: EventoComprobanteEstado,
): Promise<void> {
  saving.value = true
  try {
    await eventsService.reviewComprobante(comprobante.id, { estado })
    if (selectedId.value) await selectInscripcion(selectedId.value)
    if (selectedMovement.value && detail.value) {
      selectedMovement.value =
        detail.value.movimientos?.find((item) => item.id === selectedMovement.value?.id) ?? null
    }
    toast.add({
      severity: 'success',
      summary: t('common.success'),
      detail: t('events.comprobantesReviewSuccess'),
      life: 2200,
    })
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
  } finally {
    saving.value = false
  }
}

function onReceiptCommentAdded(
  receiptId: number,
  comment: EventoInscripcionComprobanteComentario,
): void {
  const receipt = detail.value?.comprobantes?.find((item) => item.id === receiptId)
  if (receipt) receipt.comentarios = [...(receipt.comentarios ?? []), comment]
  for (const movement of detail.value?.movimientos ?? []) {
    const movementReceipt = movement.comprobantes?.find((item) => item.id === receiptId)
    if (movementReceipt && movementReceipt !== receipt) {
      movementReceipt.comentarios = [...(movementReceipt.comentarios ?? []), comment]
    }
  }
}

function requestEstadoChange(estado: EventoInscripcionEstado): void {
  if (estado === 'aprobada' && detail.value?.estado !== 'aprobada') {
    confirmApproveVisible.value = true
    return
  }
  void updateInscripcionEstado(estado)
}

function requestApprove(): void {
  if (detail.value?.estado === 'aprobada') {
    void updateInscripcionEstado('aprobada')
    return
  }
  confirmApproveVisible.value = true
}

async function confirmApproveAndNotify(): Promise<void> {
  const ok = await updateInscripcionEstado('aprobada')
  if (ok) confirmApproveVisible.value = false
}

async function updateInscripcionEstado(estado: EventoInscripcionEstado): Promise<boolean> {
  if (!detail.value) return false
  saving.value = true
  try {
    const updated = await eventsService.reviewInscripcion(detail.value.id, {
      estado,
      observacion_revision: revisionObservacion.value.trim() || null,
      fecha_aprobacion: estado === 'aprobada'
        ? toApiDateTime(fechaAprobacion.value ?? new Date())
        : null,
    })
    await loadList()
    listTab.value = estado === 'aprobada' ? 'approved' : 'review'
    if (selectedId.value) await selectInscripcion(selectedId.value)
    const mailText = estado === 'aprobada'
      ? activityMailNoticeText(updated.notificaciones)
      : ''
    toast.add({
      severity: 'success',
      summary: t('common.success'),
      detail: mailText || t('events.revisionUpdateSuccess'),
      life: mailText ? 5500 : 2200,
    })
    return true
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
    return false
  } finally {
    saving.value = false
  }
}

watch(isMobile, (mobile) => {
  if (!mobile) detailSheetVisible.value = false
})

onMounted(() => {
  void loadList()
})
</script>

<template>
  <section class="pj-page revision-page">
    <header class="pj-page__header">
      <div>
        <Button
          type="button"
          icon="pi pi-arrow-left"
          text
          rounded
          :aria-label="t('common.back')"
          @click="router.push({ name: 'events' })"
        />
        <h1 class="pj-page__title">{{ t('events.revisionTitle') }}</h1>
        <p class="pj-page__subtitle">{{ t('events.revisionSubtitle') }}</p>
      </div>
    </header>

    <article
      v-if="revisionEvent"
      class="revision-event"
      :class="{
        'has-cover': Boolean(heroCoverUrl),
        'has-logo': showEventLogo,
      }"
      :style="heroStyle"
    >
      <div class="revision-event__identity">
        <img
          v-if="showEventLogo && eventLogoUrl"
          class="revision-event__logo"
          :src="eventLogoUrl"
          :alt="revisionEvent.name"
        />
        <span v-else-if="!heroCoverUrl" class="revision-event__mark">{{ initials(revisionEvent.name) }}</span>
        <div>
          <small>{{ t('events.revisionTitle') }}</small>
          <h2>{{ revisionEvent.name }}</h2>
        </div>
      </div>
    </article>

    <PageLoader v-if="loading && !inscripciones.length" :label="t('common.loading')" />

    <div v-else class="revision-layout">
      <aside class="revision-list">
        <div class="revision-list__head">
          <h2>{{ t('events.revisionListTitle') }}</h2>
          <span>{{ inscripciones.length }}</span>
        </div>
        <AppSearchField
          v-model="clubSearch"
          class="club-search"
          :placeholder="t('events.revisionSearchClub')"
        />
        <div class="filter-tabs" role="tablist" :aria-label="t('events.revisionListTitle')">
          <button
            type="button"
            role="tab"
            :class="{ active: listTab === 'review' }"
            :aria-selected="listTab === 'review'"
            @click="listTab = 'review'"
          >
            {{ t('events.revisionPendingList') }} ({{ pendingInscripciones.length }})
          </button>
          <button
            type="button"
            role="tab"
            :class="{ active: listTab === 'approved' }"
            :aria-selected="listTab === 'approved'"
            @click="listTab = 'approved'"
          >
            {{ t('events.revisionApprovedList') }} ({{ approvedInscripciones.length }})
          </button>
        </div>
        <p v-if="!inscripciones.length" class="pj-muted">{{ t('events.revisionEmpty') }}</p>
        <p v-else-if="!filteredInscripciones.length" class="revision-list__empty pj-muted">
          {{ t('events.revisionNoClubMatches') }}
        </p>
        <p v-else-if="!visibleInscripciones.length" class="revision-list__empty pj-muted">
          {{ t('events.revisionTabEmpty') }}
        </p>
        <section v-else class="revision-list__group">
          <button
            v-for="(item, index) in visibleInscripciones"
            :key="item.id"
            type="button"
            class="revision-list__item"
            :class="{ 'is-active': selectedId === item.id }"
            @click="selectInscripcion(item.id)"
          >
            <span class="club-logo club-logo--small">
              <img
                v-if="resolveAssetUrl(item.organizacion?.logo_url)"
                :src="resolveAssetUrl(item.organizacion?.logo_url) || ''"
                :alt="item.organizacion.nombre"
              />
              <span v-else>{{ initials(inscriptionTitle(item)) }}</span>
            </span>
            <span class="revision-list__content">
              <strong>{{ inscriptionTitle(item) }}</strong>
              <small>
                <template v-if="listTab === 'approved'">
                  {{ t('events.revisionApprovalOrder', { number: index + 1 }) }}
                  · {{ formatDateTimeOnly(item.revisado_at) }}
                  ·
                </template>
                {{ item.personas?.length ?? 0 }} {{ t('events.revisionMembers') }}
              </small>
              <span class="revision-list__meta">
                <span class="status-pill" :class="`status-pill--${item.estado}`">
                  {{ estadoLabel(item.estado) }}
                </span>
                <strong>{{ money(item.total_declarado) }}</strong>
              </span>
            </span>
          </button>
        </section>
      </aside>

      <div
        v-if="isMobile && detailSheetVisible"
        class="revision-sheet-backdrop"
        @click="closeDetailSheet"
      />

      <main
        v-if="detail"
        class="revision-detail"
        :class="{
          'is-sheet': isMobile,
          'is-sheet-open': isMobile && detailSheetVisible,
          'is-datepicker-open': approvalPickerOpen,
        }"
      >
        <div v-if="isMobile" class="revision-sheet__handle" aria-hidden="true" />
        <button
          v-if="isMobile"
          type="button"
          class="revision-sheet__close"
          :aria-label="t('common.close')"
          @click="closeDetailSheet"
        >
          <i class="pi pi-times" />
        </button>
        <header class="revision-detail__head">
          <div class="club-identity">
            <span class="club-logo">
              <img
                v-if="resolveAssetUrl(detail.organizacion?.logo_url)"
                :src="resolveAssetUrl(detail.organizacion?.logo_url) || ''"
                :alt="detail.organizacion.nombre"
              />
              <span v-else>{{ initials(inscriptionTitle(detail)) }}</span>
            </span>
            <div>
              <small>{{ t('events.revisionEnrollmentNumber', { number: detail.id }) }}</small>
              <h2>{{ inscriptionTitle(detail) }}</h2>
              <span class="status-pill" :class="`status-pill--${detail.estado}`">
                {{ estadoLabel(detail.estado) }}
              </span>
              <small v-if="detail.evento_lote">
                {{ t('publicEventos.stepLote') }}:
                {{ detail.evento_lote.nombre || detail.evento_lote.codigo }}
              </small>
              <small v-if="detail.evento_cabana">
                {{ t('publicEventos.stepCabana') }}: {{ detail.evento_cabana.nombre }}
              </small>
            </div>
          </div>
        </header>

        <div class="revision-sheet__body">
        <div class="summary-strip">
          <div>
            <i class="pi pi-users" />
            <span>{{ t('events.revisionMembers') }}</span>
            <strong>{{ detail.personas?.length ?? 0 }}</strong>
          </div>
          <div>
            <i class="pi pi-wallet" />
            <span>{{ t('events.revisionTotalDeclared') }}</span>
            <strong>{{ money(detail.total_declarado) }}</strong>
          </div>
          <div>
            <i class="pi pi-check-circle" />
            <span>{{ t('events.comprobantesApprovedTotal') }}</span>
            <strong>{{ money(detail.total_consignado_aprobado) }}</strong>
          </div>
          <div :class="{ 'has-balance': Number(detail.saldo_por_soportar ?? 0) > 0 }">
            <i class="pi pi-exclamation-circle" />
            <span>{{ t('events.comprobantesPendingBalance') }}</span>
            <strong>{{ money(detail.saldo_por_soportar) }}</strong>
          </div>
          <div>
            <i class="pi pi-building" />
            <span>{{ t('alojamiento.assigned') }}</span>
            <strong>{{ detail.alojamiento?.asignadas ?? (detail.personas || []).filter((p) => p.asignacion_cama).length }}</strong>
          </div>
        </div>

        <nav ref="reviewTabsRef" class="review-tabs" :aria-label="t('events.revisionTabsLabel')">
          <button
            type="button"
            :class="{ 'is-active': activeTab === 'history' }"
            @click="activeTab = 'history'"
          >
            <i class="pi pi-history" />
            {{ t('events.enrollHistoryTitle') }}
            <span>{{ detail.movimientos?.length ?? 0 }}</span>
          </button>
          <button
            type="button"
            :class="{ 'is-active': activeTab === 'decision' }"
            @click="activeTab = 'decision'"
          >
            <i class="pi pi-verified" />
            {{ t('events.revisionDecisionTitle') }}
          </button>
          <button
            type="button"
            :class="{ 'is-active': activeTab === 'participants' }"
            @click="activeTab = 'participants'"
          >
            <i class="pi pi-users" />
            {{ t('events.revisionMembersTitle') }}
            <span>{{ detail.personas?.length ?? 0 }}</span>
          </button>
        </nav>

        <section v-if="activeTab === 'participants'" class="tab-panel">
          <div class="participants-table-wrap">
            <table class="participants-table">
              <thead>
                <tr>
                  <th>{{ t('events.revisionPerson') }}</th>
                  <th>{{ t('events.revisionParticipantType') }}</th>
                  <th>{{ t('events.enrollmentValue') }}</th>
                  <th>{{ t('events.insuranceTitle') }}</th>
                  <th>{{ t('alojamiento.bed') }}</th>
                  <th>{{ t('events.enrollTotal') }}</th>
                  <th>{{ t('events.revisionAdditionalDetails') }}</th>
                </tr>
              </thead>
              <tbody>
                <template v-for="p in detail.personas || []" :key="p.id">
                  <tr>
                    <td>
                      <strong>{{ p.nombre || `#${p.persona_id}` }}</strong>
                      <small>{{ p.identificacion || '—' }}</small>
                    </td>
                    <td>
                      {{ participantTypeLabel(p.tipo) }}
                      <small v-if="p.cargo_directiva" class="board-role">
                        {{ boardRoleLabel(p.cargo_directiva) }}
                      </small>
                    </td>
                    <td>{{ money(p.valor_inscripcion) }}</td>
                    <td>{{ money(p.valor_seguro) }}</td>
                    <td>
                      <template v-if="p.asignacion_cama">
                        <strong>{{ p.asignacion_cama.cabana?.nombre }}</strong>
                        <small>
                          {{ p.asignacion_cama.cuarto?.nombre }} ·
                          {{ p.asignacion_cama.cama?.codigo }}
                        </small>
                      </template>
                      <span v-else class="pj-muted">{{ t('alojamiento.unassigned') }}</span>
                    </td>
                    <td class="participant-total">{{ money(participantTotal(p)) }}</td>
                    <td>
                      <button
                        v-if="hasParticipantExtras(p)"
                        type="button"
                        class="participant-extras__toggle"
                        :aria-expanded="isParticipantExpanded(p.id)"
                        @click="toggleParticipantExtras(p.id)"
                      >
                        {{ t('events.revisionViewAdditional') }}
                        <i
                          class="pi pi-chevron-down"
                          :class="{ 'is-expanded': isParticipantExpanded(p.id) }"
                        />
                      </button>
                      <span v-else class="pj-muted">{{ t('events.revisionNoAdditional') }}</span>
                    </td>
                  </tr>
                  <tr v-if="hasParticipantExtras(p) && isParticipantExpanded(p.id)" class="participant-extras-row">
                    <td colspan="7">
                      <div class="participant-extras__content">
                        <div v-if="p.descuento_nombre">
                          <span>{{ t('events.revisionAppliedDiscount') }}</span>
                          <strong>
                            {{ p.descuento_nombre }} · {{ Number(p.descuento_porcentaje ?? 0) }}%
                          </strong>
                        </div>
                        <div v-if="p.parentesco">
                          <span>{{ t('events.enrollRelationship') }}</span>
                          <strong>{{ p.parentesco }}</strong>
                        </div>
                        <div
                          v-for="reserva in p.reservas || []"
                          :key="reserva.id"
                          class="participant-extra-service"
                        >
                          <span>{{ reserva.producto || reserva.tipo }}</span>
                          <strong>
                            {{ reserva.cantidad }} × {{ money(reserva.precio_unitario) }}
                            = {{ money(reserva.valor_total) }}
                          </strong>
                        </div>
                      </div>
                    </td>
                  </tr>
                </template>
              </tbody>
              <tfoot>
                <tr>
                  <td colspan="5">{{ t('events.enrollTotal') }}</td>
                  <td class="participant-total">{{ money(participantsGrandTotal) }}</td>
                  <td></td>
                </tr>
              </tfoot>
            </table>
          </div>
        </section>

        <section v-else-if="activeTab === 'history'" class="tab-panel">
          <p v-if="!(detail.movimientos || []).length" class="pj-muted">
            {{ t('events.revisionNoHistory') }}
          </p>
          <button
            v-if="isMobile"
            v-for="movement in [...(detail.movimientos || [])].reverse()"
            :key="movement.id"
            type="button"
            class="movement-row"
            @click="openMovement(movement)"
          >
            <span>
              <strong>{{ t('events.enrollChangeNumber', { number: movement.numero }) }}</strong>
              <small>
                {{ movementChangeCount(movement) }} {{ t('events.enrollRecordedChanges') }}
              </small>
            </span>
            <span>
              <strong>{{ money(movement.valor_diferencia) }}</strong>
              <small>{{ money(movement.total_nuevo) }} {{ t('events.revisionAccumulated') }}</small>
            </span>
            <i class="pi pi-chevron-right" />
          </button>
          <details
            v-if="!isMobile"
            v-for="movement in [...(detail.movimientos || [])].reverse()"
            :key="movement.id"
            class="movement-review"
          >
            <summary>
              <span>
                <strong>{{ t('events.enrollChangeNumber', { number: movement.numero }) }}</strong>
                <small>
                  {{ movementChangeCount(movement) }} {{ t('events.enrollRecordedChanges') }}
                </small>
              </span>
              <span>
                <strong>{{ money(movement.valor_diferencia) }}</strong>
                <small>{{ money(movement.total_nuevo) }} {{ t('events.revisionAccumulated') }}</small>
              </span>
            </summary>
            <div class="movement-review__body">
              <MovementReviewPanel
                :movement="movement"
                :movements="detail.movimientos ?? []"
                :saving="saving"
                @review="updateComprobante"
                @comment-added="onReceiptCommentAdded"
              />
            </div>
          </details>
        </section>

        <section v-else class="tab-panel decision-panel">
          <div class="decision-panel__intro">
            <span><i class="pi pi-file-edit" /></span>
            <div>
              <h3>{{ t('events.revisionDecisionTitle') }}</h3>
              <p>{{ t('events.revisionDecisionLead') }}</p>
            </div>
          </div>
          <div class="observation-field">
            <label for="observacion_revision">{{ t('events.revisionObservation') }}</label>
            <Textarea
              id="observacion_revision"
              v-model="revisionObservacion"
              rows="5"
              auto-resize
              :placeholder="t('events.revisionObservationPlaceholder')"
              class="revision-textarea"
            />
            <small>{{ t('events.revisionObservationHint') }}</small>
          </div>
          <div class="approval-date">
            <label for="fecha_aprobacion">{{ t('events.revisionApprovalDate') }}</label>
            <DatePicker
              input-id="fecha_aprobacion"
              v-model="fechaAprobacion"
              date-format="dd/mm/yy"
              show-time
              hour-format="12"
              show-icon
              append-to="body"
              :base-z-index="1400"
              :manual-input="false"
              fluid
              class="w-full"
              panel-class="approval-datepicker-panel"
              @show="approvalPickerOpen = true"
              @hide="approvalPickerOpen = false"
            />
            <small>{{ t('events.revisionApprovalDateHint') }}</small>
          </div>
          <div class="revision-actions">
            <Button type="button" severity="success" icon="pi pi-check" :label="t('events.revisionApprove')" :loading="saving" @click="requestApprove" />
            <Button type="button" severity="danger" outlined icon="pi pi-times" :label="t('events.revisionReject')" :loading="saving" @click="updateInscripcionEstado('no_aprobada')" />
            <Button
              v-if="detail.estado === 'aprobada'"
              type="button"
              outlined
              icon="pi pi-calendar"
              :label="t('events.revisionSaveApprovalDate')"
              :loading="saving"
              @click="updateInscripcionEstado('aprobada')"
            />
            <Select
              :model-value="detail.estado"
              :options="inscripcionEstadoOptions"
              option-label="label"
              option-value="value"
              append-to="body"
              :base-z-index="1400"
              class="revision-estado-select"
              @update:model-value="(v) => requestEstadoChange(v as EventoInscripcionEstado)"
            />
          </div>
        </section>
        </div>
      </main>

      <div v-else-if="!loading" class="revision-empty-detail pj-muted">
        {{ t('events.revisionSelectOne') }}
      </div>
    </div>

    <AppStackDrawer
      v-model:visible="movementDrawerVisible"
      :level="2"
      :title="selectedMovement ? t('events.enrollChangeNumber', { number: selectedMovement.numero }) : t('events.revisionMovementTitle')"
    >
      <MovementReviewPanel
        v-if="selectedMovement"
        :movement="selectedMovement"
        :movements="detail?.movimientos ?? []"
        :saving="saving"
        @review="updateComprobante"
        @comment-added="onReceiptCommentAdded"
      />
    </AppStackDrawer>

    <Dialog
      v-model:visible="confirmApproveVisible"
      modal
      append-to="body"
      :base-z-index="1500"
      class="revision-confirm-dialog"
      :header="t('events.revisionApproveConfirmTitle')"
      :style="{ width: 'min(28rem, 94vw)' }"
    >
      <p class="confirm-send__text">{{ t('events.revisionApproveConfirm') }}</p>
      <div class="confirm-send__destinos">
        <p class="confirm-send__destinos-label">{{ t('events.judgeNotifyRecipients') }}</p>
        <ul v-if="approvalRecipients.length" class="confirm-send__destinos-list">
          <li v-for="dest in approvalRecipients" :key="dest.email">
            <strong>{{ dest.name || dest.email }}</strong>
            <span>{{ dest.email }}</span>
          </li>
        </ul>
        <p v-else class="confirm-send__destinos-empty">
          {{ t('events.enrollNotifyNoRecipients') }}
        </p>
      </div>
      <template #footer>
        <Button
          :label="t('common.cancel')"
          text
          :disabled="saving"
          @click="confirmApproveVisible = false"
        />
        <Button
          :label="t('events.revisionApproveConfirmAccept')"
          :loading="saving"
          @click="confirmApproveAndNotify"
        />
      </template>
    </Dialog>
  </section>
</template>

<style scoped>
.revision-page {
  --revision-sheet-gap: calc(4.75rem + env(safe-area-inset-top, 0px));
}

.confirm-send__text {
  margin: 0;
  color: #071e48;
  line-height: 1.45;
}

.confirm-send__destinos {
  margin: 0.85rem 0 0;
  display: grid;
  gap: 0.4rem;
}

.confirm-send__destinos-label {
  margin: 0;
  font-size: 0.82rem;
  font-weight: 700;
  color: #071e48;
}

.confirm-send__destinos-empty {
  margin: 0;
  font-size: 0.82rem;
  color: #5b6b82;
}

.confirm-send__destinos-list {
  margin: 0;
  padding: 0;
  list-style: none;
  display: grid;
  gap: 0.4rem;
}

.confirm-send__destinos-list li {
  display: grid;
  gap: 0.1rem;
  padding: 0.45rem 0.6rem;
  border-radius: 10px;
  border: 1px solid #e2e8f0;
  background: #fff;
}

.confirm-send__destinos-list strong {
  color: #071e48;
  font-size: 0.84rem;
}

.confirm-send__destinos-list span {
  color: #5b6b82;
  font-size: 0.78rem;
  word-break: break-all;
}

:global(html.dark) .confirm-send__text {
  color: var(--pj-text);
}

.revision-page .pj-page__header > div {
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
}

.revision-event {
  display: flex;
  align-items: flex-end;
  min-height: 7.4rem;
  margin-bottom: 1rem;
  padding: 0.9rem 1rem;
  border-radius: 16px;
  overflow: hidden;
  background: #071e48;
  color: #fff;
}

.revision-event.has-cover {
  color: var(--hero-text, #fff);
  background-image:
    var(--hero-overlay, linear-gradient(180deg, rgba(7, 18, 42, 0.22) 0%, rgba(7, 18, 42, 0.78) 100%)),
    var(--hero-image);
  background-size: cover;
  background-position: center;
}

.revision-event.has-cover.has-logo {
  overflow: visible;
  margin-bottom: 2.15rem;
  align-items: flex-end;
}

.revision-event__identity {
  display: flex;
  align-items: flex-end;
  gap: 0.75rem;
  min-width: 0;
}

.revision-event__identity h2 {
  margin: 0;
  color: inherit;
  font-size: 1.15rem;
  line-height: 1.2;
}

.revision-event__identity small {
  display: block;
  margin-bottom: 0.15rem;
  color: var(--hero-muted, rgba(255, 255, 255, 0.82));
  font-size: 0.72rem;
}

.revision-event__logo,
.revision-event__mark {
  width: 4.1rem;
  height: 4.1rem;
  flex: 0 0 auto;
  border-radius: 0.85rem;
  border: 3px solid #fff;
  background: #fff;
  object-fit: cover;
  box-shadow: 0 8px 18px rgba(15, 23, 42, 0.28);
}

.revision-event.has-cover.has-logo .revision-event__logo {
  margin-bottom: -1.85rem;
}

.revision-event__mark {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  color: #071e48;
  font-weight: 700;
}

.revision-layout {
  display: grid;
  grid-template-columns: minmax(17rem, 20rem) minmax(0, 1fr);
  gap: 1rem;
  align-items: start;
}

.revision-list,
.revision-detail {
  background: var(--pj-bg-elevated);
  border: 1px solid color-mix(in srgb, var(--pj-border) 70%, transparent);
  border-radius: 14px;
  padding: 0.85rem 1rem;
}

.revision-list h2,
.revision-detail h2,
.revision-section h3 {
  margin: 0 0 0.65rem;
}

.revision-list {
  position: sticky;
  top: 1rem;
  max-height: calc(100vh - 2rem);
  overflow-y: auto;
}

.revision-list__head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 0.65rem;
}

.revision-list__head h2 {
  margin: 0;
  color: #071e48;
}

.revision-list .filter-tabs {
  flex-wrap: nowrap;
  margin-bottom: 0.35rem;
}

.revision-list .filter-tabs > button {
  flex: 1 1 0;
  min-width: 0;
  padding: 0.48rem 0.35rem;
  font-size: 0.74rem;
  white-space: nowrap;
}

.revision-list__head span {
  display: grid;
  place-items: center;
  min-width: 1.75rem;
  height: 1.75rem;
  border-radius: 999px;
  background: color-mix(in srgb, var(--pj-navy) 8%, transparent);
  font-size: 0.78rem;
  font-weight: 700;
}

.club-search {
  margin-bottom: 0.7rem;
}

.revision-list__empty {
  padding: 1rem 0.35rem;
  text-align: center;
  font-size: 0.82rem;
}

.revision-list__item {
  width: 100%;
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  align-items: center;
  gap: 0.65rem;
  text-align: left;
  border: 1px solid color-mix(in srgb, var(--pj-border) 70%, transparent);
  border-radius: 10px;
  padding: 0.65rem 0.75rem;
  margin-bottom: 0.45rem;
  background: #fff;
  cursor: pointer;
  font: inherit;
}

.revision-list__content {
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 0.15rem;
}

.revision-list__content > strong,
.revision-list__content > small {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.revision-list__content > strong {
  color: #071e48;
}

.revision-list__content > small {
  color: #5b6b82;
  font-size: 0.75rem;
  white-space: normal;
}

.revision-list__meta {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 0.5rem;
  margin-top: 0.2rem;
  font-size: 0.75rem;
}

.revision-list__item.is-active {
  border-color: color-mix(in srgb, #0f766e 45%, transparent);
  background: color-mix(in srgb, #0f766e 8%, #fff);
}

.club-logo {
  width: 4rem;
  height: 4rem;
  flex: 0 0 auto;
  display: grid;
  place-items: center;
  overflow: hidden;
  border: 1px solid color-mix(in srgb, var(--pj-border) 70%, transparent);
  border-radius: 12px;
  background: color-mix(in srgb, var(--pj-navy) 7%, #fff);
  color: var(--pj-navy);
  font-weight: 800;
}

.club-logo img {
  width: 100%;
  height: 100%;
  min-width: 0;
  min-height: 0;
  object-fit: cover;
  display: block;
}

.club-logo--small {
  width: 2.75rem;
  height: 2.75rem;
  border-radius: 9px;
  font-size: 0.78rem;
}

.revision-detail__head {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  gap: 0.75rem;
  margin-bottom: 1rem;
}

.club-identity,
.club-identity > div {
  display: flex;
  align-items: center;
  gap: 0.85rem;
}

.club-identity > div {
  align-items: flex-start;
  flex-direction: column;
  gap: 0.15rem;
}

.club-identity h2 {
  margin: 0;
}

.club-identity small {
  color: var(--pj-text-muted);
}

.summary-strip {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(8rem, 1fr));
  gap: 0.6rem;
  margin-bottom: 1rem;
}

.summary-strip > div {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  gap: 0.1rem 0.5rem;
  padding: 0.65rem 0.75rem;
  border: 1px solid color-mix(in srgb, var(--pj-border) 60%, transparent);
  border-radius: 10px;
  background: color-mix(in srgb, var(--pj-navy) 2%, #fff);
}

.summary-strip i {
  grid-row: 1 / 3;
  align-self: center;
  color: #0f766e;
}

.summary-strip span {
  color: var(--pj-text-muted);
  font-size: 0.7rem;
}

.summary-strip strong {
  font-size: 0.9rem;
}

.summary-strip .has-balance {
  border-color: color-mix(in srgb, #dc2626 35%, transparent);
  background: color-mix(in srgb, #dc2626 5%, #fff);
}

.summary-strip .has-balance i,
.summary-strip .has-balance strong {
  color: #b91c1c;
}

.revision-section {
  margin-bottom: 1rem;
  padding-top: 0.75rem;
  border-top: 1px solid color-mix(in srgb, var(--pj-border) 65%, transparent);
}

.review-tabs {
  flex-wrap: nowrap;
  justify-content: safe center;
  overflow-x: auto;
  -webkit-overflow-scrolling: touch;
  scrollbar-width: thin;
}

.review-tabs > button {
  flex: 0 0 auto;
  white-space: nowrap;
}

.tab-panel {
  padding-top: 1rem;
}

.participants-table-wrap {
  overflow-x: auto;
  border: 1px solid color-mix(in srgb, var(--pj-border) 65%, transparent);
  border-radius: 10px;
}

.participants-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.84rem;
}

.participants-table th {
  padding: 0.65rem 0.75rem;
  background: color-mix(in srgb, var(--pj-navy) 5%, #fff);
  color: var(--pj-text-muted);
  text-align: left;
  font-size: 0.7rem;
  letter-spacing: 0.035em;
  text-transform: uppercase;
}

.participants-table td {
  min-width: 7rem;
  padding: 0.65rem 0.75rem;
  border-top: 1px solid color-mix(in srgb, var(--pj-border) 55%, transparent);
  vertical-align: top;
}

.participants-table td:first-child {
  min-width: 12rem;
}

.participants-table td:first-child strong,
.participants-table td:first-child small {
  display: block;
}

.participants-table td strong,
.participants-table td small {
  display: block;
}

.participants-table td:first-child small {
  margin-top: 0.15rem;
  color: var(--pj-text-muted);
}

.board-role {
  display: block;
  margin-top: 0.15rem;
  color: #0f766e;
  font-weight: 700;
}

.participant-total {
  color: #0f766e;
  font-weight: 750;
}

.participants-table tfoot td {
  background: #eef3f9;
  color: #5b6b82;
  font-weight: 700;
}

.participants-table tfoot .participant-total {
  color: #0b2f6b;
  font-size: 0.95rem;
  white-space: nowrap;
}

.participant-extras__toggle {
  display: inline-flex;
  align-items: center;
  gap: 0.35rem;
  padding: 0.28rem 0.55rem;
  border: 0;
  border-radius: 6px;
  background: color-mix(in srgb, #2563eb 8%, transparent);
  color: #1d4ed8;
  cursor: pointer;
  font-size: 0.75rem;
  font-weight: 700;
  list-style: none;
}

.participant-extras__toggle i {
  font-size: 0.65rem;
  transition: transform 0.2s ease;
}

.participant-extras__toggle i.is-expanded {
  transform: rotate(180deg);
}

.participant-extras-row td {
  padding: 0 !important;
  background: color-mix(in srgb, var(--pj-navy) 2%, #fff);
}

.participant-extras__content {
  display: grid;
  width: 100%;
  box-sizing: border-box;
  grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr));
  gap: 0.65rem 1.25rem;
  padding: 0.85rem 1rem;
}

.participant-extras__content > div {
  display: flex;
  min-width: 0;
  justify-content: space-between;
  gap: 0.75rem;
}

.participant-extras__content span {
  color: var(--pj-text-muted);
}

.participant-extra-service {
  padding-top: 0.35rem;
  border-top: 1px dashed color-mix(in srgb, var(--pj-border) 65%, transparent);
}

.personas-list {
  margin: 0;
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.persona-review {
  display: grid;
  grid-template-columns: minmax(11rem, 1.5fr) repeat(4, minmax(5rem, 0.7fr));
  gap: 0.65rem;
  align-items: center;
  padding: 0.55rem 0.65rem;
  border: 1px solid color-mix(in srgb, var(--pj-border) 60%, transparent);
  border-radius: 9px;
}

.persona-review > div {
  display: flex;
  flex-direction: column;
}

.persona-review__services {
  grid-column: 1 / -1;
  margin: -0.15rem 0 0;
  padding: 0.4rem 0 0 1.1rem;
  border-top: 1px dashed color-mix(in srgb, var(--pj-border) 60%, transparent);
  color: var(--pj-text-muted);
  font-size: 0.8rem;
}

.persona-review__total strong {
  color: #0f766e;
}

.movement-row {
  width: 100%;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
  margin-bottom: 0.5rem;
  padding: 0.75rem 0.8rem;
  border: 1px solid color-mix(in srgb, var(--pj-border) 65%, transparent);
  border-radius: 8px;
  background: #fff;
  color: inherit;
  text-align: left;
  cursor: pointer;
}

.movement-row > span {
  display: flex;
  flex-direction: column;
  gap: 0.15rem;
  min-width: 0;
}

.movement-row > span:nth-child(2) {
  align-items: flex-end;
}

.movement-row small {
  color: var(--pj-text-muted);
  font-size: 0.72rem;
}

.movement-row i {
  color: var(--pj-text-muted);
}

.movement-review {
  margin-bottom: 0.5rem;
  border: 1px solid color-mix(in srgb, var(--pj-border) 65%, transparent);
  border-radius: 8px;
}

.movement-review summary {
  display: flex;
  justify-content: space-between;
  gap: 0.75rem;
  padding: 0.7rem;
  cursor: pointer;
}

.movement-review summary > span {
  display: flex;
  flex-direction: column;
  gap: 0.15rem;
}

.movement-review summary > span:last-child {
  align-items: flex-end;
}

.movement-review summary small {
  color: var(--pj-text-muted);
  font-size: 0.72rem;
}

.movement-review__body {
  padding: 0.75rem;
  border-top: 1px solid color-mix(in srgb, var(--pj-border) 55%, transparent);
}

.movement-values {
  display: grid;
  grid-template-columns: repeat(3, minmax(8rem, 1fr));
  gap: 0.5rem;
}

.movement-values span {
  display: flex;
  flex-direction: column;
  gap: 0.15rem;
  padding: 0.55rem;
  border-radius: 7px;
  background: color-mix(in srgb, var(--pj-navy) 4%, #fff);
  color: var(--pj-text-muted);
  font-size: 0.72rem;
}

.movement-values strong {
  color: var(--pj-text);
  font-size: 0.85rem;
}

.movement-changes {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0.35rem;
  margin: 0.75rem 0;
  padding: 0;
  list-style: none;
}

.movement-changes li {
  display: flex;
  gap: 0.4rem;
  padding: 0.4rem 0.55rem;
  border-radius: 6px;
  background: color-mix(in srgb, #0f766e 5%, transparent);
  font-size: 0.78rem;
}

.movement-changes i {
  margin-top: 0.1rem;
  color: #0f766e;
}

.movement-receipts {
  padding-top: 0.65rem;
  border-top: 1px dashed color-mix(in srgb, var(--pj-border) 70%, transparent);
}

.movement-receipts h4 {
  display: flex;
  align-items: center;
  gap: 0.4rem;
  margin: 0 0 0.55rem;
  font-size: 0.85rem;
}

.comprobante-review {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  gap: 0.65rem;
  padding: 0.55rem 0.65rem;
  margin-bottom: 0.4rem;
  border: 1px solid color-mix(in srgb, var(--pj-border) 55%, transparent);
  border-radius: 9px;
}

.comprobante-review__info {
  display: flex;
  align-items: center;
  gap: 0.6rem;
  min-width: 0;
}

.comprobante-review__info > span:not(.status-pill):not(.movement-chip) {
  min-width: 0;
  display: flex;
  flex-direction: column;
}

.comprobante-review__info small {
  max-width: 14rem;
  overflow: hidden;
  color: var(--pj-text-muted);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.comprobante-review__icon {
  display: grid;
  place-items: center;
  width: 2rem;
  height: 2rem;
  border-radius: 7px;
  background: var(--pj-primary-soft);
  color: var(--pj-primary);
}

.movement-chip {
  padding: 0.15rem 0.4rem;
  border-radius: 5px;
  background: color-mix(in srgb, var(--pj-navy) 7%, transparent);
  font-size: 0.7rem;
  font-weight: 600;
}

.comprobante-review__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.35rem;
  align-items: center;
}

.comprobante-review__comments {
  flex: 0 0 100%;
}

.approval-date {
  display: flex;
  flex-direction: column;
  gap: 0.35rem;
  max-width: 22rem;
  margin-top: 0.85rem;
}

.approval-date label {
  color: #071e48;
  font-size: 0.82rem;
  font-weight: 700;
}

.approval-date small {
  color: #5b6b82;
}

.approval-date :deep(.p-datepicker) {
  width: 100%;
  position: relative;
  z-index: 2;
}

.approval-date :deep(.p-datepicker-input) {
  color: #071e48 !important;
  background: #fff;
}

.approval-date :deep(.p-datepicker-input::placeholder) {
  color: var(--p-form-field-placeholder-color, #5b6b82);
}

.approval-date :deep(.p-datepicker-dropdown) {
  color: #071e48;
}

.revision-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
  align-items: center;
  margin-top: 0.75rem;
}

.decision-panel {
  max-width: 52rem;
}

.decision-panel__intro {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  margin-bottom: 1rem;
  padding: 0.8rem;
  border-radius: 10px;
  background: linear-gradient(135deg, color-mix(in srgb, #0f766e 8%, #fff), #fff);
}

.decision-panel__intro > span {
  display: grid;
  place-items: center;
  width: 2.6rem;
  height: 2.6rem;
  flex: 0 0 auto;
  border-radius: 9px;
  background: #0f766e;
  color: #fff;
}

.decision-panel__intro h3,
.decision-panel__intro p {
  margin: 0;
}

.decision-panel__intro p {
  margin-top: 0.2rem;
  color: var(--pj-text-muted);
  font-size: 0.82rem;
}

.observation-field {
  display: flex;
  flex-direction: column;
  gap: 0.4rem;
}

.observation-field label {
  font-size: 0.85rem;
  font-weight: 750;
}

.revision-textarea {
  width: 100%;
  min-height: 8rem;
  padding: 0.85rem 0.95rem;
  border: 1px solid color-mix(in srgb, var(--pj-border) 85%, transparent);
  border-radius: 10px;
  background: color-mix(in srgb, var(--pj-navy) 1.5%, #fff);
  line-height: 1.5;
  resize: vertical;
  transition: border-color 0.2s ease, box-shadow 0.2s ease;
}

.revision-textarea:focus {
  border-color: #0f766e;
  box-shadow: 0 0 0 3px color-mix(in srgb, #0f766e 14%, transparent);
}

.observation-field small {
  color: var(--pj-text-muted);
  font-size: 0.75rem;
}

.revision-estado-select {
  min-width: 12rem;
}

.status-pill {
  display: inline-flex;
  align-items: center;
  padding: 0.15rem 0.5rem;
  border-radius: 999px;
  font-size: 0.72rem;
  font-weight: 700;
  background: color-mix(in srgb, #2563eb 12%, transparent);
  color: #1d4ed8;
}

.status-pill--muted {
  background: color-mix(in srgb, var(--pj-navy) 8%, transparent);
  color: var(--pj-navy);
}

.status-pill--aprobada {
  background: color-mix(in srgb, #16a34a 12%, transparent);
  color: #15803d;
}

.status-pill--no_aprobada {
  background: color-mix(in srgb, #dc2626 12%, transparent);
  color: #b91c1c;
}

.status-pill--en_revision {
  background: color-mix(in srgb, #d97706 12%, transparent);
  color: #b45309;
}

.revision-empty-detail {
  padding: 2rem 1rem;
  text-align: center;
}

@media (max-width: 900px) {
  .revision-layout {
    display: block;
  }

  .revision-list {
    position: static;
    max-height: none;
  }

  .revision-empty-detail {
    display: none;
  }

  .revision-sheet-backdrop {
    position: fixed;
    inset: 0;
    z-index: 1080;
    background: rgb(15 23 42 / 0.38);
  }

  .revision-detail.is-sheet {
    position: fixed;
    left: 0;
    right: 0;
    bottom: 0;
    z-index: 1081;
    display: flex;
    flex-direction: column;
    width: 100%;
    height: calc(100dvh - var(--revision-sheet-gap));
    max-height: calc(100dvh - var(--revision-sheet-gap));
    margin: 0;
    padding: 0.55rem 1.05rem calc(1rem + env(safe-area-inset-bottom, 0px));
    overflow: hidden;
    border-radius: 18px 18px 0 0;
    box-shadow: 0 -10px 32px rgb(15 23 42 / 0.22);
    transform: translateY(110%);
    transition: transform 0.28s ease;
    pointer-events: none;
  }

  .revision-detail.is-sheet-open {
    transform: translateY(0);
    pointer-events: auto;
  }

  .revision-detail.is-sheet .revision-detail__head {
    flex-shrink: 0;
    padding-right: 2.6rem;
    background: var(--pj-bg-elevated);
    z-index: 3;
  }

  .revision-detail.is-sheet .revision-sheet__body {
    flex: 1 1 auto;
    min-height: 0;
    overflow-y: auto;
    -webkit-overflow-scrolling: touch;
  }

  .revision-detail.is-sheet.is-datepicker-open .revision-sheet__body {
    overflow: hidden;
  }

  .revision-sheet__handle {
    width: 2.6rem;
    height: 0.28rem;
    margin: 0.15rem auto 0.45rem;
    border-radius: 999px;
    background: color-mix(in srgb, var(--pj-border, #cbd5e1) 80%, #94a3b8);
    flex-shrink: 0;
  }

  .revision-sheet__close {
    position: absolute;
    top: 0.72rem;
    right: 0.7rem;
    z-index: 20;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 2.15rem;
    height: 2.15rem;
    margin: 0;
    padding: 0;
    border: 1px solid #cbd5e1;
    border-radius: 999px;
    background: #f8fafc;
    color: #071e48;
    cursor: pointer;
    flex-shrink: 0;
  }

  .revision-sheet__close i {
    font-size: 0.95rem;
    color: #071e48;
  }

  .summary-strip {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 0.5rem;
  }

  .summary-strip > div {
    min-width: 0;
    padding: 0.55rem 0.6rem;
  }

  .summary-strip span {
    line-height: 1.2;
  }

  .summary-strip strong {
    font-size: 0.82rem;
    overflow-wrap: anywhere;
  }

  .revision-detail.is-sheet .review-tabs {
    flex-wrap: nowrap;
    justify-content: safe center;
    gap: 0.1rem;
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
    scrollbar-width: thin;
  }

  .revision-detail.is-sheet .review-tabs > button {
    flex: 1 1 auto;
    min-width: max-content;
    padding: 0.48rem 0.55rem;
    font-size: 0.78rem;
    white-space: nowrap;
  }

  .persona-review {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .persona-review__name {
    grid-column: 1 / -1;
  }

  .movement-values,
  .movement-changes {
    grid-template-columns: 1fr;
  }
}

@media (max-width: 540px) {
  .comprobante-review__info {
    flex-wrap: wrap;
  }
}
</style>

<style>
.revision-confirm-dialog.p-dialog,
.revision-confirm-dialog .p-dialog-header,
.revision-confirm-dialog .p-dialog-content,
.revision-confirm-dialog .p-dialog-footer {
  background: #ffffff;
  color: #071e48;
  border-color: #d5deeb;
}

.revision-confirm-dialog .p-dialog-title,
.revision-confirm-dialog .p-dialog-header-icon {
  color: #071e48;
}

.approval-datepicker-panel {
  z-index: 1400;
}

@media (max-width: 900px) {
  .approval-datepicker-panel.p-datepicker-panel {
    position: fixed !important;
    top: auto !important;
    right: 0 !important;
    bottom: 0 !important;
    left: 0 !important;
    width: 100% !important;
    min-width: 0 !important;
    max-width: 100% !important;
    max-height: min(72dvh, 34rem);
    overflow: auto;
    margin: 0;
    border-radius: 16px 16px 0 0;
    box-shadow: 0 -12px 32px rgb(15 23 42 / 0.28);
  }
}
</style>
