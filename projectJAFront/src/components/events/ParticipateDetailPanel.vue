<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useToast } from 'primevue/usetoast'
import Button from 'primevue/button'
import InputText from 'primevue/inputtext'
import Textarea from 'primevue/textarea'
import EventJudgeActivityCard from '@/components/events/EventJudgeActivityCard.vue'
import EventActivityRosterTab from '@/components/events/EventActivityRosterTab.vue'
import MediaGalleryUpload from '@/components/media/MediaGalleryUpload.vue'
import MediaDocumentsUpload from '@/components/media/MediaDocumentsUpload.vue'
import { dateOnly, formatDateOnly } from '@/modules/events/dateUtils'
import {
  participationNodeStatus,
  type ParticipationEvalStatus,
} from '@/modules/events/participationNodeStatus'
import { eventsService } from '@/services/eventsService'
import { directorCanSee } from '@/modules/events/directorInfoVisibility'
import { isSubeventPreparation } from '@/modules/events/subeventEstado'
import { activityMailNoticeText } from '@/modules/events/activityMailNotice'
import { getApiErrorMessage } from '@/services/api'
import { iconBoxStyle, resolveEventIconColor } from '@/utils/iconVisual'
import type {
  EventoEvidenciaItem,
  JudgeSubevento,
  JudgeTreeNode,
  ParticipationNode,
} from '@/modules/events/types'
import {
  previewFromEvidenceFile,
  previewFromEvidenceUrl,
  parseEvidenceUrl,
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

const saving = ref(false)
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

function evidenceDeadlineMs(iso: string | null | undefined): number | null {
  if (!iso) return null
  const instant = new Date(iso)
  if (Number.isNaN(instant.getTime())) return null
  const midnightUtc =
    instant.getUTCHours() === 0 &&
    instant.getUTCMinutes() === 0 &&
    instant.getUTCSeconds() === 0
  const midnightLocal =
    instant.getHours() === 0 &&
    instant.getMinutes() === 0 &&
    instant.getSeconds() === 0
  if (midnightUtc || midnightLocal) {
    const day = dateOnly(iso)
    if (day) {
      day.setHours(23, 59, 59, 999)
      return day.getTime()
    }
  }
  return instant.getTime()
}

function pad2(n: number): string {
  return String(n).padStart(2, '0')
}

const nodeStatus = computed(() => participationNodeStatus(props.node))
const actividad = computed(() => toJudgeSubevento(props.node))
const childNodes = computed(() => (props.node.hijos || []).map(toJudgeTreeNode))
const latestEvidence = computed(() => props.node.evidencias?.[0] ?? null)

const directorLocked = computed(() =>
  Boolean(props.modificacionBloqueada || props.node.modificacion_bloqueada),
)

const scoredLocked = computed(() => {
  const cal = props.node.calificacion
  if (!cal || cal.es_agregado) return false
  const hasJudge = Boolean((cal.jueces_count ?? 0) > 0 || cal.es_promedio)
  return hasJudge && !cal.permite_editar_evidencia
})

const evidenceLocked = computed(() => directorLocked.value || scoredLocked.value)

const deadlineLocked = computed(() => {
  if (!props.node.maneja_fecha_fin || props.node.permite_editar_despues_fin) return false
  const end = evidenceDeadlineMs(props.node.ends_at)
  return end != null && nowTick.value > end
})

const evidenceDeadline = computed(() => {
  if (!props.node.maneja_fecha_fin || !props.node.ends_at) return null
  return evidenceDeadlineMs(props.node.ends_at)
})

const enrollmentDeadline = computed(() => {
  if (!props.node.fecha_limite_inscripcion) return null
  return evidenceDeadlineMs(props.node.fecha_limite_inscripcion)
})

type CountdownBox = {
  expired: boolean
  days: number
  hours: number
  minutes: number
  seconds: number
  label: string
  closedOn: string | null
}

function countdownFrom(
  end: number | null,
  activeLabel: string,
  expiredLabel: string,
  closedOn: string | null,
): CountdownBox | null {
  if (end == null) return null
  const diff = end - nowTick.value
  const dateLabel = closedOn ? formatDateOnly(closedOn) : null
  if (diff <= 0) {
    return {
      expired: true,
      days: 0,
      hours: 0,
      minutes: 0,
      seconds: 0,
      label: expiredLabel,
      closedOn: dateLabel,
    }
  }
  const totalSec = Math.floor(diff / 1000)
  return {
    expired: false,
    days: Math.floor(totalSec / 86400),
    hours: Math.floor((totalSec % 86400) / 3600),
    minutes: Math.floor((totalSec % 3600) / 60),
    seconds: totalSec % 60,
    label: activeLabel,
    closedOn: dateLabel,
  }
}

const headerCountdowns = computed(() => {
  const items: Array<CountdownBox & { kind: 'evidence' | 'enroll' }> = []
  const evidence = countdownFrom(
    evidenceDeadline.value,
    t('events.evidenceDeadlineLabel'),
    t('events.evidenceDeadlineExpired'),
    props.node.ends_at ?? null,
  )
  const enrollment = countdownFrom(
    enrollmentDeadline.value,
    t('events.enrollmentDeadlineLabel'),
    t('events.enrollmentDeadlineExpired'),
    props.node.fecha_limite_inscripcion ?? null,
  )
  if (evidence) items.push({ ...evidence, kind: 'evidence' })
  if (enrollment) items.push({ ...enrollment, kind: 'enroll' })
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

const directorDefaultTab = computed(() => {
  if (hasJudgeScore.value) return 'resultado'
  if (showParticipantesTab.value) return 'participantes'
  return 'info'
})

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

function hydrateEvidenceForm(): void {
  const latest = latestEvidence.value
  const defaultTipo = props.node.tipos_evidencia?.[0] || 'link'
  evidenceForm.value = {
    tipo: latest?.tipo || defaultTipo,
    titulo: latest?.titulo || '',
    url: latest?.url || '',
    descripcion: latest?.descripcion || '',
  }
  pendingFile.value = null
  editingEvidence.value = !latest && !props.modificacionBloqueada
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
  },
  { immediate: true },
)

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

async function addEvidence(): Promise<void> {
  if (evidenceLocked.value) return

  if (evidenceForm.value.tipo === 'link' && !evidenceForm.value.url.trim()) {
    toast.add({
      severity: 'warn',
      summary: t('common.error'),
      detail: t('events.evidenceUrlRequired'),
      life: 3000,
    })
    return
  }

  if (needsFile.value && !pendingFile.value && !evidenceForm.value.url.trim()) {
    toast.add({
      severity: 'warn',
      summary: t('common.error'),
      detail: t('events.evidenceFileRequired'),
      life: 3000,
    })
    return
  }

  if (pendingFile.value && pendingFile.value.size > EVIDENCE_MAX_BYTES) {
    toast.add({
      severity: 'warn',
      summary: t('common.error'),
      detail: t('events.evidenceFileTooLarge'),
      life: 4000,
    })
    return
  }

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
    })
    pendingFile.value = null
    editingEvidence.value = false
    toast.add({
      severity: 'success',
      summary: t('events.evidenceSaved'),
      detail: activityMailNoticeText(saved.notificaciones),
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
  if (directorLocked.value) return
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
          <img v-if="node.image_url" :src="node.image_url" :alt="node.name" />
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
              <i class="pi pi-clock" />
              {{ statusMeta(nodeStatus).label }}
            </span>
          </div>
          <p v-if="node.descripcion && !sheet" class="pj-muted">{{ node.descripcion }}</p>
        </div>
      </div>
      <div class="detail-head__stats">
        <div
          v-for="box in headerCountdowns"
          :key="box.kind"
          class="deadline-box"
          :class="{
            'deadline-box--expired': box.expired,
            'deadline-box--enroll': box.kind === 'enroll' && !box.expired,
          }"
        >
          <span class="deadline-box__label"><i class="pi pi-calendar" /> {{ box.label }}</span>
          <template v-if="box.expired">
            <strong class="deadline-box__expired-text">
              {{
                box.kind === 'enroll'
                  ? t('events.enrollmentDeadlineClosed')
                  : t('events.evidenceDeadlineClosed')
              }}
            </strong>
            <small v-if="box.closedOn" class="deadline-box__date">{{ box.closedOn }}</small>
          </template>
          <div v-else class="deadline-box__digits">
            <span v-if="box.days > 0">
              <strong>{{ box.days }}</strong>
              <small>{{ t('events.evidenceDeadlineDays') }}</small>
            </span>
            <span>
              <strong>{{ pad2(box.hours) }}</strong>
              <small>{{ t('events.evidenceDeadlineHours') }}</small>
            </span>
            <span>
              <strong>{{ pad2(box.minutes) }}</strong>
              <small>{{ t('events.evidenceDeadlineMins') }}</small>
            </span>
            <span>
              <strong>{{ pad2(box.seconds) }}</strong>
              <small>{{ t('events.evidenceDeadlineSecs') }}</small>
            </span>
          </div>
        </div>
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

      <section class="detail-section">
        <h3><i class="pi pi-image" /> {{ t('events.clubEvidenceTitle') }}</h3>

        <template v-if="!node.requiere_evidencia">
          <p class="pj-muted">{{ t('events.noEvidenceRequired') }}</p>
        </template>

        <template v-else>
          <div v-if="latestEvidence && !editingEvidence" class="evidence-preview">
            <div class="evidence-preview__top">
              <div class="evidence-preview__meta">
                <span class="tipo-chip">{{ latestEvidence.tipo }}</span>
                <strong>{{ latestEvidence.titulo || t('events.evidenceTitle') }}</strong>
                <a
                  v-if="latestEvidence.url"
                  :href="latestEvidence.url"
                  target="_blank"
                  rel="noopener"
                  class="evidence-link"
                >
                  {{ latestEvidence.url }}
                  <i class="pi pi-external-link" />
                </a>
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
                  text
                  severity="danger"
                  icon="pi pi-trash"
                  @click="removeEvidence(latestEvidence)"
                />
              </div>
              <div v-else-if="scoredLocked && !directorLocked" class="evidence-preview__actions">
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
            <p v-if="scoredLocked && !directorLocked && !editingEvidence" class="pj-muted">
              {{ t('events.evidenceScoredLocked') }}
            </p>

            <div v-if="savedPreview" class="media-preview">
              <p class="media-preview__label">{{ t('events.evidencePreview') }}</p>
              <div
                v-if="savedPreview.kind === 'youtube' || savedPreview.kind === 'vimeo'"
                class="media-preview__embed"
              >
                <iframe
                  :src="savedPreview.embedSrc"
                  title="video"
                  allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture"
                  allowfullscreen
                />
              </div>
              <img
                v-else-if="savedPreview.kind === 'image'"
                :src="savedPreview.src"
                :alt="savedPreview.title || t('events.evidencePreview')"
                class="media-preview__image"
              />
              <video
                v-else-if="savedPreview.kind === 'video'"
                :src="savedPreview.src"
                class="media-preview__video"
                controls
                preload="metadata"
              />
              <audio
                v-else-if="savedPreview.kind === 'audio'"
                :src="savedPreview.src"
                class="media-preview__audio"
                controls
                preload="metadata"
              />
              <iframe
                v-else-if="savedPreview.kind === 'pdf'"
                :src="savedPreview.embedSrc || savedPreview.src"
                class="media-preview__pdf"
                title="pdf"
              />
              <div v-else class="media-preview__link">
                <div class="media-preview__link-icon">
                  <i class="pi pi-link" />
                </div>
                <div class="media-preview__link-body">
                  <strong>{{ savedPreview.title || savedPreview.host }}</strong>
                  <p class="pj-muted truncate">{{ savedPreview.src }}</p>
                  <a
                    :href="savedPreview.src"
                    target="_blank"
                    rel="noopener"
                    class="media-preview__open"
                  >
                    {{ t('events.judgeOpenEvidence') }}
                    <i class="pi pi-external-link" />
                  </a>
                </div>
              </div>
            </div>
          </div>

          <div v-else-if="evidenceLocked" class="evidence-unlock">
            <p class="pj-muted">
              {{
                deadlineLocked
                  ? t('events.evidenceDeadlineLocked')
                  : scoredLocked && !directorLocked
                    ? t('events.evidenceScoredLocked')
                    : t('events.evidenceLocked')
              }}
            </p>
            <Button
              v-if="scoredLocked && !directorLocked"
              type="button"
              outlined
              size="small"
              icon="pi pi-unlock"
              :label="t('events.allowEvidenceEdit')"
              :loading="unlockingEvidence"
              @click="unlockEvidenceEdit"
            />
          </div>

          <div v-else class="evidence-form">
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

            <div v-if="livePreview" class="media-preview media-preview--live">
              <p class="media-preview__label">{{ t('events.evidencePreview') }}</p>
              <div
                v-if="livePreview.kind === 'youtube' || livePreview.kind === 'vimeo'"
                class="media-preview__embed"
              >
                <iframe
                  :src="livePreview.embedSrc"
                  title="video"
                  allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture"
                  allowfullscreen
                />
              </div>
              <img
                v-else-if="livePreview.kind === 'image'"
                :src="livePreview.src"
                :alt="livePreview.title || t('events.evidencePreview')"
                class="media-preview__image"
              />
              <video
                v-else-if="livePreview.kind === 'video'"
                :src="livePreview.src"
                class="media-preview__video"
                controls
                preload="metadata"
              />
              <audio
                v-else-if="livePreview.kind === 'audio'"
                :src="livePreview.src"
                class="media-preview__audio"
                controls
                preload="metadata"
              />
              <iframe
                v-else-if="livePreview.kind === 'pdf'"
                :src="livePreview.embedSrc || livePreview.src"
                class="media-preview__pdf"
                title="pdf"
              />
              <div v-else class="media-preview__link">
                <div class="media-preview__link-icon">
                  <i class="pi pi-link" />
                </div>
                <div class="media-preview__link-body">
                  <strong>{{ livePreview.title || livePreview.host }}</strong>
                  <p class="pj-muted truncate">{{ livePreview.src }}</p>
                  <span v-if="livePreview.host" class="media-preview__host">{{ livePreview.host }}</span>
                  <a
                    :href="livePreview.src"
                    target="_blank"
                    rel="noopener"
                    class="media-preview__open"
                  >
                    {{ t('events.judgeOpenEvidence') }}
                    <i class="pi pi-external-link" />
                  </a>
                </div>
              </div>
            </div>

            <div class="form-actions">
              <Button
                v-if="latestEvidence"
                type="button"
                text
                :label="t('common.cancel')"
                @click="cancelEvidenceEdit"
              />
              <Button
                type="button"
                icon="pi pi-save"
                :label="t('events.saveEvidence')"
                :loading="saving"
                :disabled="!tipoOptions.length"
                @click="addEvidence"
              />
            </div>
          </div>

          <ul v-if="(node.evidencias?.length ?? 0) > 1" class="evidence-history">
            <li v-for="ev in node.evidencias.slice(1)" :key="ev.id">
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
        </template>
      </section>
    </div>
  </main>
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
  padding: 1.1rem 1.2rem 1.25rem;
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
  padding: 0.18rem 0.55rem;
  border-radius: 999px;
  font-size: 0.72rem;
  font-weight: 700;
  white-space: nowrap;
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
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem;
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
.deadline-box__label i {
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
  display: block;
  margin-bottom: 0.12rem;
  font-size: 0.6rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.03em;
  opacity: 0.9;
}

.deadline-box__digits {
  display: flex;
  justify-content: center;
  gap: 0.3rem;
}

.deadline-box__digits span {
  display: flex;
  flex-direction: column;
  align-items: center;
  min-width: 1.4rem;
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
}

.evidence-preview {
  display: grid;
  gap: 0.75rem;
  padding: 0.9rem 1rem;
  border-radius: 14px;
  border: 1px solid color-mix(in srgb, var(--pj-border) 75%, transparent);
  background: color-mix(in srgb, var(--pj-bg) 70%, transparent);
}

.evidence-preview__top {
  display: flex;
  justify-content: space-between;
  gap: 1rem;
}

.evidence-preview__meta {
  display: flex;
  flex-direction: column;
  gap: 0.3rem;
  min-width: 0;
}

.evidence-preview__actions {
  display: flex;
  flex-direction: column;
  gap: 0.35rem;
  align-items: flex-end;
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

.media-preview {
  display: grid;
  gap: 0.45rem;
  margin-top: 0.35rem;
  padding: 0.75rem;
  border-radius: 12px;
  border: 1px solid color-mix(in srgb, var(--pj-border) 80%, transparent);
  background: color-mix(in srgb, var(--pj-bg) 70%, transparent);
}

.media-preview--live {
  margin-top: 0;
}

.media-preview__label {
  margin: 0;
  font-size: 0.75rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  color: #5b6b82;
}

.media-preview__embed {
  position: relative;
  width: 100%;
  aspect-ratio: 16 / 9;
  border-radius: 10px;
  overflow: hidden;
  background: #0f172a;
}

.media-preview__embed iframe {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  border: 0;
}

.media-preview__image,
.media-preview__video {
  display: block;
  width: 100%;
  max-height: 240px;
  object-fit: contain;
  border-radius: 10px;
  background: color-mix(in srgb, #0f172a 8%, transparent);
}

.media-preview__audio {
  width: 100%;
}

.media-preview__pdf {
  width: 100%;
  height: 220px;
  border: 0;
  border-radius: 10px;
  background: #fff;
}

.media-preview__link {
  display: flex;
  gap: 0.75rem;
  align-items: center;
}

.media-preview__link-body {
  min-width: 0;
  display: grid;
  gap: 0.15rem;
}

.media-preview__link-icon {
  width: 2.75rem;
  height: 2.75rem;
  border-radius: 10px;
  display: grid;
  place-items: center;
  flex-shrink: 0;
  background: color-mix(in srgb, #2563eb 12%, transparent);
  color: #2563eb;
}

.media-preview__host {
  display: inline-block;
  font-size: 0.72rem;
  font-weight: 650;
  color: #2563eb;
}

.media-preview__open {
  display: inline-flex;
  align-items: center;
  gap: 0.3rem;
  margin-top: 0.2rem;
  font-size: 0.82rem;
  font-weight: 650;
  color: #1d4ed8;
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

.truncate {
  margin: 0.15rem 0 0;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  max-width: 28rem;
}

.form-actions {
  display: flex;
  justify-content: flex-end;
  gap: 0.45rem;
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
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: start;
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
    gap: 0.3rem;
    padding: 0.22rem 0.6rem;
    background: #fff4d6;
    color: #b45309;
  }

  .panel--detail.is-sheet .status-badge i {
    font-size: 0.72rem;
  }

  .panel--detail.is-sheet .detail-head__stats {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(8rem, 1fr));
    width: 100%;
    gap: 0.55rem;
  }

  .panel--detail.is-sheet .deadline-box,
  .panel--detail.is-sheet .score-box {
    min-height: 4.4rem;
    padding: 0.7rem 0.75rem;
    border-radius: 14px;
    justify-content: center;
  }

  .panel--detail.is-sheet .deadline-box {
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

  .panel--detail.is-sheet .deadline-box__label {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 0.35rem;
    text-transform: none;
    letter-spacing: 0;
    font-size: 0.78rem;
  }

  .panel--detail.is-sheet .score-box__icon,
  .panel--detail.is-sheet .deadline-box__label i {
    display: inline-flex;
    font-size: 0.95rem;
  }

  .panel--detail.is-sheet .deadline-box--expired {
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

  .panel--detail.is-sheet .form-actions {
    display: block;
  }

  .panel--detail.is-sheet .form-actions :deep(.p-button) {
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
  }
}
</style>
