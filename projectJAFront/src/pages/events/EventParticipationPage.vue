<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useMediaQuery } from '@vueuse/core'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { useToast } from 'primevue/usetoast'
import PageLoader from '@/components/PageLoader.vue'
import ParticipateReadyOverlay from '@/components/events/ParticipateReadyOverlay.vue'
import EventTutorialGuide from '@/components/events/EventTutorialGuide.vue'
import ParticipateDetailPanel from '@/components/events/ParticipateDetailPanel.vue'
import EventJudgeTreeNodes from '@/components/events/EventJudgeTreeNodes.vue'
import EventMaterialsViewer from '@/components/events/EventMaterialsViewer.vue'
import { participationNodeStatus } from '@/modules/events/participationNodeStatus'
import { eventListLocation } from '@/modules/events/eventListRoute'
import { eventsService } from '@/services/eventsService'
import { directorCanSee } from '@/modules/events/directorInfoVisibility'
import { isSubeventPreparation } from '@/modules/events/subeventEstado'
import { getApiErrorMessage } from '@/services/api'
import { fastImageUrl, resolveAssetUrl, toCssImageUrl } from '@/modules/settings/assetUrl'
import { extractBannerHeroVars } from '@/utils/dominantColor'
import { useEventTutorial } from '@/composables/useEventTutorial'
import { useEventIntroBrand } from '@/composables/useEventIntroBrand'
import type {
  EventParticipation,
  ParticipationNode,
  JudgeNodeStatus,
  JudgeTreeNode,
} from '@/modules/events/types'
import type { ParticipationEvalStatus as EvalStatus } from '@/modules/events/participationNodeStatus'
type FlatNode = ParticipationNode & { depth: number }

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const toast = useToast()
const {
  visible: evidenceGuideVisible,
  maybeShow: offerEvidenceTutorial,
  close: closeEvidenceTutorial,
  open: openEvidenceTutorial,
} = useEventTutorial('evidence')

const isMobile = useMediaQuery('(max-width: 900px)')
const detailSheetVisible = ref(false)
const sheetStack = ref<number[]>([])
const sheetOpenIds = ref<number[]>([])
const SHEET_MOTION_MS = 280
let sheetCloseToken = 0
const sheetTimers = new Set<number>()

const loading = ref(true)
const showReadyIntro = ref(true)
const data = ref<EventParticipation | null>(null)
const selectedId = ref<number | null>(null)
const expandedEvalIds = ref<Set<number>>(new Set())

const eventId = computed(() => Number(route.params.id))
const {
  name: introEventName,
  logoUrl: introLogoUrl,
  prepared: introBrandPrepared,
  applyLive: applyIntroBrand,
  markSourceSettled: markIntroSourceSettled,
} = useEventIntroBrand(eventId)
const bannerUrl = computed(() => resolveAssetUrl(data.value?.evento.banner_url))
const eventLogoUrl = computed(() => resolveAssetUrl(data.value?.evento.image_url) || introLogoUrl.value)
const clubLogoUrl = computed(() => fastImageUrl(data.value?.organizacion.logo_url))
const heroCoverUrl = computed(() => bannerUrl.value || eventLogoUrl.value)
const showClubLogo = computed(() => Boolean(clubLogoUrl.value && heroCoverUrl.value))
const clubEnrolled = computed(() => Boolean(data.value?.inscripcion))
const canEnrollLater = computed(() => {
  const event = data.value?.evento
  if (!event || clubEnrolled.value) return false
  if (event.permite_inscripcion_club === false) return false
  if (event.estado && event.estado !== 'publicado') return false
  if (!event.starts_at) return true
  const start = new Date(event.starts_at)
  if (Number.isNaN(start.getTime())) return true
  const closeAt = new Date(start.getFullYear(), start.getMonth(), start.getDate(), 23, 59, 59, 999)
  return Date.now() <= closeAt.getTime()
})
const heroTheme = ref<Record<string, string>>({})
let heroThemeSequence = 0
const clubHeroStyle = computed(() => {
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

const flatNodes = computed(() => {
  if (!data.value) return [] as FlatNode[]
  const out: FlatNode[] = []
  function walk(node: ParticipationNode, depth = 0) {
    if (!node.is_root) {
      out.push({ ...node, depth })
    }
    if (isSubeventPreparation(node.estado)) return
    for (const hijo of node.hijos || []) walk(hijo, depth + 1)
  }
  walk(data.value.evento, 0)
  return out
})

const selected = computed(() => {
  if (!data.value || !selectedId.value) return null
  function find(node: ParticipationNode): ParticipationNode | null {
    if (node.id === selectedId.value) return node
    for (const hijo of node.hijos || []) {
      const found = find(hijo)
      if (found) return found
    }
    return null
  }
  return find(data.value.evento)
})

function toJudgeTreeNode(node: ParticipationNode): JudgeTreeNode {
  return {
    id: node.id,
    name: node.name,
    orden: node.orden,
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

const participationTree = computed(() =>
  (data.value?.evento.hijos || []).map(toJudgeTreeNode),
)

const eventResources = computed(() => data.value?.evento.archivos ?? [])

const treeStatusById = computed(() => {
  const map: Record<number, JudgeNodeStatus> = {}
  function walk(node: ParticipationNode) {
    const status = nodeStatus(node)
    map[node.id] =
      status === 'calificada'
        ? 'evaluado'
        : status === 'inscrito'
          ? 'inscrito'
          : status === 'en_revision'
            ? 'en_revision'
            : status === 'neutral'
              ? 'neutral'
              : 'pendiente'
    for (const hijo of node.hijos || []) walk(hijo)
  }
  if (data.value) walk(data.value.evento)
  return map
})

const treePendingById = computed(() => {
  const map: Record<number, number> = {}
  function walk(node: ParticipationNode): number {
    const children = node.hijos || []
    if (!children.length) {
      const pending = nodeStatus(node) === 'pendiente' ? 1 : 0
      map[node.id] = pending
      return pending
    }
    let count = 0
    for (const hijo of children) count += walk(hijo)
    map[node.id] = count
    return count
  }
  for (const hijo of data.value?.evento.hijos || []) walk(hijo)
  return map
})

const participationEvidenciaById = computed(() => {
  const map: Record<number, number> = {}
  if (!data.value) return map
  function walk(node: ParticipationNode) {
    map[node.id] = node.evidencias?.length ?? 0
    for (const hijo of node.hijos || []) walk(hijo)
  }
  walk(data.value.evento)
  return map
})

const evidenceStats = computed(() => {
  const nodes = flatNodes.value.filter((n) => n.requiere_evidencia && !isSubeventPreparation(n.estado))
  const loaded = nodes.filter((n) =>
    (n.evidencias ?? []).some((item) => item.estado !== 'borrador'),
  ).length
  const total = nodes.length || flatNodes.value.length
  const pct = total ? Math.round((loaded / total) * 100) : 0
  return { loaded, total, pct }
})

const evalStats = computed(() => {
  const nodes = flatNodes.value.filter(
    (n) =>
      (n.es_calificable || n.puntaje_maximo != null) &&
      !n.puntaje_desde_hijos &&
      !isSubeventPreparation(n.estado),
  )
  const scored = nodes.filter((n) => n.calificacion != null).length
  const total = nodes.length
  const pct = total ? Math.round((scored / total) * 100) : 0
  return { scored, total, pct }
})

const progressPct = computed(() => {
  const p = data.value?.progreso
  if (!p || !p.puntos_total_max) return 0
  return Math.min(100, Math.round((p.puntos_total / p.puntos_total_max) * 100))
})

function isActionableNode(node: ParticipationNode): boolean {
  if (isSubeventPreparation(node.estado)) return false
  return Boolean(node.es_calificable || node.requiere_evidencia || node.requiere_inscripcion)
}

function nodeStatus(node: ParticipationNode): EvalStatus {
  return participationNodeStatus(node)
}

function applyRosterSaved(payload: { count: number }): void {
  const node = selected.value ?? (selectedId.value ? findParticipationNode(selectedId.value) : null)
  if (!node) return
  node.inscrito = payload.count > 0
}

function nodeHasChildren(node: ParticipationNode): boolean {
  if (isSubeventPreparation(node.estado)) return false
  return (node.hijos?.length ?? 0) > 0
}

function findParticipationNode(id: number): ParticipationNode | null {
  if (!data.value) return null
  function find(node: ParticipationNode): ParticipationNode | null {
    if (node.id === id) return node
    for (const hijo of node.hijos || []) {
      const found = find(hijo)
      if (found) return found
    }
    return null
  }
  return find(data.value.evento)
}

const sheetNodes = computed(() => {
  if (!detailSheetVisible.value) return [] as ParticipationNode[]
  return sheetStack.value
    .map((id) => findParticipationNode(id))
    .filter((node): node is ParticipationNode => node != null)
})

function ancestorIdsOf(id: number): number[] {
  if (!data.value) return []
  function walk(node: ParticipationNode, trail: number[]): number[] | null {
    if (node.id === id) return trail
    for (const hijo of node.hijos || []) {
      const found = walk(hijo, node.is_root ? trail : [...trail, node.id])
      if (found) return found
    }
    return null
  }
  return walk(data.value.evento, []) ?? []
}

function expandAncestors(id: number): void {
  const next = new Set(expandedEvalIds.value)
  for (const ancestor of ancestorIdsOf(id)) next.add(ancestor)
  expandedEvalIds.value = next
}

function toggleEvalTreeNode(id: number): void {
  const found = findParticipationNode(id)
  if (found && isSubeventPreparation(found.estado)) return
  const next = new Set(expandedEvalIds.value)
  if (next.has(id)) next.delete(id)
  else next.add(id)
  expandedEvalIds.value = next
}

function onEvalTreeSelect(node: JudgeTreeNode): void {
  const found = findParticipationNode(node.id)
  if (!found) return
  if (isSubeventPreparation(found.estado)) return
  if (nodeHasChildren(found) && !isActionableNode(found)) {
    toggleEvalTreeNode(found.id)
    return
  }
  if (nodeHasChildren(found)) {
    const next = new Set(expandedEvalIds.value)
    next.add(found.id)
    expandedEvalIds.value = next
  }
  selectNode(found)
}

function ringStyle(pct: number, color: string): Record<string, string> {
  const value = Math.max(0, Math.min(100, pct))
  return {
    background: `conic-gradient(${color} ${value * 3.6}deg, color-mix(in srgb, var(--pj-border) 55%, transparent) 0deg)`,
  }
}

async function load(keepSelection = false): Promise<void> {
  const prev = keepSelection ? selectedId.value : null
  const keptStack = keepSelection ? [...sheetStack.value] : []
  const keptSheet = keepSelection && detailSheetVisible.value
  if (!data.value) loading.value = true
  try {
    data.value = await eventsService.participation(eventId.value)
    applyIntroBrand(data.value.evento.name, data.value.evento.image_url)
    const nodes = flatNodes.value
    const qEvent = route.query.evento_id ?? route.query.subevento_id
    let preferred: number | null = null
    if (!keepSelection && qEvent != null && qEvent !== '') {
      const qid = Number(qEvent)
      if (Number.isFinite(qid) && nodes.some((n) => n.id === qid)) {
        preferred = qid
      }
    }
    if (keepSelection) {
      sheetStack.value = keptStack.filter((id) => nodes.some((n) => n.id === id))
      sheetOpenIds.value = sheetOpenIds.value.filter((id) => sheetStack.value.includes(id))
      const top = sheetStack.value[sheetStack.value.length - 1] ?? null
      const stillThere = prev && nodes.some((n) => n.id === prev)
      selectedId.value = top ?? (stillThere ? prev : null)
      detailSheetVisible.value = Boolean(isMobile.value && keptSheet && sheetStack.value.length)
      for (const id of sheetStack.value) armSheetOpen(id)
      return
    }
    sheetCloseToken += 1
    sheetStack.value = []
    sheetOpenIds.value = []
    detailSheetVisible.value = false
    const fallback = preferred
    const fallbackNode = fallback ? nodes.find((n) => n.id === fallback) : null
    selectedId.value = fallbackNode && isActionableNode(fallbackNode) ? fallback : null
    const current = selected.value
    if (current) selectNode(current)
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
    router.push(eventListLocation(route.query.from))
  } finally {
    loading.value = false
    markIntroSourceSettled()
  }
}

function goEnrollLater(): void {
  const query: Record<string, string> = {}
  if (typeof route.query.from === 'string' && route.query.from) {
    query.from = route.query.from
  }
  if (data.value?.inscripcion?.id) {
    query.inscripcion_id = String(data.value.inscripcion.id)
  }
  query.intro = '1'
  void router.push({
    name: 'events.enroll',
    params: { id: eventId.value },
    query: Object.keys(query).length ? query : undefined,
  })
}

function later(fn: () => void, ms: number): void {
  const id = window.setTimeout(() => {
    sheetTimers.delete(id)
    fn()
  }, ms)
  sheetTimers.add(id)
}

function armSheetOpen(id: number): void {
  if (sheetOpenIds.value.includes(id)) return
  requestAnimationFrame(() => {
    requestAnimationFrame(() => {
      if (!sheetStack.value.includes(id) || sheetOpenIds.value.includes(id)) return
      sheetOpenIds.value = [...sheetOpenIds.value, id]
    })
  })
}

function selectNode(node: ParticipationNode): void {
  if (isSubeventPreparation(node.estado)) return
  if (!isActionableNode(node) && !nodeHasChildren(node)) return
  selectedId.value = node.id
  expandAncestors(node.id)
  if (!isMobile.value) return
  sheetCloseToken += 1
  sheetStack.value = [node.id]
  detailSheetVisible.value = true
  sheetOpenIds.value = []
  armSheetOpen(node.id)
}

function closeSheetLevel(index: number): void {
  const closing = sheetStack.value.slice(index)
  if (!closing.length) return
  sheetOpenIds.value = sheetOpenIds.value.filter((id) => !closing.includes(id))
  const token = sheetCloseToken
  later(() => {
    if (token !== sheetCloseToken) return
    sheetStack.value = sheetStack.value.filter((id) => !closing.includes(id))
    detailSheetVisible.value = sheetStack.value.length > 0
    const top = sheetStack.value[sheetStack.value.length - 1]
    if (top) selectedId.value = top
  }, SHEET_MOTION_MS)
}

function onSelectChildFromCard(node: JudgeTreeNode): void {
  if (!data.value) return
  function find(n: ParticipationNode): ParticipationNode | null {
    if (n.id === node.id) return n
    for (const hijo of n.hijos || []) {
      const found = find(hijo)
      if (found) return found
    }
    return null
  }
  const found = find(data.value.evento)
  if (!found) return
  if (isMobile.value && detailSheetVisible.value && sheetStack.value.length) {
    if (isSubeventPreparation(found.estado)) return
    if (!isActionableNode(found) && !nodeHasChildren(found)) return
    selectedId.value = found.id
    expandAncestors(found.id)
    if (!sheetStack.value.includes(found.id)) {
      sheetStack.value = [...sheetStack.value, found.id]
      armSheetOpen(found.id)
    }
    return
  }
  selectNode(found)
}

function applyRosterSavedFor(nodeId: number, payload: { count: number }): void {
  const node = findParticipationNode(nodeId)
  if (!node) return
  node.inscrito = payload.count > 0
}

function maybeShowEvidenceTutorial(): void {
  if (showReadyIntro.value || loading.value || !data.value) return
  offerEvidenceTutorial()
}

onMounted(() => {
  void load()
})

watch([showReadyIntro, loading, data], () => {
  maybeShowEvidenceTutorial()
})

watch(isMobile, (mobile) => {
  if (!mobile) {
    sheetCloseToken += 1
    detailSheetVisible.value = false
    sheetStack.value = []
    sheetOpenIds.value = []
  }
})

onBeforeUnmount(() => {
  for (const id of sheetTimers) window.clearTimeout(id)
  sheetTimers.clear()
})
</script>

<template>
  <section class="pj-page participate-page">
    <ParticipateReadyOverlay
      :show="showReadyIntro && introBrandPrepared"
      :event-name="introEventName"
      :event-logo-url="introLogoUrl"
      @done="showReadyIntro = false"
    />
    <EventTutorialGuide
      :visible="evidenceGuideVisible"
      variant="evidence"
      @close="closeEvidenceTutorial"
    />
    <PageLoader
      v-if="(loading && !showReadyIntro) || (showReadyIntro && !introBrandPrepared)"
      :label="t('common.loading')"
    />

    <template v-else-if="data && !showReadyIntro">
      <div class="summary-row">
        <article
          class="summary-card summary-card--club"
          :class="{
            'has-cover': Boolean(heroCoverUrl),
            'has-logo': showClubLogo,
          }"
          :style="clubHeroStyle"
        >
          <button
            type="button"
            class="participate-guide-btn"
            :aria-label="t('events.tutorialOpen')"
            :title="t('events.tutorialOpen')"
            @click="openEvidenceTutorial"
          >
            <i class="pi pi-question-circle" />
          </button>
          <div class="club-hero__intro">
            <img
              v-if="showClubLogo && clubLogoUrl"
              class="club-hero__logo pj-fast-img"
              :src="clubLogoUrl"
              :alt="data.organizacion.nombre"
              decoding="async"
            />
            <div v-else class="club-avatar">
              <img
                v-if="fastImageUrl(data.organizacion.logo_url)"
                class="pj-fast-img"
                :src="fastImageUrl(data.organizacion.logo_url) || ''"
                :alt="data.organizacion.nombre"
                decoding="async"
              />
              <i v-else class="pi pi-flag" />
            </div>
            <div class="club-hero__copy">
              <h2>{{ data.organizacion.nombre }}</h2>
              <p class="pj-muted">{{ data.evento.name }}</p>
              <p v-if="data.inscripcion" class="chip-enrolled">
                <i class="pi pi-check" />
                {{ t('events.enrolled') }}
              </p>
              <p v-else class="chip-open">{{ t('events.notEnrolledYet') }}</p>
            </div>
          </div>
          <div class="club-hero__score">
            <span>{{ t('events.progressTotal') }}</span>
            <strong>{{ data.progreso.puntos_total }}</strong>
            <small>
              / {{ data.progreso.puntos_total_max }} pts
              <template v-if="data.progreso.puntos_total_max">
                · {{ progressPct }}%
              </template>
            </small>
          </div>
        </article>

        <article class="summary-card">
          <div class="summary-card__body">
            <h3>{{ t('events.clubProgressTitle') }}</h3>
            <p class="summary-card__metric">
              {{ evidenceStats.loaded }} / {{ evidenceStats.total }}
              {{ t('events.evidencesLoaded') }}
            </p>
            <div class="bar">
              <span :style="{ width: `${evidenceStats.pct}%` }" class="bar__fill bar__fill--green" />
            </div>
          </div>
          <div class="ring" :style="ringStyle(evidenceStats.pct, '#16a34a')">
            <div class="ring__inner">{{ evidenceStats.pct }}%</div>
          </div>
        </article>

        <article class="summary-card">
          <div class="summary-card__body">
            <h3>{{ t('events.evalProgressTitle') }}</h3>
            <p class="summary-card__metric">
              {{ evalStats.scored }} / {{ evalStats.total }}
              {{ t('events.evalsScored') }}
            </p>
            <div class="bar">
              <span :style="{ width: `${evalStats.pct}%` }" class="bar__fill bar__fill--blue" />
            </div>
            <p class="pj-muted summary-card__points">
              {{ data.progreso.puntos_total }} / {{ data.progreso.puntos_total_max }} pts ·
              {{ progressPct }}%
            </p>
          </div>
          <div class="ring" :style="ringStyle(evalStats.pct, '#2563eb')">
            <div class="ring__inner">{{ evalStats.pct }}%</div>
          </div>
        </article>
      </div>

      <aside v-if="!clubEnrolled" class="participate-enroll-note" role="status">
        <div>
          <strong>{{ t('events.participateNotEnrollTitle') }}</strong>
          <p>{{ t('events.participateNotEnrollLead') }}</p>
        </div>
        <button
          v-if="canEnrollLater"
          type="button"
          class="participate-enroll-note__btn"
          @click="goEnrollLater"
        >
          {{ t('events.enroll') }}
        </button>
      </aside>

      <div class="participate-layout">
        <div class="participate-side">
          <aside class="panel panel--list">
            <header class="panel__head">
              <h2>{{ t('events.evalListTitle') }}</h2>
              <p class="pj-muted">
                {{ t('events.evalListCount', { count: flatNodes.length }) }}
              </p>
              <p class="pj-muted">{{ t('events.evalListTreeHint') }}</p>
            </header>

            <div v-if="participationTree.length" class="eval-tree">
              <EventJudgeTreeNodes
                :nodes="participationTree"
                :expanded="expandedEvalIds"
                :selected-id="selectedId"
                :pending-by-id="treePendingById"
                :status-by-id="treeStatusById"
                :pending-label="t('events.statusPending')"
                :review-label="t('events.statusReview')"
                :scored-label="t('events.statusScored')"
                :enrolled-label="t('events.statusEnrolled')"
                @toggle="toggleEvalTreeNode"
                @select="onEvalTreeSelect"
              />
            </div>

            <p v-else class="pj-muted empty">{{ t('events.wizard.subeventsEmpty') }}</p>
          </aside>

          <section v-if="eventResources.length" class="panel panel--resources">
            <header class="panel__head">
              <h2>{{ t('events.materials.participateTitle') }}</h2>
              <p class="pj-muted">{{ t('events.materials.participateLead') }}</p>
            </header>
            <EventMaterialsViewer :files="eventResources" hide-title accordion />
          </section>
        </div>

        <template v-if="isMobile">
          <template v-for="(sheetNode, index) in sheetNodes" :key="sheetNode.id">
            <div
              class="detail-sheet-backdrop"
              :class="{ 'is-open': sheetOpenIds.includes(sheetNode.id) }"
              :style="{ zIndex: 1080 + index * 2 }"
              @click="closeSheetLevel(index)"
            />
            <ParticipateDetailPanel
              :node="sheetNode"
              :modificacion-bloqueada="Boolean(data.modificacion_bloqueada)"
              :evidencia-by-id="participationEvidenciaById"
              sheet
              :open="sheetOpenIds.includes(sheetNode.id)"
              :level="index"
              @close="closeSheetLevel(index)"
              @changed="load(true)"
              @select-subevento="onSelectChildFromCard"
              @roster-saved="applyRosterSavedFor(sheetNode.id, $event)"
            />
          </template>
        </template>

        <ParticipateDetailPanel
          v-else-if="selected"
          :node="selected"
          :modificacion-bloqueada="Boolean(data.modificacion_bloqueada)"
          :evidencia-by-id="participationEvidenciaById"
          @changed="load(true)"
          @select-subevento="onSelectChildFromCard"
          @roster-saved="applyRosterSaved"
        />
        <main v-else class="panel panel--detail">
          <p class="pj-muted empty">{{ t('events.selectSubevent') }}</p>
        </main>
      </div>
    </template>
  </section>
</template>

<style scoped>
.participate-page {
  --participate-sheet-gap: calc(4.75rem + env(safe-area-inset-top, 0px));
  --participate-ink: #071e48;
  --participate-muted: #5b6b82;
  gap: 1rem;
  color: var(--participate-ink);
}

html.dark .participate-page {
  --participate-ink: #e8eef8;
  --participate-muted: #9aabc2;
}

.participate-page .pj-muted {
  color: var(--participate-muted);
}

.participate-guide-btn {
  position: absolute;
  top: 0.55rem;
  right: 0.55rem;
  z-index: 3;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 2.15rem;
  height: 2.15rem;
  padding: 0;
  border: 0;
  border-radius: 999px;
  background: #ffcc00;
  color: #071e48;
  cursor: pointer;
  box-shadow: 0 6px 16px rgba(7, 18, 42, 0.22);
}

.participate-guide-btn i {
  color: #071e48;
  font-size: 1.05rem;
}

.summary-row {
  display: grid;
  grid-template-columns: 1.1fr 1fr 1fr;
  gap: 0.85rem;
}

.participate-enroll-note {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.85rem;
  margin: 0.85rem 0 0;
  padding: 0.85rem 1rem;
  border-radius: 14px;
  background: #fff8db;
  border: 1px solid #f5c518;
  color: #071e48;
}

.participate-enroll-note strong {
  display: block;
  font-size: 0.95rem;
}

.participate-enroll-note p {
  margin: 0.2rem 0 0;
  font-size: 0.84rem;
  color: #5b6b82;
}

.participate-enroll-note__btn {
  flex: 0 0 auto;
  border: 0;
  border-radius: 999px;
  padding: 0.5rem 0.95rem;
  background: #071e48;
  color: #fff;
  font-weight: 700;
  cursor: pointer;
}

@media (max-width: 720px) {
  .participate-enroll-note {
    flex-direction: column;
    align-items: stretch;
  }
}

.summary-card {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.85rem;
  padding: 1rem 1.1rem;
  border-radius: 16px;
  background: var(--pj-bg-elevated);
  border: 1px solid color-mix(in srgb, var(--pj-border) 70%, transparent);
  box-shadow: 0 8px 24px color-mix(in srgb, #0f172a 4%, transparent);
  color: var(--participate-ink);
}

.summary-card--club {
  position: relative;
  justify-content: space-between;
  overflow: visible;
  isolation: isolate;
  padding-right: 2.85rem;
}

.summary-card--club.has-cover {
  min-height: 7.25rem;
  color: #fff;
  background-image:
    linear-gradient(180deg, rgba(7, 18, 42, 0.42) 0%, rgba(7, 18, 42, 0.88) 100%),
    var(--hero-overlay, none),
    var(--hero-image);
  background-size: cover;
  background-position: center;
  border-color: transparent;
}

.summary-card--club.has-cover h2 {
  color: #fff;
  text-shadow: 0 1px 12px rgba(7, 18, 42, 0.55);
}

.summary-card--club.has-cover .pj-muted {
  color: rgba(255, 255, 255, 0.9);
}

.summary-card--club.has-cover .chip-enrolled,
.summary-card--club.has-cover .chip-open {
  background: rgba(15, 23, 42, 0.48);
  border: 1px solid rgba(255, 255, 255, 0.28);
  color: #fff;
}

.club-hero__intro {
  display: flex;
  align-items: center;
  gap: 0.85rem;
  min-width: 0;
}

.club-hero__copy {
  min-width: 0;
  text-align: left;
}

.club-hero__copy h2,
.club-hero__copy .pj-muted {
  text-align: left;
}

.club-hero__score {
  display: grid;
  justify-items: end;
  align-content: center;
  flex: 0 0 auto;
  margin-left: auto;
  text-align: right;
}

.club-hero__score span {
  font-size: 0.68rem;
  font-weight: 700;
  letter-spacing: 0.04em;
  text-transform: uppercase;
  color: var(--participate-muted);
}

.club-hero__score strong {
  font-size: 1.55rem;
  line-height: 1.1;
  color: var(--participate-ink);
}

.club-hero__score small {
  font-size: 0.72rem;
  color: var(--participate-muted);
}

.summary-card--club.has-cover .club-hero__score span,
.summary-card--club.has-cover .club-hero__score small {
  color: rgba(255, 255, 255, 0.86);
}

.summary-card--club.has-cover .club-hero__score strong {
  color: #fff;
  text-shadow: 0 1px 12px rgba(7, 18, 42, 0.55);
}

.club-hero__logo {
  width: 4.5rem;
  height: 4.5rem;
  flex: 0 0 auto;
  object-fit: cover;
  border-radius: 0.9rem;
  border: 3px solid #fff;
  background: #fff;
  box-shadow: 0 10px 22px rgba(15, 23, 42, 0.28);
}

.summary-card--club.has-cover.has-logo {
  position: relative;
  margin-bottom: 2.4rem;
  align-items: flex-end;
}

.summary-card--club.has-cover.has-logo .club-hero__intro {
  align-items: flex-end;
}

.summary-card--club.has-cover.has-logo .club-hero__copy .chip-enrolled,
.summary-card--club.has-cover.has-logo .club-hero__copy .chip-open {
  margin-left: calc(4.5rem + 0.85rem);
}

.summary-card--club.has-cover.has-logo .club-hero__logo {
  position: absolute;
  left: 1.1rem;
  bottom: 0;
  z-index: 2;
  margin: 0;
  transform: translateY(50%);
}

.summary-card h2,
.summary-card h3 {
  margin: 0 0 0.2rem;
  font-size: 1rem;
  color: var(--participate-ink);
}

.summary-card--club.has-cover h2 {
  color: #fff;
}

.summary-card__metric {
  margin: 0.15rem 0 0.55rem;
  font-size: 0.86rem;
  color: var(--participate-muted);
}

.summary-card__points {
  margin: 0.45rem 0 0;
  font-size: 0.78rem;
}

.club-avatar,
.detail-avatar {
  width: 3.1rem;
  height: 3.1rem;
  border-radius: 14px;
  display: grid;
  place-items: center;
  flex-shrink: 0;
  background: color-mix(in srgb, #ea580c 16%, transparent);
  color: #c2410c;
  font-size: 1.25rem;
  overflow: hidden;
}

.club-avatar img,
.detail-avatar img,
.detail-hero img {
  width: 100%;
  height: 100%;
  object-fit: cover;
  display: block;
}

.detail-hero {
  margin-top: 0.95rem;
  border-radius: 14px;
  overflow: hidden;
  height: 11rem;
  background: color-mix(in srgb, var(--pj-border) 35%, transparent);
}

.chip-enrolled,
.chip-open {
  display: inline-flex;
  align-items: center;
  gap: 0.3rem;
  margin: 0.4rem 0 0;
  padding: 0.15rem 0.55rem;
  border-radius: 999px;
  font-size: 0.75rem;
  font-weight: 650;
}

.chip-enrolled {
  background: color-mix(in srgb, #16a34a 14%, transparent);
  color: #15803d;
}

.chip-open {
  background: color-mix(in srgb, #64748b 12%, transparent);
  color: #475569;
}

.bar {
  height: 0.45rem;
  border-radius: 999px;
  background: color-mix(in srgb, var(--pj-border) 70%, transparent);
  overflow: hidden;
}

.bar__fill {
  display: block;
  height: 100%;
  border-radius: inherit;
}

.bar__fill--green {
  background: linear-gradient(90deg, #22c55e, #16a34a);
}

.bar__fill--blue {
  background: linear-gradient(90deg, #3b82f6, #2563eb);
}

.ring {
  width: 4.2rem;
  height: 4.2rem;
  border-radius: 50%;
  display: grid;
  place-items: center;
  flex-shrink: 0;
}

.ring__inner {
  width: 3.15rem;
  height: 3.15rem;
  border-radius: 50%;
  display: grid;
  place-items: center;
  background: var(--pj-bg-elevated);
  font-weight: 800;
  font-size: 0.92rem;
  color: var(--participate-ink);
}

.participate-layout {
  display: grid;
  grid-template-columns: minmax(16rem, 0.95fr) minmax(0, 1.55fr);
  gap: 0.85rem;
  align-items: start;
}

.participate-side {
  display: grid;
  gap: 0.85rem;
  min-width: 0;
}

.panel {
  background: var(--pj-bg-elevated);
  border: 1px solid color-mix(in srgb, var(--pj-border) 70%, transparent);
  border-radius: 16px;
  box-shadow: 0 8px 24px color-mix(in srgb, #0f172a 4%, transparent);
  min-height: 28rem;
  color: var(--participate-ink);
}

.panel--list,
.panel--resources {
  padding: 0.85rem;
}

.panel--resources {
  min-height: 0;
}

.panel--detail {
  padding: 1.1rem 1.2rem 1.25rem;
}

.panel__head {
  margin-bottom: 0.65rem;
  padding: 0.15rem 0.35rem 0.65rem;
  border-bottom: 1px solid color-mix(in srgb, var(--pj-border) 65%, transparent);
}

.panel__head h2 {
  margin: 0;
  font-family: var(--pj-font-sans);
  font-size: 1rem;
  font-weight: 700;
  letter-spacing: 0;
  color: var(--participate-ink);
}

.panel__head p {
  margin: 0.2rem 0 0;
  font-size: 0.8rem;
}

.eval-tree {
  padding: 0.15rem 0 0.25rem;
}

.eval-tree :deep(.judge-tree__row) {
  color: #071e48;
}

.eval-tree :deep(.judge-tree__body strong) {
  color: #071e48;
}

.eval-tree :deep(.judge-tree__pts),
.eval-tree :deep(.judge-tree__pill) {
  color: #5b6b82;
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
  color: var(--participate-ink);
}

.detail-avatar {
  background: color-mix(in srgb, #2563eb 14%, transparent);
  color: #1d4ed8;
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
  color: var(--participate-ink);
  line-height: 1.2;
}

.score-box span {
  font-size: 0.62rem;
  color: var(--participate-muted);
}

.score-box__avg {
  display: block;
  margin-top: 0.15rem;
  font-size: 0.6rem;
  font-weight: 600;
  color: var(--participate-ink);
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
  color: var(--participate-ink);
}

.detail-section h4 {
  margin: 0.75rem 0 0.45rem;
  font-size: 0.85rem;
  color: var(--participate-ink);
}

.info-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 0.65rem;
  margin: 0;
}

.info-grid dt {
  font-size: 0.72rem;
  color: var(--pj-text-muted);
  margin-bottom: 0.15rem;
}

.info-grid dd {
  margin: 0;
  font-weight: 600;
  font-size: 0.9rem;
}

.req-list ul {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 0.45rem;
}

.req-list li {
  display: flex;
  gap: 0.55rem;
  padding: 0.55rem 0.65rem;
  border-radius: 10px;
  background: color-mix(in srgb, #16a34a 6%, transparent);
}

.req-list i {
  color: #16a34a;
  margin-top: 0.15rem;
}

.req-list strong {
  display: block;
  font-size: 0.88rem;
}

.req-list span {
  font-size: 0.75rem;
  color: var(--pj-text-muted);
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
  background: color-mix(in srgb, var(--pj-surface, #fff) 92%, transparent);
  color: var(--pj-text, #1f2937);
  font-size: 0.84rem;
  font-weight: 600;
  cursor: pointer;
  transition: border-color 0.15s ease, background 0.15s ease, color 0.15s ease;
}

.tipo-option i {
  font-size: 0.95rem;
}

.tipo-option:hover {
  border-color: color-mix(in srgb, #2563eb 45%, var(--pj-border));
}

.tipo-option--active {
  border-color: #2563eb;
  background: color-mix(in srgb, #2563eb 12%, transparent);
  color: #1d4ed8;
}

.file-drop {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  padding: 0.85rem 1rem;
  border-radius: 12px;
  border: 1px dashed color-mix(in srgb, #2563eb 40%, var(--pj-border));
  background: color-mix(in srgb, #2563eb 6%, transparent);
  cursor: pointer;
}

.file-drop > i {
  font-size: 1.35rem;
  color: #2563eb;
}

.file-drop strong {
  display: block;
  font-size: 0.9rem;
}

.file-drop p {
  margin: 0.15rem 0 0;
  font-size: 0.78rem;
}

.field--nested {
  margin-top: 0.65rem;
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
  color: color-mix(in srgb, var(--pj-muted, #64748b) 90%, transparent);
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

.field-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 0.7rem;
}

.field label {
  display: block;
  margin-bottom: 0.25rem;
  font-size: 0.8rem;
  font-weight: 650;
  color: var(--participate-ink);
}

.link-preview {
  display: flex;
  gap: 0.75rem;
  align-items: center;
  padding: 0.75rem 0.85rem;
  border-radius: 12px;
  background: color-mix(in srgb, var(--pj-bg) 75%, transparent);
  border: 1px dashed color-mix(in srgb, var(--pj-border) 80%, transparent);
}

.link-preview__thumb {
  width: 3rem;
  height: 3rem;
  border-radius: 10px;
  display: grid;
  place-items: center;
  background: color-mix(in srgb, #2563eb 12%, transparent);
  color: #2563eb;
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

.empty {
  padding: 1.5rem 0.75rem;
  text-align: center;
}

@media (max-width: 1100px) {
  .summary-row {
    grid-template-columns: 1fr;
  }

  .participate-layout {
    grid-template-columns: 1fr;
  }
}

@media (max-width: 900px) {
  .participate-layout {
    display: block;
  }

  .panel,
  .panel--list {
    min-height: 0;
  }

  .detail-sheet-backdrop {
    position: fixed;
    inset: 0;
    z-index: 1080;
    background: rgb(15 23 42 / 0.38);
    opacity: 0;
    transition: opacity 0.28s ease;
  }

  .detail-sheet-backdrop.is-open {
    opacity: 1;
  }

  .panel--detail.is-sheet {
    position: fixed;
    left: 0;
    right: 0;
    bottom: 0;
    z-index: 1081;
    display: flex;
    flex-direction: column;
    width: 100%;
    height: calc(100dvh - var(--participate-sheet-gap));
    max-height: calc(100dvh - var(--participate-sheet-gap));
    margin: 0;
    padding: 0.55rem 1.05rem calc(1rem + env(safe-area-inset-bottom, 0px));
    overflow: hidden;
    border-radius: 18px 18px 0 0;
    box-shadow: 0 -10px 32px rgb(15 23 42 / 0.22);
    transform: translateY(110%);
    transition: transform 0.28s ease;
    pointer-events: none;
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
    text-align: left;
  }

  .panel--detail.is-sheet .score-box {
    display: grid;
    grid-template-columns: auto 1fr;
    column-gap: 0.45rem;
    align-content: center;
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

  .panel--detail.is-sheet .score-box {
    background: #f8fafc;
    border-color: #e2e8f0;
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
  .field-grid,
  .info-grid {
    grid-template-columns: 1fr;
  }

  .detail-head,
  .evidence-preview__top {
    flex-direction: column;
  }

  .detail-head__stats {
    flex: 0 0 auto;
    width: 100%;
  }

  .evidence-preview__actions {
    align-items: stretch;
  }
}
</style>
