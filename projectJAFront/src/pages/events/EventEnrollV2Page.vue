<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useMediaQuery } from '@vueuse/core'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { useToast } from 'primevue/usetoast'
import AutoComplete from 'primevue/autocomplete'
import Button from 'primevue/button'
import Checkbox from 'primevue/checkbox'
import Dialog from 'primevue/dialog'
import InputNumber from 'primevue/inputnumber'
import InputText from 'primevue/inputtext'
import Message from 'primevue/message'
import Select from 'primevue/select'
import Tab from 'primevue/tab'
import TabList from 'primevue/tablist'
import TabPanel from 'primevue/tabpanel'
import TabPanels from 'primevue/tabpanels'
import Tabs from 'primevue/tabs'
import PageLoader from '@/components/PageLoader.vue'
import ParticipateReadyOverlay from '@/components/events/ParticipateReadyOverlay.vue'
import EventTutorialGuide from '@/components/events/EventTutorialGuide.vue'
import AppStackDrawer from '@/components/drawers/AppStackDrawer.vue'
import MediaDocumentsUpload from '@/components/media/MediaDocumentsUpload.vue'
import ComprobanteComments from '@/components/events/ComprobanteComments.vue'
import BankAccountLogos from '@/components/settings/BankAccountLogos.vue'
import {
  documentKindFromName,
  formatFileSize,
  type MediaDocumentItem,
} from '@/modules/media/types'
import { usePageChrome } from '@/composables/usePageChrome'
import { eventListLocation } from '@/modules/events/eventListRoute'
import { buildMovementResumen } from '@/modules/events/movementResumen'
import { eventsService } from '@/services/eventsService'
import { personasService } from '@/services/clubsService'
import { getApiErrorMessage, resolveFileUrl } from '@/services/api'
import { activityMailNoticeText } from '@/modules/events/activityMailNotice'
import { useAuthStore } from '@/stores/auth'
import { useEventTutorial } from '@/composables/useEventTutorial'
import { useEventIntroBrand } from '@/composables/useEventIntroBrand'
import type {
  EventoDescuentoDirectiva,
  EventoAcompanantePersona,
  EventoInscripcion,
  EventoInscripcionEnrollPayload,
  EventoInscripcionComprobante,
  EventoInscripcionComprobanteComentario,
  EventoInscripcionMovimiento,
  EventoInscripcionMovimientoParticipante,
  EventoInscripcionMovimientoResumen,
  EventoProductoServicioOferta,
  OfficialRosterImportResult,
  RosterCobertura,
  RosterCoberturaMiembro,
} from '@/modules/events/types'

type Step = 'participantes' | 'resumen' | 'pago'
type ParticipantType =
  | 'miembro'
  | 'directiva'
  | 'acompanante'
  | 'acompanante_menor'
  | 'visitante_pasadia'
type BoardRole = 'director' | 'subdirector' | 'secretario' | 'tesorero'

interface ParticipantDraft {
  ref: string
  personaId: number | null
  tipo: ParticipantType
  cargoDirectiva: BoardRole | null
  nombre: string
  identificacion: string
  fechaNacimiento: string | null
  parentesco: string
  descuentoCodigo: string | null
  seleccionado: boolean
  cubierta: boolean
  coberturaEstado?: string
  /** null: el evento decide. true: marcado para cobrarlo. false: no se cobra. */
  pagarSeguro?: boolean | null
  retainedInsuranceValue: number
}

interface ServiceDraft {
  enabled: boolean
  cantidad: number
}

interface SummaryServiceChange {
  key: string
  name: string
  quantityDelta: number
  valueDelta: number
  quantityLabel: string
}

interface SummaryRow {
  ref: string
  name: string
  type: ParticipantType
  registration: number
  insurance: number
  services: number
  total: number
  change: 'new' | 'modified' | 'removed' | 'current'
  serviceChanges: SummaryServiceChange[]
}

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const toast = useToast()
const auth = useAuthStore()
const {
  visible: enrollGuideVisible,
  maybeShow: offerEnrollTutorial,
  close: closeEnrollTutorial,
  open: openEnrollTutorial,
} = useEventTutorial('enroll')
const isMobile = useMediaQuery('(max-width: 900px)')

const loading = ref(true)
const showEnrollIntro = ref(route.query.intro === '1')
const saving = ref(false)
const savingDraft = ref(false)
const uploading = ref(false)
const editingReceiptId = ref<number | null>(null)
const currentStep = ref<Step>('participantes')
const paymentTab = ref<'abono' | 'historial' | 'listado'>('abono')
const pendingEnrollment = ref(false)
const roster = ref<RosterCobertura | null>(null)
const offers = ref<EventoProductoServicioOferta[]>([])
const members = ref<ParticipantDraft[]>([])
const companions = ref<ParticipantDraft[]>([])
const serviceDrafts = reactive<Record<string, ServiceDraft>>({})
const inscripcion = ref<EventoInscripcion | null>(null)
const comprobantes = ref<EventoInscripcionComprobante[]>([])
const companionDialog = ref(false)
const companionDialogKind = ref<'acompanante' | 'pasadia'>('acompanante')
const companionMode = ref<'existing' | 'new'>('existing')
const selectedCompanionPersona = ref<EventoAcompanantePersona | null>(null)
const companionSearchShell = ref<HTMLElement | null>(null)
const companionCandidates = ref<EventoAcompanantePersona[]>([])
const searchingCompanions = ref(false)
const savingCompanion = ref(false)
const clubMemberSheet = ref(false)
const savingClubMember = ref(false)
const rosterFileInput = ref<HTMLInputElement | null>(null)
const rosterImportDialog = ref(false)
const rosterImportResult = ref<OfficialRosterImportResult | null>(null)
const rosterTemplateError = ref<string | null>(null)
const rosterDropActive = ref(false)
const downloadingRoster = ref(false)
const importingRoster = ref(false)
const confirmSendVisible = ref(false)
const loadingNoticeRecipients = ref(false)
const noticeRecipients = ref<Array<{ rol: string; email: string; name: string }>>([])

const clubMemberForm = reactive({
  tipoIdentificacion: 'CC',
  identificacion: '',
  nombre1: '',
  nombre2: '',
  apellido1: '',
  apellido2: '',
  fechaNacimiento: null as string | null,
  sexo: null as string | null,
  telefono: '',
  correo: '',
  direccion: '',
})

const companionForm = reactive({
  tipoIdentificacion: 'CC',
  identificacion: '',
  nombre1: '',
  nombre2: '',
  apellido1: '',
  apellido2: '',
  fechaNacimiento: null as string | null,
  sexo: null as string | null,
  telefono: '',
  correo: '',
  parentesco: '',
  menor: false,
  pasadia: false,
})

const comprobanteForm = reactive({
  valor: null as number | null,
  archivo: null as File | null,
  cuenta_bancaria_id: null as number | null,
})

const eventId = computed(() => Number(route.params.id))
const {
  name: introEventName,
  logoUrl: introLogoUrl,
  prepared: introBrandPrepared,
  applyLive: applyIntroBrand,
  markSourceSettled: markIntroSourceSettled,
} = useEventIntroBrand(eventId)
const clubOrganizacionId = computed(() => auth.contexto?.organizacion_id ?? null)
const clubId = computed(() => auth.contexto?.club_id ?? null)
const clubOrgName = computed(() => auth.contexto?.organizacion_nombre ?? '')
const clubLogoUrl = computed(() => resolveFileUrl(auth.contexto?.club_logo_url))
const bankAccounts = computed(() => {
  const fromList = roster.value?.evento.cuentas_bancarias ?? []
  if (fromList.length) return fromList
  return roster.value?.evento.cuenta_bancaria ? [roster.value.evento.cuenta_bancaria] : []
})

watch(
  bankAccounts,
  (accounts) => {
    if (!accounts.length) {
      comprobanteForm.cuenta_bancaria_id = null
      return
    }
    if (accounts.length === 1) {
      comprobanteForm.cuenta_bancaria_id = accounts[0].id
      return
    }
    if (
      comprobanteForm.cuenta_bancaria_id &&
      accounts.some((account) => account.id === comprobanteForm.cuenta_bancaria_id)
    ) {
      return
    }
    comprobanteForm.cuenta_bancaria_id = null
  },
  { immediate: true },
)

function needsPaymentAccount(): boolean {
  return bankAccounts.value.length > 0
}

const receiptAccept = 'image/jpeg,image/png,image/webp,application/pdf,.jpg,.jpeg,.png,.webp,.pdf'
const receiptMaxBytes = 10 * 1024 * 1024
const receiptDocumentItems = computed<MediaDocumentItem[]>(() => {
  const file = comprobanteForm.archivo
  if (!file) return []
  return [{
    id: 'pending-receipt',
    name: file.name,
    sizeLabel: formatFileSize(file.size),
    kind: documentKindFromName(file.name),
  }]
})
const isEnrollmentModification = computed(() =>
  Boolean(inscripcion.value?.id && inscripcion.value.estado !== 'borrador'),
)
const pendingMovementNotice = computed(() => {
  const current = inscripcion.value
  if (!current?.id) return null
  if (current.estado !== 'pendiente_revision' && current.estado !== 'en_revision') return null
  const count = current.movimientos?.length ?? 0
  return t('events.enrollPendingMovement', {
    total: money(current.total_declarado),
    count,
  })
})
const activeOffers = computed(() => offers.value.filter((offer) => offer.activo && offer.id))
const tableOffers = computed(() =>
  activeOffers.value.filter((offer) => offer.producto?.tipo !== 'PASADIA'),
)
const dayPassOffers = computed(() =>
  activeOffers.value.filter((offer) => offer.producto?.tipo === 'PASADIA'),
)
const companionGuests = computed(() =>
  companions.value.filter((companion) => companion.tipo !== 'visitante_pasadia'),
)
const dayPassVisitors = computed(() =>
  companions.value.filter((companion) => companion.tipo === 'visitante_pasadia'),
)
const selectedParticipants = computed(() => [
  ...members.value.filter((member) => member.seleccionado),
  ...companions.value,
])

const descuentos = computed<EventoDescuentoDirectiva[]>(
  () => roster.value?.evento.descuentos_directiva ?? [],
)

const descuentoOptions = computed(() => [
  { label: t('events.enrollNoDiscount'), value: null },
  ...descuentos.value.map((item) => ({
    label: `${item.nombre} (${Number(item.porcentaje)}%)`,
    value: item.codigo,
  })),
])

const boardRoleOptions = computed(() => [
  { label: t('events.enrollTypeMember'), value: null as BoardRole | null },
  { label: t('events.enrollBoardDirector'), value: 'director' as BoardRole | null },
  { label: t('events.enrollBoardDeputyDirector'), value: 'subdirector' as BoardRole | null },
  { label: t('events.enrollBoardSecretary'), value: 'secretario' as BoardRole | null },
  { label: t('events.enrollBoardTreasurer'), value: 'tesorero' as BoardRole | null },
])

function boardRoleLabel(role: BoardRole | null): string {
  return boardRoleOptions.value.find((option) => option.value === role)?.label ?? t('events.enrollTypeMember')
}

function memberInitials(name: string): string {
  const parts = name.trim().split(/\s+/).filter(Boolean)
  return ((parts[0]?.[0] ?? '') + (parts[1]?.[0] ?? '')).toUpperCase() || '?'
}

const identificationTypeOptions = ['CC', 'TI', 'CE', 'PASAPORTE', 'RC']
const sexOptions = computed(() => [
  { label: t('events.enrollCompanionMale'), value: 'M' },
  { label: t('events.enrollCompanionFemale'), value: 'F' },
])

const steps = computed(() => [
  { key: 'participantes' as Step, label: t('events.enrollStepParticipants') },
  { key: 'resumen' as Step, label: t('events.enrollStepSummary') },
  { key: 'pago' as Step, label: t('events.enrollStepPayment') },
])

const stepIndex = computed(() => steps.value.findIndex((step) => step.key === currentStep.value))

function serviceKey(participantRef: string, offerId: number): string {
  return `${participantRef}:${offerId}`
}

function serviceDraft(participantRef: string, offerId: number): ServiceDraft {
  const key = serviceKey(participantRef, offerId)
  if (!serviceDrafts[key]) {
    serviceDrafts[key] = { enabled: false, cantidad: 1 }
  }
  return serviceDrafts[key]
}

function reservationQuantity(offerId: number, cantidad: number): number {
  const offer = offers.value.find((item) => item.id === offerId)
  if (offer?.producto?.tipo === 'PASADIA') return 1
  return Math.max(1, cantidad)
}

function basePrice(participant: ParticipantDraft): number {
  const event = roster.value?.evento
  if (!event?.requiere_pago) return 0
  const late = event.inscripcion_fuera_tiempo
  const generalPrice = late ? (event.precio_fuera_tiempo ?? event.precio) : event.precio
  switch (participant.tipo) {
    case 'visitante_pasadia':
      return 0
    case 'directiva':
      return Number(
        (late ? event.precio_directiva_fuera_tiempo : null) ??
          event.precio_directiva ??
          generalPrice ??
          0,
      )
    case 'acompanante':
      return Number(
        (late ? event.precio_acompanante_fuera_tiempo : null) ??
          event.precio_acompanante ??
          generalPrice ??
          0,
      )
    case 'acompanante_menor':
      return Number(
        (late ? event.precio_acompanante_menor_fuera_tiempo : null) ??
          event.precio_acompanante_menor ??
          (late ? event.precio_acompanante_fuera_tiempo : null) ??
          event.precio_acompanante ??
          generalPrice ??
          0,
      )
    default:
      return Number(generalPrice ?? 0)
  }
}

function canSelectDiscount(participant: ParticipantDraft): boolean {
  return participant.tipo === 'miembro' || participant.tipo === 'directiva'
}

function discountPercentage(participant: ParticipantDraft): number {
  if (!canSelectDiscount(participant)) return 0
  const discount = descuentos.value.find((item) => item.codigo === participant.descuentoCodigo)
  return Math.max(0, Math.min(100, Number(discount?.porcentaje ?? 0)))
}

function enrollmentPrice(participant: ParticipantDraft): number {
  return basePrice(participant) * (1 - discountPercentage(participant) / 100)
}

function insurancePrice(participant: ParticipantDraft): number {
  if (participant.retainedInsuranceValue > 0) return participant.retainedInsuranceValue
  if (participant.pagarSeguro === false) return 0
  if (!roster.value?.evento.requiere_seguro || participant.cubierta) return 0
  return Number(roster.value.evento.seguro_valor ?? 0)
}

function insuranceStatus(participant: ParticipantDraft): {
  label: string
  className: string
} {
  if (!roster.value?.evento.requiere_seguro || participant.coberturaEstado === 'NO_REQUIERE') {
    return {
      label: t('events.enrollWizardInsuranceNotRequired'),
      className: 'not-required',
    }
  }
  if (participant.cubierta) {
    return { label: t('events.enrollWizardInsured'), className: 'insured' }
  }
  if (participant.pagarSeguro) {
    return { label: t('events.enrollWizardInsuranceMarked'), className: 'marked' }
  }
  return { label: t('events.enrollWizardUninsured'), className: 'uninsured' }
}

function canToggleInsurance(participant: ParticipantDraft): boolean {
  return Boolean(roster.value?.evento.requiere_seguro)
    && participant.coberturaEstado !== 'NO_REQUIERE'
    && !participant.cubierta
}

function insuranceChecked(participant: ParticipantDraft): boolean {
  return canToggleInsurance(participant) && participant.pagarSeguro === true
}

function setInsuranceChecked(participant: ParticipantDraft, checked: boolean): void {
  if (!checked && insuranceLocked(participant)) return
  participant.pagarSeguro = checked
  if (!checked) participant.retainedInsuranceValue = 0
  if (checked) participant.seleccionado = true
}

function participantTypeLabel(type: ParticipantType): string {
  const key = {
    miembro: 'enrollTypeMember',
    directiva: 'enrollTypeDirective',
    acompanante: 'enrollTypeCompanion',
    acompanante_menor: 'enrollTypeMinorCompanion',
    visitante_pasadia: 'enrollTypeDayVisitor',
  }[type]
  return t(`events.${key}`)
}

function onMemberRoleChange(participant: ParticipantDraft): void {
  if (participant.cargoDirectiva) {
    for (const other of members.value) {
      if (other.ref === participant.ref || other.cargoDirectiva !== participant.cargoDirectiva) continue
      other.cargoDirectiva = null
      other.tipo = 'miembro'
      other.descuentoCodigo = null
    }
  }
  participant.tipo = participant.cargoDirectiva ? 'directiva' : 'miembro'
  if (!participant.cargoDirectiva) {
    participant.descuentoCodigo = null
    return
  }

  const aliases: Record<BoardRole, string[]> = {
    director: ['director'],
    subdirector: ['subdirector'],
    secretario: ['secretario', 'secretaria'],
    tesorero: ['tesorero', 'economia', 'economa'],
  }
  participant.descuentoCodigo =
    aliases[participant.cargoDirectiva].find((code) =>
      descuentos.value.some((discount) => discount.codigo === code),
    ) ?? null
}

function canUseOffer(
  participant: ParticipantDraft,
  offer: EventoProductoServicioOferta,
): boolean {
  const isDayPass = offer.producto?.tipo === 'PASADIA'
  const isDayVisitor = participant.tipo === 'visitante_pasadia'
  return isDayPass ? isDayVisitor : !isDayVisitor
}

function serviceTotal(participant: ParticipantDraft, offer: EventoProductoServicioOferta): number {
  if (!offer.id) return 0
  const draft = serviceDraft(participant.ref, offer.id)
  if (!draft.enabled) return 0
  return Number(offer.precio) * Math.max(1, draft.cantidad)
}

function serviceQuantitySuffix(offer: EventoProductoServicioOferta): string {
  const tipo = offer.producto?.tipo
  return tipo === 'PASADIA' || tipo === 'CABANA' ? ` ${t('events.enrollDays')}` : ''
}

function participantTotal(participant: ParticipantDraft): number {
  return (
    enrollmentPrice(participant) +
    insurancePrice(participant) +
    activeOffers.value.reduce((sum, offer) => sum + serviceTotal(participant, offer), 0)
  )
}

const totals = computed(() => {
  const participantes = selectedParticipants.value
  const inscripciones = participantes.reduce((sum, participant) => sum + enrollmentPrice(participant), 0)
  const seguros = participantes.reduce((sum, participant) => sum + insurancePrice(participant), 0)
  const servicios = activeOffers.value.reduce(
    (sum, offer) =>
      sum + participantes.reduce((subtotal, participant) => subtotal + serviceTotal(participant, offer), 0),
    0,
  )
  return {
    inscripciones,
    seguros,
    servicios,
    total: inscripciones + seguros + servicios,
  }
})

const summaryRows = computed<SummaryRow[]>(() => {
  const movements = inscripcion.value?.movimientos ?? []
  const previousParticipants = movements.length
    ? movements[movements.length - 1].snapshot.participantes
    : []
  const previousByRef = new Map(previousParticipants.map((participant) => [participant.ref, participant]))
  const isModification = Boolean(inscripcion.value?.id && previousParticipants.length)
  const rows: SummaryRow[] = []

  for (const participant of selectedParticipants.value) {
    const previous = previousByRef.get(participant.ref)
    const registration = enrollmentPrice(participant)
    const insurance = insurancePrice(participant)
    const previousServices = new Map<number, { quantity: number; value: number }>()
    for (const service of previous?.servicios ?? []) {
      const id = Number(service.evento_producto_servicio_id)
      const accumulated = previousServices.get(id) ?? { quantity: 0, value: 0 }
      accumulated.quantity += Number(service.cantidad)
      accumulated.value += Number(service.valor_total)
      previousServices.set(id, accumulated)
    }

    const serviceChanges = activeOffers.value.flatMap((offer): SummaryServiceChange[] => {
      if (!offer.id || !canUseOffer(participant, offer)) return []
      const draft = serviceDraft(participant.ref, offer.id)
      const currentQuantity = draft.enabled ? Math.max(1, draft.cantidad) : 0
      const currentValue = draft.enabled ? serviceTotal(participant, offer) : 0
      const old = previousServices.get(offer.id) ?? { quantity: 0, value: 0 }
      previousServices.delete(offer.id)
      const quantityDelta = currentQuantity - old.quantity
      const valueDelta = currentValue - old.value
      if (isModification && quantityDelta === 0 && Math.abs(valueDelta) < 0.01) return []
      if (!isModification && currentQuantity === 0) return []
      return [{
        key: `${participant.ref}:${offer.id}`,
        name: offer.producto?.nombre || offer.producto?.tipo || t('events.servicesTitle'),
        quantityDelta,
        valueDelta,
        quantityLabel:
          offer.producto?.tipo === 'PASADIA' || offer.producto?.tipo === 'CABANA'
            ? t('events.enrollDays')
            : t('events.enrollUnits'),
      }]
    })

    for (const [offerId, old] of previousServices) {
      const previousService = previous?.servicios?.find(
        (service) => Number(service.evento_producto_servicio_id) === offerId,
      )
      serviceChanges.push({
        key: `${participant.ref}:${offerId}:removed`,
        name: previousService?.producto || t('events.servicesTitle'),
        quantityDelta: -old.quantity,
        valueDelta: -old.value,
        quantityLabel:
          previousService?.tipo === 'PASADIA' || previousService?.tipo === 'CABANA'
            ? t('events.enrollDays')
            : t('events.enrollUnits'),
      })
    }

    const registrationDelta = isModification
      ? registration - Number(previous?.valor_inscripcion ?? 0)
      : registration
    const insuranceDelta = isModification
      ? insurance - Number(previous?.valor_seguro ?? 0)
      : insurance
    const servicesDelta = serviceChanges.reduce((sum, service) => sum + service.valueDelta, 0)
    const metadataChanged = Boolean(previous) && (
      previous?.tipo !== participant.tipo
      || previous?.cargo_directiva !== participant.cargoDirectiva
      || Number(previous?.descuento_porcentaje ?? 0) !== discountPercentage(participant)
    )
    const changed = !previous
      || Math.abs(registrationDelta) >= 0.01
      || Math.abs(insuranceDelta) >= 0.01
      || Math.abs(servicesDelta) >= 0.01
      || metadataChanged

    if (!isModification || changed) {
      rows.push({
        ref: participant.ref,
        name: participant.nombre,
        type: participant.tipo,
        registration: registrationDelta,
        insurance: insuranceDelta,
        services: servicesDelta,
        total: registrationDelta + insuranceDelta + servicesDelta,
        change: !isModification ? 'current' : previous ? 'modified' : 'new',
        serviceChanges,
      })
    }
    previousByRef.delete(participant.ref)
  }

  if (isModification) {
    for (const previous of previousByRef.values()) {
      const services = (previous.servicios ?? []).reduce(
        (sum, service) => sum + Number(service.valor_total),
        0,
      )
      rows.push({
        ref: previous.ref,
        name: previous.nombre || previous.identificacion || previous.ref,
        type: previous.tipo as ParticipantType,
        registration: -Number(previous.valor_inscripcion),
        insurance: -Number(previous.valor_seguro),
        services: -services,
        total: -snapshotParticipantTotal(previous),
        change: 'removed',
        serviceChanges: [],
      })
    }
  }

  return rows
})

const summaryAmountToPay = computed(() =>
  Math.max(0, summaryRows.value.reduce((sum, row) => sum + row.total, 0)),
)

const hasPendingEnrollmentSave = computed(() => {
  if (!selectedParticipants.value.length) return false
  if (!inscripcion.value?.id || inscripcion.value.estado === 'borrador') return true
  return summaryRows.value.length > 0
})

const paymentSummary = computed(() => {
  const total = Number(inscripcion.value?.total_declarado ?? totals.value.total)
  const totalConsignado = comprobantes.value
    .filter((receipt) => receipt.estado !== 'rechazado')
    .reduce((sum, receipt) => sum + Number(receipt.valor), 0)
  const totalAprobado = comprobantes.value
    .filter((receipt) => receipt.estado === 'aprobado')
    .reduce((sum, receipt) => sum + Number(receipt.valor), 0)

  return {
    total,
    totalConsignado,
    totalAprobado,
    saldo: Math.max(0, total - totalConsignado),
  }
})

const currentMovement = computed<EventoInscripcionMovimiento | null>(() => {
  const movimientos = inscripcion.value?.movimientos ?? []
  return movimientos.length ? movimientos[movimientos.length - 1] : null
})

function movementIsCommitted(movement: EventoInscripcionMovimiento): boolean {
  const difference = Math.max(0, Number(movement.valor_diferencia))
  const approved = Number(movement.total_aprobado ?? 0)
  const consigned = Number(movement.total_consignado ?? 0)
  const isLast = movement.id === currentMovement.value?.id
  if (inscripcion.value?.estado === 'aprobada' && isLast) return true
  if (difference <= 0.009) return false
  return approved + 0.009 >= difference || consigned + 0.009 >= difference
}

const committedByRef = computed(() => {
  const rows = new Map<string, EventoInscripcionMovimientoParticipante>()
  for (const movement of inscripcion.value?.movimientos ?? []) {
    if (!movementIsCommitted(movement)) continue
    for (const participant of movement.snapshot?.participantes ?? []) {
      rows.set(participant.ref, participant)
    }
  }
  return rows
})

function committedParticipant(ref: string): EventoInscripcionMovimientoParticipante | null {
  return committedByRef.value.get(ref) ?? null
}

function participantLocked(participant: ParticipantDraft): boolean {
  return committedByRef.value.has(participant.ref)
}

function insuranceLocked(participant: ParticipantDraft): boolean {
  return Number(committedParticipant(participant.ref)?.valor_seguro ?? 0) > 0
}

function lockedServiceQuantity(participant: ParticipantDraft, offerId: number): number {
  const service = committedParticipant(participant.ref)?.servicios?.find(
    (item) => Number(item.evento_producto_servicio_id) === offerId,
  )
  return Math.max(0, Number(service?.cantidad ?? 0))
}

function toggleMember(member: ParticipantDraft): void {
  if (participantLocked(member)) return
  member.seleccionado = !member.seleccionado
}
const movementHistory = computed(() => [...(inscripcion.value?.movimientos ?? [])].reverse())

function movementPaymentState(movimiento: EventoInscripcionMovimiento | null) {
  if (!movimiento) return { valor: 0, consignado: 0, saldo: 0 }
  const valor = Math.max(0, Number(movimiento.valor_diferencia))
  const consignado = comprobantes.value
    .filter((receipt) => receipt.movimiento_id === movimiento.id && receipt.estado !== 'rechazado')
    .reduce((sum, receipt) => sum + Number(receipt.valor), 0)

  return {
    valor,
    consignado,
    saldo: Math.max(0, Math.min(paymentSummary.value.saldo, valor - consignado)),
  }
}

const paymentMovement = computed<EventoInscripcionMovimiento | null>(() => {
  return movementHistory.value.find((movement) => movementPaymentState(movement).saldo > 0) ?? null
})

function suggestedPayment(): number | null {
  return movementPaymentState(paymentMovement.value).saldo || paymentSummary.value.saldo || null
}

function receiptsForMovement(movementId: number): EventoInscripcionComprobante[] {
  return comprobantes.value.filter((receipt) => receipt.movimiento_id === movementId)
}

function receiptEstadoLabel(estado: string): string {
  return t(`events.comprobanteEstado.${estado}`, estado)
}

function movementResumen(movement: EventoInscripcionMovimiento): EventoInscripcionMovimientoResumen {
  return buildMovementResumen(movement, inscripcion.value?.movimientos ?? [])
}

function movementChangeLabel(change: string): string {
  if (change === 'nuevo') return t('events.enrollSummaryNew')
  if (change === 'retirado') return t('events.enrollSummaryRemoved')
  if (change === 'modificado') return t('events.enrollSummaryModified')
  return ''
}

const movementDetail = ref<EventoInscripcionMovimiento | null>(null)
const movementReceipt = ref<EventoInscripcionMovimiento | null>(null)
const movementReceiptId = ref<number | null>(null)
const movementReceipts = computed(() =>
  movementReceipt.value ? receiptsForMovement(movementReceipt.value.id) : [],
)
const movementReceiptCurrent = computed(() =>
  movementReceipts.value.find((receipt) => receipt.id === movementReceiptId.value) ?? null,
)
const movementReceiptUrl = computed(
  () => resolveFileUrl(movementReceiptCurrent.value?.archivo_url) || movementReceiptCurrent.value?.archivo_url || '',
)

function openMovementDetail(movement: EventoInscripcionMovimiento): void {
  movementDetail.value = movement
}

function closeMovementDetail(): void {
  movementDetail.value = null
}

function openMovementReceipt(movement: EventoInscripcionMovimiento): void {
  const receipts = receiptsForMovement(movement.id)
  movementReceipt.value = movement
  movementReceiptId.value = receipts.find((receipt) => receipt.archivo_url)?.id ?? receipts[0]?.id ?? null
}

function closeMovementReceipt(): void {
  movementReceipt.value = null
  movementReceiptId.value = null
}

function onReceiptCommentAdded(
  receiptId: number,
  comment: EventoInscripcionComprobanteComentario,
): void {
  const receipt = comprobantes.value.find((item) => item.id === receiptId)
  if (receipt) receipt.comentarios = [...(receipt.comentarios ?? []), comment]
  for (const movement of inscripcion.value?.movimientos ?? []) {
    const movementReceipt = movement.comprobantes?.find((item) => item.id === receiptId)
    if (movementReceipt && movementReceipt !== receipt) {
      movementReceipt.comentarios = [...(movementReceipt.comentarios ?? []), comment]
    }
  }
}

function snapshotParticipantTotal(participant: EventoInscripcionMovimientoParticipante): number {
  return Number(participant.valor_inscripcion)
    + Number(participant.valor_seguro)
    + (participant.servicios ?? []).reduce((sum, service) => sum + Number(service.valor_total), 0)
}

function snapshotServicesTotal(participant: EventoInscripcionMovimientoParticipante): number {
  return (participant.servicios ?? []).reduce(
    (sum, service) => sum + Number(service.valor_total),
    0,
  )
}

function money(value: number | string | null | undefined): string {
  return Number(value ?? 0).toLocaleString('es-CO', {
    style: 'currency',
    currency: 'COP',
    maximumFractionDigits: 0,
  })
}

function age(fecha: string | null): number | null {
  if (!fecha) return null
  const birth = new Date(`${fecha}T00:00:00`)
  if (Number.isNaN(birth.getTime())) return null
  const today = new Date()
  let years = today.getFullYear() - birth.getFullYear()
  const beforeBirthday =
    today.getMonth() < birth.getMonth() ||
    (today.getMonth() === birth.getMonth() && today.getDate() < birth.getDate())
  if (beforeBirthday) years--
  return years
}

function resetCompanionForm(): void {
  companionForm.tipoIdentificacion = 'CC'
  companionForm.identificacion = ''
  companionForm.nombre1 = ''
  companionForm.nombre2 = ''
  companionForm.apellido1 = ''
  companionForm.apellido2 = ''
  companionForm.fechaNacimiento = null
  companionForm.sexo = null
  companionForm.telefono = ''
  companionForm.correo = ''
  companionForm.parentesco = ''
  companionForm.menor = false
  companionForm.pasadia = false
  selectedCompanionPersona.value = null
  companionCandidates.value = []
}

function openCompanionDialog(kind: 'acompanante' | 'pasadia'): void {
  resetCompanionForm()
  companionDialogKind.value = kind
  companionForm.pasadia = kind === 'pasadia'
  companionMode.value = 'existing'
  companionDialog.value = true
}

function focusCompanionSearch(): void {
  const input = companionSearchShell.value?.querySelector('input')
  input?.focus()
}

function appendCompanion(persona: EventoAcompanantePersona): void {
  if (
    members.value.some((member) => member.personaId === persona.id)
    || companions.value.some((companion) => companion.personaId === persona.id)
  ) {
    toast.add({
      severity: 'warn',
      summary: t('common.warning'),
      detail: t('events.enrollCompanionAlreadyAdded'),
      life: 3000,
    })
    return
  }
  const dayPassOffer = activeOffers.value.find((offer) => offer.producto?.tipo === 'PASADIA')
  if (companionForm.pasadia && !dayPassOffer?.id) {
    toast.add({
      severity: 'warn',
      summary: t('common.warning'),
      detail: t('events.enrollDayPassUnavailable'),
      life: 3000,
    })
    return
  }
  const ref = `persona:${persona.id}`
  const participant: ParticipantDraft = {
    ref,
    personaId: persona.id,
    tipo: companionForm.pasadia
      ? 'visitante_pasadia'
      : companionForm.menor
        ? 'acompanante_menor'
        : 'acompanante',
    nombre: persona.full_name,
    cargoDirectiva: null,
    identificacion: persona.identificacion,
    fechaNacimiento: persona.fecha_nacimiento ?? null,
    parentesco: companionForm.parentesco.trim(),
    descuentoCodigo: null,
    seleccionado: true,
    cubierta: Boolean(persona.cubierta),
    retainedInsuranceValue: 0,
  }
  companions.value.push(participant)
  if (dayPassOffer?.id && participant.tipo === 'visitante_pasadia') {
    const draft = serviceDraft(participant.ref, dayPassOffer.id)
    draft.enabled = true
    draft.cantidad = 1
  }
  companionDialog.value = false
  resetCompanionForm()
}

async function searchCompanionPersonas(event: { query: string }): Promise<void> {
  if (event.query.trim().length < 3) {
    companionCandidates.value = []
    return
  }
  searchingCompanions.value = true
  try {
    const excludedIds = new Set([
      ...members.value.map((member) => member.personaId),
      ...companions.value.map((companion) => companion.personaId),
    ])
    companionCandidates.value = (await eventsService.searchCompanionPersonas(eventId.value, event.query))
      .filter((persona) => !excludedIds.has(persona.id))
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
  } finally {
    searchingCompanions.value = false
  }
}

async function addCompanion(): Promise<void> {
  if (companionMode.value === 'existing') {
    if (!selectedCompanionPersona.value) {
      toast.add({
        severity: 'warn',
        summary: t('common.warning'),
        detail: t('events.enrollCompanionSelectRequired'),
        life: 3000,
      })
      return
    }
    appendCompanion(selectedCompanionPersona.value)
    return
  }

  if (
    !companionForm.identificacion.trim()
    || !companionForm.nombre1.trim()
    || !companionForm.apellido1.trim()
  ) {
    toast.add({
      severity: 'warn',
      summary: t('common.warning'),
      detail: t('validation.required'),
      life: 3000,
    })
    return
  }

  savingCompanion.value = true
  try {
    const persona = await eventsService.createCompanionPersona(eventId.value, {
      tipo_identificacion: companionForm.tipoIdentificacion,
      identificacion: companionForm.identificacion.trim(),
      nombre1: companionForm.nombre1.trim(),
      nombre2: companionForm.nombre2.trim() || null,
      apellido1: companionForm.apellido1.trim(),
      apellido2: companionForm.apellido2.trim() || null,
      fecha_nacimiento: companionForm.fechaNacimiento,
      sexo: companionForm.sexo,
      telefono: companionForm.telefono.trim() || null,
      correo: companionForm.correo.trim() || null,
    })
    appendCompanion(persona)
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
  } finally {
    savingCompanion.value = false
  }
}

function removeCompanion(ref: string): void {
  if (committedByRef.value.has(ref)) return
  companions.value = companions.value.filter((companion) => companion.ref !== ref)
  for (const key of Object.keys(serviceDrafts)) {
    if (key.startsWith(`${ref}:`)) delete serviceDrafts[key]
  }
}

function memberFromRoster(
  member: RosterCoberturaMiembro,
  seleccionado = false,
): ParticipantDraft {
  const participant: ParticipantDraft = {
    ref: `persona:${member.id}`,
    personaId: member.id,
    tipo: member.cargo_directiva ? 'directiva' : 'miembro',
    cargoDirectiva: member.cargo_directiva ?? null,
    nombre: member.nombre,
    identificacion: member.identificacion ?? '',
    fechaNacimiento: member.fecha_nacimiento ?? null,
    parentesco: '',
    descuentoCodigo: null,
    seleccionado,
    cubierta: member.cobertura.cubierta || member.cobertura.estado === 'ASEGURADO',
    coberturaEstado: member.cobertura.estado,
    retainedInsuranceValue: 0,
  }
  if (participant.cargoDirectiva) onMemberRoleChange(participant)
  return participant
}

function resetClubMemberForm(): void {
  clubMemberForm.tipoIdentificacion = 'CC'
  clubMemberForm.identificacion = ''
  clubMemberForm.nombre1 = ''
  clubMemberForm.nombre2 = ''
  clubMemberForm.apellido1 = ''
  clubMemberForm.apellido2 = ''
  clubMemberForm.fechaNacimiento = null
  clubMemberForm.sexo = null
  clubMemberForm.telefono = ''
  clubMemberForm.correo = ''
  clubMemberForm.direccion = ''
}

function openClubMemberSheet(): void {
  if (!clubOrganizacionId.value) {
    toast.add({
      severity: 'warn',
      summary: t('common.warning'),
      detail: t('events.enrollInscribeToClubLead'),
      life: 3000,
    })
    return
  }
  resetClubMemberForm()
  clubMemberSheet.value = true
}

async function createClubMember(): Promise<void> {
  const organizacionId = clubOrganizacionId.value
  if (!organizacionId) {
    toast.add({
      severity: 'warn',
      summary: t('common.warning'),
      detail: t('events.enrollInscribeToClubLead'),
      life: 3000,
    })
    return
  }
  if (
    !clubMemberForm.identificacion.trim()
    || !clubMemberForm.nombre1.trim()
    || !clubMemberForm.apellido1.trim()
  ) {
    toast.add({
      severity: 'warn',
      summary: t('common.warning'),
      detail: t('validation.required'),
      life: 3000,
    })
    return
  }

  savingClubMember.value = true
  try {
    await personasService.create({
      tipo_identificacion: clubMemberForm.tipoIdentificacion,
      identificacion: clubMemberForm.identificacion.trim(),
      nombre1: clubMemberForm.nombre1.trim(),
      nombre2: clubMemberForm.nombre2.trim() || null,
      apellido1: clubMemberForm.apellido1.trim(),
      apellido2: clubMemberForm.apellido2.trim() || null,
      fecha_nacimiento: clubMemberForm.fechaNacimiento,
      sexo: clubMemberForm.sexo,
      telefono: clubMemberForm.telefono.trim() || null,
      correo: clubMemberForm.correo.trim() || null,
      direccion_actual: clubMemberForm.direccion.trim() || null,
      club_ids: clubId.value ? [clubId.value] : undefined,
      organizacion_ids: [organizacionId],
    })
    const rosterData = await eventsService.rosterCobertura(eventId.value)
    roster.value = rosterData
    const previous = new Map(members.value.map((member) => [member.personaId, member]))
    members.value = rosterData.miembros.map((member) => {
      const existing = previous.get(member.id)
      return existing ?? memberFromRoster(member, true)
    })
    clubMemberSheet.value = false
    resetClubMemberForm()
    toast.add({
      severity: 'success',
      summary: t('common.success'),
      detail: t('personas.createSuccess'),
      life: 2500,
    })
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
  } finally {
    savingClubMember.value = false
  }
}

async function downloadOfficialRoster(): Promise<void> {
  downloadingRoster.value = true
  try {
    await eventsService.downloadOfficialRoster(eventId.value)
    rosterTemplateError.value = null
    toast.add({
      severity: 'success',
      summary: t('common.success'),
      detail: t('events.enrollRosterDownloaded'),
      life: 2500,
    })
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
  } finally {
    downloadingRoster.value = false
  }
}

function openRosterImportDialog(): void {
  rosterImportResult.value = null
  rosterTemplateError.value = null
  rosterImportDialog.value = true
}

function closeRosterImportDialog(): void {
  rosterImportDialog.value = false
}

function pickRosterFile(): void {
  rosterFileInput.value?.click()
}

function isExcelRosterFile(file: File): boolean {
  const name = file.name.toLowerCase()
  return name.endsWith('.xlsx') || name.endsWith('.xls') || file.type.includes('spreadsheet')
}

function onRosterDragOver(event: DragEvent): void {
  event.preventDefault()
  if (!importingRoster.value) rosterDropActive.value = true
}

function onRosterDragLeave(): void {
  rosterDropActive.value = false
}

function onRosterDropped(event: DragEvent): void {
  event.preventDefault()
  rosterDropActive.value = false
  const file = event.dataTransfer?.files?.[0]
  if (!file) {
    toast.add({
      severity: 'warn',
      summary: t('common.warning'),
      detail: t('events.enrollRosterEmptyFile'),
      life: 3000,
    })
    return
  }
  void importRosterFile(file)
}

async function onRosterFile(event: Event): Promise<void> {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (!file) {
    toast.add({
      severity: 'warn',
      summary: t('common.warning'),
      detail: t('events.enrollRosterEmptyFile'),
      life: 3000,
    })
    return
  }
  await importRosterFile(file)
}

async function importRosterFile(file: File): Promise<void> {
  if (!isExcelRosterFile(file)) {
    toast.add({
      severity: 'warn',
      summary: t('common.warning'),
      detail: t('events.enrollRosterInvalidFile'),
      life: 3000,
    })
    return
  }
  importingRoster.value = true
  rosterTemplateError.value = null
  try {
    const result = await eventsService.importOfficialRoster(eventId.value, file)
    await applyImportedRoster(result)
    rosterImportResult.value = {
      ...result,
      unchanged: result.unchanged ?? 0,
      conflicts: result.conflicts ?? [],
    }
    const hasIssues = result.errors.length > 0 || (result.conflicts?.length ?? 0) > 0
    toast.add({
      severity: hasIssues ? 'warn' : 'success',
      summary: hasIssues ? t('common.warning') : t('common.success'),
      detail: hasIssues
        ? t('events.enrollRosterImportedPartial', {
            created: result.created,
            updated: result.updated,
            unchanged: result.unchanged ?? 0,
            conflicts: result.conflicts?.length ?? 0,
            errors: result.errors.length,
          })
        : t('events.enrollRosterImported', {
            created: result.created,
            updated: result.updated,
            unchanged: result.unchanged ?? 0,
          }),
      life: 4500,
    })
  } catch (error) {
    const message = getApiErrorMessage(error)
    rosterTemplateError.value = message
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: message,
      life: 6000,
    })
  } finally {
    importingRoster.value = false
  }
}

async function applyImportedRoster(result: Awaited<ReturnType<typeof eventsService.importOfficialRoster>>): Promise<void> {
  const rosterData = await eventsService.rosterCobertura(eventId.value)
  roster.value = rosterData
  const previous = new Map(members.value.map((member) => [member.personaId, member]))
  const imported = new Map(result.miembros.map((member) => [member.id, member]))
  members.value = rosterData.miembros.map((member) => {
    const draft = previous.get(member.id) ?? memberFromRoster(member, false)
    const row = imported.get(member.id)
    if (row) {
      const inscribe = Boolean(row.inscripcion)
      const asegura = Boolean(row.seguro)
      draft.seleccionado = inscribe || asegura || participantLocked(draft)
      if (!draft.cubierta) draft.pagarSeguro = asegura || insuranceLocked(draft)
      if (row.cargo_directiva) draft.cargoDirectiva = row.cargo_directiva
    }
    return draft
  })
  for (const member of members.value) {
    const row = member.personaId ? imported.get(member.personaId) : undefined
    if (!row?.cargo_directiva) continue
    onMemberRoleChange(member)
    if (row.descuento_codigo) member.descuentoCodigo = row.descuento_codigo
  }
}

function buildPayload() {
  return {
    participantes: selectedParticipants.value.map((participant) => ({
      ref: participant.ref,
      persona_id: participant.personaId,
      tipo: participant.tipo,
      cargo_directiva: participant.cargoDirectiva,
      nombre: participant.personaId ? undefined : participant.nombre,
      identificacion: participant.identificacion || undefined,
      fecha_nacimiento: participant.fechaNacimiento || undefined,
      parentesco: participant.parentesco || undefined,
      descuento_codigo: canSelectDiscount(participant) ? participant.descuentoCodigo : null,
      incluir_seguro: insurancePrice(participant) > 0,
    })),
    reservas: selectedParticipants.value.flatMap((participant) =>
      activeOffers.value.flatMap((offer) => {
        if (!offer.id || !canUseOffer(participant, offer)) return []
        const draft = serviceDraft(participant.ref, offer.id)
        if (!draft.enabled) return []
        return [{
          evento_producto_servicio_id: offer.id,
          participante_ref: participant.ref,
          cantidad: Math.max(1, draft.cantidad),
        }]
      }),
    ),
  }
}

function resetParticipantSelection(): void {
  for (const member of members.value) {
    member.seleccionado = false
  }
  companions.value = []
  for (const key of Object.keys(serviceDrafts)) {
    delete serviceDrafts[key]
  }
}

function applyDraftReservas(reservas: EventoInscripcionEnrollPayload['reservas']): void {
  for (const reserva of reservas ?? []) {
    serviceDrafts[serviceKey(reserva.participante_ref, reserva.evento_producto_servicio_id)] = {
      enabled: true,
      cantidad: reservationQuantity(reserva.evento_producto_servicio_id, Number(reserva.cantidad ?? 1)),
    }
  }
}

function hydrateDraftPayload(draft: EventoInscripcionEnrollPayload): void {
  resetParticipantSelection()
  for (const row of draft.participantes) {
    const member = row.persona_id
      ? members.value.find((item) => item.personaId === row.persona_id)
      : null
    if (member) {
      member.seleccionado = true
      member.tipo = row.tipo === 'directiva' ? 'directiva' : 'miembro'
      member.cargoDirectiva = row.cargo_directiva ?? member.cargoDirectiva
      member.descuentoCodigo = row.descuento_codigo ?? null
      if (typeof row.incluir_seguro === 'boolean') member.pagarSeguro = row.incluir_seguro
      continue
    }
    companions.value.push({
      ref: row.ref,
      personaId: row.persona_id ?? null,
      tipo:
        row.tipo === 'visitante_pasadia'
          ? 'visitante_pasadia'
          : row.tipo === 'acompanante_menor'
            ? 'acompanante_menor'
            : 'acompanante',
      nombre: row.nombre ?? '',
      cargoDirectiva: row.cargo_directiva ?? null,
      identificacion: row.identificacion ?? '',
      fechaNacimiento: row.fecha_nacimiento ?? null,
      parentesco: row.parentesco ?? '',
      descuentoCodigo: row.descuento_codigo ?? null,
      seleccionado: true,
      cubierta: false,
      pagarSeguro: typeof row.incluir_seguro === 'boolean' ? row.incluir_seguro : null,
      retainedInsuranceValue: 0,
    })
  }
  applyDraftReservas(draft.reservas)
}

function hydrateExistingEnrollment(existing: EventoInscripcion): void {
  for (const line of existing.personas ?? []) {
    const member = line.persona_id
      ? members.value.find((item) => item.personaId === line.persona_id)
      : null
    let participant: ParticipantDraft | null = null

    if (member) {
      member.seleccionado = line.estado !== 'cancelada'
      member.tipo = line.tipo === 'directiva' ? 'directiva' : 'miembro'
      member.cargoDirectiva = line.cargo_directiva ?? null
      member.descuentoCodigo = line.descuento_codigo ?? null
      member.pagarSeguro = Number(line.valor_seguro ?? 0) > 0
      member.retainedInsuranceValue = Number(line.valor_seguro ?? 0)
      participant = member
    } else {
      participant = {
        ref: line.referencia_cliente || `acompanante:${line.id}`,
        personaId: line.persona_id ?? null,
        tipo:
          line.tipo === 'visitante_pasadia'
            ? 'visitante_pasadia'
            : line.tipo === 'acompanante_menor'
              ? 'acompanante_menor'
              : 'acompanante',
        nombre: line.nombre ?? '',
        cargoDirectiva: line.cargo_directiva ?? null,
        identificacion: line.identificacion ?? '',
        fechaNacimiento: line.fecha_nacimiento ?? null,
        parentesco: line.parentesco ?? '',
        descuentoCodigo: null,
        seleccionado: true,
        cubierta: false,
        pagarSeguro: Number(line.valor_seguro ?? 0) > 0,
        retainedInsuranceValue: Number(line.valor_seguro ?? 0),
      }
      companions.value.push(participant)
    }

    if (!participant) continue
    for (const reserva of line.reservas ?? []) {
      const key = serviceKey(participant.ref, reserva.evento_producto_servicio_id)
      serviceDrafts[key] = {
        enabled: true,
        cantidad: reservationQuantity(reserva.evento_producto_servicio_id, Number(reserva.cantidad ?? 1)),
      }
    }
  }
}

async function loadData(): Promise<void> {
  loading.value = true
  try {
    const [rosterData, offersData] = await Promise.all([
      eventsService.rosterCobertura(eventId.value),
      eventsService.eventProductosServicios(eventId.value),
    ])
    roster.value = rosterData
    applyIntroBrand(rosterData.evento.name, rosterData.evento.image_url)
    offers.value = offersData
    members.value = rosterData.miembros.map((member) => memberFromRoster(member))

    const existingId = Number(route.query.inscripcion_id || rosterData.inscripcion?.id)
    if (Number.isFinite(existingId) && existingId > 0) {
      inscripcion.value = await eventsService.getInscripcion(existingId)
      comprobantes.value = inscripcion.value.comprobantes ?? []
      comprobanteForm.valor = suggestedPayment()
      if (inscripcion.value.personas?.length) {
        hydrateExistingEnrollment(inscripcion.value)
      }
      if (inscripcion.value.borrador?.participantes?.length) {
        hydrateDraftPayload(inscripcion.value.borrador)
      }
      currentStep.value = 'participantes'
      if (route.query.inscripcion_id !== String(existingId)) {
        await router.replace({
          query: { ...route.query, inscripcion_id: String(existingId) },
        })
      }
    }
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
    await router.push(eventListLocation(route.query.from))
  } finally {
    loading.value = false
    markIntroSourceSettled()
    if (showEnrollIntro.value && isEnrollmentModification.value) {
      finishEnrollIntro()
    } else {
      maybeShowEnrollTutorial()
    }
  }
}

function finishEnrollIntro(): void {
  showEnrollIntro.value = false
  maybeShowEnrollTutorial()
  if (route.query.intro == null) return
  const query = { ...route.query }
  delete query.intro
  void router.replace({ query })
}

function maybeShowEnrollTutorial(): void {
  if (showEnrollIntro.value || loading.value) return
  offerEnrollTutorial()
}

function preparePaymentStep(): void {
  pendingEnrollment.value = hasPendingEnrollmentSave.value
  if (pendingEnrollment.value) {
    comprobanteForm.valor = summaryAmountToPay.value || null
    comprobanteForm.archivo = null
    editingReceiptId.value = null
  }
}

function goToStep(step: Step): void {
  if (step === 'pago' && !inscripcion.value && !hasPendingEnrollmentSave.value) return
  if (step === 'pago') {
    paymentTab.value = 'abono'
    preparePaymentStep()
  }
  currentStep.value = step
}

function goNext(): void {
  if (currentStep.value === 'participantes') {
    if (!selectedParticipants.value.length) {
      toast.add({
        severity: 'warn',
        summary: t('common.warning'),
        detail: t('events.enrollWizardSelectMembers'),
        life: 3000,
      })
      return
    }
    currentStep.value = 'resumen'
    return
  }
  if (currentStep.value === 'resumen') {
    if (isEnrollmentModification.value && !summaryRows.value.length) return
    goToStep('pago')
  }
}

function goBack(): void {
  if (currentStep.value === 'pago' && pendingEnrollment.value) {
    currentStep.value = 'resumen'
    return
  }
  if (currentStep.value === 'pago' && inscripcion.value) {
    router.push(eventListLocation(route.query.from))
    return
  }
  if (stepIndex.value <= 0) {
    router.push(eventListLocation(route.query.from))
    return
  }
  currentStep.value = steps.value[stepIndex.value - 1].key
}

async function saveDraft(): Promise<void> {
  if (!selectedParticipants.value.length) {
    toast.add({
      severity: 'warn',
      summary: t('common.warning'),
      detail: t('events.enrollWizardSelectMembers'),
      life: 3000,
    })
    return
  }
  savingDraft.value = true
  try {
    const saved = await eventsService.saveEnrollDraft(eventId.value, buildPayload())
    inscripcion.value = saved
    if (route.query.inscripcion_id !== String(saved.id)) {
      await router.replace({
        name: route.name ?? 'events.enroll',
        params: route.params,
        query: { ...route.query, inscripcion_id: String(saved.id) },
      })
    }
    toast.add({
      severity: 'success',
      summary: t('common.success'),
      detail: t('events.enrollDraftSaved'),
      life: 3000,
    })
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
  } finally {
    savingDraft.value = false
  }
}

function enrollDocumentReady(): boolean {
  const amount = summaryAmountToPay.value
  const requiresDocument = isEnrollmentModification.value || amount > 0
  if (requiresDocument && !comprobanteForm.archivo) {
    toast.add({
      severity: 'warn',
      summary: t('common.warning'),
      detail: t('events.comprobantesRequired'),
      life: 3000,
    })
    return false
  }
  if (requiresDocument && needsPaymentAccount() && !comprobanteForm.cuenta_bancaria_id) {
    toast.add({
      severity: 'warn',
      summary: t('common.warning'),
      detail: t('events.enrollSelectAccountRequired'),
      life: 3000,
    })
    return false
  }
  return true
}

function requestSubmitEnroll(): void {
  if (!enrollDocumentReady()) return
  confirmSendVisible.value = true
  void loadEnrollNoticeRecipients()
}

async function loadEnrollNoticeRecipients(): Promise<void> {
  noticeRecipients.value = []
  loadingNoticeRecipients.value = true
  try {
    const result = await eventsService.previewEnrollNotice(eventId.value)
    noticeRecipients.value = result.destinos ?? []
  } catch {
    noticeRecipients.value = []
  } finally {
    loadingNoticeRecipients.value = false
  }
}

async function submitEnroll(): Promise<void> {
  if (!enrollDocumentReady()) return
  saving.value = true
  try {
    const created = await eventsService.enroll(
      eventId.value,
      buildPayload(),
      comprobanteForm.archivo
        ? {
            valor: comprobanteForm.valor ?? 0,
            archivo: comprobanteForm.archivo,
            cuenta_bancaria_id: comprobanteForm.cuenta_bancaria_id,
          }
        : null,
    )
    inscripcion.value = created
    comprobantes.value = created.comprobantes ?? []
    pendingEnrollment.value = false
    comprobanteForm.archivo = null
    comprobanteForm.valor = suggestedPayment()
    paymentTab.value = 'abono'
    currentStep.value = 'pago'
    confirmSendVisible.value = false
    toast.add({
      severity: 'success',
      summary: t('common.success'),
      detail: created.notificaciones?.length
        ? activityMailNoticeText(created.notificaciones)
        : t('events.enrollSuccess'),
      life: created.notificaciones?.length ? 5500 : 2500,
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

function onReceiptFiles(files: File[]): void {
  comprobanteForm.archivo = files[0] ?? null
}

function clearReceiptFile(): void {
  comprobanteForm.archivo = null
}

async function uploadComprobante(): Promise<void> {
  if (!inscripcion.value?.id || comprobanteForm.valor == null || !comprobanteForm.archivo) {
    toast.add({
      severity: 'warn',
      summary: t('common.warning'),
      detail: t('events.comprobantesRequired'),
      life: 3000,
    })
    return
  }
  if (needsPaymentAccount() && !comprobanteForm.cuenta_bancaria_id) {
    toast.add({
      severity: 'warn',
      summary: t('common.warning'),
      detail: t('events.enrollSelectAccountRequired'),
      life: 3000,
    })
    return
  }
  uploading.value = true
  try {
    const saved = editingReceiptId.value
      ? await eventsService.replaceComprobante(editingReceiptId.value, {
          valor: comprobanteForm.valor,
          archivo: comprobanteForm.archivo,
          cuenta_bancaria_id: comprobanteForm.cuenta_bancaria_id,
        })
      : await eventsService.uploadComprobante(inscripcion.value.id, {
          valor: comprobanteForm.valor,
          archivo: comprobanteForm.archivo,
          movimiento_id: paymentMovement.value?.id,
          cuenta_bancaria_id: comprobanteForm.cuenta_bancaria_id,
        })
    if (editingReceiptId.value) {
      comprobantes.value = comprobantes.value.map((receipt) =>
        receipt.id === saved.id ? saved : receipt,
      )
      for (const movement of inscripcion.value.movimientos ?? []) {
        movement.comprobantes = (movement.comprobantes ?? []).map((receipt) =>
          receipt.id === saved.id ? saved : receipt,
        )
      }
    } else {
      comprobantes.value = [saved, ...comprobantes.value]
      const movement = inscripcion.value.movimientos?.find(
        (item) => item.id === saved.movimiento_id,
      )
      if (movement) movement.comprobantes = [saved, ...(movement.comprobantes ?? [])]
    }
    const wasReplacing = editingReceiptId.value !== null
    editingReceiptId.value = null
    comprobanteForm.archivo = null
    comprobanteForm.valor = suggestedPayment()
    toast.add({
      severity: 'success',
      summary: t('common.success'),
      detail: saved.notificaciones?.length
        ? activityMailNoticeText(saved.notificaciones)
        : wasReplacing
          ? t('events.comprobantesReplaceSuccess')
          : t('events.comprobantesUploadSuccess'),
      life: saved.notificaciones?.length ? 5500 : 2500,
    })
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
  } finally {
    uploading.value = false
  }
}

const receiptPreview = ref<EventoInscripcionComprobante | null>(null)
const receiptPreviewUrl = computed(() => resolveFileUrl(receiptPreview.value?.archivo_url) || receiptPreview.value?.archivo_url || '')

function openReceiptPreview(receipt: EventoInscripcionComprobante): void {
  if (!receipt.archivo_url) return
  receiptPreview.value = receipt
}

function receiptPreviewIsPdf(receipt: EventoInscripcionComprobante): boolean {
  const mime = (receipt.mime_type || '').toLowerCase()
  const name = (receipt.archivo_nombre || receipt.archivo_url || '').toLowerCase()
  return mime.includes('pdf') || name.endsWith('.pdf')
}

function receiptAccountLabel(receipt: EventoInscripcionComprobante | null | undefined): string {
  const cuenta = receipt?.cuenta_bancaria
  if (!cuenta) return ''
  return [cuenta.nombre, cuenta.banco, cuenta.numero_cuenta].filter(Boolean).join(' · ')
}

function startReplacingComprobante(receipt: EventoInscripcionComprobante): void {
  if (receipt.estado === 'aprobado') return
  editingReceiptId.value = receipt.id
  comprobanteForm.valor = Number(receipt.valor)
  comprobanteForm.archivo = null
  comprobanteForm.cuenta_bancaria_id = receipt.cuenta_bancaria_id ?? comprobanteForm.cuenta_bancaria_id
}

function cancelReplacingComprobante(): void {
  editingReceiptId.value = null
  comprobanteForm.archivo = null
  comprobanteForm.valor = suggestedPayment()
}

async function removeComprobante(id: number): Promise<void> {
  try {
    await eventsService.deleteComprobante(id)
    comprobantes.value = comprobantes.value.filter((item) => item.id !== id)
    for (const movement of inscripcion.value?.movimientos ?? []) {
      movement.comprobantes = (movement.comprobantes ?? []).filter((item) => item.id !== id)
    }
    if (editingReceiptId.value === id) editingReceiptId.value = null
    comprobanteForm.valor = suggestedPayment()
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
  }
}

usePageChrome(() => ({
  actions:
    !isMobile.value && currentStep.value === 'participantes'
      ? [
          {
            key: 'enroll-draft',
            label: t('events.enrollSaveDraft'),
            icon: 'pi pi-save',
            outlined: true,
            loading: savingDraft.value,
            onClick: () => void saveDraft(),
          },
          {
            key: 'enroll-continue',
            label: t('events.enrollContinueSummary'),
            icon: 'pi pi-arrow-right',
            onClick: goNext,
          },
        ]
      : [],
}))

onMounted(() => void loadData())
</script>

<template>
  <section class="pj-page enroll-page" :class="{ 'enroll-page--dock': isMobile && currentStep === 'participantes' }">
    <ParticipateReadyOverlay
      :show="showEnrollIntro && introBrandPrepared"
      variant="enroll"
      :event-name="introEventName"
      :event-logo-url="introLogoUrl"
      @done="finishEnrollIntro"
    />
    <EventTutorialGuide
      :visible="enrollGuideVisible"
      variant="enroll"
      @close="closeEnrollTutorial"
    />
    <header v-if="!showEnrollIntro" class="enroll-header">
      <button type="button" class="enroll-guide-btn" @click="openEnrollTutorial">
        <i class="pi pi-question-circle" />
        {{ t('events.tutorialOpen') }}
      </button>
      <nav class="enroll-stepper">
        <button
          v-for="(step, index) in steps"
          :key="step.key"
          type="button"
          :class="{ active: currentStep === step.key, done: index < stepIndex }"
          :disabled="step.key === 'pago' && !inscripcion && !hasPendingEnrollmentSave"
          @click="goToStep(step.key)"
        >
          <span>{{ index + 1 }}</span>
          {{ step.label }}
        </button>
      </nav>
    </header>

    <PageLoader
      v-if="(loading && !showEnrollIntro) || (showEnrollIntro && !introBrandPrepared)"
      :label="t('common.loading')"
    />

    <template v-else-if="!loading && !showEnrollIntro">
      <Message
        v-if="pendingMovementNotice"
        severity="info"
        :closable="false"
        class="late-price-message"
      >
        {{ pendingMovementNotice }}
      </Message>
      <Message
        v-if="roster?.evento.inscripcion_fuera_tiempo"
        severity="warn"
        :closable="false"
        class="late-price-message"
      >
        {{ t('events.latePriceActive') }}
      </Message>
      <div v-show="currentStep === 'participantes'" class="enroll-layout">
        <main class="enroll-main">
          <section class="enroll-card">
            <div class="section-head section-head--tools">
              <div class="section-head__title">
                <img
                  v-if="clubLogoUrl"
                  class="club-logo-thumb"
                  :src="clubLogoUrl"
                  :alt="clubOrgName"
                />
                <div>
                  <h2>{{ t('events.enrollSelectParticipants') }}</h2>
                  <p>{{ t('events.enrollParticipantsLead') }}</p>
                </div>
              </div>
              <div v-if="!isMobile" class="section-head__actions">
                <Button
                  icon="pi pi-user-plus"
                  :label="t('events.enrollInscribeToClub')"
                  @click="openClubMemberSheet"
                />
                <Button
                  icon="pi pi-user-plus"
                  outlined
                  :label="t('events.enrollCompanions')"
                  @click="openCompanionDialog('acompanante')"
                />
                <Button
                  icon="pi pi-ticket"
                  outlined
                  :label="t('events.enrollDayPasses')"
                  @click="openCompanionDialog('pasadia')"
                />
                <Button
                  class="excel-btn excel-btn--template"
                  icon="pi pi-file-excel"
                  :label="t('events.enrollRosterImportEntry')"
                  @click="openRosterImportDialog"
                />
              </div>
            </div>

            <div v-if="isMobile" class="member-cards">
              <article
                v-for="(member, index) in members"
                :key="member.ref"
                class="member-card"
              >
                <div class="member-card__row">
                  <strong class="member-card__name">{{ member.nombre }}</strong>
                  <button
                    type="button"
                    class="member-switch"
                    :class="{ 'is-on': member.seleccionado }"
                    :aria-pressed="member.seleccionado"
                    :aria-label="member.nombre"
                    :disabled="participantLocked(member)"
                    @click="toggleMember(member)"
                  />
                  <span class="member-card__avatar" :data-tone="index % 4">{{ memberInitials(member.nombre) }}</span>
                  <div class="member-card__body">
                    <div class="member-card__meta">
                      <small>{{ boardRoleLabel(member.cargoDirectiva) }}</small>
                      <span class="insurance-mark">
                        <Checkbox
                          v-if="canToggleInsurance(member)"
                          :model-value="insuranceChecked(member)"
                          binary
                          :aria-label="t('events.insuranceTitle')"
                          :disabled="insuranceLocked(member)"
                          @update:model-value="setInsuranceChecked(member, Boolean($event))"
                          @click.stop
                        />
                        <span class="status" :class="insuranceStatus(member).className">
                          <i class="pi pi-shield" />
                          {{ insuranceStatus(member).label }}
                        </span>
                      </span>
                      <small>{{ money(insurancePrice(member)) }}</small>
                      <span class="member-card__price">{{ t('events.enrollValueShort') }} {{ member.seleccionado ? money(enrollmentPrice(member)) : money(0) }}</span>
                    </div>
                  </div>
                  <Select
                    v-model="member.descuentoCodigo"
                    :options="descuentoOptions"
                    option-label="label"
                    option-value="value"
                    :disabled="!member.seleccionado || participantLocked(member)"
                    class="discount-select"
                  />
                </div>
                <div v-if="tableOffers.length" class="member-card__services">
                  <div v-for="offer in tableOffers" :key="offer.id" class="member-card__service">
                    <template v-if="offer.id && canUseOffer(member, offer)">
                      <label class="service-toggle">
                        <Checkbox v-model="serviceDraft(member.ref, offer.id).enabled" binary :disabled="!member.seleccionado || lockedServiceQuantity(member, offer.id) > 0" />
                        <span>{{ offer.producto?.nombre }}</span>
                      </label>
                      <InputNumber
                        v-if="serviceDraft(member.ref, offer.id).enabled"
                        v-model="serviceDraft(member.ref, offer.id).cantidad"
                        :min="Math.max(1, lockedServiceQuantity(member, offer.id))"
                        :suffix="serviceQuantitySuffix(offer)"
                        show-buttons
                        button-layout="horizontal"
                        :disabled="!member.seleccionado"
                        class="days-input"
                      />
                      <small>{{ money(serviceTotal(member, offer)) }}</small>
                    </template>
                  </div>
                </div>
              </article>
            </div>

            <div v-else class="table-scroll">
              <table class="enroll-table">
                <thead>
                  <tr>
                    <th>{{ t('events.enrollParticipant') }}</th>
                    <th>{{ t('events.enrollClubRole') }}</th>
                    <th>{{ t('events.insuranceTitle') }}</th>
                    <th>{{ t('events.enrollmentValue') }}</th>
                    <th>{{ t('events.enrollDiscount') }}</th>
                    <th v-for="offer in tableOffers" :key="offer.id">{{ offer.producto?.nombre }}</th>
                    <th>{{ t('events.enrollTotal') }}</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="member in members" :key="member.ref" :class="{ muted: !member.seleccionado }">
                    <td>
                      <div class="participant-cell">
                        <Checkbox v-model="member.seleccionado" binary :disabled="participantLocked(member)" />
                        <div>
                          <strong>{{ member.nombre }}</strong>
                          <small>{{ member.identificacion }}<template v-if="age(member.fechaNacimiento) !== null"> · {{ age(member.fechaNacimiento) }} años</template></small>
                        </div>
                      </div>
                    </td>
                    <td>{{ boardRoleLabel(member.cargoDirectiva) }}</td>
                    <td>
                      <div class="insurance-mark">
                        <Checkbox
                          v-if="canToggleInsurance(member)"
                          :model-value="insuranceChecked(member)"
                          binary
                          :aria-label="t('events.insuranceTitle')"
                          :disabled="insuranceLocked(member)"
                          @update:model-value="setInsuranceChecked(member, Boolean($event))"
                        />
                        <span
                          class="status"
                          :class="insuranceStatus(member).className"
                        >
                          {{ insuranceStatus(member).label }}
                        </span>
                      </div>
                      <small>{{ money(insurancePrice(member)) }}</small>
                    </td>
                    <td>{{ money(enrollmentPrice(member)) }}</td>
                    <td>
                      <Select v-model="member.descuentoCodigo" :options="descuentoOptions" option-label="label" option-value="value" :disabled="!member.seleccionado || participantLocked(member)" class="discount-select" />
                    </td>
                    <td v-for="offer in tableOffers" :key="offer.id">
                      <div v-if="offer.id && canUseOffer(member, offer)" class="service-cell">
                        <label class="service-toggle">
                          <Checkbox v-model="serviceDraft(member.ref, offer.id).enabled" binary :disabled="!member.seleccionado || lockedServiceQuantity(member, offer.id) > 0" />
                          <span>{{ serviceDraft(member.ref, offer.id).enabled ? t('common.yes') : t('common.no') }}</span>
                        </label>
                        <InputNumber v-if="serviceDraft(member.ref, offer.id).enabled" v-model="serviceDraft(member.ref, offer.id).cantidad" :min="Math.max(1, lockedServiceQuantity(member, offer.id))" :suffix="serviceQuantitySuffix(offer)" show-buttons button-layout="horizontal" :disabled="!member.seleccionado" class="days-input" />
                        <small>{{ money(serviceTotal(member, offer)) }}</small>
                      </div>
                      <span v-else class="not-applicable">—</span>
                    </td>
                    <td><strong>{{ member.seleccionado ? money(participantTotal(member)) : money(0) }}</strong></td>
                  </tr>
                </tbody>
              </table>
            </div>
          </section>

          <section v-if="companionGuests.length" class="enroll-card">
            <div class="section-head">
              <h2>{{ t('events.enrollCompanions') }}</h2>
            </div>
            <div class="table-scroll">
              <table class="enroll-table">
                <thead>
                  <tr>
                    <th>{{ t('events.enrollParticipant') }}</th>
                    <th>{{ t('events.enrollType') }}</th>
                    <th>{{ t('events.insuranceTitle') }}</th>
                    <th>{{ t('events.enrollmentValue') }}</th>
                    <th v-for="offer in tableOffers" :key="offer.id">{{ offer.producto?.nombre }}</th>
                    <th>{{ t('events.enrollTotal') }}</th>
                    <th></th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="companion in companionGuests" :key="companion.ref">
                    <td>
                      <div class="participant-cell">
                        <div>
                          <strong>{{ companion.nombre }}</strong>
                          <small>
                            {{ companion.identificacion }}
                            <template v-if="companion.parentesco"> · {{ companion.parentesco }}</template>
                          </small>
                        </div>
                      </div>
                    </td>
                    <td>{{ participantTypeLabel(companion.tipo) }}</td>
                    <td>
                      <span class="status" :class="insuranceStatus(companion).className">
                        {{ insuranceStatus(companion).label }}
                      </span>
                      <small>{{ money(insurancePrice(companion)) }}</small>
                    </td>
                    <td>{{ money(enrollmentPrice(companion)) }}</td>
                    <td v-for="offer in tableOffers" :key="offer.id">
                      <div v-if="offer.id && canUseOffer(companion, offer)" class="service-cell">
                        <label class="service-toggle">
                          <Checkbox v-model="serviceDraft(companion.ref, offer.id).enabled" binary :disabled="lockedServiceQuantity(companion, offer.id) > 0" />
                          <span>{{ serviceDraft(companion.ref, offer.id).enabled ? t('common.yes') : t('common.no') }}</span>
                        </label>
                        <InputNumber v-if="serviceDraft(companion.ref, offer.id).enabled" v-model="serviceDraft(companion.ref, offer.id).cantidad" :min="Math.max(1, lockedServiceQuantity(companion, offer.id))" :suffix="serviceQuantitySuffix(offer)" show-buttons button-layout="horizontal" class="days-input" />
                        <small>{{ money(serviceTotal(companion, offer)) }}</small>
                      </div>
                      <span v-else class="not-applicable">—</span>
                    </td>
                    <td><strong>{{ money(participantTotal(companion)) }}</strong></td>
                    <td>
                      <Button
                        v-if="!participantLocked(companion)"
                        icon="pi pi-trash"
                        text
                        rounded
                        severity="danger"
                        @click="removeCompanion(companion.ref)"
                      />
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </section>

          <section v-if="dayPassVisitors.length" class="enroll-card">
            <div class="section-head">
              <h2>{{ t('events.enrollDayPasses') }}</h2>
            </div>
            <div class="table-scroll">
              <table class="enroll-table enroll-table--day-pass">
                <thead>
                  <tr>
                    <th>{{ t('events.enrollParticipant') }}</th>
                    <th>{{ t('events.insuranceTitle') }}</th>
                    <th v-for="offer in dayPassOffers" :key="offer.id">{{ offer.producto?.nombre }}</th>
                    <th>{{ t('events.enrollTotal') }}</th>
                    <th></th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="visitor in dayPassVisitors" :key="visitor.ref">
                    <td>
                      <div class="participant-cell">
                        <div>
                          <strong>{{ visitor.nombre }}</strong>
                          <small>{{ visitor.identificacion }}</small>
                        </div>
                      </div>
                    </td>
                    <td>
                      <span class="status" :class="insuranceStatus(visitor).className">
                        {{ insuranceStatus(visitor).label }}
                      </span>
                      <small>{{ money(insurancePrice(visitor)) }}</small>
                    </td>
                    <td v-for="offer in dayPassOffers" :key="offer.id">
                      <small v-if="offer.id">{{ money(serviceTotal(visitor, offer)) }}</small>
                    </td>
                    <td><strong>{{ money(participantTotal(visitor)) }}</strong></td>
                    <td>
                      <Button
                        v-if="!participantLocked(visitor)"
                        icon="pi pi-trash"
                        text
                        rounded
                        severity="danger"
                        @click="removeCompanion(visitor.ref)"
                      />
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </section>
        </main>

        <aside class="summary-card">
          <h2>{{ t('events.enrollSummary') }}</h2>
          <div class="summary-counts">
            <div><strong>{{ members.filter((member) => member.seleccionado).length }}</strong><span>{{ t('events.enrollMembers') }}</span></div>
            <div><strong>{{ companionGuests.length }}</strong><span>{{ t('events.enrollCompanions') }}</span></div>
            <div><strong>{{ dayPassVisitors.length }}</strong><span>{{ t('events.enrollDayPasses') }}</span></div>
          </div>
          <dl>
            <div><dt>{{ t('events.enrollRegistrations') }}</dt><dd>{{ money(totals.inscripciones) }}</dd></div>
            <div><dt>{{ t('events.insuranceTitle') }}</dt><dd>{{ money(totals.seguros) }}</dd></div>
            <div><dt>{{ t('events.servicesTitle') }}</dt><dd>{{ money(totals.servicios) }}</dd></div>
            <div v-if="isEnrollmentModification"><dt>{{ t('events.enrollAmountPaid') }}</dt><dd>{{ money(paymentSummary.totalConsignado) }}</dd></div>
            <div v-if="isEnrollmentModification"><dt>{{ t('events.enrollNewAmountToReport') }}</dt><dd>{{ money(summaryAmountToPay) }}</dd></div>
          </dl>
          <div class="grand-total"><span>{{ t('events.enrollTotalPay') }}</span><strong>{{ money(totals.total) }}</strong></div>
          <p v-if="committedByRef.size" class="pj-muted enroll-draft-hint">{{ t('events.enrollCommittedHint') }}</p>
          <p class="pj-muted enroll-draft-hint">{{ t('events.enrollDraftHint') }}</p>
          <div v-if="isMobile" class="summary-excel-actions">
            <Button
              class="excel-btn excel-btn--template"
              icon="pi pi-file-excel"
              :label="t('events.enrollRosterImportEntry')"
              fluid
              @click="openRosterImportDialog"
            />
          </div>
        </aside>
      </div>

      <section v-show="currentStep === 'resumen'" class="enroll-card summary-step">
        <h2>{{ t('events.enrollStepSummary') }}</h2>
        <p class="pj-muted">
          {{
            isEnrollmentModification
              ? t('events.enrollReviewChangesLead')
              : t('events.enrollReviewLead')
          }}
        </p>
        <Message
          v-if="isEnrollmentModification && !summaryRows.length"
          severity="info"
          :closable="false"
        >
          {{ t('events.enrollNoPendingChanges') }}
        </Message>
        <div v-else class="summary-table-wrap">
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
              <tr v-for="row in summaryRows" :key="row.ref">
                <td :data-label="t('events.enrollParticipant')">
                  <strong>{{ row.name }}</strong>
                  <span>{{ participantTypeLabel(row.type) }}</span>
                  <small v-if="isEnrollmentModification" class="summary-change-label">
                    {{
                      row.change === 'new'
                        ? t('events.enrollSummaryNew')
                        : row.change === 'removed'
                          ? t('events.enrollSummaryRemoved')
                          : t('events.enrollSummaryModified')
                    }}
                  </small>
                </td>
                <td
                  :data-label="t('events.enrollmentValue')"
                  :class="{ 'negative-value': row.registration < 0 }"
                >
                  {{ money(row.registration) }}
                </td>
                <td
                  :data-label="t('events.insuranceTitle')"
                  :class="{ 'negative-value': row.insurance < 0 }"
                >
                  {{ money(row.insurance) }}
                </td>
                <td
                  :data-label="t('events.servicesTitle')"
                  :class="{ 'negative-value': row.services < 0 }"
                >
                  <strong>{{ money(row.services) }}</strong>
                  <ul v-if="row.serviceChanges.length" class="summary-service-changes">
                    <li v-for="service in row.serviceChanges" :key="service.key">
                      {{ service.name }}:
                      <template v-if="service.quantityDelta > 0">
                        +{{ service.quantityDelta }} {{ service.quantityLabel }}
                      </template>
                      <template v-else>
                        {{ service.quantityDelta }} {{ service.quantityLabel }}
                      </template>
                      · {{ money(service.valueDelta) }}
                    </li>
                  </ul>
                </td>
                <td
                  :data-label="t('events.enrollNewValueToPay')"
                  class="summary-row-total"
                  :class="{ 'negative-value': row.total < 0 }"
                >
                  {{ money(row.total) }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <div class="grand-total summary-total">
          <span>
            {{
              isEnrollmentModification
                ? t('events.enrollNewValueToPay')
                : t('events.enrollTotalPay')
            }}
          </span>
          <strong>{{ money(summaryAmountToPay) }}</strong>
        </div>
      </section>

      <section v-show="currentStep === 'pago'" class="enroll-card payment-step">
        <h2>{{ t('events.enrollStepPayment') }}</h2>
        <Tabs v-model:value="paymentTab" class="payment-tabs">
          <TabList>
            <Tab value="abono">
              <i class="pi pi-wallet" />
              <span>{{ t('events.enrollPaymentTabDeposit') }}</span>
            </Tab>
            <Tab value="historial">
              <i class="pi pi-history" />
              <span>{{ t('events.enrollPaymentTabHistory') }}</span>
            </Tab>
            <Tab value="listado">
              <i class="pi pi-list" />
              <span>{{ t('events.enrollPaymentTabRoster') }}</span>
            </Tab>
          </TabList>
          <TabPanels>
            <TabPanel value="abono">
        <aside v-if="roster?.evento.requiere_pago" class="bank-account-card">
          <p v-if="roster.evento.metodo_pago" class="pj-muted">{{ roster.evento.metodo_pago }}</p>
          <BankAccountLogos
            v-model="comprobanteForm.cuenta_bancaria_id"
            :accounts="bankAccounts"
          />
        </aside>
        <Message v-if="pendingEnrollment && isEnrollmentModification" severity="warn" :closable="false">
          {{ t('events.enrollChangeRequiresDocument') }}
        </Message>
        <Message v-else-if="pendingEnrollment && summaryAmountToPay > 0" severity="warn" :closable="false">
          {{ t('events.enrollChangeRequiresReceipt') }}
        </Message>
        <Message v-if="inscripcion && !pendingEnrollment" severity="info" :closable="false">
          {{ t('events.inscripcionEstado') }}:
          {{ t(`events.revisionEstado.${inscripcion.estado}`, inscripcion.estado) }}
        </Message>
        <div v-if="pendingEnrollment" class="grand-total">
          <span>{{ t('events.enrollNewValueToPay') }}</span>
          <strong>{{ money(summaryAmountToPay) }}</strong>
        </div>
        <template v-else>
          <div class="payment-summary">
            <div>
              <small>{{ t('events.enrollTotalPay') }}</small>
              <strong>{{ money(paymentSummary.total) }}</strong>
            </div>
            <div>
              <small>{{ t('events.comprobantesTotalConsigned') }}</small>
              <strong>{{ money(paymentSummary.totalConsignado) }}</strong>
            </div>
            <div>
              <small>{{ t('events.comprobantesApprovedTotal') }}</small>
              <strong>{{ money(paymentSummary.totalAprobado) }}</strong>
            </div>
            <div class="payment-summary__balance">
              <small>{{ t('events.comprobantesPendingBalance') }}</small>
              <strong>{{ money(paymentSummary.saldo) }}</strong>
            </div>
          </div>
          <Message v-if="paymentSummary.saldo > 0" severity="warn" :closable="false">
            {{ t('events.comprobantesNewValueRequired', { value: money(suggestedPayment() ?? 0) }) }}
          </Message>
          <Message v-else severity="success" :closable="false">
            {{ t('events.comprobantesValueCovered') }}
          </Message>
        </template>
        <Message v-if="editingReceiptId" severity="info" :closable="false">
          {{ t('events.comprobantesReplacing') }}
        </Message>
        <div v-if="pendingEnrollment ? (isEnrollmentModification || summaryAmountToPay > 0) : paymentSummary.saldo > 0 || editingReceiptId" class="comprobante-form">
          <label class="comprobante-form__value">
            <span>{{ t('events.comprobantesValue') }}</span>
            <InputNumber v-model="comprobanteForm.valor" mode="currency" currency="COP" locale="es-CO" :placeholder="t('events.comprobantesValue')" />
          </label>
          <MediaDocumentsUpload
            :files="receiptDocumentItems"
            :accept="receiptAccept"
            :max-bytes="receiptMaxBytes"
            :busy="uploading || saving"
            :optimize-images="false"
            :title="t('events.comprobantesUpload')"
            :subtitle="t('events.comprobantesDocsSubtitle')"
            :hint="t('events.comprobantesDocsHint')"
            @add="onReceiptFiles"
            @remove="clearReceiptFile"
          />
          <div class="comprobante-form__actions">
            <Button
              v-if="!pendingEnrollment"
              icon="pi pi-upload"
              :label="editingReceiptId ? t('events.comprobantesReplace') : t('events.comprobantesUpload')"
              :loading="uploading"
              @click="uploadComprobante"
            />
            <Button
              v-if="editingReceiptId"
              :label="t('common.cancel')"
              text
              @click="cancelReplacingComprobante"
            />
          </div>
        </div>
            </TabPanel>
            <TabPanel value="historial">
        <section v-if="movementHistory.length" class="movement-history">
          <article v-for="movement in movementHistory" :key="movement.id" class="movement-row">
            <div class="movement-row__main">
              <div>
                <strong>{{ t('events.enrollChangeNumber', { number: movement.numero }) }}</strong>
                <small>{{ t('events.enrollNewValueToPay') }} {{ money(movementResumen(movement).total) }}</small>
                <div class="movement-row__receipts">
                  <span
                    v-for="receipt in receiptsForMovement(movement.id)"
                    :key="receipt.id"
                    class="movement-receipt-status"
                    :data-state="receipt.estado"
                  >
                    {{ money(receipt.valor) }} · {{ receiptEstadoLabel(receipt.estado) }}
                  </span>
                  <span
                    v-if="!receiptsForMovement(movement.id).length"
                    class="movement-receipt-status"
                    data-state="vacio"
                  >
                    {{ t('events.enrollHistoryNoReceipt') }}
                  </span>
                </div>
              </div>
              <div class="movement-row__actions">
                <Button
                  icon="pi pi-list"
                  :label="t('events.enrollHistoryViewDetail')"
                  outlined
                  @click="openMovementDetail(movement)"
                />
              </div>
            </div>
            <ComprobanteComments
              v-for="receipt in receiptsForMovement(movement.id)"
              :key="`movement-comments-${receipt.id}`"
              :comprobante-id="receipt.id"
              :comentarios="receipt.comentarios ?? []"
              @added="onReceiptCommentAdded(receipt.id, $event)"
            />
          </article>
        </section>
        <p v-else class="pj-muted">{{ t('events.enrollHistoryEmpty') }}</p>
            </TabPanel>
            <TabPanel value="listado">
        <section v-if="currentMovement" class="overall-enrollment">
          <div class="overall-table-wrap">
            <table class="overall-table">
              <thead>
                <tr>
                  <th>{{ t('events.enrollParticipant') }}</th>
                  <th>{{ t('events.enrollmentValue') }}</th>
                  <th>{{ t('events.insuranceTitle') }}</th>
                  <th>{{ t('events.revisionAdditionalDetails') }}</th>
                  <th>{{ t('events.enrollTotal') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="participant in currentMovement.snapshot.participantes"
                  :key="`overall-${participant.ref}`"
                >
                  <td>
                    <strong>{{ participant.nombre }}</strong>
                    <small>
                      {{ participantTypeLabel(participant.tipo as ParticipantType) }}
                      · {{ participant.identificacion || '—' }}
                    </small>
                  </td>
                  <td>{{ money(participant.valor_inscripcion) }}</td>
                  <td>{{ money(participant.valor_seguro) }}</td>
                  <td>
                    <details
                      v-if="(participant.servicios || []).length"
                      class="overall-additions"
                    >
                      <summary>
                        <span>{{ money(snapshotServicesTotal(participant)) }}</span>
                        {{ t('events.revisionViewAdditional') }}
                      </summary>
                      <ul>
                        <li v-for="service in participant.servicios" :key="service.clave">
                          <span>{{ service.producto }}</span>
                          <strong>
                            {{ service.cantidad }} × {{ money(service.precio_unitario) }}
                            = {{ money(service.valor_total) }}
                          </strong>
                        </li>
                      </ul>
                    </details>
                    <span v-else class="pj-muted">{{ t('events.revisionNoAdditional') }}</span>
                  </td>
                  <td class="overall-total">{{ money(snapshotParticipantTotal(participant)) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
          <div class="grand-total">
            <span>{{ t('events.enrollUpdatedTotal') }}</span>
            <strong>{{ money(currentMovement.total_nuevo) }}</strong>
          </div>
        </section>
        <p v-else class="pj-muted">{{ t('events.enrollOverallEmpty') }}</p>
            </TabPanel>
          </TabPanels>
        </Tabs>
      </section>

      <footer v-if="currentStep !== 'participantes'" class="enroll-footer">
        <Button :label="t('common.back')" outlined @click="goBack" />
        <Button
          v-if="currentStep === 'resumen'"
          :label="t('events.enrollSaveDraft')"
          icon="pi pi-save"
          outlined
          :loading="savingDraft"
          @click="saveDraft"
        />
        <Button
          v-if="currentStep === 'resumen'"
          :label="t('events.enrollContinueToPayment')"
          icon="pi pi-arrow-right"
          icon-pos="right"
          :disabled="isEnrollmentModification && !summaryRows.length"
          @click="goNext"
        />
        <Button
          v-else-if="pendingEnrollment"
          :label="t('events.enrollWizardSubmit')"
          icon="pi pi-check"
          :loading="saving"
          @click="requestSubmitEnroll"
        />
        <Button v-else :label="t('events.enrollWizardFinish')" icon="pi pi-check" @click="router.push(eventListLocation(route.query.from))" />
      </footer>
    </template>

    <Dialog
      v-model:visible="confirmSendVisible"
      modal
      class="enroll-confirm-dialog"
      :header="t('events.enrollSendConfirmTitle')"
      :style="{ width: 'min(28rem, 94vw)' }"
    >
      <p class="confirm-send__text">{{ t('events.enrollSendConfirm') }}</p>
      <div class="confirm-send__destinos">
        <p class="confirm-send__destinos-label">{{ t('events.judgeNotifyRecipients') }}</p>
        <p v-if="loadingNoticeRecipients" class="confirm-send__destinos-empty">
          {{ t('events.judgeNotifyRecipientsLoading') }}
        </p>
        <ul v-else-if="noticeRecipients.length" class="confirm-send__destinos-list">
          <li v-for="dest in noticeRecipients" :key="dest.email">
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
          @click="confirmSendVisible = false"
        />
        <Button
          :label="t('events.enrollSendConfirmAccept')"
          :loading="saving"
          @click="submitEnroll"
        />
      </template>
    </Dialog>

    <Dialog
      :visible="Boolean(movementDetail)"
      modal
      :header="movementDetail ? t('events.enrollChangeNumber', { number: movementDetail.numero }) : t('events.enrollHistoryTitle')"
      :style="{ width: 'min(52rem, 96vw)' }"
      @update:visible="(open: boolean) => { if (!open) closeMovementDetail() }"
    >
      <div v-if="movementDetail" class="movement-detail">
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
              <tr v-for="row in movementResumen(movementDetail).filas" :key="`${movementDetail.id}-${row.ref}-${row.cambio}`">
                <td :data-label="t('events.enrollParticipant')">
                  <strong>{{ row.nombre }}</strong>
                  <span>{{ participantTypeLabel(row.tipo as ParticipantType) }}</span>
                  <small v-if="movementChangeLabel(row.cambio)" class="summary-change-label">
                    {{ movementChangeLabel(row.cambio) }}
                  </small>
                </td>
                <td :data-label="t('events.enrollmentValue')" :class="{ 'negative-value': row.valor_inscripcion < 0 }">
                  {{ money(row.valor_inscripcion) }}
                </td>
                <td :data-label="t('events.insuranceTitle')" :class="{ 'negative-value': row.valor_seguro < 0 }">
                  {{ money(row.valor_seguro) }}
                </td>
                <td :data-label="t('events.servicesTitle')" :class="{ 'negative-value': row.servicios < 0 }">
                  {{ money(row.servicios) }}
                </td>
                <td :data-label="t('events.enrollNewValueToPay')" class="summary-row-total" :class="{ 'negative-value': row.total < 0 }">
                  {{ money(row.total) }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <div class="grand-total summary-total">
          <div class="summary-total__copy">
            <span>{{ t('events.enrollNewValueToPay') }}</span>
            <div class="movement-row__receipts">
              <span
                v-for="receipt in receiptsForMovement(movementDetail.id)"
                :key="`detail-receipt-${receipt.id}`"
                class="movement-receipt-status"
                :data-state="receipt.estado"
              >
                {{ money(receipt.valor) }} · {{ receiptEstadoLabel(receipt.estado) }}
              </span>
              <span
                v-if="!receiptsForMovement(movementDetail.id).length"
                class="movement-receipt-status"
                data-state="vacio"
              >
                {{ t('events.enrollHistoryNoReceipt') }}
              </span>
            </div>
          </div>
          <div class="summary-total__side">
            <Button
              v-if="receiptsForMovement(movementDetail.id).length"
              icon="pi pi-file"
              :label="t('events.enrollHistoryViewReceipt')"
              @click="openMovementReceipt(movementDetail)"
            />
            <strong>{{ money(movementResumen(movementDetail).total) }}</strong>
          </div>
        </div>
      </div>
    </Dialog>

    <Dialog
      :visible="Boolean(movementReceipt)"
      modal
      :header="movementReceipt ? t('events.enrollChangeNumber', { number: movementReceipt.numero }) : t('events.comprobantesTitle')"
      :style="{ width: 'min(52rem, 96vw)' }"
      @update:visible="(open: boolean) => { if (!open) closeMovementReceipt() }"
    >
      <div v-if="movementReceipt" class="movement-detail">
        <div v-if="movementReceipts.length > 1" class="movement-detail__picker">
          <button
            v-for="receipt in movementReceipts"
            :key="receipt.id"
            type="button"
            :class="{ 'is-active': receipt.id === movementReceiptId }"
            @click="movementReceiptId = receipt.id"
          >
            {{ money(receipt.valor) }}
            · {{ t(`events.comprobanteEstado.${receipt.estado}`, receipt.estado) }}
          </button>
        </div>
        <p v-if="movementReceiptCurrent" class="movement-receipt-status" :data-state="movementReceiptCurrent.estado">
          {{ t(`events.comprobanteEstado.${movementReceiptCurrent.estado}`, movementReceiptCurrent.estado) }}
          · {{ money(movementReceiptCurrent.valor) }}
          <template v-if="receiptAccountLabel(movementReceiptCurrent)">
            · {{ t('events.comprobantesAccount') }}: {{ receiptAccountLabel(movementReceiptCurrent) }}
          </template>
        </p>
        <div v-if="movementReceiptUrl" class="receipt-preview">
          <iframe
            v-if="movementReceiptCurrent && receiptPreviewIsPdf(movementReceiptCurrent)"
            :src="movementReceiptUrl"
            :title="movementReceiptCurrent.archivo_nombre || t('common.view')"
          />
          <img
            v-else
            :src="movementReceiptUrl"
            :alt="movementReceiptCurrent?.archivo_nombre || t('common.view')"
          />
        </div>
        <p v-else class="pj-muted">{{ t('events.comprobantesEmpty') }}</p>
      </div>
    </Dialog>

    <Dialog
      :visible="Boolean(receiptPreview)"
      modal
      :header="receiptPreview?.archivo_nombre || t('events.comprobantesTitle')"
      :style="{ width: 'min(52rem, 96vw)' }"
      @update:visible="(open: boolean) => { if (!open) receiptPreview = null }"
    >
      <div v-if="receiptPreviewUrl" class="receipt-preview">
        <iframe
          v-if="receiptPreview && receiptPreviewIsPdf(receiptPreview)"
          :src="receiptPreviewUrl"
          :title="receiptPreview.archivo_nombre || t('common.view')"
        />
        <img
          v-else
          :src="receiptPreviewUrl"
          :alt="receiptPreview?.archivo_nombre || t('common.view')"
        />
      </div>
    </Dialog>

    <Dialog
      v-model:visible="companionDialog"
      modal
      :header="companionDialogKind === 'pasadia' ? t('events.enrollAddDayPass') : t('events.enrollAddCompanion')"
      :style="{ width: 'min(32rem, 94vw)' }"
    >
      <div class="companion-mode">
        <Button
          :label="t('events.enrollCompanionSelectExisting')"
          :outlined="companionMode !== 'existing'"
          @click="companionMode = 'existing'"
        />
        <Button
          :label="t('events.enrollCompanionCreateNew')"
          :outlined="companionMode !== 'new'"
          @click="companionMode = 'new'"
        />
      </div>
      <div class="companion-form">
        <label v-if="companionMode === 'existing'" class="companion-search">
          <span>{{ t('events.enrollCompanionSearch') }}</span>
          <div ref="companionSearchShell" class="autocomplete-search-shell">
            <AutoComplete
              v-model="selectedCompanionPersona"
              :suggestions="companionCandidates"
              option-label="full_name"
              force-selection
              :loading="searchingCompanions"
              :placeholder="t('events.enrollCompanionSearchHint')"
              @complete="searchCompanionPersonas"
            >
              <template #option="{ option }">
                <div class="companion-option">
                  <strong>{{ option.full_name }}</strong>
                  <small>{{ option.tipo_identificacion }} {{ option.identificacion }}</small>
                </div>
              </template>
            </AutoComplete>
            <button
              type="button"
              :aria-label="t('events.enrollCompanionSearch')"
              @click="focusCompanionSearch"
            >
              <i class="pi pi-search" />
            </button>
          </div>
        </label>
        <template v-else>
          <label><span>{{ t('personas.idType') }}</span><Select v-model="companionForm.tipoIdentificacion" :options="identificationTypeOptions" /></label>
          <label><span>{{ t('events.enrollCompanionDocument') }}</span><InputText v-model="companionForm.identificacion" /></label>
          <label><span>{{ t('personas.firstName') }}</span><InputText v-model="companionForm.nombre1" /></label>
          <label><span>{{ t('personas.secondName') }}</span><InputText v-model="companionForm.nombre2" /></label>
          <label><span>{{ t('personas.lastName') }}</span><InputText v-model="companionForm.apellido1" /></label>
          <label><span>{{ t('personas.secondLastName') }}</span><InputText v-model="companionForm.apellido2" /></label>
          <label><span>{{ t('events.enrollCompanionBirthDate') }}</span><InputText v-model="companionForm.fechaNacimiento" type="date" /></label>
          <label><span>{{ t('personas.sex') }}</span><Select v-model="companionForm.sexo" :options="sexOptions" option-label="label" option-value="value" show-clear /></label>
          <label><span>{{ t('personas.phone') }}</span><InputText v-model="companionForm.telefono" /></label>
          <label><span>{{ t('personas.email') }}</span><InputText v-model="companionForm.correo" type="email" /></label>
        </template>
        <label v-if="companionDialogKind === 'acompanante'">
          <span>{{ t('events.enrollCompanionRelationship') }}</span>
          <InputText v-model="companionForm.parentesco" />
        </label>
        <small v-if="companionDialogKind === 'pasadia'" class="day-pass-hint">
          {{ t('events.enrollDayVisitorHint') }}
        </small>
        <label v-if="companionDialogKind === 'acompanante'" class="minor-check">
          <Checkbox v-model="companionForm.menor" binary :disabled="companionForm.pasadia" />
          {{ t('events.enrollCompanionIsMinor') }}
        </label>
      </div>
      <template #footer>
        <Button :label="t('common.cancel')" text @click="companionDialog = false" />
        <Button :label="t('events.servicesAdd')" icon="pi pi-plus" :loading="savingCompanion" @click="addCompanion" />
      </template>
    </Dialog>

    <Dialog
      v-model:visible="rosterImportDialog"
      modal
      :header="t('events.enrollRosterImportTitle')"
      :style="{ width: 'min(40rem, 94vw)' }"
    >
      <div class="roster-import-dialog">
        <section v-if="rosterImportResult" class="roster-import-summary" aria-live="polite">
          <h3>{{ t('events.enrollRosterSummaryTitle') }}</h3>
          <dl class="roster-import-counts">
            <div>
              <dt>{{ t('events.enrollRosterSummaryCreated') }}</dt>
              <dd>{{ rosterImportResult.created }}</dd>
            </div>
            <div>
              <dt>{{ t('events.enrollRosterSummaryUpdated') }}</dt>
              <dd>{{ rosterImportResult.updated }}</dd>
            </div>
            <div>
              <dt>{{ t('events.enrollRosterSummaryUnchanged') }}</dt>
              <dd>{{ rosterImportResult.unchanged }}</dd>
            </div>
            <div v-if="rosterImportResult.conflicts.length" class="is-warn">
              <dt>{{ t('events.enrollRosterSummaryConflicts') }}</dt>
              <dd>{{ rosterImportResult.conflicts.length }}</dd>
            </div>
            <div v-if="rosterImportResult.errors.length" class="is-error">
              <dt>{{ t('events.enrollRosterSummaryErrors') }}</dt>
              <dd>{{ rosterImportResult.errors.length }}</dd>
            </div>
          </dl>
          <Message v-if="rosterImportResult.conflicts.length" severity="warn">
            <ul class="roster-import-notes">
              <li v-for="conflict in rosterImportResult.conflicts" :key="'c-' + conflict.row">
                {{ conflict.message }}
              </li>
            </ul>
          </Message>
          <Message v-if="rosterImportResult.errors.length" severity="error">
            <ul class="roster-import-notes">
              <li v-for="error in rosterImportResult.errors" :key="'e-' + error.row">
                {{ t('events.enrollRosterRowLabel', { row: error.row }) }}: {{ error.message }}
              </li>
            </ul>
          </Message>
          <Button
            :label="t('events.enrollRosterSummaryDone')"
            icon="pi pi-check"
            @click="closeRosterImportDialog"
          />
        </section>
        <template v-else>
          <p class="roster-import-lead">{{ t('events.enrollRosterImportLead') }}</p>
          <ol class="roster-import-steps">
            <li>
              <span>1</span>
              <p>{{ t('events.enrollRosterImportStep1') }}</p>
            </li>
            <li>
              <span>2</span>
              <p>{{ t('events.enrollRosterImportStep2') }}</p>
            </li>
            <li>
              <span>3</span>
              <p>{{ t('events.enrollRosterImportStep3') }}</p>
            </li>
            <li>
              <span>4</span>
              <p>{{ t('events.enrollRosterImportStep4') }}</p>
            </li>
          </ol>
        </template>
        <Message v-if="rosterTemplateError" severity="error">
          {{ rosterTemplateError }}
        </Message>
        <div class="roster-import-actions">
          <Button
            class="excel-btn excel-btn--template"
            icon="pi pi-file-excel"
            :label="t('events.enrollRosterExcel')"
            :loading="downloadingRoster"
            @click="downloadOfficialRoster"
          />
          <Button
            class="excel-btn excel-btn--import"
            icon="pi pi-upload"
            :label="t('events.enrollRosterImport')"
            :loading="importingRoster"
            @click="pickRosterFile"
          />
        </div>
        <button
          type="button"
          class="roster-dropzone"
          :class="{ 'is-active': rosterDropActive, 'is-busy': importingRoster }"
          :disabled="importingRoster"
          @click="pickRosterFile"
          @dragover="onRosterDragOver"
          @dragleave="onRosterDragLeave"
          @drop="onRosterDropped"
        >
          <i :class="importingRoster ? 'pi pi-spin pi-spinner' : 'pi pi-cloud-upload'" aria-hidden="true" />
          <strong>{{ rosterDropActive ? t('events.enrollRosterDropActive') : t('events.enrollRosterDropTitle') }}</strong>
          <span>{{ t('events.enrollRosterDropHint') }}</span>
        </button>
      </div>
    </Dialog>

    <div v-if="isMobile && currentStep === 'participantes'" class="enroll-dock">
      <div class="enroll-dock__row">
        <Button
          icon="pi pi-user-plus"
          outlined
          :label="t('events.enrollCompanions')"
          @click="openCompanionDialog('acompanante')"
        />
        <Button
          icon="pi pi-ticket"
          outlined
          :label="t('events.enrollDayPasses')"
          @click="openCompanionDialog('pasadia')"
        />
      </div>
      <Button
        class="inscribe-club-btn"
        icon="pi pi-user-plus"
        :label="t('events.enrollInscribeToClub')"
        fluid
        @click="openClubMemberSheet"
      />
      <div class="enroll-dock__row enroll-dock__row--cta">
        <Button
          :label="t('events.enrollSaveDraftShort')"
          icon="pi pi-save"
          outlined
          :loading="savingDraft"
          @click="saveDraft"
        />
        <Button
          :label="t('events.enrollContinueShort')"
          icon="pi pi-arrow-right"
          icon-pos="right"
          @click="goNext"
        />
      </div>
    </div>

    <input
      ref="rosterFileInput"
      type="file"
      accept=".xlsx,.xls,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
      class="roster-file-input"
      @change="onRosterFile"
    />

    <AppStackDrawer
      v-model:visible="clubMemberSheet"
      :position="isMobile ? 'bottom' : 'right'"
    >
      <template #header>
        <div class="club-member-head">
          <img
            v-if="clubLogoUrl"
            class="club-logo-thumb"
            :src="clubLogoUrl"
            :alt="clubOrgName"
          />
          <div>
            <strong>{{ t('events.enrollInscribeToClub') }}</strong>
            <small>{{ clubOrgName || t('events.enrollInscribeToClubLead') }}</small>
          </div>
        </div>
      </template>
      <p class="pj-muted">{{ t('events.enrollInscribeToClubLead') }}</p>
      <div class="club-member-form">
        <label>
          <span>{{ t('personas.idType') }}</span>
          <Select v-model="clubMemberForm.tipoIdentificacion" :options="identificationTypeOptions" />
        </label>
        <label>
          <span>{{ t('personas.idNumber') }}</span>
          <InputText v-model="clubMemberForm.identificacion" />
        </label>
        <label>
          <span>{{ t('personas.firstName') }}</span>
          <InputText v-model="clubMemberForm.nombre1" />
        </label>
        <label>
          <span>{{ t('personas.secondName') }}</span>
          <InputText v-model="clubMemberForm.nombre2" />
        </label>
        <label>
          <span>{{ t('personas.lastName') }}</span>
          <InputText v-model="clubMemberForm.apellido1" />
        </label>
        <label>
          <span>{{ t('personas.secondLastName') }}</span>
          <InputText v-model="clubMemberForm.apellido2" />
        </label>
        <label>
          <span>{{ t('personas.birthDate') }}</span>
          <InputText v-model="clubMemberForm.fechaNacimiento" type="date" />
        </label>
        <label>
          <span>{{ t('personas.sex') }}</span>
          <Select
            v-model="clubMemberForm.sexo"
            :options="sexOptions"
            option-label="label"
            option-value="value"
            show-clear
          />
        </label>
        <label>
          <span>{{ t('personas.phone') }}</span>
          <InputText v-model="clubMemberForm.telefono" />
        </label>
        <label>
          <span>{{ t('personas.email') }}</span>
          <InputText v-model="clubMemberForm.correo" type="email" />
        </label>
        <label class="club-member-form__wide">
          <span>{{ t('personas.address') }}</span>
          <InputText v-model="clubMemberForm.direccion" />
        </label>
      </div>
      <template #footer>
        <Button :label="t('common.cancel')" text @click="clubMemberSheet = false" />
        <Button
          :label="t('common.create')"
          icon="pi pi-check"
          :loading="savingClubMember"
          @click="createClubMember"
        />
      </template>
    </AppStackDrawer>
  </section>
</template>

<style scoped>
.enroll-page { max-width: 100%; }
.enroll-header { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .65rem; margin-bottom: 1rem; }
.enroll-guide-btn { display: inline-flex; align-items: center; gap: .4rem; margin-left: auto; padding: .45rem .75rem; border: 0; border-radius: 999px; background: #ffcc00; color: #071e48; font-weight: 800; cursor: pointer; }
.enroll-guide-btn i { color: #071e48; }
.enroll-stepper { display: flex; flex-wrap: wrap; gap: .35rem; }
.enroll-stepper button { display: flex; align-items: center; gap: .35rem; border: 0; background: transparent; color: var(--pj-text-muted); cursor: pointer; }
.enroll-stepper button span { display: grid; place-items: center; width: 1.5rem; height: 1.5rem; border-radius: 50%; background: var(--pj-bg-elevated); border: 1px solid var(--pj-border); }
.enroll-stepper button.active { color: var(--p-primary-color); font-weight: 700; }
.enroll-stepper button.active span, .enroll-stepper button.done span { color: white; background: var(--p-primary-color); }
.enroll-layout { display: grid; grid-template-columns: minmax(0, 1fr) 18rem; gap: 1rem; align-items: start; }
.enroll-main { display: flex; flex-direction: column; gap: 1rem; min-width: 0; }
.enroll-card, .summary-card { background: var(--pj-bg-elevated); border: 1px solid var(--pj-border); border-radius: 12px; padding: 1rem; min-width: 0; max-width: 100%; }
.section-head { display: flex; justify-content: space-between; gap: .75rem; align-items: center; margin-bottom: .75rem; }
.section-head--tools { align-items: flex-start; flex-wrap: nowrap; }
.section-head__actions { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; justify-content: flex-end; }
.section-head--tools .section-head__actions {
  flex: 0 0 auto;
  flex-wrap: nowrap;
  align-self: flex-start;
  max-width: 100%;
}
.section-head--tools .section-head__actions :deep(.p-button) {
  flex: 0 0 auto;
  white-space: nowrap;
}
.section-head__title { display: flex; align-items: center; gap: .65rem; min-width: 0; }
.section-head--tools .section-head__title { flex: 1 1 auto; align-items: flex-start; }
.section-head--tools .section-head__title > div { min-width: 0; }
.section-head h2, .section-head p { margin: 0; }
.section-head p { color: var(--pj-text-muted); margin-top: .2rem; }
.club-logo-thumb {
  width: 2.35rem;
  height: 2.35rem;
  flex-shrink: 0;
  object-fit: cover;
  border-radius: 50%;
  background: var(--pj-bg);
}
.summary-actions { display: flex; flex-wrap: wrap; gap: .5rem; margin: 0 0 1rem; }
.member-cards { display: flex; flex-direction: column; }
.member-card {
  display: flex;
  flex-direction: column;
  gap: .3rem;
  padding: .4rem 0;
  border-bottom: 1px solid var(--pj-border);
}
.member-card:last-child { border-bottom: 0; padding-bottom: 0; }
.member-card__row {
  display: grid;
  grid-template-columns: auto auto minmax(0, 1fr) minmax(7.2rem, 8.2rem);
  grid-template-rows: auto auto;
  gap: .15rem .45rem;
  align-items: center;
}
.member-switch,
.member-card__avatar { grid-row: 1 / span 2; align-self: center; }
.member-switch {
  width: 1.35rem;
  height: 1.35rem;
  padding: 0;
  border: 2px solid #0b2f6b;
  border-radius: 50%;
  background: #fff;
  opacity: 1;
  cursor: pointer;
}
.member-switch.is-on {
  border-color: #1d4ed8;
  background: #1d4ed8;
  box-shadow: 0 0 0 4px rgba(29, 78, 216, 0.22);
}
.enroll-page--dock { padding-bottom: calc(14.5rem + env(safe-area-inset-bottom, 0px)); }
.summary-excel-actions {
  display: grid;
  margin: 0 0 0.5rem;
}
.summary-excel-actions :deep(.p-button) { width: 100%; }
.roster-import-dialog { display: grid; gap: 1rem; }
.roster-import-summary {
  display: grid;
  gap: 0.85rem;
}
.roster-import-summary h3 {
  margin: 0;
  color: #071e48;
  font-size: 1rem;
}
.roster-import-counts {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(6.5rem, 1fr));
  gap: 0.5rem;
  margin: 0;
}
.roster-import-counts div {
  display: grid;
  gap: 0.15rem;
  padding: 0.65rem 0.55rem;
  border: 1px solid #d7e0ee;
  border-radius: 10px;
  background: #fff;
}
.roster-import-counts dt {
  color: #5b6b82;
  font-size: 0.72rem;
  font-weight: 700;
  text-transform: uppercase;
}
.roster-import-counts dd {
  margin: 0;
  color: #071e48;
  font-size: 1.35rem;
  font-weight: 800;
}
.roster-import-counts .is-warn {
  border-color: #f4d38a;
  background: #fff8e8;
}
.roster-import-counts .is-error {
  border-color: #f0b4b4;
  background: #fff1f1;
}
.roster-import-notes {
  margin: 0;
  padding-left: 1.1rem;
  color: #071e48;
  font-size: 0.85rem;
  line-height: 1.4;
}
.roster-import-lead {
  margin: 0;
  color: #5b6b82;
  font-size: 0.9rem;
  line-height: 1.45;
}
.roster-import-steps {
  display: grid;
  gap: 0.75rem;
  margin: 0;
  padding: 0;
  list-style: none;
}
.roster-import-steps li {
  display: grid;
  grid-template-columns: 1.75rem minmax(0, 1fr);
  gap: 0.7rem;
  align-items: start;
}
.roster-import-steps span {
  display: grid;
  place-items: center;
  width: 1.75rem;
  height: 1.75rem;
  border-radius: 50%;
  background: #217346;
  color: #fff;
  font-size: 0.78rem;
  font-weight: 800;
}
.roster-import-steps p {
  margin: 0;
  color: #071e48;
  font-size: 0.88rem;
  line-height: 1.4;
}
.roster-import-actions {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 0.5rem;
}
.roster-import-actions :deep(.p-button) { width: 100%; }
.roster-dropzone {
  display: grid;
  justify-items: center;
  align-content: center;
  gap: 0.35rem;
  min-height: 7.25rem;
  padding: 1rem 0.85rem;
  border: 1.5px dashed #21a366;
  border-radius: 12px;
  background: color-mix(in srgb, #33c481 12%, #fff);
  color: #071e48;
  cursor: pointer;
  text-align: center;
}
.roster-dropzone:hover,
.roster-dropzone.is-active {
  border-color: #217346;
  background: color-mix(in srgb, #217346 12%, #fff);
}
.roster-dropzone.is-busy {
  cursor: wait;
  opacity: 0.72;
}
.roster-dropzone i {
  font-size: 1.55rem;
  color: #217346;
}
.roster-dropzone strong {
  color: #071e48;
  font-size: 0.92rem;
}
.roster-dropzone span {
  color: #5b6b82;
  font-size: 0.8rem;
}
.excel-btn.excel-btn--template {
  background: #217346;
  border-color: #185c37;
  color: #fff;
}
.excel-btn.excel-btn--template:not(:disabled):hover {
  background: #185c37;
  border-color: #0f4a2a;
  color: #fff;
}
.excel-btn.excel-btn--import {
  background: #33c481;
  border-color: #21a366;
  color: #071e48;
}
.excel-btn.excel-btn--import:not(:disabled):hover {
  background: #21a366;
  border-color: #217346;
  color: #071e48;
}
.enroll-dock {
  position: fixed;
  z-index: 28;
  left: 0.65rem;
  right: 0.65rem;
  bottom: calc(var(--pj-tabbar-clearance, 3.8rem) + 0.4rem);
  display: grid;
  gap: 0.45rem;
  padding: 0.65rem;
  border: 1px solid rgba(11, 47, 107, 0.08);
  border-radius: 16px;
  background: rgba(255, 255, 255, 0.96);
  box-shadow: 0 10px 28px rgba(7, 30, 72, 0.16);
}
.roster-file-input { display: none; }
.enroll-dock > :deep(.p-button) { width: 100%; }
.enroll-dock__row { display: grid; grid-template-columns: 1fr 1fr; gap: 0.45rem; }
.enroll-dock__row--cta { grid-template-columns: minmax(0, 1fr) minmax(0, 1.15fr); }
.enroll-dock__row :deep(.p-button) { width: 100%; }
.member-card__avatar {
  display: grid;
  place-items: center;
  width: 2.15rem;
  height: 2.15rem;
  border-radius: 50%;
  background: #e7f0ff;
  color: #1d4ed8;
  font-size: .62rem;
  font-weight: 800;
}
.member-card__avatar[data-tone="1"] { background: #f3e8ff; color: #7c3aed; }
.member-card__avatar[data-tone="2"] { background: #e7f8ef; color: #15803d; }
.member-card__avatar[data-tone="3"] { background: #fff4cc; color: #a16207; }
.member-card__body { grid-column: 3; grid-row: 2; display: flex; flex-direction: column; gap: .12rem; min-width: 0; }
.member-card__name {
  grid-column: 3 / -1;
  grid-row: 1;
  color: #071e48;
  font-size: .92rem;
  line-height: 1.25;
  white-space: normal;
  overflow: visible;
}
.member-card .discount-select { grid-column: 4; grid-row: 2; }
.member-card__meta { display: flex; flex-wrap: wrap; align-items: center; gap: .15rem .4rem; color: #5b6b82; font-size: .68rem; }
.member-card__meta .status { display: inline-flex; align-items: center; gap: .15rem; font-size: .64rem; }
.member-card__price { color: #071e48; font-weight: 700; }
.member-card .discount-select { width: 100%; min-width: 0; }
.member-card .discount-select :deep(.p-select-label) { font-size: .72rem; }
.member-card :deep(.p-select-label),
.member-card :deep(.p-select-placeholder) { color: var(--p-form-field-color, #071e48); }
.member-card__services { display: grid; gap: .4rem; }
.member-card__service { display: flex; flex-wrap: wrap; align-items: center; gap: .4rem; }
.inscribe-club-btn { min-height: 3.25rem; font-size: 1.08rem; font-weight: 800; }
.table-scroll { overflow-x: auto; }
.enroll-table { width: 100%; border-collapse: collapse; min-width: 860px; font-size: .82rem; }
.enroll-table--day-pass { min-width: 36rem; }
.enroll-table th, .enroll-table td { padding: .55rem; border-bottom: 1px solid var(--pj-border); text-align: left; vertical-align: middle; }
.enroll-table th { font-size: .72rem; color: var(--pj-text-muted); white-space: nowrap; }
.enroll-table tr.muted { opacity: .55; }
.participant-cell { display: flex; gap: .55rem; align-items: center; min-width: 12rem; }
.participant-cell div { display: flex; flex-direction: column; }
.participant-cell small, .service-cell small, .payment-step small, .receipt-row small { color: var(--pj-text-muted); }
.insurance-mark { display: flex; align-items: center; gap: .35rem; }
.insurance-mark .status { display: inline-flex; }
.status { display: block; font-size: .7rem; font-weight: 700; white-space: nowrap; }
.insured { color: #15803d; }
.marked { color: #a16207; }
.uninsured { color: #c2410c; }
.not-required { color: var(--pj-text-muted); }
.not-applicable { display: block; color: var(--pj-text-muted); text-align: center; }
.compact-select { width: 8.5rem; }
.board-role-select { width: 10.5rem; }
.discount-select { width: 10rem; }
.service-cell { display: grid; grid-template-columns: auto minmax(4.5rem, 5.25rem); align-items: center; gap: .3rem; min-width: 6.5rem; }
.service-cell small { grid-column: 1 / -1; text-align: center; }
.service-cell--stack {
  grid-template-columns: max-content;
  justify-content: center;
  justify-items: center;
  min-width: 0;
}
.service-cell--stack small { grid-column: 1; }
.service-toggle { display: inline-flex; align-items: center; gap: .25rem; color: var(--pj-text-muted); font-size: .72rem; }
.days-input { width: 5.25rem; }
.days-input :deep(.p-inputnumber-input) { width: 2.2rem; padding: .35rem .2rem; text-align: center; }
.days-input :deep(.p-inputnumber-button) { width: 1.35rem; padding: 0; }
.summary-card { position: sticky; top: 1rem; }
.summary-card h2 { margin-top: 0; }
.summary-counts { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: .5rem; margin-bottom: 1rem; }
.summary-counts div { display: flex; flex-direction: column; text-align: center; padding: .65rem; border-radius: 8px; background: color-mix(in srgb, var(--p-primary-color) 7%, transparent); }
.summary-counts strong { font-size: 1.25rem; color: var(--p-primary-color); }
.summary-counts span { font-size: .72rem; color: var(--pj-text-muted); }
.summary-card dl { margin: 0; }
.summary-card dl div { display: flex; justify-content: space-between; padding: .35rem 0; }
.summary-card dd { margin: 0; }
.grand-total { display: flex; justify-content: space-between; align-items: center; gap: 1rem; margin: 1rem 0; padding: .85rem; border-radius: 8px; background: color-mix(in srgb, var(--p-primary-color) 10%, transparent); }
.grand-total strong { color: var(--p-primary-color); font-size: 1.3rem; }
.summary-step, .payment-step { width: 100%; max-width: min(62rem, 100%); min-width: 0; margin: 0 auto; }
.summary-table-wrap { overflow-x: auto; max-width: 100%; min-width: 0; margin-top: 1rem; border: 1px solid var(--pj-border); border-radius: 10px; }
.summary-table { width: 100%; min-width: 48rem; border-collapse: collapse; font-size: .84rem; }
.summary-table th { padding: .7rem .75rem; background: color-mix(in srgb, var(--p-primary-color) 5%, #fff); color: var(--pj-text-muted); text-align: left; font-size: .72rem; text-transform: uppercase; }
.summary-table td { padding: .75rem; border-top: 1px solid var(--pj-border); vertical-align: top; }
.summary-table td:first-child { min-width: 13rem; }
.summary-table td:first-child strong, .summary-table td:first-child span, .summary-table td:first-child small { display: block; }
.summary-table td:first-child span { margin-top: .15rem; color: var(--pj-text-muted); font-size: .76rem; }
.summary-change-label { width: fit-content; margin-top: .3rem; padding: .12rem .4rem; border-radius: 999px; background: color-mix(in srgb, var(--p-primary-color) 9%, transparent); color: var(--p-primary-color); font-weight: 700; }
.summary-service-changes { min-width: 11rem; margin: .35rem 0 0; padding-left: 1rem; color: var(--pj-text-muted); font-size: .74rem; }
.summary-row-total { color: var(--p-primary-color); font-weight: 800; white-space: nowrap; }
.negative-value { color: var(--p-red-600); }
.summary-total { max-width: 24rem; margin-left: auto; }
.summary-total:has(.summary-total__side) { max-width: min(100%, 38rem); }
.payment-tabs :deep(.p-tablist-tab-list) {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  width: 100%;
}
.payment-tabs :deep(.p-tab) {
  width: 100%;
  min-width: 0;
  padding-inline: .35rem;
  white-space: normal;
  text-align: center;
  line-height: 1.15;
}
.payment-summary { display: grid; grid-template-columns: repeat(4, minmax(9rem, 1fr)); gap: .65rem; margin: 1rem 0; }
.payment-summary > div { display: flex; flex-direction: column; padding: .75rem; border: 1px solid var(--pj-border); border-radius: 8px; }
.payment-summary strong { font-size: 1.1rem; }
.payment-summary__balance { background: color-mix(in srgb, var(--p-primary-color) 10%, transparent); }
.payment-summary__balance strong { color: var(--p-primary-color); }
.change-list { display: grid; gap: .35rem; margin: .75rem 0; padding-left: 1.2rem; }
.change-list i { margin-right: .3rem; color: var(--p-primary-color); }
.movement-history { display: grid; gap: .65rem; }
.movement-row {
  display: grid;
  gap: .35rem;
  padding: .8rem .9rem;
  border: 1px solid #e6edf5;
  border-radius: 14px;
  background: #fff;
}
.movement-row__main {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: .75rem;
}
.movement-row__main > div:first-child { display: grid; gap: .15rem; min-width: 0; }
.movement-row strong { color: #071e48; }
.movement-row small { color: #5b6b82; }
.movement-row__receipts {
  display: flex;
  flex-wrap: wrap;
  gap: 0.35rem;
  margin-top: 0.35rem;
}
.movement-row__actions { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: .45rem; }
.movement-row :deep(.p-textarea),
.movement-row :deep(.receipt-comment p),
.movement-row :deep(.receipt-comment strong) {
  color: #071e48;
}
.movement-row :deep(.p-textarea::placeholder),
.movement-row :deep(.receipt-comments__empty) {
  color: #5b6b82;
}
.movement-detail { display: grid; gap: .75rem; }
.movement-detail__picker { display: flex; flex-wrap: wrap; gap: .4rem; }
.movement-detail__picker button {
  padding: .35rem .7rem;
  border: 1px solid #d5deea;
  border-radius: 999px;
  background: #fff;
  color: #071e48;
  cursor: pointer;
}
.movement-detail__picker button.is-active { border-color: #1d4ed8; color: #1d4ed8; }
.summary-total__copy {
  display: grid;
  gap: 0.35rem;
  min-width: 0;
}
.summary-total__copy > span {
  color: #5b6b82;
  font-weight: 700;
}
.summary-total__side {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-end;
  gap: 0.55rem;
  flex: 0 0 auto;
}
.movement-receipt-status {
  width: fit-content;
  margin: 0;
  padding: .3rem .7rem;
  border-radius: 999px;
  background: #eef5ff;
  color: #071e48;
  font-size: 0.75rem;
  font-weight: 700;
}
.movement-receipt-status[data-state='pendiente'] { background: #fff7e8; color: #b45309; }
.movement-receipt-status[data-state='aprobado'] { background: #e8f8ef; color: #166534; }
.movement-receipt-status[data-state='rechazado'] { background: #fee2e2; color: #991b1b; }
.movement-receipt-status[data-state='vacio'] { background: #eef2f7; color: #5b6b82; }

.confirm-send__text {
  margin: 0;
  color: #071e48;
  line-height: 1.55;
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

@media (max-width: 720px) {
  .movement-row__main { align-items: stretch; flex-direction: column; }
  .movement-row__actions { justify-content: stretch; }
}
.overall-enrollment { margin-top: 1.25rem; }
.overall-table-wrap { overflow-x: auto; border: 1px solid var(--pj-border); border-radius: 10px; }
.overall-table { width: 100%; min-width: 47rem; border-collapse: collapse; font-size: .82rem; }
.overall-table th { padding: .65rem .75rem; background: color-mix(in srgb, var(--p-primary-color) 5%, #fff); color: var(--pj-text-muted); text-align: left; font-size: .7rem; text-transform: uppercase; }
.overall-table td { padding: .7rem .75rem; border-top: 1px solid var(--pj-border); vertical-align: top; }
.overall-table td:first-child { min-width: 13rem; }
.overall-table td:first-child strong, .overall-table td:first-child small { display: block; }
.overall-table td:first-child small { margin-top: .15rem; color: var(--pj-text-muted); }
.overall-total { color: var(--p-primary-color); font-weight: 800; white-space: nowrap; }
.overall-additions summary { display: flex; align-items: center; gap: .45rem; width: fit-content; padding: .25rem .5rem; border-radius: 6px; background: color-mix(in srgb, var(--p-primary-color) 8%, transparent); color: var(--p-primary-color); cursor: pointer; list-style: none; font-size: .73rem; font-weight: 700; }
.overall-additions summary span { color: var(--pj-text); }
.overall-additions ul { display: grid; gap: .35rem; min-width: 15rem; margin: .45rem 0 0; padding: .55rem; border-radius: 7px; background: color-mix(in srgb, var(--pj-navy) 3%, #fff); list-style: none; }
.overall-additions li { display: flex; justify-content: space-between; gap: .75rem; }
.overall-additions li span { color: var(--pj-text-muted); }
.bank-account-card { display: grid; gap: .7rem; padding: .9rem 1rem; border: 1px solid var(--pj-border); border-radius: 12px; background: color-mix(in srgb, var(--p-primary-color) 5%, transparent); }
.bank-account-card h3 { margin: 0; font-size: 1rem; }
.bank-account-card__list { display: grid; gap: .85rem; }
.bank-account-card__body { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 1rem; align-items: start; }
.bank-account-card dl { display: grid; gap: .4rem; margin: 0; }
.bank-account-card dl > div { display: grid; gap: .1rem; }
.bank-account-card dt { color: var(--pj-text-muted); font-size: .72rem; text-transform: uppercase; letter-spacing: .03em; }
.bank-account-card dd { margin: 0; font-weight: 700; }
.bank-account-card__qr { margin: 0; display: grid; justify-items: center; gap: .35rem; }
.bank-account-card__qr img { width: 8.5rem; height: 8.5rem; object-fit: contain; border-radius: 10px; background: #fff; border: 1px solid var(--pj-border); }
.bank-account-card__qr figcaption { font-size: .72rem; color: var(--pj-text-muted); }
.bank-account-card__pick {
  width: 100%;
  cursor: pointer;
  border: 1px solid var(--pj-border);
  border-radius: 12px;
  background: #fff;
  color: #071e48;
  padding: .85rem 1rem;
  text-align: left;
}
.bank-account-card__pick.is-selected {
  border-color: #0b2f6b;
  box-shadow: 0 0 0 2px color-mix(in srgb, #0b2f6b 22%, transparent);
}
@media (max-width: 700px) {
  .bank-account-card__body { grid-template-columns: 1fr; }
  .bank-account-card__qr { justify-self: start; }
}
.comprobante-form { display: grid; gap: .85rem; }
.comprobante-form__value { display: flex; flex-direction: column; gap: .3rem; max-width: 16rem; }
.comprobante-form__actions { display: flex; flex-wrap: wrap; gap: .5rem; }
.receipt-row { display: grid; grid-template-columns: 1fr auto auto; gap: .75rem; align-items: center; padding: .65rem; border-bottom: 1px solid var(--pj-border); }
.receipt-row > div { display: flex; flex-direction: column; }
.receipt-row__actions { display: flex !important; flex-direction: row !important; align-items: center; gap: .15rem; }
.receipt-row__comments { grid-column: 1 / -1; }
.receipt-preview {
  display: grid;
  place-items: center;
  min-height: 16rem;
}
.receipt-preview img,
.receipt-preview iframe {
  width: 100%;
  max-height: 75vh;
  border: 0;
  border-radius: 12px;
  background: #f8fafc;
}
.receipt-preview img { object-fit: contain; }
.receipt-preview iframe { height: 75vh; }
.movement-receipts { margin: .75rem 0; padding-top: .65rem; border-top: 1px dashed var(--pj-border); }
.movement-receipts h4 { margin: 0 0 .45rem; }
.movement-receipt { display: grid; grid-template-columns: minmax(10rem, 1fr) auto auto; gap: .5rem; align-items: center; padding: .4rem .5rem; border-radius: 7px; background: color-mix(in srgb, var(--p-primary-color) 4%, transparent); }
.movement-receipt + .movement-receipt { margin-top: .35rem; }
.movement-receipt > div:first-child { display: flex; flex-direction: column; }
.movement-receipt small { color: var(--pj-text-muted); }
.enroll-draft-hint { margin: 0.65rem 0 0.45rem; }
.enroll-footer { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 0.5rem; margin: 1rem auto 0; max-width: 62rem; }
.companion-mode { display: flex; gap: .5rem; margin-bottom: 1rem; }
.club-member-head { display: flex; align-items: center; gap: .7rem; min-width: 0; }
.club-member-head > div { display: flex; flex-direction: column; min-width: 0; }
.club-member-head .club-logo-thumb { background: #fff; }
.club-member-form { display: grid; grid-template-columns: 1fr 1fr; gap: .75rem; }
.club-member-form label { display: flex; flex-direction: column; gap: .3rem; }
.club-member-form__wide { grid-column: 1 / -1; }
.companion-form { display: grid; grid-template-columns: 1fr 1fr; gap: .75rem; }
.companion-form label { display: flex; flex-direction: column; gap: .3rem; }
.companion-form .companion-search { grid-column: 1 / -1; }
.autocomplete-search-shell {
  display: flex;
  width: 100%;
  min-width: 0;
  align-items: center;
  overflow: hidden;
  border: 1px solid color-mix(in srgb, var(--p-primary-color) 18%, var(--pj-border));
  border-radius: 999px;
  background: #fff;
  box-shadow: 0 8px 24px rgb(29 78 216 / 8%);
}
.autocomplete-search-shell :deep(.p-autocomplete) { width: 100%; min-width: 0; }
.autocomplete-search-shell :deep(.p-autocomplete-input) {
  width: 100%;
  height: 3rem;
  padding: 0 1rem 0 1.2rem;
  border: 0;
  border-radius: 999px 0 0 999px;
  box-shadow: none;
}
.autocomplete-search-shell > button {
  display: grid;
  flex: 0 0 3rem;
  width: 3rem;
  height: 3rem;
  padding: 0;
  border: 0;
  border-radius: 50%;
  place-items: center;
  background: var(--p-primary-color);
  color: #fff;
  cursor: pointer;
}
.autocomplete-search-shell:focus-within {
  border-color: var(--p-primary-color);
  box-shadow: 0 0 0 3px color-mix(in srgb, var(--p-primary-color) 14%, transparent);
}
.companion-option { display: flex; flex-direction: column; }
.companion-option small { color: var(--pj-text-muted); }
.companion-form .minor-check { grid-column: 1 / -1; flex-direction: row; align-items: center; }
.day-pass-hint { grid-column: 1 / -1; margin-top: -.45rem; color: var(--pj-text-muted); }
@media (max-width: 1000px) {
  .enroll-layout { grid-template-columns: 1fr; }
  .summary-card { position: static; }
  .section-head:not(.section-head--tools) { flex-direction: column; align-items: stretch; }
  .section-head--tools { flex-direction: row; align-items: flex-start; }
  .summary-actions { flex-direction: column; }
  .summary-actions :deep(.p-button) { width: 100%; }
}
@media (max-width: 900px) {
  .summary-card { display: flex; flex-direction: column; }
  .summary-card > h2 { order: 0; }
  .summary-counts { order: 1; }
  .summary-card > dl { order: 2; }
  .summary-card > .grand-total { order: 3; }
  .enroll-draft-hint { order: 4; }
  .summary-excel-actions { order: 5; }
  .summary-counts div:nth-child(1) { background: #e7f0ff; }
  .summary-counts div:nth-child(1) strong { color: #1d4ed8; }
  .summary-counts div:nth-child(2) { background: #e7f8ef; }
  .summary-counts div:nth-child(2) strong { color: #15803d; }
  .summary-counts div:nth-child(3) { background: #f3e8ff; }
  .summary-counts div:nth-child(3) strong { color: #7c3aed; }
  .summary-card .grand-total {
    background: #eef3fb;
    border-radius: 14px;
    padding: .7rem .7rem .7rem .9rem;
  }
  .summary-card .grand-total span { color: #071e48; font-weight: 700; }
  .summary-card .grand-total strong {
    background: #0b2f6b;
    color: #fff;
    border-radius: 12px;
    padding: .55rem .85rem;
    font-size: 1.05rem;
  }
}
@media (max-width: 720px) {
  .summary-table-wrap {
    overflow: visible;
    border: 0;
  }
  .summary-table {
    display: grid;
    min-width: 0;
    gap: 0.75rem;
  }
  .summary-table thead {
    display: none;
  }
  .summary-table tbody {
    display: grid;
    gap: 0.75rem;
  }
  .summary-table tr {
    display: grid;
    gap: 0.2rem;
    padding: 0.85rem;
    border: 1px solid var(--pj-border);
    border-radius: 10px;
    background: color-mix(in srgb, var(--pj-bg) 55%, transparent);
  }
  .summary-table td {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 0.75rem;
    min-width: 0;
    padding: 0.4rem 0;
    border: 0;
  }
  .summary-table td::before {
    content: attr(data-label);
    flex: 0 1 46%;
    color: var(--pj-text-muted);
    font-size: 0.72rem;
    font-weight: 700;
    text-transform: uppercase;
  }
  .summary-table td:first-child {
    flex-direction: column;
    gap: 0.2rem;
    padding-bottom: 0.65rem;
    margin-bottom: 0.25rem;
    border-bottom: 1px solid var(--pj-border);
  }
  .summary-table td:first-child::before {
    display: none;
  }
  .summary-table td:nth-child(4) {
    flex-wrap: wrap;
  }
  .summary-table td:nth-child(4) .summary-service-changes {
    flex-basis: 100%;
    min-width: 0;
    margin-top: 0.25rem;
    padding-left: 1rem;
  }
  .summary-total {
    max-width: 100%;
    margin-left: 0;
  }
  .enroll-footer {
    max-width: 100%;
    flex-wrap: wrap;
    gap: 0.5rem;
  }
  .enroll-footer :deep(.p-button) {
    flex: 1 1 8rem;
  }
}
@media (max-width: 640px) {
  .companion-form,
  .club-member-form { grid-template-columns: 1fr; }
  .payment-summary { grid-template-columns: repeat(2, minmax(8rem, 1fr)); }
}
</style>
