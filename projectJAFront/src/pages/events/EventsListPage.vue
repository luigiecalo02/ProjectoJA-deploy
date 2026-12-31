<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { useToast } from 'primevue/usetoast'
import Button from 'primevue/button'
import Select from 'primevue/select'
import Dialog from 'primevue/dialog'
import Menu from 'primevue/menu'
import type { MenuItem } from 'primevue/menuitem'
import Paginator from 'primevue/paginator'
import PageLoader from '@/components/PageLoader.vue'
import AppSearchField from '@/components/AppSearchField.vue'
import EventChildrenAccordion from '@/components/events/EventChildrenAccordion.vue'
import EventBannerCard from '@/components/events/EventBannerCard.vue'
import CampamentoBannerCard from '@/components/events/CampamentoBannerCard.vue'
import EventEstadoSelect from '@/components/events/EventEstadoSelect.vue'
import { eventsService } from '@/services/eventsService'
import { getApiErrorMessage, isNetworkError, resolveFileUrl } from '@/services/api'
import { fastImageUrl } from '@/modules/settings/assetUrl'
import { usePermission } from '@/composables/usePermission'
import { usePageChrome, type PageChromeAction } from '@/composables/usePageChrome'
import { useAuthStore } from '@/stores/auth'
import { useFieldModeStore } from '@/stores/fieldMode'
import type { ClubEvent, TipoEvento } from '@/modules/events/types'
import type { PaginationMeta } from '@/types/api'
import {
  TIPO_CLUB,
  TIPOS_HIJO_CLUB,
} from '@/modules/organizaciones/types'
import { audienceKeyFromTipo } from '@/modules/events/audienceTipo'
import { cssColor } from '@/utils/color'
import { iconBoxStyle, resolveEventIconColor } from '@/utils/iconVisual'
import { summarizeEventPack, type FieldEventSummary } from '@/modules/fieldMode/packSummary'
import { rememberEventIntro, rememberEventIntros } from '@/modules/events/eventIntroLogo'
const ESTADOS_ACTIVOS = ['publicado', 'en_proceso'] as const

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const isCampamentos = computed(() => route.name === 'campamentos')
const toast = useToast()
const { can, canCatalog } = usePermission()
const auth = useAuthStore()
const fieldMode = useFieldModeStore()
const canCreateEvent = computed(
  () => (can('events.create') || can('events.create_organization')) && fieldMode.online,
)
const canPrepareField = computed(() => can('events.evaluate'))
const usingOfflinePack = ref(false)
const packSummaries = ref<Record<number, FieldEventSummary>>({})
const packSummaryTarget = ref<FieldEventSummary | null>(null)
const packSummaryVisible = computed({
  get: () => packSummaryTarget.value !== null,
  set: (value: boolean) => {
    if (!value) packSummaryTarget.value = null
  },
})

usePageChrome(() => {
  const actions: PageChromeAction[] = []
  if (canCreateEvent.value) {
    actions.push({
      key: 'new',
      label: t('events.new'),
      icon: 'pi pi-plus',
      floatOnMobile: true,
      onClick: () => void router.push({ name: 'events.create' }),
    })
  }
  return {
    title: isCampamentos.value ? t('campamentos.title') : t('events.title'),
    subtitle: isCampamentos.value ? t('campamentos.subtitle') : t('events.subtitle'),
    actions,
  }
})

const events = ref<ClubEvent[]>([])
const loading = ref(false)
const pagination = ref<PaginationMeta | null>(null)
const deleteTarget = ref<ClubEvent | null>(null)
const deleting = ref(false)
const menuRefs = ref<Record<number, InstanceType<typeof Menu> | null>>({})
const menuEventId = ref<number | null>(null)
const expandedChildren = ref<Set<number>>(new Set())

const deleteDialogVisible = computed({
  get: () => deleteTarget.value !== null,
  set: (value: boolean) => {
    if (!value) deleteTarget.value = null
  },
})

const VIEW_STORAGE_KEY = 'pj.events.listView'

function readViewMode(): 'tree' | 'banner' {
  try {
    return localStorage.getItem(VIEW_STORAGE_KEY) === 'tree' ? 'tree' : 'banner'
  } catch {
    return 'banner'
  }
}

const isEventsAdmin = computed(() => {
  const roles = auth.user?.roles ?? []
  return (
    Boolean(auth.user?.is_super || auth.user?.is_admin) ||
    roles.includes('super_admin') ||
    roles.includes('admin')
  )
})

const viewMode = ref<'tree' | 'banner'>(readViewMode())
const listView = computed(() => (isCampamentos.value || !isEventsAdmin.value ? 'banner' : viewMode.value))

watch(viewMode, (mode) => {
  if (!isEventsAdmin.value) return
  try {
    localStorage.setItem(VIEW_STORAGE_KEY, mode)
  } catch {
    /* ignore */
  }
})

const filters = reactive({
  search: '',
  estado: 'todos',
  audiencia: 'todos',
  tipo_evento: 'todos' as 'todos' | number,
  fecha: 'proximos',
  page: 1,
  per_page: 20,
})

const tiposEvento = ref<TipoEvento[]>([])

const estadoFilterOptions = computed(() => [
  { label: t('events.filterEstadoTodos'), value: 'todos' },
  { label: t('events.estadoPublicado'), value: 'publicado' },
  { label: t('events.estadoEnProceso'), value: 'en_proceso' },
  { label: t('events.estadoBorrador'), value: 'borrador' },
  { label: t('events.estadoCerrado'), value: 'cerrado' },
  { label: t('events.estadoCancelado'), value: 'cancelado' },
])

const audienciaFilterOptions = computed(() => [
  { label: t('events.filterAudienciaTodos'), value: 'todos' },
  { label: t('events.audienceConquistadores'), value: 'conquistadores' },
  { label: t('events.audienceAventureros'), value: 'aventureros' },
  { label: t('events.audienceGuias'), value: 'guias_mayores' },
  { label: t('events.audienceLibre'), value: 'libre' },
])

const tipoEventoFilterOptions = computed(() => [
  { label: t('events.filterTipoEventoTodos'), value: 'todos' as const },
  ...tiposEvento.value.map((tipo) => ({ label: tipo.nombre, value: tipo.id })),
])

const fechaFilterOptions = computed(() => [
  { label: t('events.filterFechaProximos'), value: 'proximos' },
  { label: t('events.filterFechaPasados'), value: 'pasados' },
  { label: t('events.filterFechaTodos'), value: 'todos' },
])

const rangeLabel = computed(() => {
  const total = pagination.value?.total ?? events.value.length
  if (!total) return t('events.showingEmpty')
  const from = ((pagination.value?.current_page ?? 1) - 1) * (pagination.value?.per_page ?? filters.per_page) + 1
  const to = Math.min(from + (pagination.value?.per_page ?? filters.per_page) - 1, total)
  return t('events.showingRange', { from, to, total })
})

const pageCount = computed(() => {
  if (pagination.value?.last_page != null) return pagination.value.last_page
  const total = events.value.length
  if (!total) return 1
  return Math.ceil(total / filters.per_page)
})

const showPaginator = computed(() => pageCount.value > 2)

const isClubDirectorContext = computed(() => {
  const ctx = auth.contexto
  if (!ctx?.organizacion_id) return false
  const tipoId = ctx.tipo_organizacion_id
  const isClubTipo =
    tipoId === TIPO_CLUB ||
    (tipoId != null && (TIPOS_HIJO_CLUB as readonly number[]).includes(tipoId))
  const role = (ctx.rol_name || '').toLowerCase()
  return isClubTipo && (role === 'director' || role === 'subdirector')
})

function canEnroll(event: ClubEvent): boolean {
  const start = new Date(event.starts_at)
  const enrollmentClosed =
    !Number.isNaN(start.getTime()) &&
    Date.now() >
      new Date(start.getFullYear(), start.getMonth(), start.getDate(), 23, 59, 59, 999).getTime()

  return (
    isClubDirectorContext.value &&
    !!event.permite_inscripcion_club &&
    event.estado === 'publicado' &&
    !enrollmentClosed
  )
}

function canEditEvent(event: ClubEvent): boolean {
  if (can('events.update')) return true
  return can('events.create_organization') && event.created_by === auth.user?.id
}

function canReviewInscripciones(event: ClubEvent): boolean {
  if (can('events.update')) return true
  if (!can('events.review_enrollments')) return false
  const userId = auth.user?.id
  if (!userId) return false
  const ids = event.coordinador_ids ?? event.coordinadores?.map((item) => item.id) ?? []
  return ids.includes(userId)
}

function canOrganizeDistribucion(): boolean {
  return canCatalog('terrenos', 'view') || can('terrenos.assign')
}

function clubOwnCount(value: number | null | undefined): string | null {
  if (!isClubDirectorContext.value || value == null) return null
  return String(value)
}

function hasAssignedLot(event: ClubEvent): boolean {
  return !!event.lote_asignado_codigo
}

function lotAssignmentCard(event: ClubEvent) {
  const card = event.lote_asignado_tarjeta
  if (!hasAssignedLot(event) || !card?.club || !card.codigo) return null
  return {
    codigo: card.codigo,
    puesto: card.puesto ?? event.puesto_seleccion_lote ?? null,
    club: card.club,
    logoUrl: resolveFileUrl(card.logo_url),
    zona: card.zona,
    distrito: card.distrito,
    iglesia: card.iglesia,
  }
}

function canAccessDistribucion(event: ClubEvent): boolean {
  if (canOrganizeDistribucion()) return true
  return can('events.self_assign') && (
    event.puede_elegir_lote === true
    || hasAssignedLot(event)
    || waitingLotTurn(event)
  )
}

function distribucionButtonLabel(event: ClubEvent): string {
  if (can('events.self_assign') && !canOrganizeDistribucion()) {
    if (hasAssignedLot(event)) return t('terrenos.verMiPuesto', { code: event.lote_asignado_codigo })
    if (waitingLotTurn(event)) return t('terrenos.lotViewMap')
    return t('terrenos.elegirLote')
  }
  return t('terrenos.distribucion')
}

function showLotSelect(event: ClubEvent): boolean {
  return event.inscripcion_estado === 'aprobada'
    && can('events.self_assign')
    && event.puede_elegir_lote === true
    && !hasAssignedLot(event)
}

function lotOpensAt(event: ClubEvent): string | null {
  if (
    event.inscripcion_estado !== 'aprobada'
    || !can('events.self_assign')
    || event.puede_elegir_lote
    || hasAssignedLot(event)
    || waitingLotTurn(event)
  ) {
    return null
  }
  const raw = event.fecha_apertura_seleccion_lote
  if (!raw) return null
  const time = new Date(raw).getTime()
  if (Number.isNaN(time) || time <= Date.now()) return null
  return raw
}

function waitingLotTurn(event: ClubEvent): boolean {
  return event.inscripcion_estado === 'aprobada'
    && can('events.self_assign')
    && !hasAssignedLot(event)
    && (event.espera_turno_lote_activo === true || !!event.espera_turno_lote)
}

function goSelectLot(event: ClubEvent): void {
  router.push({ name: 'events.distribucion', params: { id: event.id } })
}

function canAccessAlojamiento(event: ClubEvent): boolean {
  return event.puede_elegir_cama === true
}

function goEnroll(event: ClubEvent): void {
  rememberEventIntro(event.id, event.name, event.image_url)
  const query: Record<string, string> = {}
  if (isCampamentos.value) query.from = 'campamentos'
  if (event.inscripcion_id) query.inscripcion_id = String(event.inscripcion_id)
  if (event.inscripcion_estado !== 'aprobada') query.intro = '1'
  router.push({
    name: 'events.enroll',
    params: { id: event.id },
    query: Object.keys(query).length ? query : undefined,
  })
}

function goInscripcionesRevision(event: ClubEvent): void {
  router.push({ name: 'events.inscripcionesRevision', params: { id: event.id } })
}

function inscripcionStatusMeta(estado: string | null | undefined): { label: string; css: string } | null {
  if (!estado) return null
  const cssMap: Record<string, string> = {
    borrador: 'insc--draft',
    pendiente_revision: 'insc--pending',
    en_revision: 'insc--review',
    aprobada: 'insc--approved',
    no_aprobada: 'insc--rejected',
  }
  return {
    label: t(`events.revisionEstado.${estado}`, estado),
    css: cssMap[estado] || 'insc--default',
  }
}

function enrollButtonLabel(event: ClubEvent): string {
  if (event.inscripcion_estado === 'aprobada') {
    return t('events.enrollModify')
  }
  if (event.inscripcion_estado && event.inscripcion_estado !== 'aprobada') {
    return t('events.enrollContinue')
  }
  return t('events.enroll')
}

function canParticipate(event: ClubEvent): boolean {
  return isClubDirectorContext.value && (event.estado === 'publicado' || event.estado === 'en_proceso')
}

const isJudgeContext = computed(() => {
  const role = (auth.contexto?.rol_name || '').toLowerCase()
  return role === 'juez' && can('events.evaluate')
})

function judgeHasAssignedEvents(event: ClubEvent): boolean {
  if (event.progreso_juez) return true
  const walk = (nodes?: ClubEvent[] | null): boolean =>
    Boolean(nodes?.some((node) => Boolean(node.progreso_juez) || walk(node.hijos)))
  return walk(event.hijos)
}

function canJudgeCampamento(event: ClubEvent): boolean {
  if (!isCampamentos.value || !isJudgeContext.value) return false
  if (!eventHasScoring(event)) return false
  if (event.estado !== 'publicado' && event.estado !== 'en_proceso') return false
  return judgeHasAssignedEvents(event)
}

function eventHasScoring(event: ClubEvent): boolean {
  if (event.es_calificable || event.puntaje_maximo != null || event.puntaje_desde_hijos) {
    return true
  }
  return (event.hijos ?? []).some((child) => eventHasScoring(child))
}

function canJudge(event: ClubEvent): boolean {
  if (!eventHasScoring(event)) return false
  if (!can('events.evaluate') || (event.estado !== 'publicado' && event.estado !== 'en_proceso')) return false
  const ids = event.juez_ids
  if (!ids || ids.length === 0) return true
  const uid = auth.user?.id
  return uid != null && ids.includes(uid)
}

function canViewStandings(event: ClubEvent): boolean {
  if (!eventHasScoring(event)) return false
  return (
    (can('events.view_scores') || can('events.evaluate')) &&
    (event.estado === 'publicado' || event.estado === 'en_proceso' || event.estado === 'cerrado')
  )
}

function goJudge(event: ClubEvent, subeventoId?: number): void {
  const query: Record<string, string> = {}
  if (isCampamentos.value) query.from = 'campamentos'
  if (subeventoId) query.subevento_id = String(subeventoId)
  router.push({
    name: 'events.judge',
    params: { id: event.id },
    query: Object.keys(query).length ? query : undefined,
  })
}

function goJudgeEvaluaciones(event: ClubEvent): void {
  router.push({
    name: 'events.judge.evaluaciones',
    params: { id: event.id },
    query: isCampamentos.value ? { from: 'campamentos' } : undefined,
  })
}

function goParticipate(event: ClubEvent, subeventoId?: number): void {
  rememberEventIntro(event.id, event.name, event.image_url)
  const query: Record<string, string> = {}
  if (isCampamentos.value) query.from = 'campamentos'
  if (subeventoId) query.evento_id = String(subeventoId)
  router.push({
    name: 'events.participate',
    params: { id: event.id },
    query: Object.keys(query).length ? query : undefined,
  })
}

function goStandings(event: ClubEvent): void {
  router.push({ name: 'events.standings', params: { id: event.id } })
}

function goStandingsTree(event: ClubEvent): void {
  router.push({ name: 'events.standings2', params: { id: event.id } })
}

const listMode = computed<'judge' | 'director' | 'default'>(() => {
  if (isClubDirectorContext.value) return 'director'
  if (can('events.evaluate')) return 'judge'
  return 'default'
})

function onTreeNodeOpen(node: ClubEvent, rootId: number): void {
  if (listMode.value === 'judge') {
    goJudge({ id: rootId } as ClubEvent, node.id)
    return
  }
  if (listMode.value === 'director') {
    goParticipate({ id: rootId } as ClubEvent, node.id)
  }
}

function cupoLabel(event: ClubEvent): string {
  if (event.cupo_ilimitado) return String(event.inscritos_count ?? 0)
  if (event.cupo_maximo) return String(event.cupo_maximo)
  return '—'
}

function enrollmentLabel(event: ClubEvent): string {
  if (!event.requiere_pago || event.precio == null) return '—'
  return Number(event.precio).toLocaleString('es-CO', {
    style: 'currency',
    currency: 'COP',
    maximumFractionDigits: 0,
  })
}

function audienceSummary(event: ClubEvent): string {
  return audienceBadges(event).map((badge) => badge.label).join(', ')
}

function campamentoAudienceTone(event: ClubEvent): string {
  const tipos = event.tipos_organizacion ?? []
  if (!tipos.length) return 'is-libre'
  const keys = new Set(tipos.map((tipo) => audienceKeyFromTipo(tipo.id, tipo.nombre)))
  if (keys.size !== 1) return 'is-libre'
  const key = [...keys][0]
  if (key === 'conquistadores') return 'is-conquistadores'
  if (key === 'aventureros') return 'is-aventureros'
  if (key === 'guias_mayores') return 'is-guias'
  return 'is-libre'
}

function formatDateRange(startsAt: string, endsAt: string): string {
  const start = new Date(startsAt)
  const end = new Date(endsAt)
  if (Number.isNaN(start.getTime()) || Number.isNaN(end.getTime())) return '—'
  const opts: Intl.DateTimeFormatOptions = { day: 'numeric', month: 'short', year: 'numeric' }
  return `${start.toLocaleDateString('es-ES', opts)} — ${end.toLocaleDateString('es-ES', opts)}`
}

function audienceBadges(event: ClubEvent): Array<{ key: string; label: string; css: string }> {
  const tipos = event.tipos_organizacion ?? []
  if (!tipos.length) {
    return [{ key: 'libre', label: t('events.audienceLibre'), css: 'badge--all' }]
  }
  return tipos.map((tipo) => {
    const key = audienceKeyFromTipo(tipo.id, tipo.nombre)
    if (key === 'conquistadores') {
      return { key: `c-${tipo.id}`, label: t('events.audienceConquistadores'), css: 'badge--conquistadores' }
    }
    if (key === 'aventureros') {
      return { key: `a-${tipo.id}`, label: t('events.audienceAventureros'), css: 'badge--aventureros' }
    }
    if (key === 'guias_mayores') {
      return { key: `g-${tipo.id}`, label: t('events.audienceGuias'), css: 'badge--guias' }
    }
    return { key: `t-${tipo.id}`, label: tipo.nombre, css: 'badge--default' }
  })
}

const updatingEstadoId = ref<number | null>(null)

function canChangeEstado(): boolean {
  return can('events.change_status') && fieldMode.online
}

async function changeEventEstado(event: ClubEvent, estado: string): Promise<void> {
  if (!canChangeEstado()) return
  if (estado !== 'borrador' && estado !== 'publicado' && estado !== 'en_proceso' && estado !== 'cerrado') return
  if (event.estado === estado) return
  updatingEstadoId.value = event.id
  try {
    const saved = await eventsService.updateEstado(event.id, estado)
    event.estado = saved.estado
    event.is_active = saved.is_active
    toast.add({
      severity: 'success',
      summary: t('common.success'),
      detail: t('events.estadoUpdated'),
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
    updatingEstadoId.value = null
  }
}

function estadoMeta(event: ClubEvent): { label: string; css: string } {
  const estado = event.estado || (event.is_active ? 'publicado' : 'borrador')
  if (estado === 'publicado' && event.is_active) {
    return { label: t('events.estadoPublicado'), css: 'status--publicado' }
  }
  if (estado === 'en_proceso') {
    return { label: t('events.estadoEnProceso'), css: 'status--en-proceso' }
  }
  if (estado === 'borrador') {
    return { label: t('events.estadoBorrador'), css: 'status--borrador' }
  }
  if (estado === 'cerrado') {
    return { label: t('events.estadoCerrado'), css: 'status--cerrado' }
  }
  if (estado === 'cancelado') {
    return { label: t('events.estadoCancelado'), css: 'status--cancelado' }
  }
  return { label: estado, css: 'status--default' }
}

function categoryIcon(event: ClubEvent): string {
  if (event.icono) return event.icono
  if (event.tipo_evento?.icono) return event.tipo_evento.icono
  const badges = audienceBadges(event)
  if (badges.some((b) => b.css.includes('conquistadores'))) return 'pi pi-flag'
  if (badges.some((b) => b.css.includes('aventureros'))) return 'pi pi-sun'
  if (badges.some((b) => b.css.includes('guias'))) return 'pi pi-star'
  return 'pi pi-calendar'
}

function eventIconStyle(event: ClubEvent): Record<string, string> | undefined {
  const color = resolveEventIconColor(event)
  if (!event.icono && !color) return undefined
  return iconBoxStyle(color)
}

function categoryTone(event: ClubEvent): string {
  const badges = audienceBadges(event)
  if (badges.some((b) => b.css.includes('conquistadores'))) return 'tone--conquistadores'
  if (badges.some((b) => b.css.includes('aventureros'))) return 'tone--aventureros'
  if (badges.some((b) => b.css.includes('guias'))) return 'tone--guias'
  return 'tone--default'
}

function isAllFilter(value: string): boolean {
  return value === '' || value === 'todos'
}

function matchesAudiencia(event: ClubEvent): boolean {
  if (isAllFilter(filters.audiencia)) return true
  const badges = audienceBadges(event)
  if (filters.audiencia === 'libre' || filters.audiencia === 'todos') {
    return badges.some((b) => b.key === 'libre' || b.key === 'todos')
  }
  if (filters.audiencia === 'conquistadores') {
    return badges.some((b) => b.css.includes('conquistadores'))
  }
  if (filters.audiencia === 'aventureros') {
    return badges.some((b) => b.css.includes('aventureros'))
  }
  if (filters.audiencia === 'guias_mayores') {
    return badges.some((b) => b.css.includes('guias'))
  }
  return true
}

function matchesTipo(event: ClubEvent): boolean {
  if (filters.tipo_evento === 'todos') return true
  return (event.tipo_evento_id ?? event.tipo_evento?.id) === filters.tipo_evento
}

function matchesFecha(event: ClubEvent): boolean {
  if (isAllFilter(filters.fecha)) return true
  const end = new Date(event.ends_at).getTime()
  const now = Date.now()
  if (filters.fecha === 'proximos') return end >= now
  if (filters.fecha === 'pasados') return end < now
  return true
}

function isCamporeeActivo(event: ClubEvent): boolean {
  const slug = event.tipo_evento?.slug
  const estado = event.estado || (event.is_active ? 'publicado' : 'borrador')
  return slug === 'camporee' && ESTADOS_ACTIVOS.includes(estado as (typeof ESTADOS_ACTIVOS)[number])
}

const visibleEvents = computed(() =>
  events.value.filter((e) => {
    if (e.evento_padre_id) return false
    if (isCampamentos.value) {
      if (!isCamporeeActivo(e)) return false
      if (isJudgeContext.value) return judgeHasAssignedEvents(e)
      return true
    }
    return matchesTipo(e) && matchesAudiencia(e) && matchesFecha(e)
  }),
)

const emptyListMessage = computed(() => {
  if (usingOfflinePack.value && !fieldMode.lastDownloadedAt) {
    return t('fieldMode.needPack')
  }
  return isCampamentos.value ? t('campamentos.empty') : t('events.empty')
})

async function refreshPackSummaries(): Promise<void> {
  if (!canPrepareField.value) {
    packSummaries.value = {}
    return
  }
  const pack = await fieldMode.cachedPack()
  const next: Record<number, FieldEventSummary> = {}
  for (const eventPack of pack?.events ?? []) {
    next[eventPack.event.id] = summarizeEventPack(eventPack, pack?.downloaded_at)
  }
  packSummaries.value = next
}

function openPackSummary(eventId: number): void {
  const summary = packSummaries.value[eventId]
  if (summary) packSummaryTarget.value = summary
}

function formatPackDate(iso?: string | null): string {
  if (!iso) return ''
  return new Date(iso).toLocaleString()
}

async function applyCachedEvents(): Promise<boolean> {
  const cached = await fieldMode.cachedEvents()
  usingOfflinePack.value = true
  events.value = cached
  rememberEventIntros(cached)
  pagination.value = null
  expandedChildren.value = new Set()
  await refreshPackSummaries()
  return cached.length > 0
}

async function loadEvents(): Promise<void> {
  loading.value = true
  usingOfflinePack.value = false
  try {
    if (!fieldMode.online && canPrepareField.value) {
      await applyCachedEvents()
      return
    }
    const result = await eventsService.list(
      isCampamentos.value
        ? {
            page: filters.page,
            per_page: filters.per_page,
            campamentos: true,
            solo_raiz: true,
          }
        : {
            page: filters.page,
            per_page: filters.per_page,
            search: filters.search || undefined,
            estado: isAllFilter(filters.estado) ? undefined : filters.estado,
            tipo_evento_id: filters.tipo_evento === 'todos' ? undefined : filters.tipo_evento,
            fecha: isAllFilter(filters.fecha) ? undefined : filters.fecha,
            audiencia: isAllFilter(filters.audiencia) ? undefined : filters.audiencia,
            solo_raiz: true,
          },
    )
    events.value = result.items
    rememberEventIntros(result.items)
    pagination.value = result.pagination
    expandedChildren.value = new Set()
    await refreshPackSummaries()
  } catch (error) {
    if (isNetworkError(error) && canPrepareField.value) {
      const hadPack = await applyCachedEvents()
      if (hadPack) return
      toast.add({
        severity: 'warn',
        summary: t('common.warning'),
        detail: t('fieldMode.needPack'),
        life: 5000,
      })
      return
    }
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

async function uploadFieldScores(event: ClubEvent): Promise<void> {
  if (!fieldMode.online) {
    toast.add({
      severity: 'warn',
      summary: t('common.warning'),
      detail: t('fieldMode.uploadOffline'),
      life: 4000,
    })
    return
  }
  const result = await fieldMode.syncPending(event.id)
  if (result.synced === 0 && result.failed === 0) {
    toast.add({
      severity: 'info',
      summary: t('common.info'),
      detail: t('fieldMode.uploadEmpty'),
      life: 3000,
    })
    return
  }
  if (result.failed > 0) {
    toast.add({
      severity: 'warn',
      summary: t('common.warning'),
      detail: t('fieldMode.uploadFailed', { name: event.name }),
      life: 4500,
    })
    return
  }
  toast.add({
    severity: 'success',
    summary: t('common.success'),
    detail: t('fieldMode.uploadedEvent', { count: result.synced, name: event.name }),
    life: 3500,
  })
}

async function removeFieldPack(event: ClubEvent): Promise<void> {
  const pending = fieldMode.pendingForEvent(event.id)
  const ok = window.confirm(
    pending
      ? t('fieldMode.removeFromDevicePending', { name: event.name, count: pending })
      : t('fieldMode.removeFromDeviceConfirm', { name: event.name }),
  )
  if (!ok) return
  try {
    await fieldMode.removeEventFromDevice(event.id)
    if (packSummaryTarget.value?.eventId === event.id) {
      packSummaryTarget.value = null
    }
    if (usingOfflinePack.value) {
      await applyCachedEvents()
    } else {
      await refreshPackSummaries()
    }
    toast.add({
      severity: 'success',
      summary: t('common.success'),
      detail: t('fieldMode.removedFromDevice', { name: event.name }),
      life: 3500,
    })
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
  }
}

async function prepareFieldPack(event: ClubEvent): Promise<void> {
  try {
    const count = await fieldMode.downloadPack(event.id)
    const eventPack = await fieldMode.cachedEventPack(event.id)
    const summary = eventPack ? summarizeEventPack(eventPack, eventPack.downloaded_at) : null
    if (summary) {
      packSummaries.value = { ...packSummaries.value, [event.id]: summary }
      packSummaryTarget.value = summary
    }
    toast.add({
      severity: count ? 'success' : 'info',
      summary: t('common.success'),
      detail: count
        ? t('fieldMode.preparedEvent', { name: event.name })
        : t('fieldMode.preparedEventEmpty'),
      life: 3500,
    })
    if (count) {
      packSummaryTarget.value = null
      await router.push({ name: 'campo.judge', params: { id: event.id } })
      return
    }
    if (!fieldMode.online) {
      await applyCachedEvents()
    }
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
  }
}

function childrenCount(event: ClubEvent): number {
  return event.hijos_count ?? event.hijos?.length ?? 0
}

function hasChildren(event: ClubEvent): boolean {
  return childrenCount(event) > 0
}

function isExpanded(eventId: number): boolean {
  return expandedChildren.value.has(eventId)
}

function toggleRootChildren(eventId: number): void {
  const next = new Set(expandedChildren.value)
  if (next.has(eventId)) next.delete(eventId)
  else next.add(eventId)
  expandedChildren.value = next
}

function toggleTreeNode(id: number): void {
  const next = new Set(expandedChildren.value)
  if (next.has(id)) next.delete(id)
  else next.add(id)
  expandedChildren.value = next
}

function onPage(event: { page: number; rows: number }): void {
  filters.page = event.page + 1
  filters.per_page = event.rows
  void loadEvents()
}

function menuItemsFor(event: ClubEvent): MenuItem[] {
  const items: MenuItem[] = []
  if (canEditEvent(event)) {
    items.push({
      label: t('common.edit'),
      icon: 'pi pi-pencil',
      command: () => router.push({ name: 'events.edit', params: { id: event.id } }),
    })
  }
  if (canReviewInscripciones(event)) {
    items.push({
      label: t('events.revisionMenu'),
      icon: 'pi pi-inbox',
      command: () => goInscripcionesRevision(event),
    })
  }
  if (canJudge(event)) {
    items.push({
      label: t('events.judge'),
      icon: 'pi pi-star',
      command: () => goJudge(event),
    })
    if (canPrepareField.value) {
      const pending = fieldMode.pendingForEvent(event.id)
      items.push({
        label: t('fieldMode.prepare'),
        icon: 'pi pi-cloud-download',
        disabled: !fieldMode.online || fieldMode.downloading,
        command: () => {
          void prepareFieldPack(event)
        },
      })
      if (pending > 0) {
        items.push({
          label: t('fieldMode.uploadWithCount', { count: pending }),
          icon: 'pi pi-cloud-upload',
          disabled: !fieldMode.online || fieldMode.syncing,
          command: () => {
            void uploadFieldScores(event)
          },
        })
      }
      if (packSummaries.value[event.id]) {
        items.push({
          label: t('fieldMode.removeFromDevice'),
          icon: 'pi pi-trash',
          command: () => {
            void removeFieldPack(event)
          },
        })
      }
    }
  }
  if (canViewStandings(event)) {
    items.push({
      label: t('events.standings'),
      icon: 'pi pi-chart-bar',
      command: () => goStandings(event),
    })
    items.push({
      label: t('events.standingsTree'),
      icon: 'pi pi-sitemap',
      command: () => goStandingsTree(event),
    })
  }
  if (canAccessDistribucion(event)) {
    items.push({
      label: distribucionButtonLabel(event),
      icon: 'pi pi-map',
      command: () => router.push({ name: 'events.distribucion', params: { id: event.id } }),
    })
  }
  if (canAccessAlojamiento(event)) {
    items.push({
      label: event.alojamiento_asignado ? t('alojamiento.change') : t('alojamiento.action'),
      icon: 'pi pi-building',
      command: () => router.push({ name: 'events.alojamiento', params: { id: event.id } }),
    })
  }
  if (can('events.create')) {
    items.push({
      label: t('events.duplicate'),
      icon: 'pi pi-copy',
      command: () => {
        void duplicateEvent(event)
      },
    })
  }
  if (can('events.delete')) {
    items.push({
      label: t('common.delete'),
      icon: 'pi pi-trash',
      command: () => {
        deleteTarget.value = event
      },
    })
  }
  return items
}

const duplicatingId = ref<number | null>(null)

async function duplicateEvent(event: ClubEvent): Promise<void> {
  if (duplicatingId.value) return
  duplicatingId.value = event.id
  try {
    const cloned = await eventsService.duplicate(event.id)
    toast.add({
      severity: 'success',
      summary: t('common.success'),
      detail: t('events.duplicateSuccess', { name: cloned.name }),
      life: 3000,
    })
    await loadEvents()
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
  } finally {
    duplicatingId.value = null
  }
}

function toggleMenu(eventId: number, e: Event): void {
  menuEventId.value = eventId
  const menu = menuRefs.value[eventId]
  menu?.toggle(e)
}

function setMenuRef(id: number, el: unknown): void {
  menuRefs.value[id] = (el as InstanceType<typeof Menu>) || null
}

async function confirmDelete(): Promise<void> {
  if (!deleteTarget.value) return
  deleting.value = true
  try {
    await eventsService.remove(deleteTarget.value.id)
    toast.add({
      severity: 'success',
      summary: t('common.success'),
      detail: t('events.deleteSuccess'),
      life: 2500,
    })
    deleteTarget.value = null
    await loadEvents()
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
  } finally {
    deleting.value = false
  }
}

let searchTimer: ReturnType<typeof setTimeout> | undefined
watch(
  () => [route.name, filters.search, filters.estado, filters.audiencia, filters.tipo_evento, filters.fecha] as const,
  () => {
    clearTimeout(searchTimer)
    searchTimer = setTimeout(() => {
      filters.page = 1
      void loadEvents()
    }, 300)
  },
)

onMounted(() => {
  void loadEvents()
  void loadTiposEvento()
  if (fieldMode.online && fieldMode.hasPending) {
    void fieldMode.syncPending()
  }
})

async function loadTiposEvento(): Promise<void> {
  try {
    tiposEvento.value = await eventsService.tipos()
  } catch {
    tiposEvento.value = []
  }
}
</script>

<template>
  <section class="pj-page events-page">
    <header class="pj-page__header">
      <div>
        <h1 class="pj-page__title">{{ isCampamentos ? t('campamentos.title') : t('events.title') }}</h1>
        <p class="pj-page__subtitle">{{ isCampamentos ? t('campamentos.subtitle') : t('events.subtitle') }}</p>
      </div>
      <div class="events-page__actions">
        <Button
          v-if="canCreateEvent"
          icon="pi pi-plus"
          :label="t('events.new')"
          @click="router.push({ name: 'events.create' })"
        />
      </div>
    </header>

    <p v-if="usingOfflinePack" class="pj-muted field-pack-hint">
      {{ t('fieldMode.usingPack') }}
    </p>

    <div v-if="!isCampamentos" class="events-toolbar">
      <AppSearchField
        v-model="filters.search"
        class="events-toolbar__search"
        :placeholder="t('events.searchPlaceholder')"
      />
      <Select
        v-if="!isCampamentos"
        v-model="filters.estado"
        :options="estadoFilterOptions"
        option-label="label"
        option-value="value"
        class="events-toolbar__select"
      />
      <Select
        v-model="filters.audiencia"
        :options="audienciaFilterOptions"
        option-label="label"
        option-value="value"
        class="events-toolbar__select"
      />
      <Select
        v-model="filters.tipo_evento"
        :options="tipoEventoFilterOptions"
        option-label="label"
        option-value="value"
        class="events-toolbar__select events-toolbar__select--tipo"
      />
      <Select
        v-model="filters.fecha"
        :options="fechaFilterOptions"
        option-label="label"
        option-value="value"
        class="events-toolbar__select"
      />
      <div v-if="!isCampamentos" class="events-toolbar__views" role="group" :aria-label="t('events.viewMode')">
        <Button
          type="button"
          size="small"
          :outlined="viewMode !== 'tree'"
          icon="pi pi-sitemap"
          :label="t('events.viewTree')"
          @click="viewMode = 'tree'"
        />
        <Button
          type="button"
          size="small"
          :outlined="viewMode !== 'banner'"
          icon="pi pi-image"
          :label="t('events.viewBanner')"
          @click="viewMode = 'banner'"
        />
      </div>
    </div>

    <PageLoader v-if="loading && !events.length" :label="t('common.loading')" />

    <div v-else class="events-list" :class="{ 'events-list--banner': listView === 'banner' }">
      <p v-if="!visibleEvents.length" class="pj-muted events-empty">{{ emptyListMessage }}</p>

      <article
        v-for="event in visibleEvents"
        :key="event.id"
        class="event-card-wrap"
        :class="{
          'event-card-wrap--banner': listView === 'banner',
          'event-card-wrap--campamento': isCampamentos,
        }"
      >
        <div :class="listView === 'banner' ? 'event-banner-stack' : 'event-card'">
        <CampamentoBannerCard
          v-if="isCampamentos"
          :name="event.name"
          :banner-url="resolveFileUrl(event.banner_url)"
          :logo-url="resolveFileUrl(event.image_url)"
          :status-label="estadoMeta(event).label"
          :status-css="estadoMeta(event).css"
          :tipo-label="audienceSummary(event)"
          :tipo-tone="campamentoAudienceTone(event)"
          :place-label="event.lugar || t('events.wizard.previewPlace')"
          :clubs-count="String(event.clubes_inscritos_count ?? 0)"
          :participants-count="String(event.inscritos_count ?? 0)"
          :own-enrolled-count="clubOwnCount(event.club_inscritos_propios)"
          :own-companions-count="clubOwnCount(event.club_acompanantes_propios)"
          :inscription-label="enrollmentLabel(event)"
          :starts-at="event.starts_at"
          :ends-at="event.ends_at"
          :show-enroll="canEnroll(event)"
          :enroll-label="enrollButtonLabel(event)"
          :show-participate="canParticipate(event)"
          :participate-label="t('events.participate')"
          :show-judge="canJudgeCampamento(event)"
          :judge-label="t('events.judge')"
          :show-my-scores="canJudgeCampamento(event)"
          :my-scores-label="t('events.judgeMyScores')"
          :show-lot-select="showLotSelect(event)"
          :lot-select-label="t('terrenos.seleccionarLote')"
          :lot-opens-at="lotOpensAt(event)"
          :lot-assigned-code="hasAssignedLot(event) ? event.lote_asignado_codigo : null"
          :lot-assignment="lotAssignmentCard(event)"
          :lot-position="event.puesto_seleccion_lote ?? null"
          :lot-current-position="event.turno_seleccion_lote ?? null"
          :lot-payment-at="event.fecha_pago_seleccion_lote ?? null"
          :lot-current-payment-at="event.fecha_pago_turno_lote ?? null"
          :lot-next-club="waitingLotTurn(event) ? event.espera_turno_lote || null : null"
          :lot-waiting="waitingLotTurn(event)"
          @enroll="goEnroll(event)"
          @participate="goParticipate(event)"
          @judge="goJudge(event)"
          @my-scores="goJudgeEvaluaciones(event)"
          @select-lot="goSelectLot(event)"
        >
          <template v-if="canChangeEstado()" #status>
            <EventEstadoSelect
              compact
              :model-value="event.estado || 'borrador'"
              :loading="updatingEstadoId === event.id"
              @update:model-value="changeEventEstado(event, $event)"
            />
          </template>
          <template #menu>
            <Button
              v-if="menuItemsFor(event).length"
              type="button"
              icon="pi pi-ellipsis-v"
              text
              rounded
              class="event-card__menu-btn"
              :aria-label="t('common.moreActions')"
              @click="toggleMenu(event.id, $event)"
            />
            <Menu
              :ref="(el) => setMenuRef(event.id, el)"
              :model="menuItemsFor(event)"
              popup
            />
          </template>
          <template
            v-if="inscripcionStatusMeta(event.inscripcion_estado) || packSummaries[event.id]"
            #extra
          >
            <button
              v-if="packSummaries[event.id]"
              type="button"
              class="pack-chip"
              @click="openPackSummary(event.id)"
            >
              <strong>{{ t('fieldMode.packReadyAt', { date: formatPackDate(packSummaries[event.id].downloadedAt) }) }}</strong>
              <small>{{ t('fieldMode.packSummaryChip', {
                subeventos: packSummaries[event.id].subeventos.length,
                clubes: packSummaries[event.id].clubes,
              }) }}</small>
            </button>
            <span
              v-if="inscripcionStatusMeta(event.inscripcion_estado)"
              class="inscripcion-chip"
              :class="inscripcionStatusMeta(event.inscripcion_estado)?.css"
            >
              {{ inscripcionStatusMeta(event.inscripcion_estado)?.label }}
            </span>
          </template>
        </CampamentoBannerCard>
        <EventBannerCard
          v-else-if="listView === 'banner'"
          :name="event.name"
          :banner-url="resolveFileUrl(event.banner_url)"
          :logo-url="resolveFileUrl(event.image_url)"
          :status-label="estadoMeta(event).label"
          :status-css="estadoMeta(event).css"
          :audience-label="audienceSummary(event)"
          :dates-label="formatDateRange(event.starts_at, event.ends_at)"
          :place-label="event.lugar || t('events.wizard.previewPlace')"
          :description="event.descripcion"
          :cupo-label="cupoLabel(event)"
          :score-label="enrollmentLabel(event)"
          :cupo-caption="t('events.wizard.participants')"
          :score-caption="t('events.enrollmentValue')"
          :starts-at="event.starts_at"
          :ends-at="event.ends_at"
        >
          <template v-if="canChangeEstado()" #status>
            <EventEstadoSelect
              compact
              :model-value="event.estado || 'borrador'"
              :loading="updatingEstadoId === event.id"
              @update:model-value="changeEventEstado(event, $event)"
            />
          </template>
          <template #menu>
            <Button
              v-if="menuItemsFor(event).length"
              type="button"
              icon="pi pi-ellipsis-v"
              text
              rounded
              class="event-card__menu-btn event-card__menu-btn--overlay"
              :aria-label="t('common.moreActions')"
              @click="toggleMenu(event.id, $event)"
            />
            <Menu
              :ref="(el) => setMenuRef(event.id, el)"
              :model="menuItemsFor(event)"
              popup
            />
          </template>
          <div
            v-if="inscripcionStatusMeta(event.inscripcion_estado) || canEnroll(event) || canParticipate(event) || canPrepareField"
            class="event-card__side event-card__side--banner"
          >
            <button
              v-if="packSummaries[event.id]"
              type="button"
              class="pack-chip"
              @click="openPackSummary(event.id)"
            >
              <strong>{{ t('fieldMode.packReadyAt', { date: formatPackDate(packSummaries[event.id].downloadedAt) }) }}</strong>
              <small>{{ t('fieldMode.packSummaryChip', {
                subeventos: packSummaries[event.id].subeventos.length,
                clubes: packSummaries[event.id].clubes,
              }) }}</small>
            </button>
            <span v-else-if="canPrepareField" class="pack-chip pack-chip--empty">
              {{ t('fieldMode.packNotReady') }}
            </span>
            <span
              v-if="inscripcionStatusMeta(event.inscripcion_estado)"
              class="inscripcion-chip"
              :class="inscripcionStatusMeta(event.inscripcion_estado)?.css"
            >
              {{ inscripcionStatusMeta(event.inscripcion_estado)?.label }}
            </span>
            <div
              v-if="canEnroll(event) || canParticipate(event)"
              class="event-card__actions"
            >
              <Button
                v-if="canEnroll(event)"
                type="button"
                size="small"
                icon="pi pi-user-plus"
                :label="enrollButtonLabel(event)"
                @click="goEnroll(event)"
              />
              <Button
                v-if="canParticipate(event)"
                type="button"
                size="small"
                severity="secondary"
                icon="pi pi-play"
                :label="t('events.participate')"
                @click="goParticipate(event)"
              />
            </div>
          </div>
        </EventBannerCard>
          <div v-if="listView === 'tree'" class="event-card__media">
            <img
              v-if="fastImageUrl(event.image_url)"
              class="pj-fast-img"
              :src="fastImageUrl(event.image_url) || ''"
              :alt="event.name"
              decoding="async"
            />
            <div v-else class="event-card__media-empty">
              <i class="pi pi-image" />
            </div>
          </div>

          <div
            v-if="listView === 'tree'"
            class="event-card__icon"
            :class="eventIconStyle(event) ? undefined : categoryTone(event)"
            :style="eventIconStyle(event)"
          >
            <i :class="categoryIcon(event)" />
          </div>

          <div v-if="listView === 'tree'" class="event-card__body">
            <h2 class="event-card__title">{{ event.name }}</h2>
            <p v-if="event.lugar" class="event-card__meta">
              <i class="pi pi-map-marker" />
              <span>{{ event.lugar }}</span>
            </p>
            <p class="event-card__meta">
              <i class="pi pi-calendar" />
              <span>{{ formatDateRange(event.starts_at, event.ends_at) }}</span>
            </p>
            <div class="event-card__badges">
              <span
                v-if="event.tipo_evento"
                class="audience-badge badge--tipo"
                :style="event.tipo_evento.color ? { borderColor: cssColor(event.tipo_evento.color), color: cssColor(event.tipo_evento.color) } : undefined"
              >
                {{ event.tipo_evento.nombre }}
              </span>
              <span
                v-for="badge in audienceBadges(event)"
                :key="badge.key"
                class="audience-badge"
                :class="badge.css"
              >
                {{ badge.label }}
              </span>
              <button
                v-if="hasChildren(event)"
                type="button"
                class="audience-badge badge--children"
                @click="toggleRootChildren(event.id)"
              >
                <i :class="isExpanded(event.id) ? 'pi pi-chevron-down' : 'pi pi-chevron-right'" />
                {{ t('events.childrenCount', { count: childrenCount(event) }) }}
              </button>
              <span
                v-if="listMode === 'judge' && event.progreso_juez"
                class="audience-badge badge--progress"
              >
                {{ event.progreso_juez.calificados }} {{ t('events.listScoredShort') }}
                ·
                {{ event.progreso_juez.pendientes }} {{ t('events.listPendingShort') }}
              </span>
              <span
                v-else-if="listMode === 'director' && event.progreso_evidencia"
                class="audience-badge badge--progress"
              >
                {{ event.progreso_evidencia.con_evidencia }} {{ t('events.listWithEvidenceShort') }}
                ·
                {{ event.progreso_evidencia.sin_evidencia }} {{ t('events.listWithoutEvidenceShort') }}
              </span>
              <button
                v-if="packSummaries[event.id]"
                type="button"
                class="audience-badge badge--pack"
                @click="openPackSummary(event.id)"
              >
                {{ t('fieldMode.packReadyAt', { date: formatPackDate(packSummaries[event.id].downloadedAt) }) }}
              </button>
              <span v-else-if="canPrepareField" class="audience-badge badge--pack-empty">
                {{ t('fieldMode.packNotReady') }}
              </span>
            </div>
          </div>

        <div v-if="listView === 'tree'" class="event-card__side">
            <div class="event-card__side-top">
              <EventEstadoSelect
                v-if="canChangeEstado()"
                :model-value="event.estado || 'borrador'"
                :loading="updatingEstadoId === event.id"
                @update:model-value="changeEventEstado(event, $event)"
              />
              <span v-else class="status-pill" :class="estadoMeta(event).css">
                {{ estadoMeta(event).label }}
              </span>
              <Button
                v-if="menuItemsFor(event).length"
                type="button"
                icon="pi pi-ellipsis-v"
                text
                rounded
                class="event-card__menu-btn"
                :aria-label="t('common.moreActions')"
                @click="toggleMenu(event.id, $event)"
              />
              <Menu
                :ref="(el) => setMenuRef(event.id, el)"
                :model="menuItemsFor(event)"
                popup
              />
            </div>
            <span
              v-if="inscripcionStatusMeta(event.inscripcion_estado)"
              class="inscripcion-chip"
              :class="inscripcionStatusMeta(event.inscripcion_estado)?.css"
            >
              {{ inscripcionStatusMeta(event.inscripcion_estado)?.label }}
            </span>
            <div
              v-if="canEnroll(event) || canParticipate(event)"
              class="event-card__actions"
            >
              <Button
                v-if="canEnroll(event)"
                type="button"
                size="small"
                icon="pi pi-user-plus"
                :label="enrollButtonLabel(event)"
                @click="goEnroll(event)"
              />
              <Button
                v-if="canParticipate(event)"
                type="button"
                size="small"
                severity="secondary"
                icon="pi pi-play"
                :label="t('events.participate')"
                @click="goParticipate(event)"
              />
            </div>
        </div>
        </div>

        <EventChildrenAccordion
          v-if="listView === 'tree' && hasChildren(event) && isExpanded(event.id) && event.hijos?.length"
          :nodes="event.hijos"
          :expanded="expandedChildren"
          :mode="listMode"
          :root-id="event.id"
          @toggle="toggleTreeNode"
          @open="onTreeNodeOpen"
        />
      </article>
    </div>

    <div v-if="!(loading && !events.length) && !usingOfflinePack" class="events-footer">
      <p class="pj-muted">{{ rangeLabel }}</p>
      <Paginator
        v-if="showPaginator"
        :rows="filters.per_page"
        :total-records="pagination?.total ?? events.length"
        :first="((pagination?.current_page ?? 1) - 1) * (pagination?.per_page ?? filters.per_page)"
        template="PrevPageLink PageLinks NextPageLink"
        @page="onPage"
      />
    </div>

    <Dialog
      v-model:visible="packSummaryVisible"
      modal
      :header="t('fieldMode.packSummaryTitle')"
      :style="{ width: 'min(32rem, 94vw)' }"
    >
      <template v-if="packSummaryTarget">
        <p v-if="packSummaryTarget.downloadedAt" class="pj-muted">
          {{ t('fieldMode.packReadyAt', { date: formatPackDate(packSummaryTarget.downloadedAt) }) }}
        </p>
        <p class="pack-summary__lead">
          {{ t('fieldMode.packSummaryLead', {
            subeventos: packSummaryTarget.subeventos.length,
            clubes: packSummaryTarget.clubes,
          }) }}
        </p>
        <p v-if="!packSummaryTarget.subeventos.length" class="pj-muted">
          {{ t('fieldMode.packSummaryEmpty') }}
        </p>
        <ul v-else class="pack-summary__list">
          <li v-for="item in packSummaryTarget.subeventos" :key="item.actividadId">
            <strong>{{ item.nombre }}</strong>
            <span>
              {{ t('fieldMode.packSummaryClubs', { count: item.clubes }) }}
              ·
              {{ t('fieldMode.packSummaryPending', { count: item.clubesPendientes }) }}
            </span>
          </li>
        </ul>
      </template>
      <template #footer>
        <Button :label="t('fieldMode.packSummaryClose')" @click="packSummaryTarget = null" />
      </template>
    </Dialog>

    <Dialog
      v-model:visible="deleteDialogVisible"
      modal
      :header="t('common.confirm')"
      :style="{ width: '28rem' }"
    >
      <p>{{ t('events.deleteConfirm') }}</p>
      <template #footer>
        <Button :label="t('common.cancel')" text @click="deleteTarget = null" />
        <Button
          :label="t('common.delete')"
          severity="danger"
          :loading="deleting"
          @click="confirmDelete"
        />
      </template>
    </Dialog>
  </section>
</template>

<style scoped>
.events-page {
  flex: 1;
  min-height: calc(100dvh - 8.75rem);
}

.events-page__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
}

.field-pack-hint {
  margin: -0.35rem 0 0.85rem;
}

.events-toolbar {
  display: flex;
  flex-wrap: wrap;
  gap: 0.65rem;
  align-items: center;
  margin-bottom: 1rem;
  padding: 0.75rem 0.85rem;
  background: color-mix(in srgb, var(--pj-bg-elevated) 94%, transparent);
  border: 1px solid color-mix(in srgb, var(--pj-border) 70%, transparent);
  border-radius: 12px;
}

.events-toolbar__search {
  flex: 1 0 100%;
  min-width: 0;
}

.events-toolbar__select {
  min-width: 10.5rem;
}

.events-toolbar__views {
  display: flex;
  gap: 0.35rem;
  margin-left: auto;
}

.events-list--banner {
  display: flex;
  flex-direction: row;
  flex-wrap: wrap;
  justify-content: center;
  align-items: stretch;
  gap: 1.15rem;
  width: 100%;
}

.events-toolbar__select--tipo {
  min-width: 13.5rem;
}

.events-toolbar__select :deep(.p-select-label) {
  color: var(--p-form-field-color, #071e48);
}

.events-toolbar__select :deep(.p-select-label.p-placeholder) {
  color: var(--p-form-field-placeholder-color, #5b6b82);
}

.events-list--banner .events-empty {
  flex: 1 1 100%;
}

.event-card-wrap--banner {
  background: none;
  border: none;
  box-shadow: none;
  padding: 0;
  width: min(100%, 22.5rem);
  max-width: 22.5rem;
  flex: 0 1 22.5rem;
}

.event-banner-stack {
  display: flex;
  flex-direction: column;
  gap: 0.65rem;
  min-width: 0;
}

.event-card__side--banner {
  flex-direction: row;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-start;
  align-self: stretch;
  width: 100%;
  padding: 0;
  gap: 0.45rem;
}

.event-banner-stack {
  display: flex;
  flex-direction: column;
  gap: 0.65rem;
  min-width: 0;
}

.event-card__side--banner {
  flex-direction: row;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-start;
  align-self: stretch;
  width: 100%;
  padding: 0;
  gap: 0.45rem;
}

.event-card__side--banner .event-card__actions {
  justify-content: flex-start;
}

.events-list:not(.events-list--banner) {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
}

.events-empty {
  padding: 2rem 1rem;
  text-align: center;
}

.event-card-wrap {
  display: flex;
  flex-direction: column;
  gap: 0.55rem;
  padding: 0.4rem;
  border-radius: 18px;
  background: linear-gradient(180deg, color-mix(in srgb, #0f766e 5%, #fff), #fff);
  border: 1px solid color-mix(in srgb, var(--pj-border) 65%, transparent);
  box-shadow: 0 10px 28px -20px rgba(15, 23, 42, 0.4);
}

html.dark .event-card-wrap {
  background: linear-gradient(180deg, color-mix(in srgb, #0f766e 12%, var(--pj-bg-elevated)), var(--pj-bg-elevated));
  border-color: #15202e;
  box-shadow: 0 10px 28px -16px rgba(0, 0, 0, 0.55);
}

.event-card-wrap--campamento,
html.dark .event-card-wrap--campamento {
  width: min(100%, 42rem);
  max-width: 42rem;
  flex-basis: 42rem;
  padding: 0;
  background: none;
  border: none;
  box-shadow: none;
}

.event-card__media {
  height: 5.25rem;
  border-radius: 10px;
  overflow: hidden;
  background: color-mix(in srgb, var(--pj-navy) 8%, transparent);
}

.event-card__media img {
  width: 100%;
  height: 100%;
  object-fit: cover;
  display: block;
}

.event-card__media-empty {
  height: 100%;
  display: grid;
  place-items: center;
  color: color-mix(in srgb, var(--pj-navy) 40%, transparent);
  font-size: 1.4rem;
}

.event-card__icon {
  width: 2.5rem;
  height: 2.5rem;
  border-radius: 10px;
  display: grid;
  place-items: center;
  color: #fff;
  flex-shrink: 0;
  border: 1px solid transparent;
}

.tone--conquistadores { background: #ea580c; }
.tone--aventureros { background: #16a34a; }
.tone--guias { background: #7c3aed; }
.tone--default { background: #2563eb; }

.event-card__body {
  min-width: 0;
}

.event-card__title {
  margin: 0 0 0.35rem;
  font-size: 1.05rem;
  font-weight: 700;
  color: var(--pj-navy);
}

.event-card__meta {
  margin: 0.15rem 0;
  display: flex;
  align-items: center;
  gap: 0.4rem;
  color: var(--pj-text-muted);
  font-size: 0.86rem;
}

.event-card__badges {
  display: flex;
  flex-wrap: wrap;
  gap: 0.35rem;
  margin-top: 0.55rem;
}

.audience-badge {
  display: inline-flex;
  align-items: center;
  padding: 0.15rem 0.55rem;
  border-radius: 999px;
  font-size: 0.72rem;
  font-weight: 600;
}

.badge--conquistadores {
  background: color-mix(in srgb, #ea580c 16%, transparent);
  color: #c2410c;
}

.badge--aventureros {
  background: color-mix(in srgb, #16a34a 16%, transparent);
  color: #15803d;
}

.badge--guias {
  background: color-mix(in srgb, #7c3aed 16%, transparent);
  color: #6d28d9;
}

.badge--all {
  background: color-mix(in srgb, #2563eb 12%, transparent);
  color: #1d4ed8;
  border: 1px solid color-mix(in srgb, #2563eb 35%, transparent);
}

.badge--tipo {
  background: color-mix(in srgb, var(--pj-navy) 6%, transparent);
}

.badge--children {
  display: inline-flex;
  align-items: center;
  gap: 0.3rem;
  cursor: pointer;
  background: color-mix(in srgb, var(--pj-navy) 8%, transparent);
  color: var(--pj-navy);
  border: 1px solid color-mix(in srgb, var(--pj-navy) 25%, transparent);
  font: inherit;
}

.badge--children:hover {
  background: color-mix(in srgb, var(--pj-navy) 14%, transparent);
}

.badge--progress {
  background: color-mix(in srgb, #0f766e 10%, transparent);
  color: #0f766e;
  border: 1px solid color-mix(in srgb, #0f766e 22%, transparent);
  font-variant-numeric: tabular-nums;
}

.badge--pack,
.pack-chip {
  display: inline-flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 0.1rem;
  background: color-mix(in srgb, #2563eb 12%, transparent);
  color: #1d4ed8;
  border: 1px solid color-mix(in srgb, #2563eb 22%, transparent);
  font: inherit;
  font-size: 0.72rem;
  font-weight: 700;
  padding: 0.28rem 0.65rem;
  border-radius: 10px;
  cursor: pointer;
  text-align: left;
}

.pack-chip small {
  font-weight: 600;
  opacity: 0.85;
}

.pack-chip--empty,
.badge--pack-empty {
  cursor: default;
  background: color-mix(in srgb, #64748b 10%, transparent);
  color: #64748b;
  border-color: color-mix(in srgb, #64748b 22%, transparent);
}

.pack-summary__lead {
  margin: 0 0 0.75rem;
}

.pack-summary__list {
  margin: 0;
  padding: 0;
  list-style: none;
  display: grid;
  gap: 0.55rem;
}

.pack-summary__list li {
  display: flex;
  flex-direction: column;
  gap: 0.15rem;
  padding: 0.55rem 0.7rem;
  border: 1px solid color-mix(in srgb, var(--pj-border) 75%, transparent);
  border-radius: 10px;
}

.pack-summary__list span {
  color: var(--pj-text-muted);
  font-size: 0.82rem;
}

.badge--default {
  background: color-mix(in srgb, var(--pj-navy) 10%, transparent);
  color: var(--pj-navy);
}

.event-card__side {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 0.55rem;
  align-self: stretch;
  justify-content: space-between;
}

.event-card__side-top {
  display: flex;
  align-items: flex-start;
  justify-content: flex-end;
  gap: 0.35rem;
}

.event-card__menu-btn--overlay {
  background: color-mix(in srgb, #fff 90%, transparent);
  box-shadow: 0 4px 12px rgba(15, 23, 42, 0.16);
}

.event-card__actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 0.4rem;
}

.enrolled-chip {
  font-size: 0.75rem;
  color: var(--pj-text-muted);
  padding: 0.2rem 0.5rem;
  border-radius: 999px;
  border: 1px solid color-mix(in srgb, var(--pj-border) 80%, transparent);
}

.inscripcion-chip {
  font-size: 0.72rem;
  font-weight: 700;
  padding: 0.2rem 0.55rem;
  border-radius: 999px;
}

.insc--draft {
  background: color-mix(in srgb, #64748b 16%, transparent);
  color: #475569;
}

.insc--pending {
  background: color-mix(in srgb, #f59e0b 16%, transparent);
  color: #b45309;
}

.insc--review {
  background: color-mix(in srgb, #2563eb 14%, transparent);
  color: #1d4ed8;
}

.insc--approved {
  background: color-mix(in srgb, #16a34a 16%, transparent);
  color: #15803d;
}

.insc--rejected {
  background: color-mix(in srgb, #dc2626 14%, transparent);
  color: #b91c1c;
}

.insc--default {
  background: color-mix(in srgb, var(--pj-navy) 10%, transparent);
  color: var(--pj-navy);
}

.status-pill {
  display: inline-flex;
  align-items: center;
  padding: 0.25rem 0.65rem;
  border-radius: 999px;
  font-size: 0.75rem;
  font-weight: 700;
}

.status--publicado {
  background: color-mix(in srgb, #16a34a 16%, transparent);
  color: #15803d;
}

.status--en-proceso {
  background: color-mix(in srgb, #2563eb 16%, transparent);
  color: #1d4ed8;
}

.status--borrador {
  background: color-mix(in srgb, #f59e0b 18%, transparent);
  color: #b45309;
}

.status--cerrado,
.status--cancelado,
.status--default {
  background: color-mix(in srgb, #64748b 16%, transparent);
  color: #475569;
}

.events-footer {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 0.75rem;
  margin-top: auto;
  position: sticky;
  bottom: 0;
  z-index: 4;
  padding: 0.45rem 0 0.15rem;
  background: color-mix(in srgb, var(--pj-bg) 92%, transparent);
  backdrop-filter: blur(8px);
}

.events-footer p {
  min-width: 0;
  margin: 0;
}

@media (max-width: 899px) {
  .events-footer {
    padding-right: 9.75rem;
  }
}

@media (max-width: 860px) {
  .event-card {
    grid-template-columns: 5.5rem 1fr auto;
  }

  .event-card__icon {
    display: none;
  }
}

@media (max-width: 560px) {
  .event-card {
    grid-template-columns: 1fr;
  }

  .event-card__media {
    width: 100%;
    height: 8rem;
  }

  .event-card__side {
    flex-direction: row;
    justify-content: space-between;
    width: 100%;
  }
}
</style>
