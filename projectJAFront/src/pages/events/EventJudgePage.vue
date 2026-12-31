<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useMediaQuery } from '@vueuse/core'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { useToast } from 'primevue/usetoast'
import Button from 'primevue/button'
import Dialog from 'primevue/dialog'
import Popover from 'primevue/popover'
import InputNumber from 'primevue/inputnumber'
import InputText from 'primevue/inputtext'
import Textarea from 'primevue/textarea'
import PageLoader from '@/components/PageLoader.vue'
import AppStackDrawer from '@/components/drawers/AppStackDrawer.vue'
import EventJudgeClubList from '@/components/events/EventJudgeClubList.vue'
import EventJudgeTreeNodes from '@/components/events/EventJudgeTreeNodes.vue'
import EventJudgeActivityCard from '@/components/events/EventJudgeActivityCard.vue'
import EvidenceMediaPreview from '@/components/events/EvidenceMediaPreview.vue'
import { eventsService } from '@/services/eventsService'
import { fastImageUrl, resolveAssetUrl, toCssImageUrl } from '@/modules/settings/assetUrl'
import { extractBannerHeroVars } from '@/utils/dominantColor'
import { cssColor } from '@/utils/color'
import { iconBoxStyle, resolveEventIconColor } from '@/utils/iconVisual'
import { getApiErrorMessage, isNetworkError } from '@/services/api'
import { activityMailNoticeText } from '@/modules/events/activityMailNotice'
import { parseDeadlineMs } from '@/modules/events/deadlineCountdown'
import { FieldPackMissingError } from '@/services/fieldModeService'
import { resolveCachedEvidenceUrl } from '@/modules/fieldMode/evidenceCache'
import { useFieldModeStore } from '@/stores/fieldMode'
import type { FieldPhotoOutboxItem } from '@/modules/fieldMode/types'
import type {
  EventoEvidenciaItem,
  EventoValorComprobante,
  JudgeBoard,
  JudgeCalificacion,
  JudgeClub,
  JudgeClubResumen,
  JudgeDetailTab,
  JudgeNodeStatus,
  JudgeSubevento,
  JudgeTreeNode,
  ParticipationCalificacion,
} from '@/modules/events/types'
import { previewFromEvidenceUrl } from '@/modules/events/evidencePreview'
import { formatDateTime } from '@/modules/events/dateUtils'

type ClubFilter = 'todos' | 'pendientes' | 'evaluados'
type JudgeBrowseMode = 'club-first' | 'event-first'
type ClubSort = 'nombre_asc' | 'nombre_desc' | 'fecha_asc' | 'fecha_desc'

const BROWSE_MODE_KEY = 'pj.judgeBrowseMode'
const CLUB_SORT_KEY = 'pj.judgeClubSort'
const CLUB_SORTS: ClubSort[] = ['nombre_asc', 'nombre_desc', 'fecha_asc', 'fecha_desc']

function readBrowseMode(): JudgeBrowseMode {
  if (typeof localStorage === 'undefined') return 'club-first'
  return localStorage.getItem(BROWSE_MODE_KEY) === 'event-first' ? 'event-first' : 'club-first'
}

function readClubSort(): ClubSort {
  if (typeof localStorage === 'undefined') return 'fecha_asc'
  const stored = localStorage.getItem(CLUB_SORT_KEY)
  return CLUB_SORTS.includes(stored as ClubSort) ? (stored as ClubSort) : 'fecha_asc'
}

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const toast = useToast()
const fieldMode = useFieldModeStore()

const loading = ref(true)
const saving = ref(false)
const notifyingDirector = ref(false)
const confirmSendVisible = ref(false)
const confirmMode = ref<'score' | 'aviso'>('score')
const pendingGoNext = ref(false)
const noticeRecipients = ref<Array<{ rol: string; email: string; name: string }>>([])
const loadingNoticeRecipients = ref(false)
const unlockingEvidence = ref(false)
const board = ref<JudgeBoard | null>(null)
const selectedSubeventoId = ref<number | null>(null)
const selectedActividadId = ref<number | null>(null)
const selectedOrgId = ref<number | null>(null)
const clubFilter = ref<ClubFilter>('pendientes')
const browseMode = ref<JudgeBrowseMode>(readBrowseMode())
const clubSort = ref<ClubSort>(readClubSort())
const isEventFirst = computed(() => browseMode.value === 'event-first')
const clubSortOptions = computed(() => [
  { value: 'nombre_asc' as const, label: t('events.judgeClubSortNameAsc') },
  { value: 'nombre_desc' as const, label: t('events.judgeClubSortNameDesc') },
  { value: 'fecha_asc' as const, label: t('events.judgeClubSortDateAsc') },
  { value: 'fecha_desc' as const, label: t('events.judgeClubSortDateDesc') },
])
const search = ref('')
const observaciones = ref('')
const genericScore = ref<number | null>(null)
const puestoEntrega = ref('')
const durMin = ref(0)
const chronoRunning = ref(false)
const chronoBaseMs = ref(0)
const chronoStartedAt = ref<number | null>(null)
let chronoFrame = 0
const durSec = ref(0)
const durCs = ref(0)
const resultadoObtenido = ref<number | null>(null)
const criterioScores = ref<Record<number, number>>({})
const selectedEvidenceId = ref<number | null>(null)
const expandedTreeIds = ref<Set<number>>(new Set())
const treeBodyEl = ref<HTMLElement | null>(null)
const treeInitialized = ref(false)
const drawerVisible = ref(false)
const treeSheetVisible = ref(false)
const clubSheetVisible = ref(false)
const clubSheetOpenedOnce = ref(false)
const pendingClubMenu = ref<InstanceType<typeof Popover> | null>(null)
const isMobile = useMediaQuery('(max-width: 900px)')
const drawerPosition = computed(() => (isMobile.value ? 'bottom' : 'right'))
const gradingDrawerLevel = computed(() => (isMobile.value && isEventFirst.value ? 3 : 1))

const eventId = computed(() => Number(route.params.id))
const isCampo = computed(() => route.name === 'campo.judge')
const photoInput = ref<HTMLInputElement | null>(null)
const attachingPhoto = ref(false)
const localPhotos = ref<FieldPhotoOutboxItem[]>([])
const localPhotoUrls = ref<Record<string, string>>({})
const cachedPreviewSrc = ref<string | null>(null)
const bannerUrl = computed(() => resolveAssetUrl(board.value?.evento.banner_url))
const logoUrl = computed(() => resolveAssetUrl(board.value?.evento.image_url))
const heroCoverUrl = computed(() => bannerUrl.value || logoUrl.value)
const showEventLogo = computed(() => Boolean(logoUrl.value && bannerUrl.value))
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

const subevento = computed<JudgeSubevento | null>(() => {
  if (!selectedSubeventoId.value) return null
  return board.value?.subevento ?? null
})
const actividad = computed<JudgeSubevento | null>(() => {
  if (!selectedActividadId.value && !selectedSubeventoId.value) return null
  return board.value?.actividad ?? board.value?.subevento ?? null
})
const activityCoverUrl = computed(
  () => resolveAssetUrl(actividad.value?.image_url) ?? actividad.value?.image_url ?? null,
)
const clubSwitcherStyle = computed(() => {
  if (!activityCoverUrl.value) return undefined
  return { '--switcher-image': toCssImageUrl(activityCoverUrl.value) }
})

const selectedClub = computed<JudgeClub | JudgeClubResumen | null>(() => {
  if (!board.value || !selectedOrgId.value) return null
  const fromActivity = board.value.clubes.find((c) => c.organizacion_id === selectedOrgId.value)
  if (fromActivity) return fromActivity
  return board.value.clubes_resumen?.find((c) => c.organizacion_id === selectedOrgId.value) ?? null
})

function clubLogoSrc(url?: string | null): string | null {
  return resolveAssetUrl(url)
}

const clubesCatalog = computed<JudgeClubResumen[]>(() => board.value?.clubes_resumen ?? [])

function clubPendingForActivity(club: JudgeClubResumen, actividadId: number | null): number {
  if (!actividadId || !board.value?.pendientes) return club.eventos_pendientes ?? 0
  return Number(board.value.pendientes[String(club.organizacion_id)]?.[String(actividadId)] || 0)
}

function clubScoredActivity(club: JudgeClubResumen, actividadId: number | null): boolean {
  if (!actividadId || !board.value?.evaluados) return club.estado === 'evaluado'
  return board.value.evaluados[String(club.organizacion_id)]?.[String(actividadId)] != null
}

const selectedBrowseEventId = computed(
  () => selectedActividadId.value ?? selectedSubeventoId.value,
)

const hasEventSelection = computed(() => selectedBrowseEventId.value != null)

const filteredClubs = computed(() => {
  const q = search.value.trim().toLowerCase()
  const actId = isEventFirst.value ? selectedBrowseEventId.value : null
  const rows = clubesCatalog.value.filter((club) => {
    const pending = clubPendingForActivity(club, actId)
    if (clubFilter.value === 'pendientes' && pending <= 0) return false
    if (clubFilter.value === 'evaluados' && !clubScoredActivity(club, actId)) return false
    if (q && !club.nombre.toLowerCase().includes(q)) return false
    return true
  })
  if (!isEventFirst.value) return rows
  return [...rows].sort((a, b) => compareClubs(a, b, clubSort.value))
})

/** Clubes del alcance actual (sin filtro de búsqueda) para navegar en el drawer. */
const drawerClubs = computed(() => {
  if (isEventFirst.value) return filteredClubs.value
  if (board.value?.clubes?.length) return board.value.clubes
  return clubesCatalog.value
})

const pendingActivityId = computed(
  () => actividad.value?.id ?? selectedActividadId.value ?? selectedBrowseEventId.value,
)

const pendingClubsForActivity = computed(() => {
  const actId = pendingActivityId.value
  if (!actId) return [] as JudgeClubResumen[]
  return clubesCatalog.value
    .filter((club) => clubPendingForActivity(club, actId) > 0)
    .sort((a, b) => compareClubs(a, b, clubSort.value))
})

const canPickPendingClub = computed(() => pendingClubsForActivity.value.length > 0)

const pendingClubNavIndex = computed(() =>
  pendingClubsForActivity.value.findIndex((c) => c.organizacion_id === selectedOrgId.value),
)

const clubNavIndex = computed(() =>
  drawerClubs.value.findIndex((c) => c.organizacion_id === selectedOrgId.value),
)

const clubNavLabel = computed(() => {
  const idx = clubNavIndex.value
  if (idx < 0 || !drawerClubs.value.length) return ''
  return `${idx + 1} / ${drawerClubs.value.length}`
})

const canGoPrevClub = computed(() => clubNavIndex.value > 0)
const canGoNextClub = computed(() => {
  const idx = clubNavIndex.value
  return idx >= 0 && idx < drawerClubs.value.length - 1
})

const filterCounts = computed(() => {
  const clubs = clubesCatalog.value
  const actId = isEventFirst.value ? selectedBrowseEventId.value : null
  return {
    todos: clubs.length,
    pendientes: clubs.filter((c) => clubPendingForActivity(c, actId) > 0).length,
    evaluados: clubs.filter((c) =>
      actId ? clubScoredActivity(c, actId) : c.estado === 'evaluado',
    ).length,
  }
})

const clubHasSelection = computed(() => selectedOrgId.value != null)

const judgeTree = computed(() => board.value?.arbol ?? [])

const clubPendientes = computed(() => {
  if (!selectedOrgId.value || !board.value?.pendientes) return {} as Record<string, number>
  return board.value.pendientes[String(selectedOrgId.value)] || {}
})

const selectedClubPendingTotal = computed(() => {
  if (!selectedOrgId.value) return 0
  const row = clubesCatalog.value.find((c) => c.organizacion_id === selectedOrgId.value)
  if (row) return row.eventos_pendientes ?? 0
  return Object.keys(clubPendientes.value).length
})

const clubEvaluados = computed(() => {
  if (!selectedOrgId.value || !board.value?.evaluados) return {} as Record<string, number>
  return board.value.evaluados[String(selectedOrgId.value)] || {}
})

const clubEvidencias = computed(() => {
  if (!selectedOrgId.value || !board.value?.evidencias) return {} as Record<number, number>
  const raw = board.value.evidencias[String(selectedOrgId.value)] || {}
  const map: Record<number, number> = {}
  for (const [id, count] of Object.entries(raw)) {
    map[Number(id)] = Number(count) || 0
  }
  return map
})

const selectedActivityClub = computed((): JudgeClub | null => {
  const fromBoard = activityClubForOrg(selectedOrgId.value)
  if (fromBoard) return fromBoard
  const club = selectedClub.value
  if (!club) return null
  return {
    organizacion_id: club.organizacion_id,
    nombre: club.nombre,
    logo_url: club.logo_url,
    estado: club.estado,
    evidencias_count: club.evidencias_count ?? 0,
    evidencias: [],
    participantes: [],
    calificacion: null,
    eventos_pendientes: club.eventos_pendientes,
    evidencias_pendientes: 'evidencias_pendientes' in club ? club.evidencias_pendientes : 0,
    eventos_evaluados: club.eventos_evaluados,
  }
})

const treeSelectedId = computed(() => selectedActividadId.value ?? selectedSubeventoId.value)

const canScoreActivity = computed(() => {
  const act = actividad.value
  if (!act) return false
  if (act.puede_calificar != null) return Boolean(act.puede_calificar)
  return Boolean(act.es_calificable)
})

function nodeCanScore(node: JudgeTreeNode): boolean {
  if (node.puede_calificar != null) return Boolean(node.puede_calificar)
  return Boolean(node.es_calificable)
}

const activityDefaultTab = computed<JudgeDetailTab>(() => 'info')

const obsResultado = computed<ParticipationCalificacion | null>(() => {
  const club = selectedActivityClub.value
  if (!club) return null
  const cal = club.calificacion
  if (!cal && !club.observaciones_director) return null
  return {
    id: cal?.id ?? null,
    puntaje_obtenido: cal?.puntaje_obtenido ?? 0,
    observaciones: cal?.observaciones ?? null,
    calificado_por: cal?.calificado_por ?? null,
    updated_at: cal?.updated_at ?? null,
    detalles: cal?.detalles ?? [],
    observaciones_director:
      club.observaciones_director ?? cal?.observaciones_director ?? null,
    observaciones_director_updated_at:
      club.observaciones_director_updated_at ??
      cal?.observaciones_director_updated_at ??
      null,
  }
})

const canWriteJudgeObs = computed(
  () => canScoreActivity.value && Boolean(selectedActivityClub.value?.calificacion),
)

const drawerTitle = computed(() => t('events.judgeClubsTitle'))

const drawerSubtitle = computed(() => {
  const act = actividad.value?.name
  const parent = parentEventName.value || board.value?.evento.name || ''
  if (act && parent && parent !== act) return `${act} · ${parent}`
  return act || parent || t('events.judgeTitle')
})

const CRIT_ICONS = [
  'pi pi-flag',
  'pi pi-users',
  'pi pi-lightbulb',
  'pi pi-check-circle',
  'pi pi-star',
  'pi pi-heart',
]

function criterionIcon(icon: string | null | undefined, index: number): string {
  const value = (icon || '').trim()
  if (value) return value.startsWith('pi ') ? value : `pi ${value}`
  return CRIT_ICONS[index % CRIT_ICONS.length]
}

function clubInitials(name?: string | null): string {
  const parts = (name || '').trim().split(/\s+/).filter(Boolean).slice(0, 2)
  const letters = parts.map((part) => part[0] || '').join('')
  return letters.toUpperCase() || 'CL'
}

const gradingProgress = computed(() => {
  const clubs = drawerClubs.value
  const actId = selectedActividadId.value ?? selectedSubeventoId.value
  const total = clubs.length
  const done = clubs.filter((club) => clubScoredActivity(club, actId)).length
  const pct = total ? Math.round((done / total) * 100) : 0
  return { total, done, pct }
})

const displayMaxScore = computed(() => {
  if (splitCriteria.value && hasCriteria.value && !awardsParticipation.value) {
    return judgeCriteriaMax.value || 0
  }
  return Number(maxScore.value ?? participationBase.value ?? 0)
})

function closeGradingDrawer(): void {
  drawerVisible.value = false
}

function findTreeNode(nodes: JudgeTreeNode[], id: number): JudgeTreeNode | null {
  for (const node of nodes) {
    if (node.id === id) return node
    const found = findTreeNode(node.hijos ?? [], id)
    if (found) return found
  }
  return null
}

function findTreeParent(
  nodes: JudgeTreeNode[],
  id: number,
  parent: JudgeTreeNode | null = null,
): JudgeTreeNode | null | undefined {
  for (const node of nodes) {
    if (node.id === id) return parent
    const found = findTreeParent(node.hijos ?? [], id, node)
    if (found !== undefined) return found
  }
  return undefined
}

const activityIconClass = computed(() => {
  const act = actividad.value
  const icon =
    act?.icono?.trim() ||
    act?.categoria_subevento?.icono?.trim() ||
    act?.tipo_evento?.icono?.trim() ||
    'pi pi-flag'
  return icon.startsWith('pi ') ? icon : `pi ${icon}`
})

const parentEventName = computed(() => {
  const actId = actividad.value?.id
  if (!actId) return board.value?.evento.name || ''

  const treeParent = findTreeParent(judgeTree.value, actId)
  if (treeParent?.name) return treeParent.name

  if (subevento.value && subevento.value.id !== actId) return subevento.value.name

  const rootName = board.value?.evento.name
  if (rootName && rootName !== actividad.value?.name) return rootName
  return ''
})

/** Hijos del evento padre actual (rama seleccionada o actividad con hijos). */
const activityChildNodes = computed(() => {
  const tree = judgeTree.value
  const branchId = subevento.value?.id
  if (branchId) {
    const branch = findTreeNode(tree, branchId)
    if (branch?.hijos?.length) return branch.hijos
  }
  const actId = actividad.value?.id
  if (actId) {
    const act = findTreeNode(tree, actId)
    if (act?.hijos?.length) return act.hijos
  }
  return [] as JudgeTreeNode[]
})

const judgeHiddenTabs = computed<JudgeDetailTab[]>(() => {
  const hidden: JudgeDetailTab[] = ['categoria']
  if (!activityChildNodes.value.length) hidden.push('puntaje')
  return hidden
})

const treePendingById = computed(() => {
  const map: Record<number, number> = {}
  const walk = (nodes: JudgeTreeNode[]): number => {
    let sum = 0
    for (const node of nodes) {
      const self = pendingForEvento(node.id)
      const children = node.hijos?.length ? walk(node.hijos) : 0
      const total = self + children
      map[node.id] = total
      sum += total
    }
    return sum
  }
  walk(judgeTree.value)
  return map
})

const treeStatusById = computed(() => {
  const map: Record<number, JudgeNodeStatus> = {}
  const walk = (nodes: JudgeTreeNode[]): JudgeNodeStatus => {
    let anyPending = false
    let anyScored = false
    let anyRelevant = false
    for (const node of nodes) {
      let status: JudgeNodeStatus = 'neutral'
      const childStatus = node.hijos?.length ? walk(node.hijos) : 'neutral'
      const pending = pendingForEvento(node.id)
      const scored = isEvaluado(node.id)

      if (pending > 0) {
        status = 'en_revision'
        anyPending = true
        anyRelevant = true
      } else if (nodeCanScore(node)) {
        anyRelevant = true
        if (scored) {
          status = 'evaluado'
          anyScored = true
        }
      }

      if (childStatus === 'pendiente' || childStatus === 'en_revision') {
        status = node.hijos?.length ? 'pendiente' : 'en_revision'
        anyPending = true
        anyRelevant = true
      } else if (status === 'neutral' && childStatus === 'evaluado') {
        status = 'evaluado'
        anyScored = true
        anyRelevant = true
      } else if (childStatus === 'evaluado') {
        anyScored = true
        anyRelevant = true
        if (status === 'neutral') status = 'evaluado'
      }

      map[node.id] = status
    }
    if (anyPending) return 'pendiente'
    if (anyScored) return 'evaluado'
    return anyRelevant ? 'neutral' : 'neutral'
  }
  walk(judgeTree.value)
  return map
})

function pendingForEvento(eventoId: number): number {
  if (isEventFirst.value) {
    const pendientes = board.value?.pendientes ?? {}
    let total = 0
    for (const byEvent of Object.values(pendientes)) {
      total += Number(byEvent?.[String(eventoId)] || 0)
    }
    return total
  }
  return Number(clubPendientes.value[String(eventoId)] || 0)
}

function isEvaluado(eventoId: number): boolean {
  if (isEventFirst.value) {
    const evaluados = board.value?.evaluados ?? {}
    return Object.values(evaluados).some((byEvent) => byEvent?.[String(eventoId)] != null)
  }
  return clubEvaluados.value[String(eventoId)] != null
}

function toggleBrowseMode(): void {
  browseMode.value = browseMode.value === 'club-first' ? 'event-first' : 'club-first'
  localStorage.setItem(BROWSE_MODE_KEY, browseMode.value)
  treeSheetVisible.value = false
  clubSheetVisible.value = false
  drawerVisible.value = false
  clubSheetOpenedOnce.value = false
}

function persistClubSort(value: ClubSort): void {
  clubSort.value = value
  localStorage.setItem(CLUB_SORT_KEY, value)
}

function clubInscriptionAt(club: JudgeClubResumen): string | null {
  const byEvent = board.value?.inscripciones?.[String(club.organizacion_id)]
  const actId = selectedBrowseEventId.value
  if (actId != null && byEvent?.[String(actId)]) return byEvent[String(actId)]
  const rootId = board.value?.evento?.id
  if (rootId != null && byEvent?.[String(rootId)]) return byEvent[String(rootId)]
  return club.fecha_inscripcion ?? null
}

function compareClubs(a: JudgeClubResumen, b: JudgeClubResumen, sort: ClubSort): number {
  const byName = a.nombre.localeCompare(b.nombre, 'es', { sensitivity: 'base' })
  if (sort === 'nombre_asc') return byName
  if (sort === 'nombre_desc') return -byName
  const ta = clubInscriptionAt(a)
  const tb = clubInscriptionAt(b)
  const pa = ta ? Date.parse(ta) : NaN
  const pb = tb ? Date.parse(tb) : NaN
  const ha = Number.isFinite(pa)
  const hb = Number.isFinite(pb)
  let byDate = 0
  if (ha && hb) byDate = pa - pb
  else if (ha) byDate = -1
  else if (hb) byDate = 1
  if (sort === 'fecha_desc') byDate = -byDate
  return byDate || byName
}

function clubEnrolledLabel(club: JudgeClubResumen): string {
  const at = clubInscriptionAt(club)
  if (!at) return ''
  return t('events.judgeClubEnrolledAt', { date: formatDateTime(at) })
}

function collectExpandableIds(nodes: JudgeTreeNode[], into: Set<number>): void {
  for (const node of nodes) {
    if (node.hijos?.length) {
      into.add(node.id)
      collectExpandableIds(node.hijos, into)
    }
  }
}

function syncExpandedTree(nodes: JudgeTreeNode[]): void {
  const next = new Set<number>()
  collectExpandableIds(nodes, next)
  expandedTreeIds.value = next
}

function toggleTreeNode(id: number): void {
  const next = new Set(expandedTreeIds.value)
  if (next.has(id)) next.delete(id)
  else next.add(id)
  expandedTreeIds.value = next
}

function expandPendingTreeBranches(): void {
  const pendingMap = treePendingById.value
  const next = new Set(expandedTreeIds.value)
  const walk = (nodes: JudgeTreeNode[], ancestors: number[]): void => {
    for (const node of nodes) {
      const path = [...ancestors, node.id]
      if ((pendingMap[node.id] || 0) > 0) {
        for (const id of ancestors) next.add(id)
        if (node.hijos?.length) next.add(node.id)
      }
      if (node.hijos?.length) walk(node.hijos, path)
    }
  }
  walk(judgeTree.value, [])
  expandedTreeIds.value = next
}

function scrollToFirstPendingEvent(): void {
  const row = treeBodyEl.value?.querySelector('.judge-tree__row.is-pendiente')
  if (!(row instanceof HTMLElement)) return
  row.scrollIntoView({ block: 'center', behavior: 'smooth' })
}

function findSelectableFor(eventoId: number) {
  const all = board.value?.subeventos ?? []
  const candidates = all.filter(
    (s) => s.id === eventoId || (s.actividad_ids?.includes(eventoId) ?? false),
  )
  if (!candidates.length) return null
  return [...candidates].sort((a, b) => (b.depth ?? 0) - (a.depth ?? 0))[0]
}

async function onTreeNodeSelect(node: JudgeTreeNode): Promise<void> {
  if (!isEventFirst.value && !clubHasSelection.value) {
    toast.add({
      severity: 'info',
      summary: t('events.judgePhaseClubFirst'),
      detail: t('events.judgeSelectClubFirst'),
      life: 3000,
    })
    return
  }

  const sel = findSelectableFor(node.id)
  if (!sel) return

  const isLeafActivity = Boolean(nodeCanScore(node) && node.id !== sel.id)
  const isSelfCalificable =
    Boolean(nodeCanScore(node) && node.id === sel.id && !sel.tiene_hijos_calificables)

  if (isLeafActivity || isSelfCalificable) {
    if (selectedSubeventoId.value === sel.id && selectedActividadId.value === node.id) {
      if (isEventFirst.value && isMobile.value) {
        openClubSheet()
        return
      }
      if (!isEventFirst.value || clubHasSelection.value) openGradingDrawer()
      return
    }
    selectedSubeventoId.value = sel.id
    selectedActividadId.value = node.id
    await load(true)
    if (isEventFirst.value && isMobile.value) {
      openClubSheet()
      return
    }
    if (!isEventFirst.value || clubHasSelection.value) openGradingDrawer()
    return
  }

  await onSubeventoChange(sel.id)
  if (!nodeCanScore(node)) {
    drawerVisible.value = false
    clubSheetVisible.value = false
    clubSheetOpenedOnce.value = false
    return
  }
  if (isEventFirst.value && isMobile.value) {
    openClubSheet()
    return
  }
  if (!isEventFirst.value || clubHasSelection.value) openGradingDrawer()
}

function openClubSheet(): void {
  if (!isMobile.value || !isEventFirst.value) return
  drawerVisible.value = false
  clubSheetVisible.value = true
  clubSheetOpenedOnce.value = true
}

function openGradingDrawer(): void {
  if (isMobile.value && !isEventFirst.value) treeSheetVisible.value = false
  drawerVisible.value = true
}

const hasCriteria = computed(() => (actividad.value?.criterios?.length ?? 0) > 0)
const criteriaShared = computed(() => actividad.value?.criterios_compartidos !== false)
const splitCriteria = computed(() => actividad.value?.criterios_compartidos === false)

const resultadoEsperado = computed(() => actividad.value?.resultado_esperado ?? null)
const awardsParticipation = computed(() => Boolean(actividad.value?.puntaje_por_participar))
const scoreByParticipation = computed(() => awardsParticipation.value)
const participationBase = computed(() => {
  if (!actividad.value?.puntaje_por_participar) return 0
  return Number(actividad.value.puntaje_maximo ?? 0)
})
const configuredPenalty = computed(() => {
  const activity = actividad.value
  if (!activity?.permite_editar_despues_fin || !activity.maneja_penalizaciones) return 0
  return Math.max(0, Number(activity.puntos_penalizacion ?? 0))
})
const latePenaltyConfigured = computed(() => configuredPenalty.value > 0)
const latestEvidenceAtMs = computed(() => {
  const stamps = visibleEvidencias.value
    .map((ev) => (ev.created_at ? Date.parse(ev.created_at) : NaN))
    .filter((ms) => Number.isFinite(ms))
  return stamps.length ? Math.max(...stamps) : null
})
const evidenceIsLate = computed(() => {
  if (!latePenaltyConfigured.value) return false
  const deadline = parseDeadlineMs(actividad.value?.ends_at)
  const submitted = latestEvidenceAtMs.value
  return deadline != null && submitted != null && submitted > deadline
})
const participationPenalty = computed(() => {
  if (!scoreByParticipation.value || !evidenceIsLate.value) return 0
  return Math.min(configuredPenalty.value, participationBase.value)
})
const participationNet = computed(() =>
  Math.max(0, Math.round((participationBase.value - participationPenalty.value) * 100) / 100),
)
const rejectingReceipt = ref(false)
const selectedReceiptId = ref<number | null>(null)

function formatPts(value: number): string {
  const n = Math.round(Number(value || 0) * 100) / 100
  return Number.isInteger(n) ? String(n) : String(n)
}
const usesChrono = computed(() => actividad.value?.modo_captura_tiempo === 'cronometro')

function formatDuration(min: number, sec: number, cs: number): string {
  const m = Math.max(0, Math.floor(Number(min) || 0))
  const s = Math.min(59, Math.max(0, Math.floor(Number(sec) || 0)))
  const c = Math.min(99, Math.max(0, Math.floor(Number(cs) || 0)))
  return `${m}:${String(s).padStart(2, '0')}.${String(c).padStart(2, '0')}`
}

function parseDuration(value: string | null | undefined): { min: number; sec: number; cs: number } {
  const match = /^(\d{1,3}):([0-5]\d)\.(\d{2})$/.exec((value || '').trim())
  if (!match) return { min: 0, sec: 0, cs: 0 }
  return { min: Number(match[1]), sec: Number(match[2]), cs: Number(match[3]) }
}

const tiempoEntrega = computed(() => formatDuration(durMin.value, durSec.value, durCs.value))

const chronoDisplay = computed(() => {
  const m = Math.max(0, Math.floor(Number(durMin.value) || 0))
  const s = Math.min(59, Math.max(0, Math.floor(Number(durSec.value) || 0)))
  const c = Math.min(99, Math.max(0, Math.floor(Number(durCs.value) || 0)))
  return `${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}.${String(c).padStart(2, '0')}`
})

function durationToMs(min: number, sec: number, cs: number): number {
  return (Math.max(0, min) * 60 + Math.max(0, sec)) * 1000 + Math.max(0, cs) * 10
}

function applyMsToDuration(ms: number): void {
  const capped = Math.max(0, Math.min(ms, 999 * 60 * 1000 + 59 * 1000 + 990))
  const totalCs = Math.floor(capped / 10)
  durCs.value = totalCs % 100
  const totalSec = Math.floor(totalCs / 100)
  durSec.value = totalSec % 60
  durMin.value = Math.min(999, Math.floor(totalSec / 60))
}

function syncChronoFace(): void {
  if (chronoStartedAt.value == null) return
  applyMsToDuration(chronoBaseMs.value + (performance.now() - chronoStartedAt.value))
}

function tickChrono(): void {
  if (!chronoRunning.value) return
  syncChronoFace()
  chronoFrame = requestAnimationFrame(tickChrono)
}

function startChrono(): void {
  if (chronoRunning.value) return
  chronoBaseMs.value = durationToMs(durMin.value, durSec.value, durCs.value)
  chronoStartedAt.value = performance.now()
  chronoRunning.value = true
  tickChrono()
}

function pauseChrono(): void {
  if (!chronoRunning.value) return
  syncChronoFace()
  chronoRunning.value = false
  chronoStartedAt.value = null
  cancelAnimationFrame(chronoFrame)
}

function resetChrono(): void {
  pauseChrono()
  durMin.value = 0
  durSec.value = 0
  durCs.value = 0
  chronoBaseMs.value = 0
}

const criteriaBonusTotal = computed(() => {
  if (!hasCriteria.value || !actividad.value) return 0
  return actividad.value.criterios.reduce((sum, c) => sum + (Number(criterioScores.value[c.id]) || 0), 0)
})

const scoredTotal = computed(() => {
  if (!actividad.value) return 0
  if (scoreByParticipation.value) {
    return Math.round((participationNet.value + criteriaBonusTotal.value) * 100) / 100
  }
  if (hasCriteria.value) {
    return criteriaBonusTotal.value
  }
  const expected = resultadoEsperado.value
  if (expected != null && expected > 0 && resultadoObtenido.value != null) {
    const max = Number(actividad.value.puntaje_maximo ?? 0)
    return Math.round((resultadoObtenido.value / expected) * max * 100) / 100
  }
  return Number(genericScore.value) || 0
})

const maxScore = computed(() => actividad.value?.puntaje_maximo ?? null)

const judgeCriteriaMax = computed(() =>
  (actividad.value?.criterios ?? []).reduce((sum, row) => sum + (Number(row.puntos) || 0), 0),
)

const scorePct = computed(() => {
  const cap = Number(displayMaxScore.value) || 0
  if (!cap) return 0
  return Math.min(100, Math.round((scoredTotal.value / cap) * 100))
})

const scoreOverflow = computed(() => {
  if (scoreByParticipation.value) return false
  const cap = splitCriteria.value ? judgeCriteriaMax.value : maxScore.value
  if (cap == null) return false
  return scoredTotal.value > cap + 0.001
})

function isJudgeObservationPhoto(item: EventoEvidenciaItem): boolean {
  return item.tipo === 'imagen' && (item.titulo || '').trim() === 'Foto del juez'
}

const uploadedJudgePhotos = computed<EventoEvidenciaItem[]>(() =>
  (selectedActivityClub.value?.evidencias ?? []).filter(isJudgeObservationPhoto),
)

const hasJudgePhotos = computed(
  () => uploadedJudgePhotos.value.length > 0 || localPhotos.value.length > 0,
)

const visibleEvidencias = computed<EventoEvidenciaItem[]>(() =>
  (selectedActivityClub.value?.evidencias ?? []).filter((item) => !isJudgeObservationPhoto(item)),
)

function judgePhotoSrc(item: EventoEvidenciaItem): string {
  return resolveAssetUrl(item.url) || item.url || ''
}

const requiresEvidence = computed(() => Boolean(actividad.value?.requiere_evidencia))

const missingRequiredEvidence = computed(
  () =>
    requiresEvidence.value &&
    visibleEvidencias.value.filter((item) => item.estado !== 'borrador').length === 0,
)

const canPersistJudgeScore = computed(
  () =>
    Boolean(selectedOrgId.value && actividad.value && canScoreActivity.value) &&
    !missingRequiredEvidence.value,
)

const showEvidenceUnlock = computed(
  () => requiresEvidence.value && Boolean(selectedActivityClub.value?.calificacion),
)

const showScoreHintRow = computed(
  () => (!scoreByParticipation.value && splitCriteria.value) || showEvidenceUnlock.value,
)

const showEvidencePanel = computed(
  () => requiresEvidence.value || visibleEvidencias.value.length > 0,
)

const selectedEvidence = computed<EventoEvidenciaItem | null>(() => {
  const list = visibleEvidencias.value
  if (!list.length) return null
  if (selectedEvidenceId.value) {
    return list.find((e) => e.id === selectedEvidenceId.value) ?? list[0]
  }
  return list[0]
})

const evidencePreview = computed(() => {
  const ev = selectedEvidence.value
  const src = cachedPreviewSrc.value || ev?.url
  if (!src) return null
  return previewFromEvidenceUrl(src, {
    preferredTipo: ev?.tipo,
    title: ev?.titulo,
  })
})

const clubReceipts = computed<EventoValorComprobante[]>(
  () => selectedActivityClub.value?.comprobantes ?? [],
)
const selectedReceipt = computed<EventoValorComprobante | null>(() => {
  const list = clubReceipts.value
  if (!list.length) return null
  if (selectedReceiptId.value) {
    return list.find((item) => item.id === selectedReceiptId.value) ?? list[0]
  }
  return list[0]
})
const receiptPreview = computed(() => {
  const receipt = selectedReceipt.value
  const src = resolveAssetUrl(receipt?.archivo_url) || receipt?.archivo_url
  if (!src) return null
  const mime = (receipt.mime_type || '').toLowerCase()
  const name = (receipt.archivo_nombre || '').toLowerCase()
  const preferredTipo = mime.includes('pdf') || name.endsWith('.pdf') ? 'pdf' : 'imagen'
  return previewFromEvidenceUrl(src, {
    preferredTipo,
    title: receipt.archivo_nombre || t('events.judgeReceiptsTitle'),
  })
})

function money(value: number): string {
  return Number(value || 0).toLocaleString('es-CO', {
    style: 'currency',
    currency: 'COP',
    maximumFractionDigits: 0,
  })
}

function receiptStatusLabel(estado: string): string {
  if (estado === 'pendiente') return t('events.statusReview')
  return t(`events.comprobanteEstado.${estado}`, estado)
}

function receiptChipClass(estado: string): string {
  if (estado === 'pendiente') return 'is-review'
  return `is-${estado}`
}

async function rejectSelectedReceipt(): Promise<void> {
  const receipt = selectedReceipt.value
  if (!actividad.value || !receipt || receipt.estado === 'aprobado') return
  rejectingReceipt.value = true
  try {
    const saved = await eventsService.rejectValorComprobante(actividad.value.id, receipt.id)
    if (board.value && selectedOrgId.value) {
      const orgId = selectedOrgId.value
      board.value = {
        ...board.value,
        clubes: board.value.clubes.map((club) =>
          club.organizacion_id === orgId
            ? {
                ...club,
                comprobantes: (club.comprobantes ?? []).map((item) =>
                  item.id === saved.id ? saved : item,
                ),
              }
            : club,
        ),
      }
    }
    toast.add({
      severity: 'success',
      summary: t('common.success'),
      detail: t('events.judgeReceiptRejected'),
      life: 3500,
    })
    await load(true)
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
  } finally {
    rejectingReceipt.value = false
  }
}

function revokeLocalPhotoUrls(): void {
  for (const url of Object.values(localPhotoUrls.value)) {
    URL.revokeObjectURL(url)
  }
  localPhotoUrls.value = {}
}

async function refreshLocalPhotos(): Promise<void> {
  revokeLocalPhotoUrls()
  if (!selectedOrgId.value || !selectedActividadId.value) {
    localPhotos.value = []
    return
  }
  const items = await fieldMode.cachedPhotos(
    eventId.value,
    selectedActividadId.value,
    selectedOrgId.value,
  )
  localPhotos.value = items
  const urls: Record<string, string> = {}
  for (const item of items) {
    urls[item.id] = URL.createObjectURL(item.blob)
  }
  localPhotoUrls.value = urls
}

async function onPhotoPicked(event: Event): Promise<void> {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (!file) return
  if (!selectedOrgId.value || !selectedActividadId.value) {
    toast.add({
      severity: 'warn',
      summary: t('common.warning'),
      detail: t('fieldMode.photoNeedClub'),
      life: 3500,
    })
    return
  }
  if (!file.type.startsWith('image/')) {
    toast.add({
      severity: 'warn',
      summary: t('common.warning'),
      detail: t('fieldMode.photoNeedImage'),
      life: 3500,
    })
    return
  }
  attachingPhoto.value = true
  try {
    if (fieldMode.online && !isCampo.value) {
      try {
        await eventsService.storeJudgePhoto(selectedActividadId.value, {
          organizacion_id: selectedOrgId.value,
          archivo: file,
        })
        await load(true)
        toast.add({
          severity: 'success',
          summary: t('common.success'),
          detail: t('events.judgeSaved'),
          life: 3000,
        })
        return
      } catch (error) {
        if (!isNetworkError(error)) throw error
      }
    }
    await fieldMode.enqueuePhoto(
      eventId.value,
      selectedActividadId.value,
      selectedOrgId.value,
      file,
    )
    await refreshLocalPhotos()
    toast.add({
      severity: 'success',
      summary: t('common.success'),
      detail: t('fieldMode.photoQueued'),
      life: 3500,
    })
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
  } finally {
    attachingPhoto.value = false
  }
}

function hydrateForm(club: JudgeClub | null): void {
  pauseChrono()
  observaciones.value = club?.calificacion?.observaciones || ''
  const details = club?.calificacion?.detalles ?? []
  const map: Record<number, number> = {}
  for (const c of actividad.value?.criterios ?? []) {
    const found = details.find((d) => d.criterio_evaluacion_id === c.id)
    map[c.id] = found ? Number(found.puntos) : 0
  }
  criterioScores.value = map
  genericScore.value = club?.calificacion ? Number(club.calificacion.puntaje_obtenido) : null
  puestoEntrega.value = club?.calificacion?.puesto_entrega || ''
  const duration = parseDuration(club?.calificacion?.tiempo_entrega)
  durMin.value = duration.min
  durSec.value = duration.sec
  durCs.value = duration.cs
  resultadoObtenido.value =
    club?.calificacion?.resultado_obtenido != null ? Number(club.calificacion.resultado_obtenido) : null
  selectedEvidenceId.value = club?.evidencias?.[0]?.id ?? null
  selectedReceiptId.value = club?.comprobantes?.[0]?.id ?? null
}

function activityClubForOrg(orgId: number | null): JudgeClub | null {
  if (!orgId || !board.value) return null
  return board.value.clubes.find((c) => c.organizacion_id === orgId) ?? null
}

async function load(keepClub = false): Promise<void> {
  const prevOrg = keepClub ? selectedOrgId.value : null
  loading.value = true
  try {
    if (!keepClub && !selectedSubeventoId.value) {
      const qSub = route.query.subevento_id
      if (qSub != null && qSub !== '') {
        const sid = Number(qSub)
        if (Number.isFinite(sid) && sid > 0) {
          selectedSubeventoId.value = sid
          selectedActividadId.value = sid
        }
      }
    }
    board.value = await loadJudgeBoard()
    if (board.value.arbol?.length && !treeInitialized.value) {
      syncExpandedTree(board.value.arbol)
      treeInitialized.value = true
    }
    const clubs = board.value.clubes
    if (prevOrg) {
      selectedOrgId.value = prevOrg
    } else if (!selectedOrgId.value) {
      const qOrg = route.query.organizacion_id
      if (qOrg != null && qOrg !== '') {
        const orgId = Number(qOrg)
        const fromResumen = (board.value.clubes_resumen ?? []).find(
          (c) => c.organizacion_id === orgId,
        )
        const fromClubes = clubs.find((c) => c.organizacion_id === orgId)
        if (fromResumen || fromClubes) {
          selectedOrgId.value = orgId
        }
      }
    }
    // Fase 1: no auto-seleccionar club; el juez elige primero.
    hydrateForm(activityClubForOrg(selectedOrgId.value))
  } catch (error) {
    if (keepClub && board.value && (error instanceof FieldPackMissingError || isNetworkError(error))) {
      return
    }
    toast.add({
      severity: error instanceof FieldPackMissingError ? 'warn' : 'error',
      summary: t('common.error'),
      detail:
        error instanceof FieldPackMissingError
          ? t('fieldMode.needPack')
          : getApiErrorMessage(error),
      life: 4000,
    })
    router.push(
      isCampo.value
        ? { name: 'campo' }
        : route.query.from === 'campamentos'
          ? { name: 'campamentos' }
          : { name: 'events' },
    )
  } finally {
    loading.value = false
  }
}

async function loadJudgeBoard() {
  if (isCampo.value) {
    try {
      return await fieldMode.getJudgeBoard(
        eventId.value,
        selectedSubeventoId.value,
        selectedActividadId.value,
      )
    } catch (error) {
      if (error instanceof FieldPackMissingError && fieldMode.online) {
        return eventsService.judgeBoard(
          eventId.value,
          selectedSubeventoId.value,
          selectedActividadId.value,
        )
      }
      throw error
    }
  }
  if (!fieldMode.online) {
    return fieldMode.getJudgeBoard(
      eventId.value,
      selectedSubeventoId.value,
      selectedActividadId.value,
    )
  }
  try {
    return await eventsService.judgeBoard(
      eventId.value,
      selectedSubeventoId.value,
      selectedActividadId.value,
    )
  } catch (error) {
    if (isNetworkError(error)) {
      return fieldMode.getJudgeBoard(
        eventId.value,
        selectedSubeventoId.value,
        selectedActividadId.value,
      )
    }
    throw error
  }
}

async function onSubeventoChange(id: number | null): Promise<void> {
  if (id === selectedSubeventoId.value && board.value?.subevento?.id === id && !selectedActividadId.value) {
    return
  }
  selectedSubeventoId.value = id
  selectedActividadId.value = null
  await load(true)
}

function selectClub(club: JudgeClub | JudgeClubResumen): void {
  const keepDrawer = drawerVisible.value
  selectedOrgId.value = club.organizacion_id
  hydrateForm(activityClubForOrg(club.organizacion_id))
  if (isEventFirst.value) {
    if (hasEventSelection.value && canScoreActivity.value) {
      drawerVisible.value = true
    }
    return
  }
  if (isMobile.value) {
    if (keepDrawer && actividad.value) {
      drawerVisible.value = true
      return
    }
    treeSheetVisible.value = true
    return
  }
  if (keepDrawer && actividad.value) {
    drawerVisible.value = true
  }
}

function clubPendingCount(club: JudgeClubResumen): number {
  if (isEventFirst.value) {
    return clubPendingForActivity(club, selectedBrowseEventId.value)
  }
  return club.eventos_pendientes ?? 0
}

function clubTurn(index: number): number {
  return index + 1
}

function criterionMax(criterioId: number): number {
  const c = actividad.value?.criterios.find((x) => x.id === criterioId)
  return c ? Number(c.puntos) : 0
}

function clampCriterion(criterioId: number, value: number | null): void {
  const max = criterionMax(criterioId)
  let next = Number(value) || 0
  if (next < 0) next = 0
  if (next > max) next = max
  criterioScores.value = { ...criterioScores.value, [criterioId]: next }
}

function clubStatusMeta(estado: string): { label: string; css: string } {
  if (estado === 'evaluado') {
    return { label: t('events.statusScored'), css: 'is-scored' }
  }
  if (estado === 'en_revision') {
    return { label: t('events.statusReview'), css: 'is-review' }
  }
  return { label: t('events.statusPending'), css: 'is-pending' }
}

function applyEvidenceEditUnlock(): void {
  if (!board.value || !selectedOrgId.value) return
  const orgId = selectedOrgId.value
  board.value = {
    ...board.value,
    clubes: board.value.clubes.map((club) =>
      club.organizacion_id === orgId && club.calificacion
        ? {
            ...club,
            calificacion: { ...club.calificacion, permite_editar_evidencia: true },
          }
        : club,
    ),
  }
}

async function unlockDirectorEvidence(): Promise<void> {
  if (!actividad.value || !selectedOrgId.value) return
  unlockingEvidence.value = true
  try {
    await eventsService.unlockJudgeEvidenceEdit(actividad.value.id, selectedOrgId.value)
    applyEvidenceEditUnlock()
    toast.add({
      severity: 'success',
      summary: t('common.success'),
      detail: t('events.judgeEvidenceEditUnlocked'),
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
    unlockingEvidence.value = false
  }
}

function applyLocalBoardScore(calificacion: JudgeCalificacion): void {
  if (!board.value || !selectedOrgId.value || !actividad.value) return
  const orgId = selectedOrgId.value
  const actId = actividad.value.id
  const score = Number(calificacion.puntaje_obtenido) || 0
  const max = actividad.value.puntaje_maximo
  const orgKey = String(orgId)
  const actKey = String(actId)
  board.value = {
    ...board.value,
    clubes: board.value.clubes.map((club) =>
      club.organizacion_id === orgId
        ? {
            ...club,
            estado: 'evaluado',
            puntaje_obtenido: score,
            porcentaje: max ? Math.round((score / max) * 100) : club.porcentaje,
            calificacion: {
              ...calificacion,
              observaciones_director: club.calificacion?.observaciones_director ?? club.observaciones_director,
            },
            comprobantes: (club.comprobantes ?? []).map((receipt) =>
              receipt.estado === 'pendiente' ? { ...receipt, estado: 'aprobado' } : receipt,
            ),
          }
        : club,
    ),
    clubes_resumen: (board.value.clubes_resumen ?? []).map((club) => {
      if (club.organizacion_id !== orgId) return club
      const wasPending = club.estado !== 'evaluado'
      return {
        ...club,
        estado: 'evaluado',
        eventos_evaluados: wasPending ? club.eventos_evaluados + 1 : club.eventos_evaluados,
        eventos_pendientes: wasPending ? Math.max(0, club.eventos_pendientes - 1) : club.eventos_pendientes,
      }
    }),
    evaluados: {
      ...(board.value.evaluados ?? {}),
      [orgKey]: {
        ...(board.value.evaluados?.[orgKey] ?? {}),
        [actKey]: score,
      },
    },
  }
}

function evidenceLabel(ev: EventoEvidenciaItem): string {
  return ev.titulo || ev.tipo || t('events.evidenceTitle')
}

function scorePayload(notificar = true) {
  const activity = actividad.value
  const orgId = selectedOrgId.value
  if (!activity || !orgId) {
    throw new Error('Actividad u organización no seleccionada')
  }
  return {
    organizacion_id: orgId,
    observaciones: observaciones.value || null,
    puntaje_obtenido: scoredTotal.value,
    criterios: hasCriteria.value
      ? activity.criterios.map((c) => ({
          criterio_evaluacion_id: c.id,
          puntos: Number(criterioScores.value[c.id]) || 0,
        }))
      : undefined,
    puesto_entrega: activity.requiere_puesto_entrega ? puestoEntrega.value.trim() || null : null,
    tiempo_entrega: activity.requiere_tiempo_entrega ? tiempoEntrega.value : null,
    resultado_obtenido:
      resultadoEsperado.value != null ? resultadoObtenido.value : null,
    notificar,
  }
}

function showMissingEvidenceToast(): void {
  toast.add({
    severity: 'warn',
    summary: t('common.error'),
    detail: t('events.judgeEvidenceRequiredToScore'),
    life: 4500,
  })
}

function validateScore(): boolean {
  if (!actividad.value || !selectedOrgId.value) return false
  if (missingRequiredEvidence.value) {
    showMissingEvidenceToast()
    return false
  }
  if (!canScoreActivity.value) {
    toast.add({
      severity: 'warn',
      summary: t('common.error'),
      detail: actividad.value.es_calificable
        ? t('events.judgeNotAssigned')
        : t('events.judgeReadOnlyParent'),
      life: 4000,
    })
    return false
  }
  if (!actividad.value.es_calificable) {
    toast.add({
      severity: 'warn',
      summary: t('common.error'),
      detail: t('events.judgePickChildActivity'),
      life: 3500,
    })
    return false
  }
  if (scoreOverflow.value) {
    toast.add({
      severity: 'warn',
      summary: t('common.error'),
      detail: t('events.judgeScoreOverflow'),
      life: 3500,
    })
    return false
  }

  if (hasCriteria.value) {
    for (const c of actividad.value.criterios) {
      const pts = Number(criterioScores.value[c.id]) || 0
      if (pts > Number(c.puntos) + 0.001) {
        toast.add({
          severity: 'warn',
          summary: t('common.error'),
          detail: t('events.judgeCriterionOverflow', { name: c.nombre, max: c.puntos }),
          life: 3500,
        })
        return false
      }
    }
  }

  return true
}

function requestSaveScore(goNext: boolean): void {
  pauseChrono()
  if (!validateScore()) return
  pendingGoNext.value = goNext
  confirmMode.value = 'score'
  confirmSendVisible.value = true
  void loadNoticeRecipients()
}

function requestNotifyDirector(): void {
  if (!actividad.value || !selectedOrgId.value || !canScoreActivity.value) return
  if (missingRequiredEvidence.value) {
    showMissingEvidenceToast()
    return
  }
  confirmMode.value = 'aviso'
  pendingGoNext.value = false
  confirmSendVisible.value = true
  void loadNoticeRecipients()
}

async function loadNoticeRecipients(): Promise<void> {
  noticeRecipients.value = []
  if (!actividad.value || !selectedOrgId.value || isCampo.value) return
  loadingNoticeRecipients.value = true
  try {
    const result = await eventsService.previewDirectorNotice(
      actividad.value.id,
      selectedOrgId.value,
    )
    noticeRecipients.value = result.destinos ?? []
  } catch {
    noticeRecipients.value = []
  } finally {
    loadingNoticeRecipients.value = false
  }
}

async function confirmJudgeAction(notificar: boolean): Promise<void> {
  const ok =
    confirmMode.value === 'aviso'
      ? notificar
        ? await notifyDirector()
        : await persistScore(false, false)
      : await persistScore(pendingGoNext.value, notificar)
  if (ok) confirmSendVisible.value = false
}

async function persistScore(goNext: boolean, notificar: boolean): Promise<boolean> {
  if (!actividad.value || !selectedOrgId.value) return false
  if (missingRequiredEvidence.value) {
    showMissingEvidenceToast()
    return false
  }
  saving.value = true
  try {
    const result = await fieldMode.saveCalificacion(
      eventId.value,
      actividad.value.id,
      scorePayload(notificar),
      isCampo.value,
    )
    applyLocalBoardScore(result.calificacion)
    const savedPoints = awardsParticipation.value
      ? Math.round(
          ((Number(result.calificacion.puntos_participacion_neta ?? participationNet.value) || 0) +
            (Number(result.calificacion.puntos_criterios ?? criteriaBonusTotal.value) || 0)) *
            100,
        ) / 100
      : Number(result.calificacion.puntaje_obtenido ?? scoredTotal.value) || scoredTotal.value
    toast.add({
      severity: 'success',
      summary: result.queued
        ? t('common.success')
        : notificar
          ? t('events.judgeSavedWithScore', { points: formatPts(savedPoints) })
          : t('events.judgeDraftSavedWithScore', { points: formatPts(savedPoints) }),
      detail: result.queued
        ? t('fieldMode.savedOffline')
        : notificar
          ? activityMailNoticeText(result.calificacion.notificaciones)
          : t('events.judgeDraftSavedHint'),
      life: result.queued ? 2500 : 5500,
    })
    await load(true)
    if (goNext) {
      const idx = drawerClubs.value.findIndex((c) => c.organizacion_id === selectedOrgId.value)
      const next =
        drawerClubs.value[idx + 1]
        || drawerClubs.value.find((c) => c.estado === 'en_revision' || c.estado === 'pendiente')
      if (next) selectClub(next)
    }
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

async function notifyDirector(): Promise<boolean> {
  if (!actividad.value || !selectedOrgId.value || !canScoreActivity.value) return false
  if (missingRequiredEvidence.value) {
    showMissingEvidenceToast()
    return false
  }
  notifyingDirector.value = true
  try {
    const result = await eventsService.notifyDirector(actividad.value.id, {
      organizacion_id: selectedOrgId.value,
      observaciones: observaciones.value || null,
    })
    toast.add({
      severity: 'success',
      summary: t('events.judgeNotifySent'),
      detail: activityMailNoticeText(result.notificaciones),
      life: 5500,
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
    notifyingDirector.value = false
  }
}

async function saveJudgeObservacion(): Promise<void> {
  if (!canWriteJudgeObs.value) {
    toast.add({
      severity: 'warn',
      summary: t('common.error'),
      detail: t('events.obsJudgeNeedScore'),
      life: 3500,
    })
    return
  }
  requestSaveScore(false)
}

function goPrevClub(): void {
  if (!canGoPrevClub.value) return
  selectClub(drawerClubs.value[clubNavIndex.value - 1])
}

function goNextClub(): void {
  if (!canGoNextClub.value) return
  selectClub(drawerClubs.value[clubNavIndex.value + 1])
}

function togglePendingClubs(event: Event): void {
  if (!canPickPendingClub.value) return
  pendingClubMenu.value?.toggle(event)
}

function pickPendingClub(club: JudgeClubResumen): void {
  pendingClubMenu.value?.hide()
  if (club.organizacion_id === selectedOrgId.value) return
  selectClub(club)
  void nextTick(() => pendingClubMenu.value?.hide())
}

function onDrawerClubChange(orgId: number | null): void {
  if (orgId == null) return
  const club = drawerClubs.value.find((c) => c.organizacion_id === orgId)
  if (club) selectClub(club)
}

watch(
  () => selectedOrgId.value,
  async (orgId) => {
    hydrateForm(activityClubForOrg(orgId))
    if (!orgId || isEventFirst.value) return
    expandPendingTreeBranches()
    await nextTick()
    requestAnimationFrame(() => scrollToFirstPendingEvent())
  },
)

watch(isMobile, (mobile) => {
  if (!mobile) {
    treeSheetVisible.value = false
    clubSheetVisible.value = false
  }
})

watch(drawerVisible, (open) => {
  if (!open) pendingClubMenu.value?.hide()
  if (open || !isMobile.value) return
  if (isEventFirst.value) {
    if (hasEventSelection.value) clubSheetVisible.value = true
    return
  }
  if (clubHasSelection.value) treeSheetVisible.value = true
})

watch(
  [selectedOrgId, selectedActividadId],
  () => {
    void refreshLocalPhotos()
  },
)

watch(selectedEvidence, async (ev) => {
  if (!ev?.url) {
    cachedPreviewSrc.value = null
    return
  }
  cachedPreviewSrc.value = await resolveCachedEvidenceUrl(ev.url)
})

onMounted(() => {
  void (async () => {
    if (fieldMode.online && fieldMode.pendingForEvent(eventId.value) > 0) {
      await fieldMode.syncPending(eventId.value)
    }
    await load(false)
    await refreshLocalPhotos()
  })()
})

onBeforeUnmount(() => {
  pauseChrono()
  revokeLocalPhotoUrls()
})
</script>

<template>
  <div class="judge-page">
    <PageLoader v-if="loading && !board" />

    <template v-else-if="board">
      <div
        class="judge-top"
        :class="{
          'has-cover': Boolean(heroCoverUrl),
          'has-logo': showEventLogo,
        }"
        :style="heroStyle"
      >
        <div class="judge-top__intro">
          <img
            v-if="showEventLogo && logoUrl"
            class="judge-top__logo"
            :src="logoUrl"
            :alt="board.evento.name"
          />
          <h1>{{ board.evento.name }}</h1>
        </div>

        <div class="judge-top__meta">
          <div class="judge-top__stats">
            <div class="progress-pill">
              <strong>{{ board.progreso.evaluados }}/{{ board.progreso.total }}</strong>
              <span>{{ t('events.judgeProgress', { pct: board.progreso.pct }) }}</span>
            </div>
            <div v-if="actividad" class="max-chip">
              <span>{{ t('events.maxScoreLabel') }}</span>
              <strong>{{ actividad.puntaje_maximo ?? '—' }} pts</strong>
            </div>
          </div>
          <div class="judge-top__actions">
            <Button
              type="button"
              outlined
              :icon="isEventFirst ? 'pi pi-users' : 'pi pi-sitemap'"
              :label="isEventFirst ? t('events.judgeBrowseClubFirst') : t('events.judgeBrowseEventFirst')"
              @click="toggleBrowseMode"
            />
            <Button
              v-if="fieldMode.online"
              type="button"
              outlined
              icon="pi pi-list"
              :label="t('events.judgeMyEvaluations')"
              @click="
                router.push({
                  name: 'events.judge.evaluaciones',
                  params: { id: eventId },
                })
              "
            />
          </div>
        </div>
      </div>

      <p v-if="!judgeTree.length" class="pj-muted empty">{{ t('events.judgeNoSubevents') }}</p>

      <div v-else class="judge-layout" :class="{ 'judge-layout--event-first': isEventFirst }">
        <aside
          v-if="!(isMobile && isEventFirst)"
          class="panel panel--list"
          :class="{ 'is-locked': isEventFirst && !hasEventSelection }"
        >
          <EventJudgeClubList
            v-model:search="search"
            v-model:club-filter="clubFilter"
            :clubs="filteredClubs"
            :selected-org-id="selectedOrgId"
            :is-event-first="isEventFirst"
            :has-event-selection="hasEventSelection"
            :filter-counts="filterCounts"
            :club-sort="clubSort"
            :club-sort-options="clubSortOptions"
            :club-turn="clubTurn"
            :club-logo-src="clubLogoSrc"
            :club-enrolled-label="clubEnrolledLabel"
            :club-pending-count="clubPendingCount"
            :club-status-meta="clubStatusMeta"
            @persist-sort="persistClubSort"
            @select="selectClub"
          />
        </aside>

        <button
          v-if="isMobile && !isEventFirst && clubHasSelection && !treeSheetVisible && !drawerVisible"
          type="button"
          class="tree-reopen"
          @click="treeSheetVisible = true"
        >
          <i class="pi pi-sitemap" />
          <span>{{ t('events.judgeReopenEvents', { club: selectedClub?.nombre || '' }) }}</span>
        </button>

        <button
          v-if="
            isMobile &&
            isEventFirst &&
            hasEventSelection &&
            canScoreActivity &&
            clubSheetOpenedOnce &&
            !clubSheetVisible &&
            !drawerVisible
          "
          type="button"
          class="tree-reopen"
          @click="clubSheetVisible = true"
        >
          <i class="pi pi-users" />
          <span>{{ t('events.judgeReopenClubs', { event: actividad?.name || '' }) }}</span>
        </button>

        <div
          v-if="isMobile && !isEventFirst && treeSheetVisible"
          class="tree-sheet-backdrop"
          @click="treeSheetVisible = false"
        />

        <aside
          class="panel panel--tree"
          :class="{
            'is-locked': !isEventFirst && !clubHasSelection,
            'is-sheet': isMobile && !isEventFirst,
            'is-sheet-open': isMobile && !isEventFirst && treeSheetVisible,
          }"
        >
          <div v-if="isMobile && !isEventFirst" class="tree-sheet__handle" aria-hidden="true" />
          <div class="tree-head">
            <div class="phase-chip">
              <span class="phase-chip__step" :class="{ 'is-ready': isEventFirst || clubHasSelection }">
                {{ isEventFirst ? 1 : 2 }}
              </span>
              <div
                v-if="!isEventFirst && selectedClub"
                class="phase-chip__logo"
              >
                <img
                  v-if="clubLogoSrc(selectedClub.logo_url)"
                  :src="clubLogoSrc(selectedClub.logo_url) || ''"
                  :alt="selectedClub.nombre"
                />
                <span v-else>{{ clubInitials(selectedClub.nombre) }}</span>
              </div>
              <div>
                <strong>{{ isEventFirst ? t('events.judgePhaseEventFirst') : t('events.judgePhaseEvents') }}</strong>
                <p class="pj-muted">
                  <template v-if="isEventFirst">
                    {{ t('events.judgePhaseEventFirstHint') }}
                  </template>
                  <template v-else-if="clubHasSelection">
                    {{ t('events.judgePhaseEventsHintSelected', { club: selectedClub?.nombre || '' }) }}
                    <template v-if="selectedClubPendingTotal > 0">
                      · {{ t('events.judgeClubPendingEvents', { count: selectedClubPendingTotal }) }}
                    </template>
                  </template>
                  <template v-else>
                    {{ t('events.judgePhaseEventsHintLocked') }}
                  </template>
                </p>
              </div>
            </div>
            <button
              v-if="isMobile && !isEventFirst"
              type="button"
              class="tree-sheet__close"
              :aria-label="t('events.judgeEventsSheetClose')"
              @click="treeSheetVisible = false"
            >
              <i class="pi pi-times" />
            </button>
          </div>

          <div v-if="!isEventFirst && !clubHasSelection" class="tree-lock">
            <i class="pi pi-lock" />
            <p>{{ t('events.judgeSelectClubFirst') }}</p>
          </div>

          <div v-else ref="treeBodyEl" class="tree-body">
            <EventJudgeTreeNodes
              :nodes="judgeTree"
              :expanded="expandedTreeIds"
              :selected-id="treeSelectedId"
              :pending-by-id="treePendingById"
              :status-by-id="treeStatusById"
              :pending-label="t('events.statusPending')"
              :review-label="t('events.statusReview')"
              :scored-label="t('events.statusScored')"
              @toggle="toggleTreeNode"
              @select="onTreeNodeSelect"
            />
          </div>
        </aside>
      </div>

      <AppStackDrawer
        v-if="isMobile && isEventFirst"
        v-model:visible="clubSheetVisible"
        :title="t('events.judgePhaseClub')"
        :subtitle="actividad?.name || ''"
        :level="2"
        :position="drawerPosition"
      >
        <EventJudgeClubList
          v-model:search="search"
          v-model:club-filter="clubFilter"
          :show-phase-chip="false"
          :clubs="filteredClubs"
          :selected-org-id="selectedOrgId"
          :is-event-first="isEventFirst"
          :has-event-selection="hasEventSelection"
          :filter-counts="filterCounts"
          :club-sort="clubSort"
          :club-sort-options="clubSortOptions"
          :club-turn="clubTurn"
          :club-logo-src="clubLogoSrc"
          :club-enrolled-label="clubEnrolledLabel"
          :club-pending-count="clubPendingCount"
          :club-status-meta="clubStatusMeta"
          @persist-sort="persistClubSort"
          @select="selectClub"
        />
      </AppStackDrawer>

      <AppStackDrawer
        v-model:visible="drawerVisible"
        :title="drawerTitle"
        :subtitle="drawerSubtitle"
        :level="gradingDrawerLevel"
        :position="drawerPosition"
      >
        <template #header>
          <div class="drawer-club-head">
            <strong>{{ drawerTitle }}</strong>
            <small>{{ drawerSubtitle }}</small>
          </div>
        </template>

        <div v-if="loading" class="drawer-loading">
          <i class="pi pi-spin pi-spinner" />
          <span>{{ t('common.loading') }}</span>
        </div>

        <template v-else-if="actividad">
          <section class="grade-head">
            <div class="grade-head__activity">
              <span
                v-if="actividad.image_url"
                class="grade-head__thumb"
              >
                <img
                  class="pj-fast-img"
                  :src="fastImageUrl(actividad.image_url) || ''"
                  :alt="actividad.name"
                  decoding="async"
                />
              </span>
              <span
                v-else
                class="grade-head__thumb"
                :style="iconBoxStyle(resolveEventIconColor(actividad))"
              >
                <i :class="activityIconClass" />
              </span>
              <div class="grade-head__titles">
                <strong>{{ actividad.name }}</strong>
                <small v-if="parentEventName">{{ parentEventName }}</small>
                <span
                  v-if="selectedClub"
                  class="status-badge"
                  :class="clubStatusMeta(selectedClub.estado).css"
                >
                  {{ clubStatusMeta(selectedClub.estado).label }}
                </span>
              </div>
            </div>

            <div class="grade-head__nav-wrap">
            <div class="grade-head__nav">
              <Button
                type="button"
                outlined
                size="small"
                icon="pi pi-chevron-left"
                :label="t('events.judgePrevClub')"
                :disabled="!canGoPrevClub"
                @click="goPrevClub"
              />
              <button
                v-if="canPickPendingClub"
                type="button"
                class="grade-head__club grade-head__club--picker"
                @click="togglePendingClubs"
              >
                <span>
                  <i class="pi pi-users" />
                  {{ t('events.judgeClubLabel') }}
                </span>
                <strong>{{ selectedClub?.nombre || t('events.judgeSelectClub') }}</strong>
                <small>
                  {{
                    pendingClubNavIndex >= 0
                      ? t('events.judgeClubOfPending', {
                          current: pendingClubNavIndex + 1,
                          total: pendingClubsForActivity.length,
                        })
                      : t('events.judgePendingClubsCount', {
                          count: pendingClubsForActivity.length,
                        })
                  }}
                  <i class="pi pi-chevron-down" />
                </small>
              </button>
              <div v-else class="grade-head__club">
                <span>
                  <i class="pi pi-users" />
                  {{ t('events.judgeClubLabel') }}
                </span>
                <strong>{{ selectedClub?.nombre || t('events.judgeSelectClub') }}</strong>
              </div>
              <Button
                type="button"
                size="small"
                :label="t('events.judgeNextClub')"
                icon="pi pi-chevron-right"
                icon-pos="right"
                :disabled="!canGoNextClub"
                @click="goNextClub"
              />
            </div>
            <Popover
              ref="pendingClubMenu"
              class="pending-clubs-popover"
              append-to="body"
              :base-z-index="1400"
            >
              <p class="pending-clubs-popover__title">{{ t('events.judgePendingClubsTitle') }}</p>
              <div class="pending-clubs-list">
                <button
                  v-for="club in pendingClubsForActivity"
                  :key="club.organizacion_id"
                  type="button"
                  class="pending-clubs-list__item"
                  :class="{ active: selectedOrgId === club.organizacion_id }"
                    @click.stop="pickPendingClub(club)"
                >
                  <span class="pending-clubs-list__avatar">
                    <img
                      v-if="clubLogoSrc(club.logo_url)"
                      :src="clubLogoSrc(club.logo_url) || ''"
                      :alt="club.nombre"
                    />
                    <i v-else class="pi pi-building" />
                  </span>
                  <strong>{{ club.nombre }}</strong>
                </button>
              </div>
            </Popover>
            </div>

            <div class="grade-head__progress">
              <div class="grade-head__progress-top">
                <span>{{ t('events.judgeProgressTitle') }}</span>
                <strong>
                  {{
                    t('events.judgeProgressClubs', {
                      done: gradingProgress.done,
                      total: gradingProgress.total,
                      pct: gradingProgress.pct,
                    })
                  }}
                </strong>
              </div>
              <div class="grade-head__bar" :style="{ '--pct': `${gradingProgress.pct}%` }" />
            </div>
          </section>

          <EventJudgeActivityCard
            :actividad="actividad"
            :default-tab="activityDefaultTab"
            :hidden-tabs="judgeHiddenTabs"
            compact-judge
            :show-evidencia-tab="true"
            :show-calificacion="canScoreActivity"
            :show-observaciones="false"
            observaciones-mode="judge"
            :resultado="obsResultado"
            :judge-observacion="observaciones"
            :can-write-judge-obs="canWriteJudgeObs"
            :saving-judge-obs="saving"
            :tip-text="canScoreActivity ? '' : t('events.judgeReadOnlyParent')"
            :subeventos="activityChildNodes"
            :evidencia-by-id="clubEvidencias"
            :has-club-selected="!!selectedOrgId"
            :hide-media="true"
            :hide-head="true"
            :show-participantes="
              actividad.participantes_min != null ||
              actividad.participantes_max != null ||
              Boolean(actividad.permite_inscribir_no_participantes) ||
              Boolean(selectedActivityClub?.participantes?.length)
            "
            @select-subevento="onTreeNodeSelect"
            @update:judge-observacion="observaciones = $event"
            @save-judge-obs="saveJudgeObservacion"
          >
            <template #participantes>
              <p v-if="!selectedActivityClub?.participantes?.length" class="pj-muted">
                {{ t('events.activityRosterJudgeEmpty') }}
              </p>
              <ul v-else class="judge-roster">
                <li v-for="row in selectedActivityClub.participantes" :key="row.id">
                  <strong>{{ row.nombre }}</strong>
                  <small v-if="row.sexo === 'M'">{{ t('events.activityRosterMale') }}</small>
                  <small v-else-if="row.sexo === 'F'">{{ t('events.activityRosterFemale') }}</small>
                </li>
              </ul>
            </template>
            <template #sticky>
              <template v-if="selectedActivityClub">
                <div class="grade-board">
                  <section class="grade-criteria">
                    <header class="grade-criteria__head">
                      <h3>
                        <i class="pi pi-star" />
                        {{ t('events.criteriaTitle') }}
                      </h3>
                      <span class="grade-criteria__badge">
                        {{
                          t('events.judgeCriteriaTotalBadge', {
                            points: formatPts(displayMaxScore),
                          })
                        }}
                      </span>
                    </header>
                    <p v-if="missingRequiredEvidence" class="grade-board__evidence-block">
                      {{ t('events.judgeEvidenceRequiredToScore') }}
                    </p>

                    <article v-if="scoreByParticipation" class="crit-card crit-card--grant">
                      <span class="crit-card__icon is-grant"><i class="pi pi-verified" /></span>
                      <div class="crit-card__text">
                        <strong>{{ t('events.wizard.subOptScoreByParticipation') }}</strong>
                        <p v-if="participationPenalty > 0">
                          {{ t('events.judgeLatePenaltyLabel') }}
                          −{{ formatPts(participationPenalty) }} pts
                        </p>
                        <p v-else-if="latePenaltyConfigured">
                          {{
                            t('events.judgeLatePenaltyConfiguredHint', {
                              points: formatPts(configuredPenalty),
                            })
                          }}
                        </p>
                      </div>
                      <div class="crit-card__score">
                        <strong>{{ formatPts(participationNet) }}</strong>
                        <small>/ {{ formatPts(participationBase) }} pts</small>
                      </div>
                    </article>

                    <div v-if="showScoreHintRow" class="score-hint-row">
                      <p v-if="splitCriteria && !scoreByParticipation" class="pj-muted">
                        {{ t('events.judgeSplitCriteriaHint') }}
                      </p>
                      <div v-if="showEvidenceUnlock" class="score-hint-row__action">
                        <p
                          v-if="selectedActivityClub.calificacion.permite_editar_evidencia"
                          class="pj-muted"
                        >
                          {{ t('events.judgeEvidenceEditEnabled') }}
                        </p>
                        <Button
                          v-else
                          type="button"
                          outlined
                          size="small"
                          icon="pi pi-unlock"
                          :label="t('events.judgeAllowEvidenceEdit')"
                          :loading="unlockingEvidence"
                          :disabled="!canScoreActivity"
                          @click="unlockDirectorEvidence"
                        />
                      </div>
                    </div>

                    <div
                      v-if="
                        actividad.requiere_puesto_entrega ||
                        actividad.requiere_tiempo_entrega ||
                        resultadoEsperado != null
                      "
                      class="grading-extras"
                    >
                      <section v-if="actividad.requiere_puesto_entrega" class="grade-card">
                        <label>{{ t('events.judgePuestoEntrega') }}</label>
                        <InputText v-model="puestoEntrega" class="w-full" />
                      </section>
                      <section v-if="actividad.requiere_tiempo_entrega" class="grade-card grade-card--chrono">
                        <header class="grade-card__head">
                          <strong>{{ t('events.judgeTiempoEntrega') }}</strong>
                          <small>
                            {{
                              actividad.criterio_tiempo === 'mayor'
                                ? t('events.judgeChronoHintMayor')
                                : t('events.judgeChronoHintMenor')
                            }}
                          </small>
                          <small v-if="!usesChrono">
                            {{ t('events.judgeTiempoDigitarHint') }}
                          </small>
                        </header>
                        <div v-if="usesChrono" class="chrono">
                          <div class="chrono__face" :class="{ 'is-running': chronoRunning }">
                            {{ chronoDisplay }}
                          </div>
                          <div class="chrono__actions">
                            <Button
                              v-if="!chronoRunning"
                              type="button"
                              class="chrono__primary"
                              icon="pi pi-play"
                              :label="t('events.judgeChronoPlay')"
                              :disabled="!canScoreActivity"
                              @click="startChrono"
                            />
                            <Button
                              v-else
                              type="button"
                              class="chrono__primary"
                              icon="pi pi-pause"
                              :label="t('events.judgeChronoPause')"
                              @click="pauseChrono"
                            />
                            <Button
                              type="button"
                              class="chrono__reset"
                              outlined
                              icon="pi pi-replay"
                              :label="t('events.judgeChronoReset')"
                              :disabled="!canScoreActivity && !chronoRunning"
                              @click="resetChrono"
                            />
                          </div>
                        </div>
                        <div v-else class="duration-input">
                          <div>
                            <InputNumber
                              v-model="durMin"
                              :min="0"
                              :max="999"
                              input-class="w-full"
                            />
                            <small>{{ t('events.judgeTiempoMin') }}</small>
                          </div>
                          <span>:</span>
                          <div>
                            <InputNumber
                              v-model="durSec"
                              :min="0"
                              :max="59"
                              input-class="w-full"
                            />
                            <small>{{ t('events.judgeTiempoSec') }}</small>
                          </div>
                          <span>.</span>
                          <div>
                            <InputNumber
                              v-model="durCs"
                              :min="0"
                              :max="99"
                              input-class="w-full"
                            />
                            <small>{{ t('events.judgeTiempoCs') }}</small>
                          </div>
                        </div>
                      </section>
                      <section v-if="resultadoEsperado != null" class="grade-card grade-card--result">
                        <label>
                          {{
                            actividad.resultado_esperado_etiqueta
                              ? t('events.judgeResultadoObtenidoLabeled', {
                                  label: actividad.resultado_esperado_etiqueta,
                                })
                              : t('events.judgeResultadoObtenido')
                          }}
                        </label>
                        <div class="result-row">
                          <InputNumber
                            v-model="resultadoObtenido"
                            :min="0"
                            :max="resultadoEsperado"
                            input-class="w-full"
                          />
                          <span class="result-row__badge">
                            {{
                              actividad.resultado_esperado_etiqueta
                                ? t('events.judgeResultadoOfLabeled', {
                                    got: resultadoObtenido ?? 0,
                                    expected: resultadoEsperado,
                                    label: actividad.resultado_esperado_etiqueta,
                                  })
                                : t('events.judgeResultadoOf', {
                                    got: resultadoObtenido ?? 0,
                                    expected: resultadoEsperado,
                                  })
                            }}
                          </span>
                        </div>
                      </section>
                    </div>

                    <p v-if="splitCriteria && !hasCriteria && !awardsParticipation" class="pj-muted">
                      {{ t('events.judgeCriteriaNotAssigned') }}
                    </p>
                    <template v-else-if="hasCriteria">
                    <article
                      v-for="(c, index) in actividad.criterios"
                      :key="c.id"
                      class="crit-card"
                    >
                      <span
                        class="crit-card__icon"
                        :style="c.color ? { color: cssColor(c.color) } : undefined"
                      >
                        <i :class="criterionIcon(c.icono, index)" />
                      </span>
                      <div class="crit-card__text">
                        <strong>{{ c.nombre }}</strong>
                        <p v-if="c.descripcion">{{ c.descripcion }}</p>
                      </div>
                      <div class="crit-card__score">
                        <InputNumber
                          :model-value="criterioScores[c.id] ?? 0"
                          :min="0"
                          :max="Number(c.puntos)"
                          :max-fraction-digits="2"
                          show-buttons
                          button-layout="vertical"
                          input-class="crit-card__input"
                          @update:model-value="(v) => clampCriterion(c.id, v)"
                        />
                        <small>/ {{ c.puntos }} pts</small>
                      </div>
                    </article>
                    </template>

                    <div
                      v-else-if="!scoreByParticipation && resultadoEsperado == null && !splitCriteria"
                      class="generic-score"
                    >
                      <p class="pj-muted">{{ t('events.criteriaGenericHint') }}</p>
                      <label>{{ t('events.judgeScoreObtained') }}</label>
                      <InputNumber
                        v-model="genericScore"
                        :min="0"
                        :max="maxScore ?? undefined"
                        :max-fraction-digits="2"
                        input-class="w-full"
                      />
                    </div>

                    <div class="club-score-bar" :class="{ 'is-bad': scoreOverflow }">
                      <span>
                        <i class="pi pi-trophy" />
                        {{ t('events.judgeClubScoreBar') }}
                      </span>
                      <strong>
                        {{ formatPts(scoredTotal) }} / {{ formatPts(displayMaxScore) }} pts
                      </strong>
                    </div>
                  </section>

                  <aside class="grade-side">
                    <div class="club-mini">
                      <div class="club-mini__avatar">
                        <img
                          v-if="clubLogoSrc(selectedClub?.logo_url)"
                          :src="clubLogoSrc(selectedClub?.logo_url) || ''"
                          :alt="selectedClub?.nombre"
                        />
                        <span v-else>{{ clubInitials(selectedClub?.nombre) }}</span>
                      </div>
                      <div class="club-mini__text">
                        <strong>{{ selectedClub?.nombre }}</strong>
                        <small>
                          <i class="pi pi-users" />
                          {{ t('events.judgeClubLabel') }}
                        </small>
                      </div>
                      <span
                        v-if="selectedClub"
                        class="status-badge"
                        :class="clubStatusMeta(selectedClub.estado).css"
                      >
                        {{ clubStatusMeta(selectedClub.estado).label }}
                      </span>
                    </div>

                    <div class="score-summary">
                      <h4>
                        <i class="pi pi-chart-bar" />
                        {{ t('events.judgeSummaryTitle') }}
                      </h4>
                      <div class="score-summary__body">
                        <div
                          class="score-ring"
                          :style="{ '--pct': `${scorePct}%` }"
                        >
                          <strong>{{ scorePct }}%</strong>
                        </div>
                        <dl>
                          <div>
                            <dt>{{ t('events.judgeSummaryObtained') }}</dt>
                            <dd>{{ formatPts(scoredTotal) }} pts</dd>
                          </div>
                          <div>
                            <dt>{{ t('events.judgeSummaryMax') }}</dt>
                            <dd>{{ formatPts(displayMaxScore) }} pts</dd>
                          </div>
                          <div>
                            <dt>{{ t('events.judgeSummaryStatus') }}</dt>
                            <dd>
                              <span
                                v-if="selectedClub"
                                class="status-badge"
                                :class="clubStatusMeta(selectedClub.estado).css"
                              >
                                {{ clubStatusMeta(selectedClub.estado).label }}
                              </span>
                            </dd>
                          </div>
                        </dl>
                      </div>
                    </div>

                    <div class="obs-box">
                      <label>
                        <i class="pi pi-comment" />
                        {{ t('events.judgeObsOptional') }}
                      </label>
                      <Textarea
                        v-model="observaciones"
                        rows="4"
                        auto-resize
                        class="w-full"
                        :maxlength="500"
                        :placeholder="t('events.judgeObsPlaceholder')"
                        :disabled="!canScoreActivity"
                      />
                      <input
                        ref="photoInput"
                        type="file"
                        accept="image/*"
                        capture="environment"
                        class="sr-only"
                        @change="onPhotoPicked"
                      />
                      <div class="obs-box__toolbar">
                        <Button
                          type="button"
                          size="small"
                          icon="pi pi-camera"
                          :label="t('fieldMode.photoAttach')"
                          :loading="attachingPhoto"
                          :disabled="!selectedOrgId"
                          @click="photoInput?.click()"
                        />
                        <small>{{ (observaciones || '').length }}/500</small>
                      </div>
                      <ul v-if="hasJudgePhotos" class="obs-photos">
                        <li v-for="item in uploadedJudgePhotos" :key="`up-${item.id}`">
                          <img
                            :src="judgePhotoSrc(item)"
                            :alt="item.titulo || t('fieldMode.judgePhotos')"
                          />
                        </li>
                        <li v-for="item in localPhotos" :key="item.id">
                          <img
                            :src="localPhotoUrls[item.id]"
                            :alt="item.titulo || t('fieldMode.photoLocal')"
                          />
                          <small>{{ t('fieldMode.photoLocal') }}</small>
                        </li>
                      </ul>
                    </div>
                  </aside>
                </div>
              </template>
              <p v-else class="pj-muted empty">{{ t('events.judgeSelectClub') }}</p>
            </template>
            <template #evidencia>
              <section class="evidence-panel">
                    <header v-if="clubReceipts.length || actividad.requiere_pago || actividad.precio != null" class="score-panel__head">
                      <h3>{{ t('events.judgeReceiptsTitle') }}</h3>
                    </header>
                    <p
                      v-if="(actividad.requiere_pago || actividad.precio != null) && !clubReceipts.length"
                      class="pj-muted"
                    >
                      {{ t('events.judgeReceiptEmpty') }}
                    </p>
                    <template v-if="clubReceipts.length">
                      <div class="evidence-tabs">
                        <button
                          v-for="receipt in clubReceipts"
                          :key="receipt.id"
                          type="button"
                          class="evidence-tab"
                          :class="{ active: selectedReceipt?.id === receipt.id }"
                          @click="selectedReceiptId = receipt.id"
                        >
                          <i class="pi pi-wallet" />
                          {{ money(receipt.valor) }}
                        </button>
                      </div>
                      <div v-if="selectedReceipt" class="evidence-card">
                        <div class="evidence-card__tags">
                          <span class="tipo-chip" :class="receiptChipClass(selectedReceipt.estado)">
                            {{ receiptStatusLabel(selectedReceipt.estado) }}
                          </span>
                          <strong>{{ money(selectedReceipt.valor) }}</strong>
                        </div>
                        <p v-if="selectedReceipt.cuenta_bancaria" class="pj-muted">
                          {{ selectedReceipt.cuenta_bancaria.banco || selectedReceipt.cuenta_bancaria.nombre }}
                          · {{ selectedReceipt.cuenta_bancaria.numero_cuenta }}
                        </p>
                        <EvidenceMediaPreview :preview="receiptPreview" />
                        <div
                          v-if="canScoreActivity && selectedReceipt.estado === 'pendiente'"
                          class="receipt-review-actions"
                        >
                          <Button
                            type="button"
                            icon="pi pi-check"
                            :label="t('events.judgeReceiptApprove')"
                            :disabled="!canPersistJudgeScore"
                            @click="requestSaveScore(false)"
                          />
                          <Button
                            type="button"
                            outlined
                            severity="danger"
                            icon="pi pi-times"
                            :label="t('events.judgeReceiptReject')"
                            :loading="rejectingReceipt"
                            @click="rejectSelectedReceipt"
                          />
                        </div>
                      </div>
                    </template>
                    <header class="score-panel__head">
                      <h3>{{ t('events.clubEvidenceTitle') }}</h3>
                      <span v-if="evidenceIsLate" class="evidence-late-chip">
                        {{ t('events.judgeEvidenceLateBadge') }}
                      </span>
                    </header>
                    <p v-if="!visibleEvidencias.length" class="pj-muted">
                      {{
                        requiresEvidence
                          ? t('events.judgeEvidenceRequiredToScore')
                          : t('events.evidenceEmpty')
                      }}
                    </p>
                    <template v-else>
                      <div class="evidence-tabs">
                        <button
                          v-for="ev in visibleEvidencias"
                          :key="ev.id"
                          type="button"
                          class="evidence-tab"
                          :class="{ active: selectedEvidence?.id === ev.id }"
                          @click="selectedEvidenceId = ev.id"
                        >
                          <i
                            :class="{
                              'pi pi-link': ev.tipo === 'link',
                              'pi pi-file-pdf': ev.tipo === 'pdf',
                              'pi pi-image': ev.tipo === 'imagen',
                              'pi pi-volume-up': ev.tipo === 'audio',
                              'pi pi-video': ev.tipo === 'video',
                              'pi pi-file': !['link', 'pdf', 'imagen', 'audio', 'video'].includes(ev.tipo),
                            }"
                          />
                          {{ evidenceLabel(ev) }}
                        </button>
                      </div>

                      <div v-if="selectedEvidence" class="evidence-card">
                        <div class="evidence-card__tags">
                          <span class="tipo-chip">{{ selectedEvidence.tipo }}</span>
                          <span v-if="selectedEvidence.estado === 'borrador'" class="tipo-chip is-draft">
                            {{ t('events.evidenceDraftBadge') }}
                          </span>
                          <span v-else class="tipo-chip is-review">
                            {{ t('events.statusReview') }}
                          </span>
                          <strong>{{ evidenceLabel(selectedEvidence) }}</strong>
                        </div>
                        <p v-if="selectedEvidence.descripcion" class="pj-muted">
                          {{ selectedEvidence.descripcion }}
                        </p>
                        <EvidenceMediaPreview :preview="evidencePreview" />
                      </div>
                    </template>
              </section>
            </template>
          </EventJudgeActivityCard>
        </template>

        <p v-else class="pj-muted empty">{{ t('events.judgeSelectEvent') }}</p>

        <template #footer>
          <div class="grade-footer">
            <Button
              type="button"
              text
              class="grade-footer__list"
              icon="pi pi-list"
              :label="t('events.judgeListClubs')"
              @click="closeGradingDrawer"
            />
            <div class="grade-footer__actions">
              <Button
                v-if="!isMobile"
                type="button"
                text
                :label="t('common.cancel')"
                @click="closeGradingDrawer"
              />
              <Button
                type="button"
                outlined
                class="grade-footer__notify"
                icon="pi pi-envelope"
                :label="isMobile ? t('events.judgeNotifyShort') : t('events.judgeNotifyDirector')"
                :loading="notifyingDirector"
                :disabled="!canPersistJudgeScore"
                @click="requestNotifyDirector"
              />
              <Button
                type="button"
                outlined
                class="grade-footer__save"
                icon="pi pi-save"
                :label="t('common.save')"
                :loading="saving"
                :disabled="!canPersistJudgeScore"
                @click="requestSaveScore(false)"
              />
              <Button
                type="button"
                class="grade-footer__next"
                icon="pi pi-arrow-right"
                icon-pos="right"
                :label="t('events.judgeSaveNext')"
                :loading="saving"
                :disabled="!canPersistJudgeScore"
                @click="requestSaveScore(true)"
              />
            </div>
          </div>
        </template>
      </AppStackDrawer>
    </template>

    <Dialog
      v-model:visible="confirmSendVisible"
      modal
      class="judge-confirm-dialog"
      :header="
        confirmMode === 'aviso'
          ? t('events.judgeNotifyConfirmTitle')
          : t('events.judgeSendConfirmTitle')
      "
      :style="{ width: 'min(28rem, 94vw)' }"
    >
      <p class="confirm-send__text">
        {{
          confirmMode === 'aviso'
            ? t('events.judgeNotifyConfirm')
            : t('events.judgeSendConfirm')
        }}
      </p>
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
          {{ t('events.judgeNotifyNoRecipients') }}
        </p>
      </div>
      <ul v-if="confirmMode === 'score'" class="confirm-send__score">
        <template v-if="scoreByParticipation">
          <li>
            <span>{{ t('events.wizard.subOptScoreByParticipation') }}</span>
            <strong>{{ formatPts(participationBase) }} pts</strong>
          </li>
          <li v-if="participationPenalty > 0" class="is-penalty">
            <span>{{ t('events.judgeLatePenaltyLabel') }}</span>
            <strong>−{{ formatPts(participationPenalty) }} pts</strong>
          </li>
          <li v-if="hasCriteria">
            <span>{{ t('events.judgeCriteriaBonusLabel') }}</span>
            <strong>+{{ formatPts(criteriaBonusTotal) }} pts</strong>
          </li>
        </template>
        <li class="is-total">
          <span>{{ t('events.judgeTotal') }}</span>
          <strong>{{ formatPts(scoredTotal) }} pts</strong>
        </li>
      </ul>
      <template #footer>
        <Button
          :label="t('common.cancel')"
          text
          :disabled="saving || notifyingDirector"
          @click="confirmSendVisible = false"
        />
        <Button
          :label="t('events.evidenceSaveDraft')"
          outlined
          :loading="saving"
          :disabled="notifyingDirector || missingRequiredEvidence"
          @click="confirmJudgeAction(false)"
        />
        <Button
          :label="
            confirmMode === 'aviso'
              ? t('events.judgeNotifyConfirmAccept')
              : t('events.judgeSendConfirmAccept')
          "
          :loading="saving || notifyingDirector"
          :disabled="missingRequiredEvidence"
          @click="confirmJudgeAction(true)"
        />
      </template>
    </Dialog>
  </div>
</template>

<style scoped>
.judge-page {
  --judge-sheet-gap: calc(4.75rem + env(safe-area-inset-top, 0px));
  display: grid;
  gap: 1rem;
}

.judge-top {
  display: flex;
  justify-content: space-between;
  gap: 1rem;
  align-items: flex-start;
  flex-wrap: wrap;
  padding: 1.1rem 1.2rem;
  border-radius: 16px;
  overflow: visible;
  isolation: isolate;
}

.judge-top__intro {
  display: flex;
  align-items: center;
  gap: 0.95rem;
  min-width: 0;
  flex: 1;
}

.judge-top__logo {
  width: 4.5rem;
  height: 4.5rem;
  flex: 0 0 auto;
  object-fit: cover;
  border-radius: 0.9rem;
  border: 3px solid #fff;
  background: #fff;
  box-shadow: 0 10px 22px rgba(15, 23, 42, 0.28);
}

.judge-top.has-cover.has-logo {
  overflow: visible;
  margin-bottom: 2.4rem;
  align-items: flex-end;
}

.judge-top.has-cover.has-logo .judge-top__intro {
  align-items: flex-end;
  align-self: flex-end;
}

.judge-top.has-cover.has-logo .judge-top__logo {
  position: relative;
  z-index: 2;
  margin-bottom: -2.4rem;
}

.judge-top.has-cover {
  min-height: 7.25rem;
  color: var(--hero-text, #fff);
  background-image:
    var(--hero-overlay, linear-gradient(180deg, rgba(7, 18, 42, 0.28) 0%, rgba(7, 18, 42, 0.78) 100%)),
    var(--hero-image);
  background-size: cover;
  background-position: center;
}

.judge-top.has-cover .pj-muted {
  color: var(--hero-muted, rgba(255, 255, 255, 0.82));
}

.judge-top.has-cover :deep(.p-button.p-button-outlined) {
  color: var(--hero-btn-text, #fff);
  background: var(--hero-btn-bg, rgba(15, 23, 42, 0.35));
  border-color: var(--hero-btn-border, rgba(255, 255, 255, 0.38));
}

.judge-top.has-cover :deep(.p-button.p-button-outlined:hover) {
  background: color-mix(in srgb, var(--hero-btn-bg, rgba(15, 23, 42, 0.35)) 80%, #fff);
}

.judge-top.has-cover .progress-pill,
.judge-top.has-cover .max-chip {
  color: var(--hero-chip-text, #fff);
  background: var(--hero-chip-bg, rgba(15, 23, 42, 0.48));
  border-color: var(--hero-chip-border, rgba(255, 255, 255, 0.28));
}

.judge-top.has-cover .progress-pill span,
.judge-top.has-cover .max-chip span {
  color: var(--hero-chip-muted, rgba(255, 255, 255, 0.78));
}

.judge-top.has-cover h1 {
  text-shadow: 0 1px 12px color-mix(in srgb, var(--hero-chip-bg, rgba(15, 23, 42, 0.5)) 70%, transparent);
}

.judge-top h1 {
  margin: 0.15rem 0 0.2rem;
  font-size: 1.45rem;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
}

.judge-top.has-cover.has-logo .judge-top__meta {
  align-self: flex-start;
}

.judge-top__meta {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 0.55rem;
  margin-left: auto;
  flex-shrink: 0;
}

.judge-top__actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 0.45rem;
}

.judge-top__stats {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 0.55rem;
}

.judge-toolbar .field {
  min-width: min(100%, 22rem);
  flex: 1;
}

.judge-toolbar {
  display: flex;
  gap: 0.85rem;
  align-items: flex-end;
  flex-wrap: wrap;
  justify-content: flex-end;
}

.judge-toolbar .field {
  min-width: min(100%, 22rem);
  flex: 1;
}

.judge-toolbar label {
  display: block;
  margin-bottom: 0.25rem;
  font-size: 0.8rem;
  font-weight: 650;
}

.selection-crumb {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.35rem;
  margin-bottom: 0.75rem;
  font-size: 0.86rem;
  color: var(--pj-text-muted, #64748b);
}

.selection-crumb strong {
  color: var(--pj-text, #0f172a);
}

.selection-crumb small {
  margin-left: 0.35rem;
  font-weight: 700;
}

.progress-pill,
.max-chip {
  padding: 0.65rem 0.85rem;
  border-radius: 12px;
  border: 1px solid color-mix(in srgb, var(--pj-border) 80%, transparent);
  background: color-mix(in srgb, var(--pj-bg) 70%, transparent);
}

.progress-pill strong,
.max-chip strong {
  display: block;
}

.progress-pill span,
.max-chip span {
  font-size: 0.72rem;
  color: var(--pj-text-muted);
}

.judge-layout {
  display: grid;
  grid-template-columns: minmax(280px, 380px) minmax(0, 1fr);
  gap: 1rem;
  align-items: start;
}

.judge-layout--event-first {
  grid-template-columns: minmax(280px, 1fr) minmax(420px, 1.2fr);
}

.judge-layout--event-first .panel--tree {
  order: 1;
}

.judge-layout--event-first .panel--list {
  order: 2;
}

.panel {
  border-radius: 16px;
  border: 1px solid color-mix(in srgb, var(--pj-border) 75%, transparent);
  background: color-mix(in srgb, var(--pj-surface, #fff) 94%, transparent);
  padding: 0.9rem;
}

.panel--list,
.panel--tree {
  display: grid;
  gap: 0.55rem;
  max-height: calc(100vh - 12rem);
  overflow: auto;
  align-content: start;
}

.drawer-loading {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 0.55rem;
  padding: 2rem 1rem;
  color: var(--pj-text-muted, #64748b);
  font-size: 0.9rem;
}

.drawer-club-head {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 0.12rem;
  min-width: 0;
}

.drawer-club-head strong {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  max-width: 100%;
}

.drawer-club-head small {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  max-width: 100%;
}

.drawer-club-head .club-item__avatar {
  background: rgb(255 255 255 / 0.16);
  color: #fff;
  box-shadow: 0 0 0 1px rgb(255 255 255 / 0.28);
}

.drawer-club-head__text {
  display: flex;
  flex-direction: column;
  gap: 0.15rem;
  min-width: 0;
}

.drawer-club-head__text strong {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.drawer-event-line {
  opacity: 0.85;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.grade-head {
  display: grid;
  grid-template-columns: minmax(13rem, 1fr) minmax(20rem, 1.25fr) minmax(15rem, 0.9fr);
  gap: 1rem;
  align-items: center;
  padding: 0.75rem 0.85rem;
  border: 1px solid #e2e8f0;
  border-radius: 16px;
  background: #fff;
}

.grade-head__activity {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  gap: 0.7rem;
  align-items: center;
  min-width: 0;
}

.grade-head__thumb {
  width: 3.4rem;
  height: 3.4rem;
  border-radius: 12px;
  overflow: hidden;
  display: grid;
  place-items: center;
  background: #eef2ff;
  color: #1d4ed8;
  flex-shrink: 0;
}

.grade-head__thumb img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.grade-head__titles {
  display: grid;
  gap: 0.2rem;
  min-width: 0;
}

.grade-head__titles strong {
  font-size: 1rem;
  color: #071e48;
  line-height: 1.2;
}

.grade-head__titles small {
  color: #5b6b82;
  font-size: 0.78rem;
}

.grade-head__nav-wrap {
  min-width: 0;
}

.grade-head__nav {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  gap: 0.45rem;
  align-items: center;
}

.grade-head__club {
  display: grid;
  justify-items: center;
  text-align: center;
  min-width: 0;
  color: #071e48;
}

.grade-head__club--picker {
  width: 100%;
  margin: 0;
  padding: 0.2rem 0.45rem;
  border: none;
  border-radius: 10px;
  background: #f8fafc;
  cursor: pointer;
}

.grade-head__club--picker:hover,
.grade-head__club--picker:focus-visible {
  background: #eef4fb;
}

.grade-head__club span {
  font-size: 0.72rem;
  color: #5b6b82;
}

.grade-head__club strong {
  font-size: 0.95rem;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  max-width: 100%;
}

.grade-head__club small {
  display: inline-flex;
  align-items: center;
  gap: 0.25rem;
  font-size: 0.72rem;
  color: #5b6b82;
}

.grade-head__progress {
  display: grid;
  gap: 0.35rem;
  padding-left: 0.75rem;
  border-left: 1px solid #e2e8f0;
}

.grade-head__progress-top {
  display: flex;
  justify-content: space-between;
  gap: 0.5rem;
  font-size: 0.75rem;
  color: #5b6b82;
}

.grade-head__progress-top strong {
  color: #071e48;
  font-weight: 700;
  white-space: nowrap;
}

.grade-head__bar {
  height: 0.45rem;
  border-radius: 999px;
  background: #e2e8f0;
  overflow: hidden;
}

.grade-head__bar::after {
  content: '';
  display: block;
  width: var(--pct, 0%);
  height: 100%;
  border-radius: inherit;
  background: #16a34a;
}

.grade-board {
  display: grid;
  grid-template-columns: minmax(0, 1.35fr) minmax(16rem, 0.85fr);
  gap: 0.85rem;
  align-items: start;
}

.grade-criteria,
.grade-side,
.obs-box {
  border: 1px solid #e2e8f0;
  border-radius: 16px;
  background: #fff;
}

.grade-criteria {
  display: grid;
  gap: 0.55rem;
  padding: 0.75rem;
}

.grade-criteria__head {
  display: flex;
  justify-content: space-between;
  gap: 0.5rem;
  align-items: center;
}

.grade-criteria__head h3 {
  margin: 0;
  display: flex;
  align-items: center;
  gap: 0.4rem;
  font-size: 0.95rem;
  color: #071e48;
}

.grade-criteria__head h3 i {
  color: #2563eb;
}

.grade-criteria__badge {
  padding: 0.2rem 0.6rem;
  border-radius: 999px;
  background: #eef2ff;
  color: #1e3a8a;
  font-size: 0.72rem;
  font-weight: 750;
  white-space: nowrap;
}

.crit-card {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  gap: 0.65rem;
  align-items: center;
  padding: 0.55rem 0.35rem;
  border-bottom: 1px solid #eef2f7;
}

.crit-card:last-of-type {
  border-bottom: 0;
}

.crit-card__icon {
  width: 2rem;
  height: 2rem;
  border-radius: 10px;
  display: grid;
  place-items: center;
  background: #eef2ff;
  color: #2563eb;
  font-size: 0.9rem;
}

.crit-card__icon.is-grant {
  background: #ecfdf5;
  color: #15803d;
}

.crit-card__text {
  min-width: 0;
}

.crit-card__text strong {
  display: block;
  color: #071e48;
  font-size: 0.88rem;
}

.crit-card__text p {
  margin: 0.1rem 0 0;
  color: #5b6b82;
  font-size: 0.75rem;
}

.crit-card__score {
  display: flex;
  align-items: center;
  gap: 0.35rem;
  color: #071e48;
}

.crit-card__score small {
  color: #5b6b82;
  white-space: nowrap;
}

.crit-card__score :deep(.p-inputnumber-input),
.crit-card__input {
  width: 3.4rem;
  text-align: center;
  color: #071e48;
}

.crit-card--grant .crit-card__score strong {
  font-size: 1.05rem;
}

.club-score-bar {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 0.75rem;
  margin-top: 0.25rem;
  padding: 0.7rem 0.85rem;
  border-radius: 12px;
  background: #fffbeb;
  border: 1px solid #fde68a;
  color: #92400e;
  white-space: nowrap;
}

.club-score-bar span {
  display: flex;
  align-items: center;
  gap: 0.45rem;
  font-weight: 700;
}

.club-score-bar.is-bad {
  background: #fff1f2;
  border-color: #fecdd3;
  color: #be123c;
}

.grade-side {
  display: grid;
  gap: 0.75rem;
  padding: 0.75rem;
}

.club-mini {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  gap: 0.55rem;
  align-items: center;
}

.club-mini__avatar {
  width: 2.5rem;
  height: 2.5rem;
  border-radius: 12px;
  overflow: hidden;
  display: grid;
  place-items: center;
  background: #1e3a8a;
  color: #fff;
  font-weight: 800;
  font-size: 0.78rem;
}

.club-mini__avatar img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.club-mini__text {
  display: grid;
  gap: 0.1rem;
  min-width: 0;
}

.club-mini__text strong {
  color: #071e48;
  font-size: 0.92rem;
}

.club-mini__text small {
  display: flex;
  align-items: center;
  gap: 0.28rem;
  color: #5b6b82;
  font-size: 0.72rem;
}

.score-summary {
  padding: 0.15rem 0 0.25rem;
}

.score-summary h4 {
  margin: 0 0 0.55rem;
  display: flex;
  align-items: center;
  gap: 0.35rem;
  font-size: 0.88rem;
  color: #071e48;
}

.score-summary__body {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  gap: 0.75rem;
  align-items: center;
}

.score-ring {
  width: 5.4rem;
  height: 5.4rem;
  border-radius: 50%;
  display: grid;
  place-items: center;
  background:
    radial-gradient(circle closest-side, #fff 68%, transparent 69%),
    conic-gradient(#2563eb var(--pct, 0%), #e2e8f0 0);
  color: #1e3a8a;
  font-size: 0.95rem;
}

.score-summary dl {
  margin: 0;
  display: grid;
  gap: 0.35rem;
}

.score-summary dl div {
  display: flex;
  justify-content: space-between;
  gap: 0.5rem;
  font-size: 0.78rem;
}

.score-summary dt {
  color: #5b6b82;
}

.score-summary dd {
  margin: 0;
  color: #071e48;
  font-weight: 750;
}

.obs-box {
  display: grid;
  gap: 0.35rem;
  padding: 0.75rem;
}

.obs-box label {
  display: flex;
  align-items: center;
  gap: 0.35rem;
  font-size: 0.82rem;
  font-weight: 700;
  color: #071e48;
}

.obs-box :deep(textarea) {
  color: #071e48;
}

.obs-box small {
  justify-self: end;
  color: #5b6b82;
  font-size: 0.72rem;
}

.obs-box__toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
}

.obs-box__toolbar small {
  justify-self: unset;
}

.grade-board__evidence-block {
  margin: 0 0 0.75rem;
  padding: 0.65rem 0.8rem;
  border-radius: 10px;
  background: #fff4e5;
  color: #071e48;
  font-size: 0.85rem;
  line-height: 1.4;
}

.grade-footer {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 0.6rem;
  width: 100%;
}

.grade-footer__actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 0.4rem;
}

.grade-side .obs-box {
  border: 0;
  padding: 0;
}

.club-switcher {
  display: grid;
  gap: 0.4rem;
  padding: 0.5rem 0.65rem;
  margin-bottom: 0.15rem;
  border-radius: 14px;
  border: 1px solid color-mix(in srgb, #2563eb 22%, transparent);
  background: color-mix(in srgb, #2563eb 12%, var(--pj-surface));
  position: sticky;
  top: 0;
  z-index: 2;
  overflow: hidden;
  isolation: isolate;
}

.club-switcher--photo {
  border-color: color-mix(in srgb, #0b2f6b 25%, transparent);
  background:
    linear-gradient(180deg, rgba(7, 30, 72, 0.38) 0%, rgba(7, 30, 72, 0.78) 100%),
    var(--switcher-image) center / cover no-repeat;
  color: #fff;
}

.club-switcher--photo .club-switcher__score,
.club-switcher--photo .club-switcher__count,
.club-switcher--photo .club-switcher__parent,
.club-switcher--photo .club-switcher__index,
.club-switcher--photo .club-switcher__activity-text strong,
.club-switcher--photo .club-switcher__activity-text small {
  color: #fff;
  font-family: var(--pj-font-sans);
  font-weight: 700;
  letter-spacing: 0;
}

.club-switcher--photo .club-switcher__index {
  opacity: 1;
}

.club-switcher--photo :deep(.p-button.p-button-outlined) {
  color: #fff;
  border-color: rgba(255, 255, 255, 0.75);
  background: rgba(7, 30, 72, 0.35);
}

.club-switcher--photo :deep(.p-button.p-button-outlined:hover) {
  color: #fff;
  background: rgba(255, 255, 255, 0.18);
  border-color: #fff;
}

.club-switcher--photo :deep(.p-button.p-button-outlined:disabled) {
  color: rgba(255, 255, 255, 0.55);
  border-color: rgba(255, 255, 255, 0.35);
}

.club-switcher__tags {
  display: flex;
  flex-wrap: wrap;
  gap: 0.4rem;
  align-items: center;
}

.club-switcher__score {
  font-size: 0.78rem;
  font-weight: 700;
  color: var(--pj-text-muted, #64748b);
}

.club-switcher__nav {
  display: grid;
  gap: 0.55rem;
  align-items: center;
}

.club-switcher__activity {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  gap: 0.65rem;
  align-items: center;
  min-width: 0;
}

.club-switcher__thumb {
  width: 2.6rem;
  height: 2.6rem;
  border-radius: 10px;
  overflow: hidden;
  display: grid;
  place-items: center;
  flex-shrink: 0;
  border: 1px solid color-mix(in srgb, #2563eb 22%, transparent);
  background: color-mix(in srgb, #2563eb 12%, #fff);
  color: #1d4ed8;
  font-size: 1.05rem;
}

.club-switcher__thumb img {
  width: 100%;
  height: 100%;
  object-fit: cover;
  display: block;
}

.club-switcher__activity-text {
  display: grid;
  gap: 0.18rem;
  min-width: 0;
}

.club-switcher__activity-text strong {
  font-size: 1.02rem;
  font-weight: 800;
  line-height: 1.25;
  color: #071e48;
}

.club-switcher__activity-text small {
  font-size: 0.75rem;
  font-weight: 650;
  color: #5b6b82;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.club-switcher__cat {
  justify-self: start;
  font-size: 0.68rem;
  font-weight: 700;
  padding: 0.05rem 0.4rem;
  border-radius: 999px;
  border: 1px solid;
  background: #fff;
}

.club-switcher__count {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: 0.55rem;
  min-width: 0;
  font-size: 0.78rem;
  font-weight: 700;
  color: #1d4ed8;
}

.club-switcher__parent {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.club-switcher__index {
  flex-shrink: 0;
  white-space: nowrap;
  opacity: 0.8;
}

.club-switcher__pick {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  gap: 0.4rem;
  align-items: center;
}

.club-switcher__select {
  width: 100%;
  min-width: 0;
}

.club-switcher__arrows {
  display: flex;
  gap: 0.3rem;
}

.club-switcher__arrows :deep(.p-button) {
  width: 2.35rem;
  height: 2.35rem;
  padding: 0;
}

.tree-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 0.55rem;
  position: sticky;
  top: 0;
  background: var(--pj-surface);
  z-index: 1;
  padding-bottom: 0.35rem;
}

.tree-head .phase-chip {
  flex: 1;
  min-width: 0;
}

.tree-head strong {
  font-size: 0.95rem;
}

.tree-head p {
  margin: 0;
  font-size: 0.75rem;
}

.list-head {
  display: grid;
  gap: 0.55rem;
  position: sticky;
  top: 0;
  background: var(--pj-surface);
  z-index: 1;
  padding-bottom: 0.35rem;
}

.filter-tabs {
  margin-bottom: 0.15rem;
}

.club-item__turn {
  width: 1.7rem;
  height: 1.7rem;
  border-radius: 999px;
  display: grid;
  place-items: center;
  font-size: 0.75rem;
  font-weight: 800;
  color: #1d4ed8;
  background: color-mix(in srgb, #2563eb 14%, transparent);
}

.club-item {
  display: grid;
  grid-template-columns: auto 1fr auto;
  gap: 0.65rem;
  align-items: center;
  width: 100%;
  text-align: left;
  padding: 0.65rem;
  border-radius: 12px;
  border: 1px solid transparent;
  background: transparent;
  cursor: pointer;
}

.club-item:has(.club-item__turn) {
  grid-template-columns: auto auto 1fr auto;
}

.club-item:hover,
.club-item.active {
  background: color-mix(in srgb, #2563eb 8%, transparent);
  border-color: color-mix(in srgb, #2563eb 25%, transparent);
}

.club-item__avatar {
  width: 2.5rem;
  height: 2.5rem;
  border-radius: 10px;
  overflow: hidden;
  display: grid;
  place-items: center;
  background: color-mix(in srgb, #2563eb 12%, transparent);
  color: #1d4ed8;
  flex-shrink: 0;
}

.club-item__avatar.lg {
  width: 3.25rem;
  height: 3.25rem;
}

.club-item__avatar img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.club-item__body {
  display: grid;
  gap: 0.15rem;
  min-width: 0;
}

.club-item__body strong {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: #071e48;
}

.club-sort {
  display: grid;
  gap: 0.3rem;
}

.club-sort label {
  font-size: 0.75rem;
  font-weight: 650;
  color: #5b6b82;
}

.club-sort :deep(.p-select) {
  width: 100%;
}

.club-item__score {
  text-align: right;
  font-size: 0.82rem;
}

.club-item__score small {
  display: block;
  color: var(--pj-text-muted);
}

.club-item__pending {
  display: grid;
  justify-items: end;
  align-content: center;
  gap: 0.2rem;
  min-width: 3.2rem;
}

.pending-badge {
  display: inline-grid;
  place-items: center;
  min-width: 1.7rem;
  height: 1.7rem;
  padding: 0 0.4rem;
  border-radius: 999px;
  font-size: 0.75rem;
  font-weight: 800;
  background: color-mix(in srgb, #ea580c 18%, transparent);
  color: #c2410c;
  border: 1px solid color-mix(in srgb, #ea580c 35%, transparent);
}

.phase-chip {
  display: flex;
  gap: 0.65rem;
  align-items: center;
  margin-bottom: 0.35rem;
}

.phase-chip__step {
  width: 1.55rem;
  height: 1.55rem;
  border-radius: 999px;
  display: grid;
  place-items: center;
  flex-shrink: 0;
  font-size: 0.78rem;
  font-weight: 800;
  background: color-mix(in srgb, #94a3b8 20%, transparent);
  color: #475569;
}

.phase-chip__step.is-ready {
  background: color-mix(in srgb, #0f766e 20%, transparent);
  color: #0f766e;
}

.phase-chip__logo {
  width: 2.25rem;
  height: 2.25rem;
  border-radius: 10px;
  overflow: hidden;
  display: grid;
  place-items: center;
  flex-shrink: 0;
  background: #1e3a8a;
  color: #fff;
  font-size: 0.72rem;
  font-weight: 800;
}

.phase-chip__logo img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.phase-chip strong {
  display: block;
  font-family: var(--pj-font-sans);
  font-size: 0.95rem;
  font-weight: 700;
  letter-spacing: 0;
  line-height: 1.25;
  color: var(--pj-text);
}

.phase-chip .pj-muted {
  margin: 0.1rem 0 0;
  font-size: 0.75rem;
  line-height: 1.3;
  color: var(--pj-text-muted);
}

.panel--tree.is-locked,
.panel--list.is-locked {
  opacity: 0.72;
  background: color-mix(in srgb, var(--pj-surface) 88%, var(--pj-bg-muted));
}

.tree-lock {
  display: grid;
  place-items: center;
  gap: 0.55rem;
  min-height: 12rem;
  padding: 1.5rem 1rem;
  text-align: center;
  color: var(--pj-text-muted, #64748b);
  border: 1px dashed color-mix(in srgb, var(--pj-border) 80%, transparent);
  border-radius: 12px;
}

.tree-lock i {
  font-size: 1.4rem;
}

.tree-body {
  min-height: 0;
  overflow: auto;
}

.status-badge {
  display: inline-flex;
  align-self: flex-start;
  padding: 0.1rem 0.45rem;
  border-radius: 999px;
  font-size: 0.68rem;
  font-weight: 700;
}

.status-badge.is-scored {
  background: color-mix(in srgb, #16a34a 14%, transparent);
  color: #15803d;
}

.status-badge.is-pending {
  background: color-mix(in srgb, #ca8a04 16%, transparent);
  color: #a16207;
}

.status-badge.is-review {
  background: color-mix(in srgb, #ea580c 16%, transparent);
  color: #c2410c;
}

.detail-head {
  display: flex;
  justify-content: space-between;
  gap: 1rem;
  flex-wrap: wrap;
  align-items: center;
  padding-bottom: 0.85rem;
  border-bottom: 1px solid color-mix(in srgb, var(--pj-border) 70%, transparent);
}

.detail-head__main {
  display: flex;
  gap: 0.75rem;
  align-items: center;
  min-width: 0;
}

.detail-head h2 {
  margin: 0;
  font-family: var(--pj-font-sans);
  font-size: 1.2rem;
  font-weight: 700;
  letter-spacing: 0;
  color: var(--pj-text);
}

.nav-clubs {
  display: flex;
  gap: 0.25rem;
  flex-wrap: wrap;
}

.workspace {
  display: grid;
  grid-template-columns: 1.15fr 0.85fr;
  gap: 0.75rem;
  margin-top: 0.55rem;
}

.workspace--solo {
  grid-template-columns: 1fr;
}

.score-panel,
.evidence-panel {
  display: grid;
  gap: 0.45rem;
  align-content: start;
}

.score-panel__head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
}

.score-panel__mode {
  padding: 0.18rem 0.55rem;
  border-radius: 999px;
  font-size: 0.7rem;
  font-weight: 750;
  color: #15803d;
  background: color-mix(in srgb, #16a34a 14%, #fff);
  border: 1px solid color-mix(in srgb, #16a34a 28%, transparent);
  white-space: nowrap;
}

.score-breakdown,
.confirm-send__score {
  display: grid;
  gap: 0.22rem;
  padding: 0.55rem 0.7rem;
  border-radius: 12px;
  border: 1px solid color-mix(in srgb, #16a34a 28%, transparent);
  background: color-mix(in srgb, #16a34a 9%, #fff);
}

.score-breakdown__row,
.confirm-send__score li {
  display: flex;
  justify-content: space-between;
  gap: 0.75rem;
  align-items: baseline;
  font-size: 0.84rem;
  color: #071e48;
}

.score-breakdown__row strong,
.confirm-send__score li strong {
  font-weight: 800;
  white-space: nowrap;
}

.score-breakdown__row.is-penalty,
.confirm-send__score li.is-penalty {
  color: #b45309;
}

.score-breakdown__row.is-total,
.confirm-send__score li.is-total {
  margin-top: 0.2rem;
  padding-top: 0.4rem;
  border-top: 1px solid color-mix(in srgb, #16a34a 22%, transparent);
  font-size: 0.92rem;
}

.score-breakdown__hint {
  margin: 0;
  font-size: 0.75rem;
  color: #b45309;
}

.evidence-late-chip {
  padding: 0.18rem 0.55rem;
  border-radius: 999px;
  font-size: 0.7rem;
  font-weight: 750;
  color: #b45309;
  background: #fff7ed;
  border: 1px solid #fdba74;
  white-space: nowrap;
}

.score-panel h3,
.evidence-panel h3 {
  margin: 0;
  font-family: var(--pj-font-sans);
  font-size: 0.95rem;
  font-weight: 700;
  letter-spacing: 0;
  color: var(--pj-text);
}

.score-roster {
  display: grid;
  gap: 0.45rem;
}

.score-roster h4 {
  margin: 0;
  font-size: 0.88rem;
  font-weight: 700;
  color: var(--pj-text);
}

.score-roster h4 small {
  font-weight: 600;
  color: var(--pj-text-muted, #64748b);
}

.score-hint-row {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: 0.75rem;
}

.score-hint-row .pj-muted {
  margin: 0;
  flex: 1 1 16rem;
}

.score-hint-row__action {
  flex: 0 0 auto;
}

.score-hint-row__action .pj-muted {
  flex: none;
}

.evidence-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
}

.obs-photos__label {
  margin: 0;
  font-size: 0.8rem;
  font-weight: 650;
  color: var(--pj-text);
}

.obs-photos {
  list-style: none;
  margin: 0;
  padding: 0;
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(88px, 1fr));
  gap: 0.5rem;
}

.obs-photos li {
  display: grid;
  gap: 0.25rem;
}

.obs-photos img {
  width: 100%;
  aspect-ratio: 1;
  object-fit: cover;
  border-radius: 8px;
  border: 1px solid var(--pj-border);
}

.obs-photos small {
  color: var(--pj-text-muted);
  font-size: 0.7rem;
}

.sr-only {
  position: absolute;
  width: 1px;
  height: 1px;
  padding: 0;
  margin: -1px;
  overflow: hidden;
  clip: rect(0, 0, 0, 0);
  white-space: nowrap;
  border: 0;
}

.criteria-table {
  display: grid;
  gap: 0.2rem;
}

.criteria-row {
  display: grid;
  grid-template-columns: 1.4fr 0.55fr 0.75fr;
  gap: 0.4rem;
  align-items: center;
  padding: 0.28rem 0.2rem;
  border-bottom: 1px solid color-mix(in srgb, var(--pj-border) 55%, transparent);
}

.criteria-row--head {
  font-size: 0.72rem;
  font-weight: 700;
  text-transform: uppercase;
  color: var(--pj-text-muted);
}

.max-pts {
  font-weight: 700;
  text-align: center;
}

.generic-score {
  display: grid;
  gap: 0.35rem;
}

.total-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 0.7rem 0.85rem;
  border-radius: 12px;
  background: color-mix(in srgb, #2563eb 8%, transparent);
  border: 1px solid color-mix(in srgb, #2563eb 20%, transparent);
}

.total-row--bad {
  background: color-mix(in srgb, #dc2626 10%, transparent);
  border-color: color-mix(in srgb, #dc2626 28%, transparent);
  color: #b91c1c;
}

.total-row small {
  margin-left: 0.35rem;
  font-weight: 600;
  opacity: 0.8;
}

.field label {
  display: block;
  margin-bottom: 0.25rem;
  font-size: 0.8rem;
  font-weight: 650;
}

.director-obs-box {
  margin-top: 0.85rem;
  padding: 0.75rem 0.85rem;
  border-radius: 12px;
  background: color-mix(in srgb, #0f766e 8%, transparent);
  border: 1px solid color-mix(in srgb, #0f766e 22%, transparent);
}

.director-obs-box h4 {
  margin: 0 0 0.35rem;
  font-size: 0.82rem;
  color: #0f766e;
}

.director-obs-box p {
  margin: 0;
  font-size: 0.9rem;
  line-height: 1.45;
  color: #334155;
  white-space: pre-wrap;
}

.form-actions {
  display: flex;
  justify-content: flex-end;
  gap: 0.5rem;
  flex-wrap: wrap;
}

.evidence-tabs {
  margin-bottom: 0.15rem;
}

.evidence-card {
  display: grid;
  gap: 0.4rem;
  padding: 0.85rem;
  border-radius: 12px;
  border: 1px solid color-mix(in srgb, var(--pj-border) 75%, transparent);
  background: color-mix(in srgb, var(--pj-bg) 70%, transparent);
}

.evidence-card__tags {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.4rem;
}

.evidence-card__tags strong {
  font-size: 0.92rem;
  color: #071e48;
}

.tipo-chip {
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

.tipo-chip.is-aprobado {
  background: color-mix(in srgb, #16a34a 16%, transparent);
  color: #166534;
}

.tipo-chip.is-rechazado {
  background: color-mix(in srgb, #dc2626 16%, transparent);
  color: #b91c1c;
}

.receipt-review-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
  margin-top: 0.75rem;
}

.grading-extras {
  display: grid;
  gap: 0.75rem;
  margin-bottom: 1rem;
}

.grade-card {
  display: grid;
  gap: 0.55rem;
  padding: 0.85rem 0.9rem;
  border-radius: 14px;
  border: 1px solid color-mix(in srgb, var(--pj-border, #cbd5e1) 80%, transparent);
  background: color-mix(in srgb, #2563eb 4%, #fff);
}

.grade-card > label,
.grade-card__head strong {
  color: #071e48;
  font-size: 0.92rem;
  font-weight: 700;
  line-height: 1.25;
}

.grade-card__head {
  display: grid;
  gap: 0.2rem;
  text-align: center;
}

.grade-card__head small {
  color: #5b6b82;
  font-size: 0.78rem;
  line-height: 1.35;
}

.grade-card--result > label {
  text-align: center;
}

.result-row {
  display: grid;
  gap: 0.55rem;
  justify-items: center;
}

.result-row :deep(.p-inputnumber) {
  width: 100%;
  max-width: 12rem;
}

.result-row__badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 4.5rem;
  padding: 0.35rem 0.75rem;
  border-radius: 999px;
  background: color-mix(in srgb, #2563eb 12%, #fff);
  color: #1d4ed8;
  font-size: 0.88rem;
  font-weight: 700;
}

.chrono {
  display: grid;
  gap: 0.75rem;
  justify-items: center;
}

.chrono__face {
  width: 100%;
  max-width: 18rem;
  padding: 0.85rem 1rem;
  border-radius: 16px;
  background: #071e48;
  color: #f8fafc;
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 2.35rem;
  font-weight: 700;
  letter-spacing: 0.06em;
  text-align: center;
}

.chrono__face.is-running {
  background: #14532d;
}

.chrono__actions {
  display: grid;
  gap: 0.55rem;
  width: 100%;
  max-width: 18rem;
}

.chrono__actions :deep(.p-button) {
  width: 100%;
  justify-content: center;
}

.chrono__actions :deep(.chrono__primary) {
  min-height: 3.15rem;
  font-size: 1.05rem;
  font-weight: 700;
}

.chrono__actions :deep(.chrono__reset) {
  min-height: 2.75rem;
  font-weight: 700;
}

.duration-input {
  display: flex;
  align-items: end;
  justify-content: center;
  gap: 0.4rem;
}

.duration-input > div {
  display: grid;
  gap: 0.2rem;
  min-width: 4.5rem;
}

.duration-input span {
  padding-bottom: 1.15rem;
  font-weight: 700;
}

.duration-input small {
  color: var(--pj-text-muted, #64748b);
  font-size: 0.72rem;
}

.judge-roster {
  list-style: none;
  margin: 0;
  padding: 0;
  display: grid;
  gap: 0.45rem;
}

.judge-roster li {
  display: flex;
  flex-wrap: wrap;
  gap: 0.35rem 0.75rem;
  align-items: baseline;
  padding: 0.55rem 0.7rem;
  border-radius: 10px;
  border: 1px solid color-mix(in srgb, var(--pj-border) 75%, transparent);
}

.judge-roster small {
  color: var(--pj-text-muted, #64748b);
}

.judge-roster--score {
  display: flex;
  flex-wrap: wrap;
  gap: 0.4rem;
}

.judge-roster--score li {
  padding: 0.4rem 0.65rem;
}

.empty {
  margin: 1rem 0;
}

@media (min-width: 901px) {
  .judge-layout--event-first .club-item__body strong {
    white-space: normal;
    overflow: visible;
    text-overflow: unset;
    line-height: 1.3;
  }

  .grade-card--chrono .grade-card__head,
  .grade-card--result > label {
    text-align: left;
  }

  .chrono,
  .result-row {
    justify-items: start;
  }

  .chrono__face {
    max-width: 14rem;
    padding: 0.55rem 0.9rem;
    font-size: 1.85rem;
  }

  .chrono__actions {
    grid-template-columns: 1fr auto;
    max-width: 22rem;
  }

  .result-row {
    grid-template-columns: minmax(8rem, 12rem) auto;
    align-items: center;
  }
}

@media (max-width: 900px) {
  .judge-layout,
  .workspace,
  .grade-head,
  .grade-board {
    grid-template-columns: 1fr;
  }

  .grade-head {
    gap: 0.85rem;
    padding: 0.8rem;
  }

  .grade-head__activity {
    order: 1;
  }

  .grade-head__progress {
    order: 2;
    padding-left: 0;
    border-left: 0;
  }

  .grade-head__nav-wrap {
    order: 3;
  }

  .grade-head__nav {
    order: unset;
  }

  .grade-head__thumb {
    width: 4.4rem;
    height: 4.4rem;
  }

  .grade-head__nav :deep(.p-button) {
    padding: 0.5rem 0.7rem;
    font-size: 0.82rem;
  }

  .grade-side .club-mini,
  .grade-side .score-summary {
    display: none;
  }

  .grade-footer {
    flex-direction: column;
    align-items: stretch;
  }

  .grade-footer__list {
    display: none;
  }

  .grade-footer__actions {
    display: grid;
    grid-template-columns: 1fr 1fr;
  }

  .grade-footer__save {
    order: 1;
  }

  .grade-footer__notify {
    order: 2;
  }

  .grade-footer__next {
    order: 3;
    grid-column: 1 / -1;
  }

  .crit-card {
    grid-template-columns: auto minmax(0, 1fr);
  }

  .crit-card__score {
    grid-column: 2;
    justify-self: start;
  }

  .judge-layout--event-first .panel--tree {
    max-height: none;
  }

  .panel--list {
    max-height: none;
  }

  .tree-sheet-backdrop {
    position: fixed;
    inset: 0;
    z-index: 1080;
    background: rgb(15 23 42 / 0.38);
  }

  .panel--tree.is-sheet {
    position: fixed;
    left: 0;
    right: 0;
    bottom: 0;
    z-index: 1081;
    display: flex;
    flex-direction: column;
    width: 100%;
    height: calc(100dvh - var(--judge-sheet-gap));
    max-height: calc(100dvh - var(--judge-sheet-gap));
    margin: 0;
    padding: 0.55rem 0.9rem calc(0.9rem + env(safe-area-inset-bottom, 0px));
    overflow: hidden;
    border-radius: 18px 18px 0 0;
    box-shadow: 0 -10px 32px rgb(15 23 42 / 0.22);
    transform: translateY(110%);
    transition: transform 0.28s ease;
    pointer-events: none;
  }

  .panel--tree.is-sheet-open {
    transform: translateY(0);
    pointer-events: auto;
  }

  .panel--tree.is-sheet .tree-head {
    flex-shrink: 0;
  }

  .panel--tree.is-sheet .tree-lock,
  .panel--tree.is-sheet .tree-body {
    flex: 1 1 auto;
    min-height: 0;
    overflow: auto;
  }

  .tree-sheet__handle {
    width: 2.6rem;
    height: 0.28rem;
    margin: 0.15rem auto 0.45rem;
    border-radius: 999px;
    background: color-mix(in srgb, var(--pj-border, #cbd5e1) 80%, #94a3b8);
    flex-shrink: 0;
  }

  .tree-sheet__close {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 2rem;
    height: 2rem;
    margin: 0;
    padding: 0;
    border: 0;
    border-radius: 8px;
    background: color-mix(in srgb, #1e3a8a 10%, transparent);
    color: #1e3a8a;
    cursor: pointer;
    flex-shrink: 0;
  }

  .tree-reopen {
    position: sticky;
    bottom: 0.65rem;
    z-index: 3;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 0.45rem;
    width: 100%;
    padding: 0.75rem 1rem;
    border: 0;
    border-radius: 14px;
    background: #1e3a8a;
    color: #fff;
    font-weight: 700;
    box-shadow: 0 8px 22px rgb(30 58 138 / 0.28);
  }
}

:deep(.judge-activity__tabs) {
  justify-content: center;
  gap: 0.15rem;
  padding: 0.18rem;
  margin-bottom: 0.15rem;
}

:deep(.judge-activity__tabs > button) {
  padding: 0.38rem 0.55rem;
  font-size: 0.78rem;
  gap: 0.28rem;
}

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

.confirm-send__score {
  margin: 0.75rem 0 0;
  list-style: none;
}
</style>

<style>
.judge-confirm-dialog.p-dialog,
.judge-confirm-dialog .p-dialog-header,
.judge-confirm-dialog .p-dialog-content,
.judge-confirm-dialog .p-dialog-footer {
  background: #ffffff;
  color: #071e48;
  border-color: #d5deeb;
}

.judge-confirm-dialog .p-dialog-title,
.judge-confirm-dialog .p-dialog-header-icon {
  color: #071e48;
}

.judge-confirm-dialog .p-button-text,
.judge-confirm-dialog .p-button-outlined {
  color: #071e48;
}

.pending-clubs-popover.p-popover {
  z-index: 1400 !important;
}

.pending-clubs-popover .p-popover-content {
  padding: 0.55rem;
  min-width: 16rem;
  max-width: min(22rem, 92vw);
  background: #fff;
  color: #071e48;
}

.pending-clubs-popover__title {
  margin: 0 0 0.45rem;
  font-size: 0.78rem;
  font-weight: 700;
  color: #5b6b82;
}

.pending-clubs-list {
  display: grid;
  gap: 0.25rem;
  max-height: min(50vh, 20rem);
  overflow: auto;
}

.pending-clubs-list__item {
  display: grid;
  grid-template-columns: 2rem minmax(0, 1fr);
  align-items: center;
  gap: 0.55rem;
  width: 100%;
  margin: 0;
  padding: 0.45rem 0.5rem;
  border: none;
  border-radius: 10px;
  background: #fff;
  color: #071e48;
  text-align: left;
  cursor: pointer;
}

.pending-clubs-list__item:hover,
.pending-clubs-list__item.active {
  background: #eef4fb;
}

.pending-clubs-list__item strong {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: 0.88rem;
}

.pending-clubs-list__avatar {
  display: grid;
  place-items: center;
  width: 2rem;
  height: 2rem;
  border-radius: 999px;
  overflow: hidden;
  background: #e8eef6;
  color: #5b6b82;
  flex-shrink: 0;
}

.pending-clubs-list__avatar img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}
</style>
