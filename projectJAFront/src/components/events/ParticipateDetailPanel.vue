<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useToast } from 'primevue/usetoast'
import Button from 'primevue/button'
import Dialog from 'primevue/dialog'
import InputNumber from 'primevue/inputnumber'
import InputText from 'primevue/inputtext'
import Message from 'primevue/message'
import Textarea from 'primevue/textarea'
import EventJudgeActivityCard from '@/components/events/EventJudgeActivityCard.vue'
import EventActivityRosterTab from '@/components/events/EventActivityRosterTab.vue'
import BankAccountLogos from '@/components/settings/BankAccountLogos.vue'
import DeadlineCountdownBox from '@/components/events/DeadlineCountdownBox.vue'
import FacebookLinkCopyHint from '@/components/events/FacebookLinkCopyHint.vue'
import EvidenceMediaPreview from '@/components/events/EvidenceMediaPreview.vue'
import MediaGalleryUpload from '@/components/media/MediaGalleryUpload.vue'
import MediaDocumentsUpload from '@/components/media/MediaDocumentsUpload.vue'
import { parseDeadlineMs } from '@/modules/events/deadlineCountdown'
import {
  participationNodeStatus,
  type ParticipationEvalStatus,
} from '@/modules/events/participationNodeStatus'
import { eventsService } from '@/services/eventsService'
import { useAuthStore } from '@/stores/auth'
import { directorCanSee } from '@/modules/events/directorInfoVisibility'
import { isSubeventPreparation } from '@/modules/events/subeventEstado'
import { activityMailNoticeText } from '@/modules/events/activityMailNotice'
import { getApiErrorMessage, resolveFileUrl } from '@/services/api'
import { iconBoxStyle, resolveEventIconColor } from '@/utils/iconVisual'
import { fastImageUrl } from '@/modules/settings/assetUrl'
import type {
  EventoEvidenciaItem,
  EventoValorComprobante,
  JudgeSubevento,
  JudgeTreeNode,
  ParticipationNode,
} from '@/modules/events/types'
import type { CuentaBancaria } from '@/modules/settings/types'
import {
  previewFromEvidenceFile,
  previewFromEvidenceUrl,
  parseEvidenceUrl,
  isFacebookShareLink,
  type EvidencePreview,
} from '@/modules/events/evidencePreview'
import {
  documentKindFromName,
  formatFileSize,
  type MediaDocumentItem,
  type MediaGalleryItem,
} from '@/modules/media/types'

const props = withDefaults(
  defineProps<{
    node: ParticipationNode
    modificacionBloqueada: boolean
    evidenciaById: Record<number, number>
    sheet?: boolean
    open?: boolean
    level?: number
  }>(),
  {
    sheet: false,
    open: true,
    level: 0,
  },
)

const emit = defineEmits<{
  close: []
  changed: []
  'select-subevento': [node: JudgeTreeNode]
  'roster-saved': [payload: { count: number }]
}>()

const { t } = useI18n()
const toast = useToast()
const auth = useAuthStore()

const saving = ref(false)
const confirmSendVisible = ref(false)
const savingDirectorObs = ref(false)
const unlockingEvidence = ref(false)
const editingEvidence = ref(true)
const pendingFile = ref<File | null>(null)
const fileObjectUrl = ref<string | null>(null)
const evidenceForm = ref({
  tipo: 'link',
  titulo: '',
  url: '',
  descripcion: '',
})

const EVIDENCE_MAX_BYTES = 100 * 1024 * 1024

const nowTick = ref(Date.now())
let deadlineTimer: ReturnType<typeof setInterval> | null = null

function toJudgeSubevento(node: ParticipationNode): JudgeSubevento {
  return {
    id: node.id,
    name: node.name,
    descripcion: node.descripcion,
    reglas: node.reglas,
    estado: node.estado,
    image_url: node.image_url,
    icono: node.icono || node.categoria_subevento?.icono || node.tipo_evento?.icono || 'pi pi-flag',
    color: node.color || node.categoria_subevento?.color || node.tipo_evento?.color || null,
    starts_at: node.starts_at,
    ends_at: node.ends_at,
    puntaje_maximo: node.puntaje_maximo,
    requiere_evidencia: node.requiere_evidencia,
    permite_varias_evidencias: node.permite_varias_evidencias,
    max_evidencias: node.max_evidencias,
    tipos_evidencia: node.tipos_evidencia,
    es_calificable: node.es_calificable,
    puntaje_desde_hijos: node.puntaje_desde_hijos,
    puntaje_por_participar: node.puntaje_por_participar,
    criterios_compartidos: node.criterios_compartidos !== false,
    tiempo_estimado_minutos: node.tiempo_estimado_minutos,
    requiere_puesto_entrega: node.requiere_puesto_entrega,
    requiere_tiempo_entrega: node.requiere_tiempo_entrega,
    criterio_tiempo: node.criterio_tiempo,
    modo_captura_tiempo: node.modo_captura_tiempo,
    resultado_esperado: node.resultado_esperado,
    resultado_esperado_etiqueta: node.resultado_esperado_etiqueta,
    mostrar_resultados_participantes: node.mostrar_resultados_participantes !== false,
    visibilidad_director: node.visibilidad_director,
    participantes_min: node.participantes_min,
    participantes_max: node.participantes_max,
    permite_inscribir_no_participantes: node.permite_inscribir_no_participantes,
    fecha_limite_inscripcion: node.fecha_limite_inscripcion,
    participantes_genero: node.participantes_genero,
    participantes_min_m: node.participantes_min_m,
    participantes_max_m: node.participantes_max_m,
    participantes_min_f: node.participantes_min_f,
    participantes_max_f: node.participantes_max_f,
    es_conjunto: node.es_conjunto,
    nivel_conjunto: node.nivel_conjunto,
    rol_conjunto: node.rol_conjunto,
    maneja_fecha_fin: node.maneja_fecha_fin,
    permite_editar_despues_fin: node.permite_editar_despues_fin,
    maneja_penalizaciones: node.maneja_penalizaciones,
    puntos_penalizacion: node.puntos_penalizacion,
    reglas_penalizacion: node.reglas_penalizacion,
    premia_puestos: node.premia_puestos,
    puntos_puesto_1: node.puntos_puesto_1,
    puntos_puesto_2: node.puntos_puesto_2,
    puntos_puesto_3: node.puntos_puesto_3,
    requiere_pago: node.requiere_pago,
    precio: node.precio,
    tipo_evento: node.tipo_evento,
    categoria_subevento: node.categoria_subevento,
    jueces: node.jueces,
    supervisores: node.supervisores,
    criterios: node.criterios,
    archivos: node.archivos ?? [],
    hijos: [],
  }
}

function toJudgeTreeNode(node: ParticipationNode): JudgeTreeNode {
  return {
    id: node.id,
    name: node.name,
    image_url: node.image_url,
    puntaje_obtenido: node.calificacion?.puntaje_obtenido ?? null,
    es_calificable: node.es_calificable,
    requiere_evidencia: node.requiere_evidencia,
    icono: node.icono || node.categoria_subevento?.icono || node.tipo_evento?.icono || 'pi pi-flag',
    color: node.color || node.categoria_subevento?.color || node.tipo_evento?.color || null,
    categoria: directorCanSee(node.visibilidad_director, 'categoria')
      ? node.categoria_subevento?.nombre || null
      : null,
    tipo: directorCanSee(node.visibilidad_director, 'tipo_evento')
      ? node.tipo_evento?.nombre || null
      : null,
    visibilidad_director: node.visibilidad_director,
    puntaje_maximo: directorCanSee(node.visibilidad_director, 'puntaje') ? node.puntaje_maximo : null,
    estado: node.estado,
    hijos: isSubeventPreparation(node.estado) ? [] : (node.hijos || []).map(toJudgeTreeNode),
  }
}

function nodeIcon(node: ParticipationNode): string {
  const icon =
    node.icono?.trim() ||
    node.categoria_subevento?.icono?.trim() ||
    node.tipo_evento?.icono?.trim() ||
    'pi pi-flag'
  return icon.startsWith('pi ') ? icon : `pi ${icon}`
}

function statusMeta(status: ParticipationEvalStatus): { label: string; css: string } {
  if (status === 'calificada' || status === 'inscrito') {
    return {
      label: status === 'inscrito' ? t('events.statusEnrolled') : t('events.statusScored'),
      css: 'is-scored',
    }
  }
  if (status === 'en_revision') {
    return { label: t('events.statusReview'), css: 'is-review' }
  }
  if (status === 'neutral') {
    return { label: '', css: 'is-neutral' }
  }
  return { label: t('events.statusPending'), css: 'is-pending' }
}

const nodeStatus = computed(() => participationNodeStatus(props.node))
const actividad = computed(() => toJudgeSubevento(props.node))
const childNodes = computed(() => (props.node.hijos || []).map(toJudgeTreeNode))
const JUDGE_PHOTO_TITLE = 'Foto del juez'

const clubEvidencias = computed(() =>
  (props.node.evidencias ?? []).filter((item) => item.titulo !== JUDGE_PHOTO_TITLE),
)
const latestEvidence = computed(() => clubEvidencias.value[0] ?? null)
const allowsMultipleEvidencias = computed(() => Boolean(props.node.permite_varias_evidencias))
const maxEvidencias = computed(() => {
  if (!allowsMultipleEvidencias.value) return 1
  return Math.max(2, Number(props.node.max_evidencias || 2))
})
const canAddMoreEvidencias = computed(
  () => clubEvidencias.value.length < maxEvidencias.value,
)

const directorLocked = computed(() =>
  Boolean(props.modificacionBloqueada || props.node.modificacion_bloqueada),
)

const scoredLocked = computed(() => {
  const cal = props.node.calificacion
  if (!cal || cal.es_agregado) return false
  const hasJudge = Boolean((cal.jueces_count ?? 0) > 0 || cal.es_promedio)
  return hasJudge && !cal.permite_editar_evidencia
})

const deadlineLocked = computed(() => {
  if (!props.node.maneja_fecha_fin || props.node.permite_editar_despues_fin) return false
  const end = parseDeadlineMs(props.node.ends_at)
  return end != null && nowTick.value > end
})

const evidenceStateLocked = computed(() => {
  if (props.node.permite_editar_despues_fin) return false
  if (props.node.maneja_fecha_fin) return deadlineLocked.value
  return Boolean(props.node.evidencia_bloqueada)
})

const evidenceLocked = computed(() => evidenceStateLocked.value || scoredLocked.value)

const showEvidenceAddAction = computed(
  () =>
    Boolean(props.node.requiere_evidencia) &&
    allowsMultipleEvidencias.value &&
    !evidenceLocked.value &&
    canAddMoreEvidencias.value &&
    !editingEvidence.value &&
    clubEvidencias.value.length > 0,
)

const showEvidenceSaveAction = computed(
  () =>
    Boolean(props.node.requiere_evidencia) &&
    !evidenceLocked.value &&
    editingEvidence.value &&
    (!allowsMultipleEvidencias.value || canAddMoreEvidencias.value),
)

const showEvidenceFooter = computed(
  () => showEvidenceAddAction.value || showEvidenceSaveAction.value,
)

const RECEIPT_ACCEPT = 'image/jpeg,image/png,image/webp,application/pdf,.jpg,.jpeg,.png,.webp,.pdf'
const RECEIPT_MAX_BYTES = 10 * 1024 * 1024

const uploadingReceipt = ref(false)
const replacingReceiptId = ref<number | null>(null)
const receiptForm = ref<{
  valor: number | null
  archivo: File | null
  cuenta_bancaria_id: number | null
}>({
  valor: null,
  archivo: null,
  cuenta_bancaria_id: null,
})

const showPayment = computed(() => {
  const node = props.node
  return Boolean(
    node.requiere_pago ||
      node.precio != null ||
      (node.cuentas_bancarias?.length ?? 0) > 0 ||
      node.cuenta_bancaria,
  )
})

const bankAccounts = computed<CuentaBancaria[]>(() => {
  const fromList = props.node.cuentas_bancarias ?? []
  if (fromList.length) return fromList
  return props.node.cuenta_bancaria ? [props.node.cuenta_bancaria] : []
})

const paymentLocked = computed(() => {
  const estado = props.node.estado
  return estado === 'cerrado' || estado === 'cancelado'
})

const uploadedReceipts = computed<EventoValorComprobante[]>(() => props.node.comprobantes ?? [])

const receiptDocumentItems = computed<MediaDocumentItem[]>(() => {
  const file = receiptForm.value.archivo
  if (!file) return []
  return [
    {
      id: 'pending-receipt',
      name: file.name,
      sizeLabel: formatFileSize(file.size),
      kind: documentKindFromName(file.name),
    },
  ]
})

function money(value: number | null | undefined): string {
  return Number(value || 0).toLocaleString('es-CO', {
    style: 'currency',
    currency: 'COP',
    maximumFractionDigits: 0,
  })
}

function receiptFileUrl(receipt: EventoValorComprobante): string | null {
  return resolveFileUrl(receipt.archivo_url) || receipt.archivo_url || null
}

function receiptStatusLabel(estado: string): string {
  if (estado === 'pendiente') return t('events.statusReview')
  return t(`events.comprobanteEstado.${estado}`, estado)
}

function receiptChipClass(estado: string): string {
  if (estado === 'pendiente') return 'is-review'
  return `is-${estado}`
}

function hydrateReceiptForm(): void {
  replacingReceiptId.value = null
  receiptForm.value = {
    valor: props.node.precio != null ? Number(props.node.precio) : null,
    archivo: null,
    cuenta_bancaria_id: bankAccounts.value.length === 1 ? bankAccounts.value[0].id : null,
  }
}

function onReceiptFiles(files: File[]): void {
  const file = files[0]
  if (!file) return
  if (file.size > RECEIPT_MAX_BYTES) {
    toast.add({
      severity: 'warn',
      summary: t('common.warning'),
      detail: t('events.comprobantesDocsHint'),
      life: 3500,
    })
    return
  }
  receiptForm.value.archivo = file
}

function clearReceiptFile(): void {
  receiptForm.value.archivo = null
}

function startReplaceReceipt(receipt: EventoValorComprobante): void {
  if (paymentLocked.value || receipt.estado === 'aprobado') return
  replacingReceiptId.value = receipt.id
  receiptForm.value.valor = Number(receipt.valor)
  receiptForm.value.cuenta_bancaria_id = receipt.cuenta_bancaria_id ?? receiptForm.value.cuenta_bancaria_id
  receiptForm.value.archivo = null
}

function cancelReplaceReceipt(): void {
  replacingReceiptId.value = null
  receiptForm.value.archivo = null
  if (props.node.precio != null) receiptForm.value.valor = Number(props.node.precio)
}

async function uploadReceipt(): Promise<void> {
  if (paymentLocked.value) return
  const valor = receiptForm.value.valor
  const archivo = receiptForm.value.archivo
  if (valor == null || valor < 0) {
    toast.add({
      severity: 'warn',
      summary: t('common.warning'),
      detail: t('events.comprobantesValueRequired'),
      life: 3500,
    })
    return
  }
  if (!archivo) {
    toast.add({
      severity: 'warn',
      summary: t('common.warning'),
      detail: t('events.comprobantesFileRequired'),
      life: 3500,
    })
    return
  }
  if (bankAccounts.value.length > 1 && !receiptForm.value.cuenta_bancaria_id) {
    toast.add({
      severity: 'warn',
      summary: t('common.warning'),
      detail: t('events.participatePaymentSelectAccount'),
      life: 3500,
    })
    return
  }

  uploadingReceipt.value = true
  try {
    const payload = {
      valor,
      archivo,
      cuenta_bancaria_id: receiptForm.value.cuenta_bancaria_id,
    }
    const saved = replacingReceiptId.value
      ? await eventsService.replaceValorComprobante(replacingReceiptId.value, payload)
      : await eventsService.uploadValorComprobante(props.node.id, payload)
    toast.add({
      severity: 'success',
      summary: t('common.success'),
      detail: saved.notificaciones?.length
        ? activityMailNoticeText(saved.notificaciones)
        : t(
          replacingReceiptId.value
            ? 'events.comprobantesReplaceSuccess'
            : 'events.comprobantesUploadSuccess',
        ),
      life: saved.notificaciones?.length ? 5500 : 3500,
    })
    hydrateReceiptForm()
    emit('changed')
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
  } finally {
    uploadingReceipt.value = false
  }
}

async function removeReceipt(receipt: EventoValorComprobante): Promise<void> {
  if (paymentLocked.value || receipt.estado === 'aprobado') return
  uploadingReceipt.value = true
  try {
    await eventsService.deleteValorComprobante(receipt.id)
    if (replacingReceiptId.value === receipt.id) cancelReplaceReceipt()
    toast.add({
      severity: 'success',
      summary: t('common.success'),
      detail: t('events.comprobantesDeleteSuccess'),
      life: 3500,
    })
    emit('changed')
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
  } finally {
    uploadingReceipt.value = false
  }
}

const evidenceDeadline = computed(() => {
  if (!props.node.maneja_fecha_fin || !props.node.ends_at) return null
  return parseDeadlineMs(props.node.ends_at)
})

const enrollmentDeadline = computed(() => {
  if (!props.node.fecha_limite_inscripcion) return null
  return parseDeadlineMs(props.node.fecha_limite_inscripcion)
})

const headerCountdowns = computed(() => {
  const items: Array<{
    kind: 'evidence' | 'enroll'
    endIso: string
    label: string
    closedLabel: string
  }> = []
  if (props.node.maneja_fecha_fin && props.node.ends_at) {
    items.push({
      kind: 'evidence',
      endIso: props.node.ends_at,
      label: t('events.evidenceDeadlineLabel'),
      closedLabel: t('events.evidenceDeadlineClosed'),
    })
  }
  if (props.node.fecha_limite_inscripcion) {
    items.push({
      kind: 'enroll',
      endIso: props.node.fecha_limite_inscripcion,
      label: t('events.enrollmentDeadlineLabel'),
      closedLabel: t('events.enrollmentDeadlineClosed'),
    })
  }
  return items
})

const showParticipantesTab = computed(() => {
  const node = props.node
  return (
    node.participantes_min != null ||
    node.participantes_max != null ||
    Boolean(node.permite_inscribir_no_participantes) ||
    Boolean(node.fecha_limite_inscripcion)
  )
})

const hasJudgeScore = computed(() => {
  const cal = props.node.calificacion
  if (!cal) return false
  if ((cal.jueces_count ?? 0) > 0 || cal.es_promedio || cal.es_agregado) return true
  if ((cal.aportes?.length ?? 0) > 0) return true
  if (cal.calificado_por != null || cal.id != null) return true
  return Boolean(cal.tiempo_entrega || cal.puesto_entrega || cal.resultado_obtenido != null)
})

const hasJudgeObservation = computed(() => {
  const cal = props.node.calificacion
  if (!cal) return false
  if ((cal.observaciones_director || '').trim()) return true
  if ((cal.aportes ?? []).some((aporte) => (aporte.observaciones || '').trim())) return true
  const texto = (cal.observaciones || '').trim()
  return Boolean(texto && !cal.es_agregado && !cal.es_promedio)
})

const directorDefaultTab = computed(() => 'info')

const tipoOptions = computed(() => {
  const tipos = props.node.tipos_evidencia || []
  const meta: Record<string, { label: string; icon: string }> = {
    link: { label: t('events.wizard.subEvidenceLink'), icon: 'pi pi-link' },
    pdf: { label: t('events.wizard.subEvidencePdf'), icon: 'pi pi-file-pdf' },
    imagen: { label: t('events.wizard.subEvidenceImage'), icon: 'pi pi-image' },
    audio: { label: t('events.wizard.subEvidenceAudio'), icon: 'pi pi-volume-up' },
    video: { label: t('events.wizard.subEvidenceVideo'), icon: 'pi pi-video' },
  }
  const order = ['link', 'video', 'imagen', 'pdf', 'audio']
  return [...tipos]
    .sort((a, b) => order.indexOf(a) - order.indexOf(b))
    .map((tipo) => ({
      value: tipo,
      label: meta[tipo]?.label || tipo,
      icon: meta[tipo]?.icon || 'pi pi-file',
    }))
})

const usesUrlField = computed(() =>
  ['link', 'video', 'imagen'].includes(evidenceForm.value.tipo),
)

const facebookShareWarn = computed(() => isFacebookShareLink(evidenceForm.value.url))
const showFacebookCopyHint = computed(() => {
  if (!usesUrlField.value || evidenceForm.value.tipo !== 'link') return false
  const url = evidenceForm.value.url.trim()
  return !url || facebookShareWarn.value
})

const needsFile = computed(() => evidenceForm.value.tipo !== 'link')

const acceptForTipo = computed(() => {
  switch (evidenceForm.value.tipo) {
    case 'pdf':
      return '.pdf,application/pdf'
    case 'imagen':
      return 'image/*'
    case 'audio':
      return 'audio/*,.mp3,.wav,.ogg,.m4a,.aac,.flac,.oga,.opus'
    case 'video':
      return 'video/*'
    default:
      return '*/*'
  }
})

const fileHint = computed(() => {
  switch (evidenceForm.value.tipo) {
    case 'pdf':
      return t('events.evidenceFileHintPdf')
    case 'imagen':
      return t('events.evidenceFileHintImage')
    case 'audio':
      return t('events.evidenceFileHintAudio')
    case 'video':
      return t('events.evidenceFileHintVideo')
    default:
      return t('events.evidenceFileHint')
  }
})

function revokeFileObjectUrl(): void {
  if (fileObjectUrl.value) {
    URL.revokeObjectURL(fileObjectUrl.value)
    fileObjectUrl.value = null
  }
}

const evidenceGalleryItems = computed<MediaGalleryItem[]>(() => {
  if (evidenceForm.value.tipo !== 'imagen' || !pendingFile.value || !fileObjectUrl.value) return []
  return [{ id: 'pending', src: fileObjectUrl.value, name: pendingFile.value.name }]
})

const evidenceDocumentItems = computed<MediaDocumentItem[]>(() => {
  if (evidenceForm.value.tipo === 'link' || evidenceForm.value.tipo === 'imagen' || !pendingFile.value) {
    return []
  }
  return [
    {
      id: 'pending',
      name: pendingFile.value.name,
      sizeLabel: formatFileSize(pendingFile.value.size),
      kind: documentKindFromName(pendingFile.value.name),
    },
  ]
})

const livePreview = computed<EvidencePreview | null>(() => {
  if (pendingFile.value && fileObjectUrl.value) {
    return previewFromEvidenceFile(pendingFile.value, fileObjectUrl.value, evidenceForm.value.tipo)
  }
  const url = evidenceForm.value.url.trim()
  if (!url) return null
  return previewFromEvidenceUrl(url, {
    preferredTipo: evidenceForm.value.tipo,
    title: evidenceForm.value.titulo,
  })
})

const savedPreview = computed<EvidencePreview | null>(() => {
  const ev = latestEvidence.value
  if (!ev?.url) return null
  return previewFromEvidenceUrl(ev.url, {
    preferredTipo: ev.tipo,
    title: ev.titulo,
  })
})

function emptyEvidenceForm(): void {
  const defaultTipo = props.node.tipos_evidencia?.[0] || 'link'
  evidenceForm.value = {
    tipo: defaultTipo,
    titulo: '',
    url: '',
    descripcion: '',
  }
  pendingFile.value = null
}

function hydrateEvidenceForm(): void {
  if (allowsMultipleEvidencias.value) {
    emptyEvidenceForm()
    editingEvidence.value = clubEvidencias.value.length === 0 && !evidenceLocked.value
    return
  }
  const latest = latestEvidence.value
  const defaultTipo = props.node.tipos_evidencia?.[0] || 'link'
  evidenceForm.value = {
    tipo: latest?.tipo || defaultTipo,
    titulo: latest?.titulo || '',
    url: latest?.url || '',
    descripcion: latest?.descripcion || '',
  }
  pendingFile.value = null
  editingEvidence.value = !latest && !evidenceLocked.value
}

function previewForEvidence(ev: EventoEvidenciaItem | null): EvidencePreview | null {
  if (!ev?.url) return null
  return previewFromEvidenceUrl(ev.url, {
    preferredTipo: ev.tipo,
    title: ev.titulo,
  })
}

function startDeadlineTicker(): void {
  if (deadlineTimer) return
  deadlineTimer = setInterval(() => {
    nowTick.value = Date.now()
  }, 1000)
}

function stopDeadlineTicker(): void {
  if (!deadlineTimer) return
  clearInterval(deadlineTimer)
  deadlineTimer = null
}

watch(
  () => props.node.id,
  () => {
    hydrateEvidenceForm()
    hydrateReceiptForm()
  },
  { immediate: true },
)

watch(bankAccounts, (accounts) => {
  if (!accounts.length) {
    receiptForm.value.cuenta_bancaria_id = null
    return
  }
  if (accounts.length === 1) {
    receiptForm.value.cuenta_bancaria_id = accounts[0].id
    return
  }
  if (
    receiptForm.value.cuenta_bancaria_id &&
    accounts.some((account) => account.id === receiptForm.value.cuenta_bancaria_id)
  ) {
    return
  }
  receiptForm.value.cuenta_bancaria_id = null
})

watch(
  [evidenceDeadline, enrollmentDeadline],
  ([evidenceEnd, enrollmentEnd]) => {
    if (evidenceEnd != null || enrollmentEnd != null) {
      nowTick.value = Date.now()
      startDeadlineTicker()
    } else {
      stopDeadlineTicker()
    }
  },
  { immediate: true },
)

watch(pendingFile, (file) => {
  revokeFileObjectUrl()
  if (file) fileObjectUrl.value = URL.createObjectURL(file)
})

onBeforeUnmount(() => {
  revokeFileObjectUrl()
  stopDeadlineTicker()
})

function selectEvidenceTipo(tipo: string): void {
  evidenceForm.value.tipo = tipo
  clearPendingFile()
  if (tipo !== 'link') evidenceForm.value.url = ''
}

function startChangeEvidence(): void {
  if (evidenceLocked.value) return
  const latest = latestEvidence.value
  evidenceForm.value = {
    tipo: latest?.tipo || props.node.tipos_evidencia?.[0] || 'link',
    titulo: latest?.titulo || '',
    url: latest?.url || '',
    descripcion: latest?.descripcion || '',
  }
  pendingFile.value = null
  editingEvidence.value = true
}

function startAddEvidence(): void {
  if (evidenceLocked.value || !canAddMoreEvidencias.value) return
  emptyEvidenceForm()
  editingEvidence.value = true
}

function setPendingEvidenceFile(file: File | null): void {
  revokeFileObjectUrl()
  if (file && file.size > EVIDENCE_MAX_BYTES) {
    pendingFile.value = null
    toast.add({
      severity: 'warn',
      summary: t('common.error'),
      detail: t('events.evidenceFileTooLarge'),
      life: 4000,
    })
    return
  }
  pendingFile.value = file
  if (file?.type.startsWith('image/')) {
    fileObjectUrl.value = URL.createObjectURL(file)
  }
  if (file && !evidenceForm.value.titulo) {
    evidenceForm.value.titulo = file.name.replace(/\.[^.]+$/, '')
  }
}

function onEvidenceFiles(files: File[]): void {
  setPendingEvidenceFile(files[0] ?? null)
}

function clearPendingFile(): void {
  revokeFileObjectUrl()
  pendingFile.value = null
}

async function pasteEvidenceUrl(): Promise<void> {
  try {
    const text = (await navigator.clipboard.readText()).trim()
    if (text) evidenceForm.value.url = text
  } catch {
    toast.add({
      severity: 'warn',
      summary: t('common.error'),
      detail: t('events.evidencePasteError'),
      life: 3000,
    })
  }
}

const directorEmail = computed(() => auth.user?.email?.trim() || '')

function evidenceFormIsValid(): boolean {
  if (evidenceForm.value.tipo === 'link' && !evidenceForm.value.url.trim()) {
    toast.add({
      severity: 'warn',
      summary: t('common.error'),
      detail: t('events.evidenceUrlRequired'),
      life: 3000,
    })
    return false
  }

  if (needsFile.value && !pendingFile.value && !evidenceForm.value.url.trim()) {
    toast.add({
      severity: 'warn',
      summary: t('common.error'),
      detail: t('events.evidenceFileRequired'),
      life: 3000,
    })
    return false
  }

  if (pendingFile.value && pendingFile.value.size > EVIDENCE_MAX_BYTES) {
    toast.add({
      severity: 'warn',
      summary: t('common.error'),
      detail: t('events.evidenceFileTooLarge'),
      life: 4000,
    })
    return false
  }

  return true
}

function requestSaveEvidence(): void {
  if (evidenceLocked.value) return
  if (!evidenceFormIsValid()) return
  confirmSendVisible.value = true
}

async function addEvidence(estado: 'enviada' | 'borrador'): Promise<void> {
  if (evidenceLocked.value) return
  if (allowsMultipleEvidencias.value && !canAddMoreEvidencias.value) {
    toast.add({
      severity: 'warn',
      summary: t('common.error'),
      detail: t('events.clubEvidenceLimitReached'),
      life: 3500,
    })
    return
  }
  if (!evidenceFormIsValid()) return

  saving.value = true
  try {
    const rawUrl = evidenceForm.value.url.trim()
    const normalizedUrl = rawUrl ? parseEvidenceUrl(rawUrl)?.href || rawUrl : null
    const saved = await eventsService.createEvidencia(props.node.id, {
      tipo: evidenceForm.value.tipo,
      titulo: evidenceForm.value.titulo || null,
      url: normalizedUrl,
      descripcion: evidenceForm.value.descripcion || null,
      archivo: pendingFile.value,
      estado,
    })
    pendingFile.value = null
    editingEvidence.value = false
    confirmSendVisible.value = false
    if (allowsMultipleEvidencias.value) emptyEvidenceForm()
    toast.add({
      severity: 'success',
      summary: estado === 'borrador' ? t('events.evidenceDraftSaved') : t('events.evidenceSaved'),
      detail: estado === 'borrador'
        ? t('events.evidenceDraftSavedHint')
        : activityMailNoticeText(saved.notificaciones),
      life: 5500,
    })
    emit('changed')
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

async function removeEvidence(item: EventoEvidenciaItem): Promise<void> {
  if (evidenceLocked.value) return
  try {
    await eventsService.removeEvidencia(item.id)
    emit('changed')
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
  }
}

async function unlockEvidenceEdit(): Promise<void> {
  if (evidenceStateLocked.value) return
  unlockingEvidence.value = true
  try {
    await eventsService.unlockDirectorEvidenceEdit(props.node.id)
    toast.add({
      severity: 'success',
      summary: t('common.success'),
      detail: t('events.evidenceEditUnlocked'),
      life: 2500,
    })
    emit('changed')
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
  } finally {
    unlockingEvidence.value = false
  }
}

async function saveDirectorObservacion(observaciones: string): Promise<void> {
  if (!props.node.calificacion || props.node.puntaje_desde_hijos) return
  savingDirectorObs.value = true
  try {
    await eventsService.saveDirectorObservacion(props.node.id, observaciones)
    toast.add({
      severity: 'success',
      summary: t('common.success'),
      detail: t('events.directorObsSaved'),
      life: 2500,
    })
    emit('changed')
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
  } finally {
    savingDirectorObs.value = false
  }
}

function cancelEvidenceEdit(): void {
  pendingFile.value = null
  editingEvidence.value = false
  if (allowsMultipleEvidencias.value) emptyEvidenceForm()
}
</script>

<template>
  <main
    class="panel panel--detail"
    :class="{
      'is-sheet': sheet,
      'is-sheet-open': sheet && open,
    }"
    :style="sheet ? { zIndex: 1081 + level * 2 } : undefined"
  >
    <div v-if="sheet" class="detail-sheet__handle" aria-hidden="true" />
    <button
      v-if="sheet"
      type="button"
      class="detail-sheet__close"
      :aria-label="t('common.close')"
      @click="emit('close')"
    >
      <i class="pi pi-times" />
    </button>

    <header class="detail-head" :class="{ 'has-image': Boolean(node.image_url) }">
      <div class="detail-head__main">
        <div
          class="detail-avatar"
          :style="node.image_url ? undefined : iconBoxStyle(resolveEventIconColor(node))"
        >
          <img
            v-if="fastImageUrl(node.image_url)"
            class="pj-fast-img"
            :src="fastImageUrl(node.image_url) || ''"
            :alt="node.name"
            decoding="async"
          />
          <i v-else :class="nodeIcon(node)" />
        </div>
        <div class="detail-head__copy">
          <div class="detail-head__title-row">
            <h2>{{ node.name }}</h2>
            <span
              v-if="nodeStatus !== 'neutral'"
              class="status-badge"
              :class="statusMeta(nodeStatus).css"
            >
              <i class="pi pi-clock" aria-hidden="true" />
              <span>{{ statusMeta(nodeStatus).label }}</span>
            </span>
          </div>
          <p v-if="node.descripcion && !sheet" class="pj-muted">{{ node.descripcion }}</p>
        </div>
      </div>
      <div class="detail-head__stats">
        <DeadlineCountdownBox
          v-for="box in headerCountdowns"
          :key="box.kind"
          :end-iso="box.endIso"
          :label="box.label"
          :closed-label="box.closedLabel"
          :variant="box.kind"
          :now="nowTick"
        />
        <div class="score-box">
          <i class="pi pi-star score-box__icon" />
          <strong>
            {{ node.calificacion ? node.calificacion.puntaje_obtenido : '—' }}
            <template v-if="directorCanSee(node.visibilidad_director, 'puntaje')">
              /
              {{ node.puntaje_maximo ?? '—' }}
            </template>
          </strong>
          <span>{{ t('events.maxScoreLabel') }}</span>
          <small v-if="node.calificacion?.es_promedio" class="score-box__avg">
            {{
              t('events.judgeResultAverage', {
                count: node.calificacion.jueces_count || node.calificacion.aportes?.length || 0,
              })
            }}
          </small>
        </div>
      </div>
    </header>

    <div class="detail-sheet__body">
      <section v-if="showPayment" class="detail-section payment-section">
        <h3><i class="pi pi-wallet" /> {{ t('events.participatePaymentTitle') }}</h3>
        <p class="hint">{{ t('events.participatePaymentLead') }}</p>
        <div v-if="node.precio != null" class="payment-amount">
          <span>{{ t('events.participatePaymentAmount') }}</span>
          <strong>{{ money(node.precio) }}</strong>
        </div>
        <p v-if="node.metodo_pago" class="hint">{{ node.metodo_pago }}</p>

        <BankAccountLogos
          v-model="receiptForm.cuenta_bancaria_id"
          :accounts="bankAccounts"
          :disabled="paymentLocked"
        />

        <ul v-if="uploadedReceipts.length" class="receipt-list">
          <li v-for="receipt in uploadedReceipts" :key="receipt.id" class="receipt-item">
            <div class="receipt-item__meta">
              <span class="tipo-chip" :class="receiptChipClass(receipt.estado)">
                {{ receiptStatusLabel(receipt.estado) }}
              </span>
              <strong>{{ money(receipt.valor) }}</strong>
              <small v-if="receipt.cuenta_bancaria">
                {{ receipt.cuenta_bancaria.banco || receipt.cuenta_bancaria.nombre }}
                · {{ receipt.cuenta_bancaria.numero_cuenta }}
              </small>
              <a
                v-if="receiptFileUrl(receipt)"
                :href="receiptFileUrl(receipt)!"
                target="_blank"
                rel="noopener"
                class="evidence-link"
              >
                {{ receipt.archivo_nombre || t('events.comprobantesView') }}
                <i class="pi pi-external-link" />
              </a>
            </div>
            <div v-if="!paymentLocked && receipt.estado !== 'aprobado'" class="receipt-item__actions">
              <Button
                size="small"
                text
                icon="pi pi-pencil"
                :label="t('events.comprobantesReplace')"
                :disabled="uploadingReceipt"
                @click="startReplaceReceipt(receipt)"
              />
              <Button
                size="small"
                text
                severity="danger"
                icon="pi pi-trash"
                :label="t('common.delete')"
                :disabled="uploadingReceipt"
                @click="removeReceipt(receipt)"
              />
            </div>
          </li>
        </ul>
        <p v-else class="hint">{{ t('events.participatePaymentEmpty') }}</p>

        <Message v-if="paymentLocked" severity="warn" :closable="false">
          {{ t('events.participatePaymentLocked') }}
        </Message>
        <Message v-else-if="replacingReceiptId" severity="info" :closable="false">
          {{ t('events.comprobantesReplacing') }}
        </Message>

        <div v-if="!paymentLocked" class="comprobante-form">
          <label class="comprobante-form__value">
            <span>{{ t('events.comprobantesValue') }}</span>
            <InputNumber
              v-model="receiptForm.valor"
              mode="currency"
              currency="COP"
              locale="es-CO"
              :min="0"
              class="w-full"
              :placeholder="t('events.comprobantesValue')"
            />
          </label>
          <MediaDocumentsUpload
            :files="receiptDocumentItems"
            :accept="RECEIPT_ACCEPT"
            :max-bytes="RECEIPT_MAX_BYTES"
            :busy="uploadingReceipt"
            :optimize-images="false"
            :title="t('events.comprobantesUpload')"
            :subtitle="t('events.comprobantesDocsSubtitle')"
            :hint="t('events.comprobantesDocsHint')"
            @add="onReceiptFiles"
            @remove="clearReceiptFile"
          />
          <div class="comprobante-form__actions">
            <Button
              icon="pi pi-upload"
              :label="replacingReceiptId ? t('events.comprobantesReplace') : t('events.comprobantesUpload')"
              :loading="uploadingReceipt"
              @click="uploadReceipt"
            />
            <Button
              v-if="replacingReceiptId"
              :label="t('common.cancel')"
              text
              @click="cancelReplaceReceipt"
            />
          </div>
        </div>
      </section>

      <EventJudgeActivityCard
        :actividad="actividad"
        hide-media
        hide-head
        :hidden-tabs="['descripcion', 'categoria']"
        :default-tab="directorDefaultTab"
        :show-calificacion="false"
        :show-resultado="hasJudgeScore"
        :show-observaciones="hasJudgeObservation"
        :show-participantes="showParticipantesTab"
        observaciones-mode="director"
        :resultado="node.calificacion"
        :tip-text="t('events.participateActivityTip')"
        :subeventos="childNodes"
        :evidencia-by-id="evidenciaById"
        :has-club-selected="true"
        :can-edit-director-obs="
          Boolean(
            node.calificacion && !node.puntaje_desde_hijos && !node.calificacion.es_agregado,
          )
        "
        :saving-director-obs="savingDirectorObs"
        @select-subevento="emit('select-subevento', $event)"
        @save-director-obs="saveDirectorObservacion"
      >
        <template #participantes>
          <EventActivityRosterTab
            :actividad-id="node.id"
            :locked="directorLocked"
            @saved="emit('roster-saved', $event)"
          />
        </template>
      </EventJudgeActivityCard>

      <section v-if="node.requiere_evidencia" class="detail-section">
        <h3><i class="pi pi-image" /> {{ t('events.clubEvidenceTitle') }}</h3>
          <p v-if="allowsMultipleEvidencias" class="pj-muted evidence-count">
            {{ t('events.clubEvidenceCount', { count: clubEvidencias.length, max: maxEvidencias }) }}
          </p>

          <template v-if="allowsMultipleEvidencias">
            <div
              v-for="ev in clubEvidencias"
              :key="ev.id"
              class="evidence-preview"
            >
              <div class="evidence-preview__top">
                <div class="evidence-preview__meta">
                  <div class="evidence-preview__tags">
                    <span class="tipo-chip">{{ ev.tipo }}</span>
                    <span v-if="ev.estado === 'borrador'" class="tipo-chip is-draft">
                      {{ t('events.evidenceDraftBadge') }}
                    </span>
                    <span v-else class="tipo-chip is-review">
                      {{ t('events.statusReview') }}
                    </span>
                    <strong>{{ ev.titulo || t('events.evidenceTitle') }}</strong>
                  </div>
                  <p v-if="ev.descripcion" class="pj-muted">
                    {{ ev.descripcion }}
                  </p>
                </div>
                <div v-if="!evidenceLocked" class="evidence-preview__actions">
                  <Button
                    type="button"
                    outlined
                    severity="danger"
                    icon="pi pi-trash"
                    :aria-label="t('common.delete')"
                    @click="removeEvidence(ev)"
                  />
                </div>
              </div>
              <EvidenceMediaPreview :preview="previewForEvidence(ev)" />
            </div>
            <div
              v-if="scoredLocked && !evidenceStateLocked && clubEvidencias.length"
              class="evidence-preview__actions"
            >
              <Button
                type="button"
                outlined
                size="small"
                icon="pi pi-unlock"
                :label="t('events.allowEvidenceEdit')"
                :loading="unlockingEvidence"
                @click="unlockEvidenceEdit"
              />
            </div>
            <p v-if="scoredLocked && !evidenceStateLocked && clubEvidencias.length" class="pj-muted">
              {{ t('events.evidenceScoredLocked') }}
            </p>
            <p v-if="!canAddMoreEvidencias && clubEvidencias.length" class="pj-muted">
              {{ t('events.clubEvidenceLimitReached') }}
            </p>
          </template>

          <div v-else-if="latestEvidence && !editingEvidence" class="evidence-preview">
            <div class="evidence-preview__top">
              <div class="evidence-preview__meta">
                <div class="evidence-preview__tags">
                  <span class="tipo-chip">{{ latestEvidence.tipo }}</span>
                  <span v-if="latestEvidence.estado === 'borrador'" class="tipo-chip is-draft">
                    {{ t('events.evidenceDraftBadge') }}
                  </span>
                  <span v-else class="tipo-chip is-review">
                    {{ t('events.statusReview') }}
                  </span>
                  <strong>{{ latestEvidence.titulo || t('events.evidenceTitle') }}</strong>
                </div>
                <p v-if="latestEvidence.descripcion" class="pj-muted">
                  {{ latestEvidence.descripcion }}
                </p>
              </div>
              <div v-if="!evidenceLocked" class="evidence-preview__actions">
                <Button
                  type="button"
                  outlined
                  icon="pi pi-pencil"
                  :label="t('events.changeEvidence')"
                  @click="startChangeEvidence"
                />
                <Button
                  type="button"
                  outlined
                  severity="danger"
                  icon="pi pi-trash"
                  :aria-label="t('common.delete')"
                  @click="removeEvidence(latestEvidence)"
                />
              </div>
              <div v-else-if="scoredLocked && !evidenceStateLocked" class="evidence-preview__actions">
                <Button
                  type="button"
                  outlined
                  size="small"
                  icon="pi pi-unlock"
                  :label="t('events.allowEvidenceEdit')"
                  :loading="unlockingEvidence"
                  @click="unlockEvidenceEdit"
                />
              </div>
            </div>
            <p v-if="scoredLocked && !evidenceStateLocked && !editingEvidence" class="pj-muted">
              {{ t('events.evidenceScoredLocked') }}
            </p>

            <EvidenceMediaPreview :preview="savedPreview" />
          </div>

          <div
            v-if="evidenceLocked && (!allowsMultipleEvidencias ? !latestEvidence || editingEvidence : !clubEvidencias.length)"
            class="evidence-unlock"
          >
            <p class="pj-muted">
              {{
                  deadlineLocked
                  ? t('events.evidenceDeadlineLocked')
                  : scoredLocked && !evidenceStateLocked
                    ? t('events.evidenceScoredLocked')
                    : t('events.evidenceLocked')
              }}
            </p>
            <Button
              v-if="scoredLocked && !evidenceStateLocked"
              type="button"
              outlined
              size="small"
              icon="pi pi-unlock"
              :label="t('events.allowEvidenceEdit')"
              :loading="unlockingEvidence"
              @click="unlockEvidenceEdit"
            />
          </div>

          <div
            v-else-if="
              !evidenceLocked &&
              editingEvidence &&
              (!allowsMultipleEvidencias || canAddMoreEvidencias)
            "
            class="evidence-form"
          >
            <div v-if="tipoOptions.length" class="tipo-chips" role="group">
              <button
                v-for="opt in tipoOptions"
                :key="opt.value"
                type="button"
                class="tipo-option"
                :data-tipo="opt.value"
                :class="{ 'tipo-option--active': evidenceForm.tipo === opt.value }"
                @click="selectEvidenceTipo(opt.value)"
              >
                <i :class="opt.icon" />
                <span>{{ opt.label }}</span>
              </button>
            </div>
            <p v-else class="pj-muted hint">{{ t('events.evidenceTypesEmpty') }}</p>

            <div v-if="usesUrlField" class="evidence-url">
              <i class="pi pi-link" />
              <InputText
                v-model="evidenceForm.url"
                class="w-full"
                :placeholder="t('events.evidenceUrlPlaceholder')"
              />
              <button type="button" class="evidence-url__paste" @click="pasteEvidenceUrl">
                <i class="pi pi-clipboard" />
                {{ t('events.evidencePaste') }}
              </button>
            </div>
            <Message v-if="facebookShareWarn" severity="warn" :closable="false">
              {{ t('events.evidenceFacebookShareWarn') }}
            </Message>
            <FacebookLinkCopyHint v-if="showFacebookCopyHint" />

            <div v-if="needsFile" class="field">
              <MediaGalleryUpload
                v-if="evidenceForm.tipo === 'imagen'"
                :items="evidenceGalleryItems"
                :max="1"
                :subtitle="t('media.evidenceGallerySubtitle')"
                @add="onEvidenceFiles"
                @remove="clearPendingFile"
              />
              <MediaDocumentsUpload
                v-else
                :files="evidenceDocumentItems"
                :accept="acceptForTipo"
                :max-bytes="EVIDENCE_MAX_BYTES"
                :optimize-images="false"
                :subtitle="t('media.evidenceDocsSubtitle')"
                :hint="fileHint"
                @add="onEvidenceFiles"
                @remove="clearPendingFile"
              />
            </div>

            <div class="evidence-desc">
              <i class="pi pi-file" />
              <Textarea
                v-model="evidenceForm.descripcion"
                rows="3"
                class="w-full"
                auto-resize
                :placeholder="t('events.evidenceDescPlaceholder')"
              />
            </div>

            <EvidenceMediaPreview :preview="livePreview" live />
          </div>

          <ul
            v-if="!allowsMultipleEvidencias && clubEvidencias.length > 1"
            class="evidence-history"
          >
            <li v-for="ev in clubEvidencias.slice(1)" :key="ev.id">
              <span>{{ ev.titulo || ev.tipo }}</span>
              <Button
                v-if="!evidenceLocked"
                type="button"
                icon="pi pi-trash"
                text
                rounded
                severity="danger"
                size="small"
                @click="removeEvidence(ev)"
              />
            </li>
          </ul>
      </section>
    </div>

    <div v-if="showEvidenceFooter" class="evidence-footer">
      <div v-if="showEvidenceAddAction" class="evidence-float">
        <Button
          type="button"
          icon="pi pi-plus"
          :label="t('events.evidenceAdd')"
          :aria-label="t('events.evidenceAdd')"
          @click="startAddEvidence"
        />
      </div>
      <div v-else class="form-actions evidence-float">
        <Button
          v-if="allowsMultipleEvidencias ? clubEvidencias.length > 0 : latestEvidence"
          type="button"
          text
          :label="t('common.cancel')"
          @click="cancelEvidenceEdit"
        />
        <Button
          type="button"
          icon="pi pi-save"
          :label="allowsMultipleEvidencias ? t('events.evidenceAdd') : t('events.saveEvidence')"
          :aria-label="allowsMultipleEvidencias ? t('events.evidenceAdd') : t('events.saveEvidence')"
          :loading="saving"
          :disabled="!tipoOptions.length"
          @click="requestSaveEvidence"
        />
      </div>
    </div>
  </main>

  <Dialog
    v-model:visible="confirmSendVisible"
    modal
    :header="t('events.evidenceSendConfirmTitle')"
    :style="{ width: 'min(28rem, 94vw)' }"
  >
    <p class="confirm-send__text">
      {{
        t('events.evidenceSendConfirm', {
          email: directorEmail || t('events.evidenceSendConfirmFallback'),
        })
      }}
    </p>
    <template #footer>
      <Button
        :label="t('common.cancel')"
        text
        :disabled="saving"
        @click="confirmSendVisible = false"
      />
      <Button
        :label="t('events.evidenceSaveDraft')"
        outlined
        :loading="saving"
        @click="addEvidence('borrador')"
      />
      <Button
        :label="t('events.evidenceSendConfirmAccept')"
        :loading="saving"
        @click="addEvidence('enviada')"
      />
    </template>
  </Dialog>
</template>

<style scoped>
.panel {
  background: var(--pj-bg-elevated);
  border: 1px solid color-mix(in srgb, var(--pj-border) 70%, transparent);
  border-radius: 16px;
  box-shadow: 0 8px 24px color-mix(in srgb, #0f172a 4%, transparent);
  min-height: 28rem;
  color: var(--participate-ink, #071e48);
}

.panel--detail {
  display: flex;
  flex-direction: column;
  padding: 1.1rem 1.2rem 1.25rem;
}

.detail-sheet__body {
  flex: 1 1 auto;
  min-height: 0;
}

.pj-muted {
  color: var(--participate-muted, #5b6b82);
}

.detail-avatar {
  width: 3.1rem;
  height: 3.1rem;
  border-radius: 14px;
  display: grid;
  place-items: center;
  flex-shrink: 0;
  overflow: hidden;
  background: color-mix(in srgb, #2563eb 14%, transparent);
  color: #1d4ed8;
  font-size: 1.25rem;
}

.detail-avatar img {
  width: 100%;
  height: 100%;
  object-fit: cover;
  display: block;
}

.status-badge {
  display: inline-flex;
  align-items: center;
  gap: 0.35rem;
  padding: 0.18rem 0.55rem;
  border-radius: 999px;
  font-size: 0.72rem;
  font-weight: 700;
  white-space: nowrap;
}

.status-badge .pi {
  font-size: 0.95em;
  line-height: 1;
  width: 1em;
}

.status-badge.is-scored {
  background: color-mix(in srgb, #16a34a 14%, transparent);
  color: #15803d;
}

.status-badge.is-review {
  background: color-mix(in srgb, #ea580c 14%, transparent);
  color: #c2410c;
}

.status-badge.is-pending {
  background: color-mix(in srgb, #94a3b8 16%, transparent);
  color: #475569;
}

.detail-head {
  display: flex;
  justify-content: space-between;
  gap: 1rem;
  align-items: flex-start;
  flex-wrap: wrap;
  padding-bottom: 1rem;
  border-bottom: 1px solid color-mix(in srgb, var(--pj-border) 65%, transparent);
}

.detail-head__main {
  display: flex;
  gap: 0.85rem;
  min-width: 0;
}

.detail-head__copy {
  min-width: 0;
}

.detail-head__title-row {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 0.28rem;
}

.detail-head h2 {
  margin: 0;
  font-family: var(--pj-font-sans);
  font-size: 1.25rem;
  font-weight: 700;
  letter-spacing: 0;
  color: var(--participate-ink, #071e48);
}

.detail-head__stats {
  display: flex;
  flex: 1 1 auto;
  align-items: stretch;
  align-self: stretch;
  gap: 0.45rem;
  min-width: 0;
}

.score-box {
  display: flex;
  flex: 1 1 0;
  flex-direction: column;
  justify-content: center;
  align-self: stretch;
  min-width: 0;
  height: auto;
  padding: 0.4rem 0.55rem;
  border-radius: 10px;
  text-align: center;
  background: color-mix(in srgb, var(--pj-navy) 6%, transparent);
  border: 1px solid color-mix(in srgb, var(--pj-navy) 12%, transparent);
}

.score-box__icon,
:deep(.deadline-box__label i) {
  display: none;
}

.detail-section h3 {
  display: flex;
  align-items: center;
  gap: 0.45rem;
}

.score-box strong {
  display: block;
  font-size: 0.92rem;
  color: var(--participate-ink, #071e48);
  line-height: 1.2;
}

.score-box span {
  font-size: 0.62rem;
  color: var(--participate-muted, #5b6b82);
}

.score-box__avg {
  display: block;
  margin-top: 0.15rem;
  font-size: 0.6rem;
  font-weight: 600;
  color: var(--participate-ink, #071e48);
  opacity: 0.85;
}

:deep(.deadline-box) {
  flex: 1 1 0;
  align-self: stretch;
  min-width: 0;
  height: auto;
}

.detail-section {
  margin-top: 1.1rem;
}

.detail-section h3 {
  margin: 0 0 0.65rem;
  font-size: 0.95rem;
  color: var(--participate-ink, #071e48);
}

.hint {
  margin: 0.35rem 0 0;
  font-size: 0.84rem;
  color: var(--participate-muted, #5b6b82);
}

.payment-section {
  display: grid;
  gap: 0.75rem;
}

.payment-amount {
  display: flex;
  justify-content: space-between;
  align-items: baseline;
  gap: 0.75rem;
  padding: 0.7rem 0.9rem;
  border-radius: 12px;
  background: #fff;
  border: 1px solid var(--pj-border);
  color: #071e48;
}

.payment-amount span {
  font-size: 0.78rem;
  color: #5b6b82;
}

.payment-amount strong {
  font-size: 1.05rem;
}

.receipt-list {
  display: grid;
  gap: 0.65rem;
  margin: 0;
  padding: 0;
  list-style: none;
}

.receipt-item {
  display: flex;
  justify-content: space-between;
  gap: 0.75rem;
  padding: 0.75rem 0.85rem;
  border-radius: 12px;
  border: 1px solid var(--pj-border);
  background: #fff;
}

.receipt-item__meta {
  display: flex;
  flex-direction: column;
  gap: 0.2rem;
  min-width: 0;
  color: #071e48;
}

.receipt-item__meta small {
  color: #5b6b82;
}

.receipt-item__actions {
  display: flex;
  flex-direction: column;
  gap: 0.2rem;
  align-items: flex-end;
}

.comprobante-form {
  display: grid;
  gap: 0.75rem;
}

.comprobante-form__value {
  display: grid;
  gap: 0.35rem;
  color: #071e48;
}

.comprobante-form__value span {
  font-size: 0.82rem;
  font-weight: 600;
  color: #071e48;
}

.comprobante-form__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
}

.tipo-chip.is-pendiente {
  background: color-mix(in srgb, #f59e0b 18%, #fff);
  color: #92400e;
}

.tipo-chip.is-aprobado {
  background: color-mix(in srgb, #16a34a 16%, #fff);
  color: #166534;
}

.tipo-chip.is-rechazado {
  background: color-mix(in srgb, #dc2626 16%, #fff);
  color: #991b1b;
}

.evidence-count {
  margin: 0 0 0.65rem;
}

.evidence-preview {
  display: grid;
  gap: 0.75rem;
  padding: 0.9rem 1rem;
  border-radius: 14px;
  border: 1px solid color-mix(in srgb, var(--pj-border) 75%, transparent);
  background: color-mix(in srgb, var(--pj-bg) 70%, transparent);
}

.detail-section .evidence-preview + .evidence-preview {
  margin-top: 0.75rem;
}

.evidence-preview__top {
  display: flex;
  justify-content: space-between;
  gap: 1rem;
}

.evidence-preview__meta {
  display: flex;
  flex-direction: column;
  gap: 0.35rem;
  min-width: 0;
}

.evidence-preview__tags {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.4rem;
}

.evidence-preview__tags .tipo-chip {
  align-self: center;
}

.evidence-preview__tags strong {
  font-size: 0.92rem;
}

.evidence-preview__actions {
  display: flex;
  flex-direction: row;
  flex-shrink: 0;
  gap: 0.4rem;
  align-items: center;
}

.evidence-unlock {
  display: grid;
  gap: 0.65rem;
  justify-items: start;
}

.evidence-unlock .pj-muted {
  margin: 0;
}

.tipo-chip {
  align-self: flex-start;
  padding: 0.12rem 0.45rem;
  border-radius: 999px;
  font-size: 0.7rem;
  font-weight: 700;
  text-transform: uppercase;
  background: color-mix(in srgb, #2563eb 12%, transparent);
  color: #1d4ed8;
}

.tipo-chip.is-draft {
  background: color-mix(in srgb, #f59e0b 18%, transparent);
  color: #b45309;
}

.tipo-chip.is-review {
  background: color-mix(in srgb, #ea580c 16%, transparent);
  color: #c2410c;
}

.confirm-send__text {
  margin: 0;
  color: #071e48;
  line-height: 1.45;
}

:global(html.dark) .confirm-send__text {
  color: var(--pj-text);
}

.tipo-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 0.45rem;
}

.tipo-option {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  padding: 0.45rem 0.75rem;
  border-radius: 10px;
  border: 1px solid color-mix(in srgb, var(--pj-border) 85%, transparent);
  background: #fff;
  color: #071e48;
  font-size: 0.84rem;
  font-weight: 600;
  cursor: pointer;
}

.tipo-option i {
  font-size: 0.95rem;
}

.tipo-option--active {
  border-color: #db2777;
  background: #fde8f4;
  color: #db2777;
}

.tipo-option[data-tipo='video'].tipo-option--active,
.tipo-option[data-tipo='imagen'].tipo-option--active {
  border-color: #2563eb;
  background: #eff6ff;
  color: #1d4ed8;
}

.evidence-url,
.evidence-desc {
  display: flex;
  align-items: center;
  gap: 0.55rem;
  padding: 0.35rem 0.45rem 0.35rem 0.75rem;
  border: 1px solid #d7e0ee;
  border-radius: 14px;
  background: #fff;
}

.evidence-desc {
  align-items: flex-start;
  padding-top: 0.7rem;
}

.evidence-url > i,
.evidence-desc > i {
  color: #94a3b8;
  font-size: 1rem;
}

.evidence-url :deep(.p-inputtext),
.evidence-desc :deep(.p-textarea) {
  border: 0;
  box-shadow: none;
  background: transparent;
  color: #071e48;
}

.evidence-url :deep(.p-inputtext::placeholder),
.evidence-desc :deep(.p-textarea::placeholder) {
  color: #5b6b82;
}

.evidence-url__paste {
  display: inline-flex;
  align-items: center;
  gap: 0.35rem;
  flex: 0 0 auto;
  padding: 0.45rem 0.75rem;
  border: 0;
  border-radius: 10px;
  background: #e8f0fe;
  color: #1d4ed8;
  font: inherit;
  font-weight: 700;
  cursor: pointer;
}

.field--nested {
  margin-top: 0.65rem;
}

.evidence-link {
  display: inline-flex;
  align-items: center;
  gap: 0.35rem;
  font-size: 0.84rem;
  word-break: break-all;
}

.evidence-form {
  display: grid;
  gap: 0.7rem;
}

.field label {
  display: block;
  margin-bottom: 0.25rem;
  font-size: 0.8rem;
  font-weight: 650;
  color: var(--participate-ink, #071e48);
}

.form-actions {
  display: flex;
  justify-content: flex-end;
  gap: 0.45rem;
}

.evidence-footer {
  flex: 0 0 auto;
  position: sticky;
  bottom: 0;
  z-index: 8;
  margin-top: auto;
  padding: 0.55rem 0 0.15rem;
  background: var(--pj-bg-elevated, #fff);
  box-shadow: 0 -12px 18px -16px rgb(15 23 42 / 0.35);
}

.evidence-float {
  display: flex;
  justify-content: flex-end;
  gap: 0.45rem;
}

.evidence-float :deep(.p-button) {
  box-shadow: 0 10px 24px rgb(15 23 42 / 0.18);
}

.evidence-history {
  list-style: none;
  margin: 0.85rem 0 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 0.35rem;
}

.evidence-history li {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 0.4rem 0.55rem;
  border-radius: 8px;
  background: color-mix(in srgb, var(--pj-bg) 70%, transparent);
  font-size: 0.82rem;
}

.w-full {
  width: 100%;
}

@media (max-width: 900px) {
  .panel--detail.is-sheet {
    position: fixed;
    left: 0;
    right: 0;
    bottom: 0;
    display: flex;
    flex-direction: column;
    width: 100%;
    height: calc(100dvh - var(--participate-sheet-gap, 4.75rem));
    max-height: calc(100dvh - var(--participate-sheet-gap, 4.75rem));
    margin: 0;
    padding: 0.55rem 1.05rem calc(1rem + env(safe-area-inset-bottom, 0px));
    overflow: hidden;
    border-radius: 18px 18px 0 0;
    box-shadow: 0 -10px 32px rgb(15 23 42 / 0.22);
    transform: translateY(110%);
    transition: transform 0.28s ease;
    pointer-events: none;
    min-height: 0;
  }

  .panel--detail.is-sheet-open {
    transform: translateY(0);
    pointer-events: auto;
  }

  .panel--detail.is-sheet .detail-head {
    flex: 0 0 auto;
    flex-direction: column;
    gap: 0.75rem;
    padding-right: 0;
    padding-bottom: 0.75rem;
    border-bottom: 0;
    background: var(--pj-bg-elevated);
    z-index: 3;
  }

  .panel--detail.is-sheet .detail-head__main {
    align-items: center;
    width: 100%;
    padding-right: 2.5rem;
  }

  .panel--detail.is-sheet .detail-head.has-image {
    display: grid;
    grid-template-columns: 6.15rem minmax(0, 1fr);
    grid-template-areas:
      'cover copy'
      'cover stats';
    align-items: stretch;
    column-gap: 0.75rem;
    row-gap: 0.55rem;
  }

  .panel--detail.is-sheet .detail-head.has-image .detail-head__main {
    display: contents;
    padding-right: 0;
  }

  .panel--detail.is-sheet .detail-head.has-image .detail-avatar {
    grid-area: cover;
    width: 6.15rem;
    height: auto;
    min-height: 6.15rem;
    align-self: stretch;
    border-radius: 16px;
  }

  .panel--detail.is-sheet .detail-head.has-image .detail-head__copy {
    grid-area: copy;
    align-self: center;
    padding-right: 2.5rem;
  }

  .panel--detail.is-sheet .detail-head.has-image .detail-head__title-row {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    width: 100%;
  }

  .panel--detail.is-sheet .detail-head.has-image .detail-head__stats {
    grid-area: stats;
    width: auto;
  }

  .panel--detail.is-sheet .detail-head h2 {
    font-size: 1.02rem;
    line-height: 1.2;
    text-transform: uppercase;
  }

  .panel--detail.is-sheet .status-badge {
    gap: 0.35rem;
    padding: 0.22rem 0.6rem;
    background: #fff4d6;
    color: #b45309;
  }

  .panel--detail.is-sheet .status-badge .pi {
    font-size: 0.95em;
  }

  .panel--detail.is-sheet .detail-head__stats {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(8rem, 1fr));
    width: 100%;
    gap: 0.55rem;
  }

  .panel--detail.is-sheet :deep(.deadline-box),
  .panel--detail.is-sheet .score-box {
    min-height: 4.4rem;
    padding: 0.7rem 0.75rem;
    border-radius: 14px;
    justify-content: center;
  }

  .panel--detail.is-sheet :deep(.deadline-box) {
    display: flex;
    flex-direction: column;
    align-items: center;
    text-align: center;
  }

  .panel--detail.is-sheet .score-box {
    display: grid;
    grid-template-columns: auto 1fr;
    column-gap: 0.45rem;
    align-content: center;
    text-align: left;
    background: #f8fafc;
    border-color: #e2e8f0;
  }

  .panel--detail.is-sheet .score-box__icon {
    grid-row: 1 / span 2;
    align-self: center;
  }

  .panel--detail.is-sheet .score-box strong,
  .panel--detail.is-sheet .score-box > span {
    grid-column: 2;
  }

  .panel--detail.is-sheet :deep(.deadline-box__label) {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 0.35rem;
    text-transform: none;
    letter-spacing: 0;
    font-size: 0.78rem;
  }

  .panel--detail.is-sheet .score-box__icon,
  .panel--detail.is-sheet :deep(.deadline-box__label i) {
    display: inline-flex;
    font-size: 0.95rem;
  }

  .panel--detail.is-sheet :deep(.deadline-box--expired) {
    background: #fff1f2;
    border-color: #fecdd3;
    color: #e11d48;
  }

  .panel--detail.is-sheet :deep(.judge-activity__tabs) {
    justify-content: safe center;
    flex-wrap: nowrap;
    overflow-x: auto;
    gap: 0.1rem;
    margin: 0 0 0.75rem;
    padding: 0.28rem;
    border-radius: 14px;
  }

  .panel--detail.is-sheet :deep(.judge-activity__tabs > button) {
    flex: 1 1 auto;
    justify-content: center;
    min-width: max-content;
    padding: 0.48rem 0.32rem;
    font-size: 0.78rem;
    text-align: center;
    white-space: nowrap;
  }

  .panel--detail.is-sheet :deep(.meta-list) {
    gap: 0;
  }

  .panel--detail.is-sheet :deep(.meta-list li) {
    padding: 0.55rem 0;
    border-bottom: 1px solid color-mix(in srgb, var(--pj-border) 70%, transparent);
  }

  .panel--detail.is-sheet .tipo-chips {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 0.45rem;
  }

  .panel--detail.is-sheet .tipo-option {
    flex-direction: column;
    justify-content: center;
    gap: 0.35rem;
    min-height: 4.4rem;
    padding: 0.55rem 0.3rem;
    border: 0;
    border-radius: 16px;
    font-size: 0.72rem;
  }

  .panel--detail.is-sheet .tipo-option[data-tipo='link'] {
    background: #fde8f4;
    color: #db2777;
  }

  .panel--detail.is-sheet .tipo-option[data-tipo='pdf'] {
    background: #fee2e2;
    color: #dc2626;
  }

  .panel--detail.is-sheet .tipo-option[data-tipo='imagen'] {
    background: #dcfce7;
    color: #16a34a;
  }

  .panel--detail.is-sheet .tipo-option[data-tipo='audio'],
  .panel--detail.is-sheet .tipo-option[data-tipo='video'] {
    background: #ede9fe;
    color: #7c3aed;
  }

  .panel--detail.is-sheet .evidence-footer {
    position: static;
    padding: 0.45rem 0 0;
    background: var(--pj-bg-elevated, #fff);
  }

  .panel--detail.is-sheet .form-actions,
  .panel--detail.is-sheet .evidence-float {
    display: flex;
    justify-content: stretch;
  }

  .panel--detail.is-sheet .form-actions :deep(.p-button),
  .panel--detail.is-sheet .evidence-float :deep(.p-button) {
    width: 100%;
  }

  .panel--detail.is-sheet .detail-sheet__close {
    top: 0.85rem;
    width: 2.1rem;
    height: 2.1rem;
    border-radius: 999px;
    background: #f1f5f9;
    box-shadow: none;
    color: #334155;
  }

  .panel--detail.is-sheet .detail-sheet__body {
    flex: 1 1 auto;
    min-height: 0;
    overflow-y: auto;
    padding-bottom: 0.75rem;
    -webkit-overflow-scrolling: touch;
  }

  .detail-sheet__handle {
    width: 2.6rem;
    height: 0.28rem;
    margin: 0.15rem auto 0.45rem;
    border-radius: 999px;
    background: color-mix(in srgb, var(--pj-border, #cbd5e1) 80%, #94a3b8);
    flex-shrink: 0;
  }

  .detail-sheet__close {
    position: absolute;
    top: 0.55rem;
    right: 0.75rem;
    z-index: 20;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 2rem;
    height: 2rem;
    margin: 0;
    padding: 0;
    border: 0;
    border-radius: 8px;
    background: var(--pj-bg-elevated);
    box-shadow: 0 0 0 1px color-mix(in srgb, var(--pj-border, #cbd5e1) 80%, transparent);
    color: #1e3a8a;
    cursor: pointer;
    flex-shrink: 0;
  }
}

@media (max-width: 720px) {
  .detail-head,
  .evidence-preview__top {
    flex-direction: column;
  }

  .detail-head__stats {
    flex: 0 0 auto;
    width: 100%;
  }

  .panel--detail.is-sheet .detail-head.has-image {
    flex-direction: unset;
  }

  .panel--detail.is-sheet .detail-head.has-image .detail-head__stats {
    width: auto;
  }

  .evidence-preview__actions {
    align-items: stretch;
    justify-content: flex-end;
  }

  .receipt-item {
    flex-direction: column;
  }

  .receipt-item__actions {
    align-items: stretch;
  }
}
</style>
