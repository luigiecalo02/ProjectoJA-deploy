<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useMediaQuery } from '@vueuse/core'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import Textarea from 'primevue/textarea'
import type {
  JudgeDetailTab,
  JudgeSubevento,
  JudgeTreeNode,
  ParticipationCalificacion,
} from '@/modules/events/types'
import { dateTimeOnly, formatDateOnly, formatDateTimeOnly } from '@/modules/events/dateUtils'
import { directorCanSee } from '@/modules/events/directorInfoVisibility'
import { cssColor } from '@/utils/color'
import { iconBoxStyle, resolveEventIconColor } from '@/utils/iconVisual'
import { fastImageUrl } from '@/modules/settings/assetUrl'
import RichTextView from '@/components/RichTextView.vue'
import EventMaterialsViewer from '@/components/events/EventMaterialsViewer.vue'

type EvidenceKind = 'faltante' | 'cargada' | 'no_aplica' | 'mixto'

type ObsMessage = {
  key: string
  role: 'juez' | 'director'
  autor: string
  texto: string
  at?: string | null
  mine?: boolean
}

const props = withDefaults(
  defineProps<{
    actividad: JudgeSubevento
    defaultTab?: JudgeDetailTab
    showCalificacion?: boolean
    showResultado?: boolean
    showObservaciones?: boolean
    /** Quién usa la pestaña de observaciones */
    observacionesMode?: 'judge' | 'director'
    resultado?: ParticipationCalificacion | null
    tipText?: string
    subeventos?: JudgeTreeNode[]
    evidenciaById?: Record<number, number>
    hasClubSelected?: boolean
    canEditDirectorObs?: boolean
    savingDirectorObs?: boolean
    /** Borrador / texto de observación propia (juez) */
    judgeObservacion?: string
    canWriteJudgeObs?: boolean
    savingJudgeObs?: boolean
    showParticipantes?: boolean
    hideMedia?: boolean
    hideHead?: boolean
    hiddenTabs?: JudgeDetailTab[]
    compactJudge?: boolean
    showEvidenciaTab?: boolean
  }>(),
  {
    defaultTab: 'info',
    showCalificacion: true,
    showResultado: false,
    showObservaciones: false,
    observacionesMode: 'judge',
    resultado: null,
    tipText: '',
    subeventos: () => [],
    evidenciaById: () => ({}),
    hasClubSelected: false,
    canEditDirectorObs: false,
    savingDirectorObs: false,
    judgeObservacion: '',
    canWriteJudgeObs: false,
    savingJudgeObs: false,
    showParticipantes: false,
    hideMedia: false,
    hideHead: false,
    hiddenTabs: () => [],
    compactJudge: false,
    showEvidenciaTab: false,
  },
)

const emit = defineEmits<{
  selectSubevento: [node: JudgeTreeNode]
  saveDirectorObs: [observaciones: string]
  'update:judgeObservacion': [value: string]
  saveJudgeObs: []
}>()

const { t } = useI18n()
const detailTab = ref<JudgeDetailTab>(props.defaultTab)
const directorObsDraft = ref('')

watch(
  () => [props.actividad.id, props.defaultTab, props.hiddenTabs] as const,
  ([, tab]) => {
    detailTab.value = props.hiddenTabs.includes(tab) ? 'info' : tab
  },
)

watch(
  () => props.resultado?.observaciones_director ?? '',
  (value) => {
    directorObsDraft.value = value || ''
  },
  { immediate: true },
)

const hasSubeventos = computed(() => (props.subeventos?.length ?? 0) > 0)

const resourceFiles = computed(() => props.actividad.archivos ?? [])

const hasRecursos = computed(() => resourceFiles.value.length > 0)

watch(
  () => [props.actividad.id, props.actividad.archivos] as const,
  () => {
    if (detailTab.value === 'recursos' && !hasRecursos.value) {
      detailTab.value = 'info'
    }
  },
)

const isCompactMobile = useMediaQuery('(max-width: 900px)')
const moreOpen = ref(false)
const COMPACT_MOBILE_TABS: JudgeDetailTab[] = ['info', 'reglas', 'evidencia']

const tabIcons: Partial<Record<JudgeDetailTab, string>> = {
  info: 'pi pi-info-circle',
  subeventos: 'pi pi-sitemap',
  participantes: 'pi pi-users',
  descripcion: 'pi pi-align-left',
  reglas: 'pi pi-shield',
  puntaje: 'pi pi-star',
  categoria: 'pi pi-tag',
  recursos: 'pi pi-folder-open',
  resultado: 'pi pi-check-circle',
  calificacion: 'pi pi-star',
  observaciones: 'pi pi-comments',
  evidencia: 'pi pi-images',
}

const isDirectorView = computed(() => props.observacionesMode === 'director')

const embedSubeventosInInfo = computed(
  () => isDirectorView.value && hasSubeventos.value && !props.actividad.requiere_evidencia,
)

function directorSees(key: 'puntaje' | 'tipo_evento' | 'categoria' | 'fecha_fin' | 'jueces' | 'supervisores'): boolean {
  if (!isDirectorView.value && !props.compactJudge) return true
  return directorCanSee(props.actividad.visibilidad_director, key)
}

const showInfoDescription = computed(() => {
  if (props.hiddenTabs.includes('descripcion')) return false
  if (props.compactJudge) return Boolean(props.actividad.descripcion?.trim())
  return true
})

const tabs = computed(() => {
  const hidden = new Set(props.hiddenTabs)
  const directorRosterFirst =
    props.observacionesMode === 'director' && props.showParticipantes
  const base: Array<{ id: JudgeDetailTab; label: string; icon?: string }> = []
  if (directorRosterFirst) {
    base.push({ id: 'participantes', label: t('events.activityRosterTab'), icon: tabIcons.participantes })
  }
  base.push({ id: 'info', label: t('events.wizard.subTabInfo'), icon: tabIcons.info })
  if (hasSubeventos.value && !embedSubeventosInInfo.value) {
    base.push({ id: 'subeventos', label: t('events.judgeTabSubeventos'), icon: tabIcons.subeventos })
  }
  if (props.showParticipantes && !directorRosterFirst) {
    base.push({ id: 'participantes', label: t('events.activityRosterTab'), icon: tabIcons.participantes })
  }
  if (!props.compactJudge) {
    base.push({ id: 'descripcion', label: t('events.judgeTabDescripcion'), icon: tabIcons.descripcion })
  }
  base.push({ id: 'reglas', label: t('events.wizard.subTabRules'), icon: tabIcons.reglas })
  if (directorSees('puntaje')) {
    base.push({ id: 'puntaje', label: t('events.wizard.subTabScore'), icon: tabIcons.puntaje })
  }
  if (directorSees('categoria')) {
    base.push({ id: 'categoria', label: t('events.wizard.subTabCategory'), icon: tabIcons.categoria })
  }
  if (hasRecursos.value) {
    base.push({ id: 'recursos', label: t('events.wizard.subTabResources'), icon: tabIcons.recursos })
  }
  if (props.showResultado) {
    base.push({ id: 'resultado', label: t('events.judgeTabCalificacion'), icon: tabIcons.resultado })
  }
  if (props.showCalificacion && !props.compactJudge) {
    base.push({ id: 'calificacion', label: t('events.judgeTabCalificacion'), icon: tabIcons.calificacion })
  }
  if (props.showEvidenciaTab) {
    base.push({ id: 'evidencia', label: t('events.judgeTabEvidencia'), icon: tabIcons.evidencia })
  }
  if (props.showObservaciones && !props.compactJudge) {
    base.push({
      id: 'observaciones',
      icon: tabIcons.observaciones,
      label:
        props.observacionesMode === 'director'
          ? t('events.judgeTabObsJueces')
          : t('events.judgeTabObsDirectores'),
    })
  }
  const filtered = base.filter((tab) => !hidden.has(tab.id))
  if (!props.compactJudge || !props.showCalificacion) return filtered

  const byId = new Map(filtered.map((tab) => [tab.id, tab]))
  const ordered: typeof filtered = []
  const take = (id: JudgeDetailTab) => {
    const tab = byId.get(id)
    if (!tab) return
    ordered.push(tab)
    byId.delete(id)
  }
  take('calificacion')
  take('info')
  take('reglas')
  take('evidencia')
  take('observaciones')
  ordered.push(...byId.values())
  return ordered
})

const compactMobile = computed(() => props.compactJudge && isCompactMobile.value)

const primaryTabs = computed(() => {
  if (!compactMobile.value) return tabs.value
  return tabs.value.filter((tab) => COMPACT_MOBILE_TABS.includes(tab.id))
})

const overflowTabs = computed(() => {
  if (!compactMobile.value) return []
  return tabs.value.filter((tab) => !COMPACT_MOBILE_TABS.includes(tab.id))
})

const moreTabActive = computed(
  () => overflowTabs.value.some((tab) => tab.id === detailTab.value),
)

function selectDetailTab(id: JudgeDetailTab): void {
  detailTab.value = id
  moreOpen.value = false
}

function tabHasScoreNotice(id: JudgeDetailTab): boolean {
  return (id === 'resultado' || id === 'calificacion') && Boolean(props.showResultado && props.resultado)
}

function tabAriaLabel(tab: { id: JudgeDetailTab; label: string }): string {
  if (!tabHasScoreNotice(tab.id)) return tab.label
  return `${tab.label}. ${t('events.judgeTabScoreNotice')}`
}

const conversation = computed<ObsMessage[]>(() => {
  const msgs: ObsMessage[] = []
  const r = props.resultado
  if (!r) return msgs

  const aportes = r.aportes ?? []
  if (aportes.length > 0) {
    aportes.forEach((aporte, index) => {
      const texto = (aporte.observaciones || '').trim()
      if (!texto) return
      msgs.push({
        key: `juez-${index}-${aporte.updated_at || index}`,
        role: 'juez',
        autor: aporte.etiqueta || `Juez ${index + 1}`,
        texto,
        at: aporte.updated_at,
        mine: props.observacionesMode === 'judge' && aportes.length === 1,
      })
    })
  } else {
    const texto = (r.observaciones || '').trim()
    if (texto && !r.es_agregado && !r.es_promedio) {
      msgs.push({
        key: `juez-own-${r.updated_at || 'x'}`,
        role: 'juez',
        autor: props.observacionesMode === 'judge' ? t('events.obsYou') : t('events.obsJudgeLabel'),
        texto,
        at: r.updated_at,
        mine: props.observacionesMode === 'judge',
      })
    }
  }

  const directorTexto = (r.observaciones_director || '').trim()
  if (directorTexto) {
    msgs.push({
      key: `director-${r.observaciones_director_updated_at || 'x'}`,
      role: 'director',
      autor:
        props.observacionesMode === 'director' ? t('events.obsYou') : t('events.obsDirectorLabel'),
      texto: directorTexto,
      at: r.observaciones_director_updated_at,
      mine: props.observacionesMode === 'director',
    })
  }

  return msgs.sort((a, b) => {
    const ta = a.at ? Date.parse(a.at) : 0
    const tb = b.at ? Date.parse(b.at) : 0
    if (ta && tb && ta !== tb) return ta - tb
    if (a.role === b.role) return 0
    return a.role === 'juez' ? -1 : 1
  })
})

function formatObsAt(value?: string | null): string {
  if (!value) return ''
  const d = new Date(value)
  if (Number.isNaN(d.getTime())) return ''
  return d.toLocaleString('es-ES', {
    day: 'numeric',
    month: 'short',
    hour: '2-digit',
    minute: '2-digit',
  })
}

function formatEndsAt(value?: string | null): string {
  const dt = dateTimeOnly(value)
  if (!dt) return '—'
  if (dt.getHours() === 0 && dt.getMinutes() === 0) return formatDateOnly(value)
  return formatDateTimeOnly(value)
}

const activityTip = computed(
  () => props.tipText || t('events.judgeActivityTip'),
)

const resultadoPct = computed(() => {
  const score = props.resultado?.puntaje_obtenido
  const max = props.actividad.puntaje_maximo
  if (score == null || max == null || max <= 0) return null
  return Math.min(100, Math.round((Number(score) / Number(max)) * 100))
})

const scoreSplit = computed(() => {
  const nodes = props.subeventos ?? []
  if (!nodes.length) return []
  const total = Number(props.actividad.puntaje_maximo || 0)
  const rows: Array<{ id: number; name: string; points: number; depth: number; share: number | null }> = []
  function pointsOf(node: JudgeTreeNode): number {
    const own = Number(node.puntaje_maximo || 0)
    if (own > 0 || !node.hijos?.length) return own
    return node.hijos.reduce((sum, child) => sum + pointsOf(child), 0)
  }
  function walk(list: JudgeTreeNode[], depth: number): void {
    for (const node of list) {
      const points = pointsOf(node)
      rows.push({
        id: node.id,
        name: node.name,
        points,
        depth,
        share: total > 0 ? Math.round((points / total) * 100) : null,
      })
      if (node.hijos?.length) walk(node.hijos, depth + 1)
    }
  }
  walk(nodes, 0)
  return rows
})

const resultadoDetalles = computed(() => {
  const detalles = props.resultado?.detalles ?? []
  if (!detalles.length || !props.actividad.criterios?.length) return []
  return props.actividad.criterios.map((c) => {
    const found = detalles.find((d) => d.criterio_evaluacion_id === c.id)
    return {
      id: c.id,
      nombre: c.nombre,
      descripcion: c.descripcion,
      max: Number(c.puntos),
      puntos: found ? Number(found.puntos) : 0,
    }
  })
})

const hasResultExtras = computed(() => {
  const r = props.resultado
  if (!r) return false
  return Boolean(r.puesto_entrega || r.tiempo_entrega || r.resultado_obtenido != null)
})

function resultadoEsperadoLabel(): string {
  const label = props.actividad.resultado_esperado_etiqueta
  if (label) return t('events.judgeResultadoObtenidoLabeled', { label })
  return t('events.judgeResultadoObtenido')
}

function resultadoObtenidoText(got: number): string {
  const expected = props.actividad.resultado_esperado
  const label = props.actividad.resultado_esperado_etiqueta
  if (expected == null) return String(got)
  if (label) {
    return t('events.judgeResultadoOfLabeled', { got, expected, label })
  }
  return t('events.judgeResultadoOf', { got, expected })
}

watch(tabs, (list) => {
  if (!list.some((tab) => tab.id === detailTab.value)) {
    detailTab.value = list[0]?.id ?? 'info'
  }
})

watch([hasSubeventos, embedSubeventosInInfo], ([ok, embed]) => {
  if ((!ok || embed) && detailTab.value === 'subeventos') {
    detailTab.value = 'info'
  }
})

watch(
  () => props.showCalificacion,
  (ok) => {
    if (!ok && detailTab.value === 'calificacion') {
      detailTab.value = 'info'
    }
  },
)

const estadoLabel = computed(() => {
  const estado = props.actividad.estado
  if (estado === 'publicado') return t('events.estadoPublicado')
  if (estado === 'en_proceso') return t('events.estadoEnProceso')
  if (estado === 'borrador') return t('events.estadoBorrador')
  if (estado === 'cerrado') return t('events.estadoCerrado')
  if (estado === 'cancelado') return t('events.estadoCancelado')
  if (estado === 'deshabilitado') return t('events.estadoDeshabilitado')
  return estado || '—'
})

function iconFor(item: JudgeSubevento | JudgeTreeNode): string {
  const icon =
    ('icono' in item ? item.icono : null) ||
    ('categoria_subevento' in item ? item.categoria_subevento?.icono : null) ||
    ('tipo_evento' in item ? item.tipo_evento?.icono : null) ||
    'pi pi-flag'
  const value = icon || 'pi pi-flag'
  return value.startsWith('pi ') ? value : `pi ${value}`
}

function peopleNames(
  people: Array<{ id: number; name: string }> | null | undefined,
  emptyLabel: string,
): string {
  if (!people?.length) return emptyLabel
  return people.map((p) => p.name).join(', ')
}

function evidenciaTiposLabel(tipos: string[] | null | undefined): string {
  if (!tipos?.length) return '—'
  const labels: Record<string, string> = {
    link: t('events.wizard.subEvidenceLink'),
    pdf: t('events.wizard.subEvidencePdf'),
    imagen: t('events.wizard.subEvidenceImage'),
    audio: t('events.wizard.subEvidenceAudio'),
    video: t('events.wizard.subEvidenceVideo'),
  }
  return tipos.map((tipo) => labels[tipo] || tipo).join(', ')
}

function nivelConjuntoLabel(nivel: string | null | undefined): string {
  if (!nivel) return '—'
  const map: Record<string, string> = {
    club: t('events.wizard.subNivelClub'),
    iglesia: t('events.wizard.subNivelIglesia'),
    distrito: t('events.wizard.subNivelDistrito'),
    zona: t('events.wizard.subNivelZona'),
    asociacion: t('events.wizard.subNivelAsociacion'),
  }
  return map[nivel] || nivel
}

function rolConjuntoLabel(rol: string | null | undefined): string {
  if (!rol) return ''
  const map: Record<string, string> = {
    director: t('events.wizard.subRolDirector'),
    subdirector: t('events.wizard.subRolSubdirector'),
    secretario: t('events.wizard.subRolSecretario'),
    tesorero: t('events.wizard.subRolTesorero'),
    pastor: t('events.wizard.subRolPastor'),
  }
  return map[rol] || rol
}

function evidenceCount(id: number): number {
  return Number(props.evidenciaById[id] || 0)
}

function collectEvidenceTargets(node: JudgeTreeNode): JudgeTreeNode[] {
  const children = node.hijos ?? []
  if (children.length) {
    return children.flatMap((child) => collectEvidenceTargets(child))
  }
  if (node.requiere_evidencia || node.es_calificable) {
    return [node]
  }
  return []
}

function evidenceMeta(node: JudgeTreeNode): { kind: EvidenceKind; label: string; count: number } {
  const targets = collectEvidenceTargets(node)
  if (!targets.length) {
    return { kind: 'no_aplica', label: t('events.judgeEvidenceNotRequired'), count: 0 }
  }

  let loaded = 0
  let total = 0
  for (const target of targets) {
    total += 1
    if (evidenceCount(target.id) > 0) loaded += 1
  }

  if (loaded === 0) {
    return { kind: 'faltante', label: t('events.judgeEvidenceMissing'), count: 0 }
  }
  if (loaded === total) {
    const count = evidenceCount(node.id) || targets.reduce((s, n) => s + evidenceCount(n.id), 0)
    return { kind: 'cargada', label: t('events.judgeEvidenceLoaded'), count }
  }
  return {
    kind: 'mixto',
    label: t('events.judgeEvidenceMixed', { loaded, total }),
    count: loaded,
  }
}

const subeventoRows = computed(() =>
  (props.subeventos ?? []).map((child) => ({
    child,
    meta: evidenceMeta(child),
  })),
)
</script>

<template>
  <article class="judge-activity" :class="{ 'judge-activity--compact': compactJudge }">
    <div v-if="actividad.image_url && !hideMedia" class="judge-activity__media">
      <img :src="fastImageUrl(actividad.image_url) || ''" :alt="actividad.name" decoding="async" />
    </div>

    <div v-if="!hideHead" class="judge-activity__head">
      <span
        v-if="!actividad.image_url"
        class="judge-activity__icon"
        :style="iconBoxStyle(resolveEventIconColor(actividad))"
      >
        <i :class="iconFor(actividad)" />
      </span>
      <div class="judge-activity__titles">
        <h3>{{ actividad.name }}</h3>
        <span
          v-if="actividad.categoria_subevento && directorSees('categoria')"
          class="cat-pill"
          :style="{
            color: cssColor(actividad.categoria_subevento.color),
            borderColor: cssColor(actividad.categoria_subevento.color),
          }"
        >
          {{ actividad.categoria_subevento.nombre }}
        </span>
      </div>
      <span class="estado-pill" :class="`is-${actividad.estado || 'borrador'}`">
        {{ estadoLabel }}
      </span>
    </div>

    <div class="judge-activity__tabs" role="tablist">
      <button
        v-for="tab in primaryTabs"
        :key="tab.id"
        type="button"
        role="tab"
        :class="{ 'is-active': detailTab === tab.id, 'has-score-notice': tabHasScoreNotice(tab.id) }"
        :aria-selected="detailTab === tab.id"
        :aria-label="tabAriaLabel(tab)"
        @click="selectDetailTab(tab.id)"
      >
        <i v-if="tab.icon" :class="tab.icon" />
        {{ compactMobile && tab.id === 'info' ? t('events.judgeTabInfoShort') : tab.label }}
        <span v-if="tabHasScoreNotice(tab.id)" class="tab-score-notice" aria-hidden="true" />
      </button>
      <div v-if="overflowTabs.length" class="judge-activity__more">
        <button
          type="button"
          role="tab"
          :class="{ 'is-active': moreTabActive || moreOpen }"
          :aria-expanded="moreOpen"
          @click="moreOpen = !moreOpen"
        >
          <i class="pi pi-ellipsis-h" />
          {{ t('events.judgeTabMore') }}
        </button>
        <div v-if="moreOpen" class="judge-activity__more-menu" role="menu">
          <button
            v-for="tab in overflowTabs"
            :key="tab.id"
            type="button"
            role="menuitem"
            :class="{ 'is-active': detailTab === tab.id, 'has-score-notice': tabHasScoreNotice(tab.id) }"
            @click="selectDetailTab(tab.id)"
          >
            <i v-if="tab.icon" :class="tab.icon" />
            {{ tab.label }}
            <span v-if="tabHasScoreNotice(tab.id)" class="tab-score-notice" aria-hidden="true" />
          </button>
        </div>
      </div>
    </div>

    <div v-show="detailTab === 'info'" class="judge-activity__body">
      <template v-if="showInfoDescription">
        <h4>{{ t('events.wizard.shortDescription') }}</h4>
        <p>{{ actividad.descripcion || t('events.wizard.previewPending') }}</p>
      </template>
      <h4 v-else-if="hiddenTabs.includes('descripcion')">{{ t('events.participateDetails') }}</h4>
      <ul class="meta-list">
        <li
          v-if="
            directorSees('puntaje') &&
            (actividad.puntaje_maximo != null ||
              actividad.es_calificable ||
              actividad.puntaje_desde_hijos ||
              actividad.puntaje_por_participar)
          "
        >
          <i :class="actividad.puntaje_por_participar ? 'pi pi-verified' : 'pi pi-star'" />
          <span>
            {{
              actividad.puntaje_por_participar
                ? t('events.wizard.subOptScoreByParticipation')
                : t('events.wizard.subColScore')
            }}
          </span>
          <strong>
            {{ Number(actividad.puntaje_maximo || 0) }} pts
            <template v-if="actividad.puntaje_desde_hijos">
              · {{ t('events.wizard.subScoreFromChildrenBadge') }}
            </template>
          </strong>
        </li>
        <li v-if="directorSees('tipo_evento') && actividad.tipo_evento?.nombre">
          <i class="pi pi-bookmark" />
          <span>{{ t('events.tipoEvento') }}</span>
          <strong>{{ actividad.tipo_evento.nombre }}</strong>
        </li>
        <li v-if="directorSees('categoria') && actividad.categoria_subevento?.nombre">
          <i class="pi pi-tag" />
          <span>{{ t('events.wizard.subColCategory') }}</span>
          <strong>{{ actividad.categoria_subevento.nombre }}</strong>
        </li>
        <li v-if="actividad.requiere_puesto_entrega">
          <i class="pi pi-map-marker" />
          <span>{{ t('events.wizard.subPuestoEntrega') }}</span>
          <strong>{{ t('common.yes') }}</strong>
        </li>
        <li v-if="actividad.requiere_tiempo_entrega">
          <i class="pi pi-clock" />
          <span>{{ t('events.wizard.subTiempoEntrega') }}</span>
          <strong>
            {{
              [
                actividad.criterio_tiempo === 'mayor'
                  ? t('events.wizard.subTiempoMayor')
                  : t('events.wizard.subTiempoMenor'),
                actividad.modo_captura_tiempo === 'cronometro'
                  ? t('events.wizard.subTiempoCronometro')
                  : t('events.wizard.subTiempoDigitar'),
              ].join(' · ')
            }}
          </strong>
        </li>
        <li v-if="actividad.resultado_esperado != null">
          <i class="pi pi-check-square" />
          <span>{{ t('events.wizard.subResultadoEsperado') }}</span>
          <strong>
            {{ actividad.resultado_esperado }}
            <template v-if="actividad.resultado_esperado_etiqueta">
              {{ actividad.resultado_esperado_etiqueta }}
            </template>
          </strong>
        </li>
        <li
          v-if="
            actividad.participantes_min != null ||
            actividad.participantes_max != null ||
            actividad.participantes_genero != null
          "
        >
          <i class="pi pi-users" />
          <span>{{ t('events.wizard.subParticipants') }}</span>
          <strong>
            <template v-if="actividad.participantes_genero === 'mixto'">
              {{ t('events.wizard.subParticipantsGenderMixto') }}
              <template v-if="actividad.participantes_max != null">
                · {{ t('events.wizard.subParticipantsMaxTotal') }} {{ actividad.participantes_max }}
              </template>
              · M
              {{ actividad.participantes_min_m ?? '—' }}<template v-if="actividad.participantes_max_m != null">–{{ actividad.participantes_max_m }}</template>
              / F
              {{ actividad.participantes_min_f ?? '—' }}<template v-if="actividad.participantes_max_f != null">–{{ actividad.participantes_max_f }}</template>
            </template>
            <template v-else>
              {{ actividad.participantes_min ?? '—' }}<template v-if="actividad.participantes_max != null">–{{ actividad.participantes_max }}</template>
              <template v-if="actividad.participantes_genero === 'M'">
                · {{ t('events.wizard.subParticipantsGenderM') }}
              </template>
              <template v-else-if="actividad.participantes_genero === 'F'">
                · {{ t('events.wizard.subParticipantsGenderF') }}
              </template>
              <template v-else-if="actividad.participantes_genero === 'cualquiera'">
                · {{ t('events.wizard.subParticipantsGenderCualquiera') }}
              </template>
            </template>
          </strong>
        </li>
        <li v-if="actividad.fecha_limite_inscripcion">
          <i class="pi pi-calendar" />
          <span>{{ t('events.wizard.enrollmentDeadline') }}</span>
          <strong>{{ formatDateOnly(actividad.fecha_limite_inscripcion) }}</strong>
        </li>
        <li v-if="actividad.es_conjunto">
          <i class="pi pi-share-alt" />
          <span>{{ t('events.wizard.subOptJoint') }}</span>
          <strong>
            {{ nivelConjuntoLabel(actividad.nivel_conjunto) }}
            <template v-if="actividad.rol_conjunto">
              · {{ rolConjuntoLabel(actividad.rol_conjunto) }}
            </template>
          </strong>
        </li>
        <li v-if="actividad.maneja_fecha_fin && directorSees('fecha_fin')">
          <i class="pi pi-calendar-times" />
          <span>{{ t('events.endsAt') }}</span>
          <strong>{{ formatEndsAt(actividad.ends_at) }}</strong>
        </li>
        <li v-if="actividad.maneja_penalizaciones">
          <i class="pi pi-exclamation-triangle" />
          <span>{{ t('events.wizard.subOptPenalties') }}</span>
          <strong>
            −{{ Number(actividad.puntos_penalizacion || 0) }} pts
            <template v-if="actividad.reglas_penalizacion">
              · {{ actividad.reglas_penalizacion }}
            </template>
          </strong>
        </li>
        <li v-if="actividad.premia_puestos">
          <i class="pi pi-trophy" />
          <span>{{ t('events.wizard.subOptPlacement') }}</span>
          <strong>
            {{
              t('events.wizard.subPlacementSummary', {
                first: Number(actividad.puntos_puesto_1 || 0),
                second: Number(actividad.puntos_puesto_2 || 0),
                third: Number(actividad.puntos_puesto_3 || 0),
              })
            }}
          </strong>
        </li>
        <li v-if="actividad.requiere_pago || actividad.precio != null">
          <i class="pi pi-dollar" />
          <span>{{ t('events.wizard.subOptValue') }}</span>
          <strong>
            {{
              Number(actividad.precio || 0).toLocaleString('es-ES', {
                style: 'currency',
                currency: 'USD',
              })
            }}
          </strong>
        </li>
        <li v-if="actividad.requiere_evidencia">
          <i class="pi pi-paperclip" />
          <span>{{ t('events.wizard.subOptEvidence') }}</span>
          <strong>
            {{ evidenciaTiposLabel(actividad.tipos_evidencia) }}
            <template v-if="actividad.permite_varias_evidencias">
              · {{ t('events.wizard.subEvidenceMultiple', { count: actividad.max_evidencias || 2 }) }}
            </template>
          </strong>
        </li>
        <li v-if="directorSees('jueces') && (!compactJudge || (actividad.jueces?.length ?? 0) > 0)">
          <i class="pi pi-user" />
          <span>{{ t('events.wizard.subJudge') }}</span>
          <strong>{{ peopleNames(actividad.jueces, t('events.wizard.subJudgeEmpty')) }}</strong>
        </li>
        <li v-if="directorSees('supervisores') && (!compactJudge || (actividad.supervisores?.length ?? 0) > 0)">
          <i class="pi pi-eye" />
          <span>{{ t('events.wizard.subSupervisor') }}</span>
          <strong>
            {{ peopleNames(actividad.supervisores, t('events.wizard.subSupervisorEmpty')) }}
          </strong>
        </li>
      </ul>
      <div v-if="!compactJudge" class="tips-mini">
        <i class="pi pi-lightbulb" />
        <p>{{ activityTip }}</p>
      </div>
    </div>

    <div
      v-if="hasSubeventos"
      v-show="embedSubeventosInInfo ? detailTab === 'info' : detailTab === 'subeventos'"
      class="judge-activity__body"
      :class="{ 'is-embedded-subevents': embedSubeventosInInfo }"
    >
      <p class="pj-muted subevents-hint">
        {{
          hasClubSelected
            ? t('events.judgeSubeventsHint')
            : t('events.judgeSubeventsPickClub')
        }}
      </p>
      <ul v-if="subeventoRows.length" class="subevents-list">
        <li v-for="{ child, meta } in subeventoRows" :key="child.id">
          <button type="button" class="subevents-item" @click="emit('selectSubevento', child)">
            <span
              class="subevents-item__thumb"
              :style="!child.image_url ? iconBoxStyle(resolveEventIconColor(child)) : undefined"
            >
              <img
                v-if="fastImageUrl(child.image_url)"
                class="pj-fast-img"
                :src="fastImageUrl(child.image_url) || ''"
                :alt="child.name"
                decoding="async"
              />
              <i v-else :class="iconFor(child)" />
            </span>
            <div class="subevents-item__body">
              <strong>{{ child.name }}</strong>
              <small v-if="directorSees('puntaje') && child.puntaje_maximo != null">{{ child.puntaje_maximo }} pts</small>
            </div>
            <span
              v-if="hasClubSelected"
              class="subevents-item__badge"
              :class="`is-${meta.kind}`"
            >
              <template v-if="meta.kind === 'cargada' && meta.count > 0">
                {{ meta.label }} ({{ meta.count }})
              </template>
              <template v-else>
                {{ meta.label }}
              </template>
            </span>
            <i class="pi pi-angle-right subevents-item__go" />
          </button>
        </li>
      </ul>
      <p v-else class="pj-muted">{{ t('events.judgeSubeventsEmpty') }}</p>
    </div>

    <div v-show="detailTab === 'descripcion'" class="judge-activity__body">
      <h4>{{ t('events.judgeTabDescripcion') }}</h4>
      <p class="judge-activity__prose">
        {{ actividad.descripcion || t('events.wizard.previewPending') }}
      </p>
    </div>

    <div v-show="detailTab === 'reglas'" class="judge-activity__body">
      <RichTextView
        class="judge-activity__prose"
        :html="actividad.reglas"
        :empty="t('events.wizard.subNoRules')"
      />
    </div>

    <div v-show="detailTab === 'puntaje'" class="judge-activity__body">
      <p>
        <strong>{{ Number(actividad.puntaje_maximo || 0) }}</strong>
        {{ t('events.wizard.subPointsLabel') }}
      </p>
      <template v-if="scoreSplit.length">
        <p class="pj-muted score-split__lead">{{ t('events.scoreSplitTitle') }}</p>
        <ul class="criteria-preview score-split">
          <li
            v-for="row in scoreSplit"
            :key="row.id"
            :style="{ marginLeft: `${row.depth * 0.85}rem` }"
          >
            <div>
              <strong>{{ row.name }}</strong>
              <p v-if="row.share != null" class="pj-muted">
                {{ t('events.scoreSplitShare', { pct: row.share }) }}
              </p>
            </div>
            <span>{{ row.points }} pts</span>
          </li>
        </ul>
      </template>
      <ul v-if="actividad.criterios?.length" class="criteria-preview">
        <li v-for="c in actividad.criterios" :key="c.id">
          <div>
            <strong>{{ c.nombre }}</strong>
            <p v-if="c.descripcion" class="pj-muted">{{ c.descripcion }}</p>
          </div>
          <span>{{ c.puntos }} pts</span>
        </li>
      </ul>
      <p v-else-if="!scoreSplit.length" class="pj-muted">{{ t('events.criteriaGenericHint') }}</p>
    </div>

    <div v-show="detailTab === 'categoria'" class="judge-activity__body">
      <p>{{ actividad.categoria_subevento?.nombre || '—' }}</p>
    </div>

    <div v-show="detailTab === 'recursos'" class="judge-activity__body">
      <EventMaterialsViewer :files="resourceFiles" hide-title accordion />
    </div>

    <div v-show="detailTab === 'resultado'" class="judge-activity__body">
      <template v-if="resultado">
        <div class="result-score">
          <span>{{ t('events.judgeResultScore') }}</span>
          <strong>
            {{ resultado.puntaje_obtenido }}
            <template v-if="directorSees('puntaje')">
              /
              {{ actividad.puntaje_maximo ?? '—' }}
            </template>
            pts
            <small v-if="resultadoPct != null">({{ resultadoPct }}%)</small>
          </strong>
        </div>

        <ul v-if="hasResultExtras" class="result-extras">
          <li v-if="resultado.puesto_entrega">
            <span>{{ t('events.judgePuestoEntrega') }}</span>
            <strong>{{ resultado.puesto_entrega }}</strong>
          </li>
          <li v-if="resultado.tiempo_entrega">
            <div>
              <span>{{ t('events.judgeTiempoEntrega') }}</span>
              <small v-if="actividad.criterio_tiempo === 'mayor'" class="pj-muted">
                {{ t('events.judgeChronoHintMayor') }}
              </small>
              <small v-else-if="actividad.criterio_tiempo === 'menor'" class="pj-muted">
                {{ t('events.judgeChronoHintMenor') }}
              </small>
            </div>
            <strong>{{ resultado.tiempo_entrega }}</strong>
          </li>
          <li v-if="resultado.resultado_obtenido != null">
            <span>{{ resultadoEsperadoLabel() }}</span>
            <strong>{{ resultadoObtenidoText(Number(resultado.resultado_obtenido)) }}</strong>
          </li>
        </ul>

        <p v-if="resultado.es_agregado" class="pj-muted result-rollup">
          {{ resultado.observaciones || t('events.judgeResultFromChildren') }}
        </p>
        <p v-else-if="resultado.es_promedio" class="pj-muted result-rollup">
          {{ t('events.judgeResultAverage', { count: resultado.jueces_count || resultado.aportes?.length || 0 }) }}
        </p>

        <ul
          v-if="resultado.aportes && resultado.aportes.length > 1"
          class="result-aportes"
        >
          <li class="result-aportes__head">
            <strong>{{ t('events.judgeResultAportes') }}</strong>
          </li>
          <li v-for="aporte in resultado.aportes" :key="aporte.etiqueta">
            <div>
              <span>{{ aporte.etiqueta }}</span>
              <small
                v-if="aporte.tiempo_entrega || aporte.puesto_entrega || aporte.resultado_obtenido != null"
                class="pj-muted"
              >
                <template v-if="aporte.puesto_entrega">{{ aporte.puesto_entrega }}</template>
                <template v-if="aporte.tiempo_entrega">
                  {{ aporte.puesto_entrega ? ' · ' : '' }}{{ aporte.tiempo_entrega }}
                </template>
                <template v-if="aporte.resultado_obtenido != null">
                  {{ aporte.puesto_entrega || aporte.tiempo_entrega ? ' · ' : ''
                  }}{{ resultadoObtenidoText(Number(aporte.resultado_obtenido)) }}
                </template>
              </small>
            </div>
            <strong>{{ aporte.puntaje_obtenido }} pts</strong>
          </li>
        </ul>

        <ul v-if="resultadoDetalles.length" class="criteria-preview">
          <li class="criteria-preview__head">
            <strong>{{ t('events.judgeResultCriteria') }}</strong>
          </li>
          <li v-for="row in resultadoDetalles" :key="row.id">
            <div>
              <strong>{{ row.nombre }}</strong>
              <p v-if="row.descripcion" class="pj-muted">{{ row.descripcion }}</p>
            </div>
            <span>{{ row.puntos }} / {{ row.max }} pts</span>
          </li>
        </ul>

      </template>
      <p v-else class="pj-muted">{{ t('events.judgeResultPending') }}</p>
    </div>

    <div v-if="showParticipantes" v-show="detailTab === 'participantes'" class="judge-activity__body">
      <slot name="participantes" />
    </div>

    <div v-show="detailTab === 'observaciones'" class="judge-activity__body">
      <p class="pj-muted obs-hint">
        {{
          observacionesMode === 'director'
            ? t('events.obsHintDirector')
            : t('events.obsHintJudge')
        }}
      </p>

      <div v-if="conversation.length" class="obs-thread" role="log">
        <article
          v-for="msg in conversation"
          :key="msg.key"
          class="obs-bubble"
          :class="[`is-${msg.role}`, { 'is-mine': msg.mine }]"
        >
          <header class="obs-bubble__head">
            <strong>{{ msg.autor }}</strong>
            <time v-if="formatObsAt(msg.at)">{{ formatObsAt(msg.at) }}</time>
          </header>
          <p class="obs-bubble__text">{{ msg.texto }}</p>
        </article>
      </div>
      <p v-else class="pj-muted obs-empty">{{ t('events.obsConversationEmpty') }}</p>

      <div v-if="observacionesMode === 'director' && canEditDirectorObs" class="obs-composer">
        <label>{{ t('events.directorObsTitle') }}</label>
        <Textarea
          v-model="directorObsDraft"
          rows="3"
          auto-resize
          class="w-full"
          :placeholder="t('events.directorObsPlaceholder')"
        />
        <Button
          type="button"
          icon="pi pi-send"
          :label="t('events.directorObsSave')"
          :loading="savingDirectorObs"
          :disabled="!directorObsDraft.trim()"
          @click="emit('saveDirectorObs', directorObsDraft.trim())"
        />
      </div>

      <div v-else-if="observacionesMode === 'judge' && canWriteJudgeObs" class="obs-composer">
        <label>{{ t('events.judgeObservations') }}</label>
        <Textarea
          :model-value="judgeObservacion"
          rows="3"
          auto-resize
          class="w-full"
          :maxlength="500"
          :placeholder="t('events.obsJudgePlaceholder')"
          @update:model-value="emit('update:judgeObservacion', String($event ?? ''))"
        />
        <div class="obs-composer__footer">
          <small class="pj-muted">{{ (judgeObservacion || '').length }}/500</small>
          <Button
            type="button"
            icon="pi pi-send"
            :label="t('events.obsJudgeSave')"
            :loading="savingJudgeObs"
            :disabled="!(judgeObservacion || '').trim()"
            @click="emit('saveJudgeObs')"
          />
        </div>
      </div>
      <p
        v-else-if="observacionesMode === 'judge' && !canWriteJudgeObs"
        class="pj-muted obs-composer-locked"
      >
        {{ t('events.obsJudgeNeedScore') }}
      </p>

      <div v-if="observacionesMode === 'judge'" class="obs-attachments">
        <slot name="observacionesAdjuntos" />
      </div>
    </div>

    <div v-show="detailTab === 'calificacion'" class="judge-activity__body judge-activity__body--score">
      <slot name="calificacion" />
    </div>

    <div
      v-if="showEvidenciaTab"
      v-show="detailTab === 'evidencia'"
      class="judge-activity__body"
    >
      <slot name="evidencia" />
    </div>

    <div v-if="$slots.sticky" class="judge-activity__sticky">
      <slot name="sticky" />
    </div>
  </article>
</template>

<style scoped>
.judge-activity {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
  padding: 0.15rem 0 0;
  min-width: 0;
}

.judge-activity__media {
  border-radius: 10px;
  overflow: hidden;
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 5rem;
  max-height: 12rem;
  padding: 0.4rem;
  background: color-mix(in srgb, var(--pj-navy, #1e3a5f) 8%, #e2e8f0);
}

.judge-activity__media img {
  max-width: 100%;
  max-height: 11.2rem;
  width: auto;
  height: auto;
  object-fit: contain;
  object-position: center;
  display: block;
}

.judge-activity__head {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  gap: 0.65rem;
}

.judge-activity__icon {
  width: 2.4rem;
  height: 2.4rem;
  border-radius: 10px;
  display: grid;
  place-items: center;
  border: 1px solid transparent;
  font-size: 1.05rem;
  flex-shrink: 0;
}

.judge-activity__titles {
  min-width: 0;
  flex: 1;
}

.judge-activity__titles h3 {
  margin: 0 0 0.25rem;
  font-size: 1.05rem;
  color: #071e48;
  line-height: 1.25;
}

html.dark .judge-activity__titles h3 {
  color: var(--pj-text);
}

.cat-pill {
  display: inline-flex;
  padding: 0.12rem 0.5rem;
  border-radius: 999px;
  border: 1px solid color-mix(in srgb, var(--pj-border) 80%, transparent);
  font-size: 0.72rem;
  font-weight: 650;
}

.estado-pill {
  margin-left: auto;
  padding: 0.28rem 0.7rem;
  border-radius: 999px;
  font-size: 0.75rem;
  font-weight: 700;
  background: color-mix(in srgb, #16a34a 14%, transparent);
  color: #15803d;
  white-space: nowrap;
}

.estado-pill.is-en_proceso {
  background: color-mix(in srgb, #2563eb 14%, transparent);
  color: #1d4ed8;
}

.estado-pill.is-borrador {
  background: color-mix(in srgb, #64748b 14%, transparent);
  color: #475569;
}

.estado-pill.is-cerrado,
.estado-pill.is-cancelado {
  background: color-mix(in srgb, #dc2626 12%, transparent);
  color: #b91c1c;
}

.judge-activity__tabs {
  margin-bottom: 0.35rem;
}

.judge-activity__tabs > button,
.judge-activity__more-menu > button {
  position: relative;
}

.tab-score-notice {
  position: absolute;
  top: 0.18rem;
  right: 0.18rem;
  width: 0.52rem;
  height: 0.52rem;
  border-radius: 999px;
  background: #ef4444;
  box-shadow: 0 0 0 2px #fff;
}

.judge-activity__body.is-embedded-subevents {
  margin-top: 0.15rem;
  padding-top: 0.85rem;
  border-top: 1px solid color-mix(in srgb, var(--pj-border) 70%, transparent);
}

.judge-activity__body h4 {
  margin: 0 0 0.35rem;
  font-size: 0.82rem;
}

.judge-activity__body p {
  margin: 0 0 0.75rem;
  font-size: 0.88rem;
  color: color-mix(in srgb, var(--pj-text) 85%, transparent);
}

.judge-activity__prose {
  white-space: pre-wrap;
  line-height: 1.55;
}

.judge-activity__body--score {
  margin: 0;
}

.meta-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 0.45rem;
}

.meta-list li {
  display: grid;
  grid-template-columns: 1.1rem 1fr auto;
  gap: 0.45rem;
  align-items: center;
  font-size: 0.84rem;
}

.meta-list i {
  color: var(--pj-primary, #2563eb);
}

.tips-mini {
  margin-top: 0.85rem;
  display: flex;
  gap: 0.45rem;
  padding: 0.7rem 0.8rem;
  border-radius: 10px;
  background: color-mix(in srgb, #fbbf24 12%, #fff);
  border: 1px solid color-mix(in srgb, #f59e0b 25%, transparent);
  font-size: 0.8rem;
}

.tips-mini i {
  color: #d97706;
}

.tips-mini p {
  margin: 0;
}

.criteria-preview {
  list-style: none;
  margin: 0.5rem 0 0;
  padding: 0;
  display: grid;
  gap: 0.45rem;
}

.criteria-preview li {
  display: flex;
  justify-content: space-between;
  gap: 0.75rem;
  align-items: flex-start;
  padding: 0.55rem 0.65rem;
  border-radius: 10px;
  border: 1px solid color-mix(in srgb, var(--pj-border) 70%, transparent);
  font-size: 0.84rem;
}

.criteria-preview .pj-muted {
  margin: 0.2rem 0 0;
  font-size: 0.78rem;
}

.criteria-preview span {
  font-weight: 700;
  white-space: nowrap;
}

.score-split__lead {
  margin: 0.75rem 0 0;
  font-size: 0.8rem;
}

.score-split li > div {
  min-width: 0;
}

.score-split strong {
  overflow-wrap: anywhere;
}

.subevents-hint {
  margin: 0 0 0.65rem;
  font-size: 0.8rem;
}

.subevents-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: grid;
  gap: 0.45rem;
}

.subevents-item {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto auto;
  gap: 0.65rem;
  align-items: center;
  width: 100%;
  text-align: left;
  padding: 0.45rem 0.55rem 0.45rem 0.45rem;
  border-radius: 12px;
  border: 1px solid color-mix(in srgb, var(--pj-border) 55%, transparent);
  background: #fff;
  cursor: pointer;
  color: inherit;
  transition:
    border-color 0.15s ease,
    background 0.15s ease,
    box-shadow 0.15s ease;
}

.subevents-item:hover {
  border-color: color-mix(in srgb, #2563eb 35%, transparent);
  background: color-mix(in srgb, #2563eb 5%, #fff);
  box-shadow: 0 4px 12px -8px rgba(37, 99, 235, 0.35);
}

.subevents-item__thumb {
  width: 3rem;
  height: 3rem;
  border-radius: 10px;
  overflow: hidden;
  display: grid;
  place-items: center;
  border: 1px solid transparent;
  background: color-mix(in srgb, #2563eb 10%, #f1f5f9);
  color: #1d4ed8;
  font-size: 1rem;
  flex-shrink: 0;
}

.subevents-item__thumb img {
  width: 100%;
  height: 100%;
  object-fit: cover;
  display: block;
}

.subevents-item__body {
  min-width: 0;
  display: grid;
  gap: 0.12rem;
}

.subevents-item__body strong {
  font-size: 0.86rem;
  line-height: 1.25;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.subevents-item__body small {
  font-size: 0.72rem;
  color: var(--pj-text-muted, #64748b);
}

.subevents-item__badge {
  padding: 0.12rem 0.45rem;
  border-radius: 999px;
  font-size: 0.68rem;
  font-weight: 700;
  white-space: nowrap;
}

.subevents-item__badge.is-faltante {
  background: color-mix(in srgb, #dc2626 12%, transparent);
  color: #b91c1c;
}

.subevents-item__badge.is-cargada {
  background: color-mix(in srgb, #16a34a 14%, transparent);
  color: #15803d;
}

.subevents-item__badge.is-mixto {
  background: color-mix(in srgb, #ca8a04 16%, transparent);
  color: #a16207;
}

.subevents-item__badge.is-no_aplica {
  background: color-mix(in srgb, #64748b 12%, transparent);
  color: #475569;
}

.subevents-item__go {
  color: var(--pj-text-muted, #64748b);
  font-size: 0.85rem;
}

.result-score {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 0.75rem;
  padding: 0.75rem 0.85rem;
  border-radius: 12px;
  background: color-mix(in srgb, #2563eb 8%, transparent);
  border: 1px solid color-mix(in srgb, #2563eb 20%, transparent);
  margin-bottom: 0.75rem;
  font-size: 0.88rem;
}

.result-score strong {
  font-size: 1rem;
}

.result-score small {
  margin-left: 0.3rem;
  font-weight: 600;
  opacity: 0.8;
}

.result-extras {
  list-style: none;
  margin: 0 0 0.85rem;
  padding: 0;
  display: grid;
  gap: 0.45rem;
}

.result-extras li {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 0.75rem;
  padding: 0.65rem 0.85rem;
  border-radius: 12px;
  border: 1px solid color-mix(in srgb, var(--pj-border) 75%, transparent);
  font-size: 0.88rem;
}

.result-extras li > div {
  display: grid;
  gap: 0.15rem;
}

.result-extras small {
  font-size: 0.75rem;
}

.result-aportes {
  list-style: none;
  margin: 0 0 0.85rem;
  padding: 0.7rem 0.85rem;
  border-radius: 12px;
  background: color-mix(in srgb, var(--pj-navy, #1e3a5f) 6%, white);
  border: 1px solid color-mix(in srgb, var(--pj-navy, #1e3a5f) 12%, transparent);
}

.result-aportes__head {
  margin-bottom: 0.35rem;
  font-size: 0.8rem;
  color: #334155;
}

.result-aportes li {
  display: flex;
  justify-content: space-between;
  gap: 0.75rem;
  padding: 0.35rem 0;
  border-top: 1px solid color-mix(in srgb, var(--pj-navy, #1e3a5f) 8%, transparent);
  color: #475569;
  font-size: 0.88rem;
}

.result-aportes li:first-child,
.result-aportes__head + li {
  border-top: 0;
  padding-top: 0;
}

.result-obs h4 {
  margin: 0.85rem 0 0.35rem;
  font-size: 0.82rem;
}

.obs-hint {
  margin: 0 0 0.75rem;
  font-size: 0.82rem;
}

.obs-empty {
  margin: 0 0 1rem;
  font-size: 0.86rem;
}

.obs-thread {
  display: grid;
  gap: 0.65rem;
  margin-bottom: 1rem;
  max-height: 22rem;
  overflow: auto;
  padding: 0.25rem 0.15rem 0.35rem;
}

.obs-bubble {
  max-width: min(92%, 28rem);
  padding: 0.65rem 0.8rem;
  border-radius: 14px;
  border: 1px solid color-mix(in srgb, var(--pj-border) 55%, transparent);
  background: #f8fafc;
}

.obs-bubble.is-juez {
  justify-self: start;
  border-bottom-left-radius: 4px;
  background: color-mix(in srgb, #2563eb 7%, #fff);
  border-color: color-mix(in srgb, #2563eb 18%, transparent);
}

.obs-bubble.is-director {
  justify-self: end;
  border-bottom-right-radius: 4px;
  background: color-mix(in srgb, #0f766e 8%, #fff);
  border-color: color-mix(in srgb, #0f766e 20%, transparent);
}

.obs-bubble.is-mine {
  box-shadow: inset 0 0 0 1px color-mix(in srgb, #2563eb 12%, transparent);
}

.obs-bubble__head {
  display: flex;
  justify-content: space-between;
  gap: 0.75rem;
  align-items: baseline;
  margin-bottom: 0.3rem;
}

.obs-bubble__head strong {
  font-size: 0.75rem;
  letter-spacing: 0.02em;
  text-transform: uppercase;
  color: #334155;
}

.obs-bubble__head time {
  font-size: 0.68rem;
  color: var(--pj-text-muted, #64748b);
  white-space: nowrap;
}

.obs-bubble__text {
  margin: 0 !important;
  font-size: 0.88rem;
  line-height: 1.45;
  white-space: pre-wrap;
  color: color-mix(in srgb, var(--pj-text) 90%, transparent);
}

.obs-composer {
  display: grid;
  gap: 0.45rem;
  padding-top: 0.75rem;
  border-top: 1px solid color-mix(in srgb, var(--pj-border) 70%, transparent);
}

.obs-composer label {
  font-size: 0.8rem;
  font-weight: 650;
  color: #334155;
}

.obs-composer > .p-button,
.obs-composer__footer .p-button {
  justify-self: start;
}

.obs-composer__footer {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 0.75rem;
}

.obs-composer-locked {
  margin: 0.5rem 0 0;
  font-size: 0.84rem;
}

.obs-attachments {
  display: grid;
  gap: 0.55rem;
  padding-top: 0.75rem;
  border-top: 1px solid color-mix(in srgb, var(--pj-border) 70%, transparent);
}

.result-director-obs {
  margin-top: 1rem;
  padding-top: 0.85rem;
  border-top: 1px solid color-mix(in srgb, var(--pj-navy, #1e3a5f) 12%, transparent);
  display: flex;
  flex-direction: column;
  gap: 0.55rem;
}

.result-director-obs h4 {
  margin: 0;
  font-size: 0.88rem;
  color: #071e48;
}

html.dark .result-director-obs h4 {
  color: var(--pj-text);
}

.result-director-obs__hint {
  margin: 0;
  font-size: 0.82rem;
}

.result-director-obs__save {
  align-self: flex-start;
}

.w-full {
  width: 100%;
}

.criteria-preview__head {
  border: 0 !important;
  padding: 0.15rem 0.15rem 0.25rem !important;
  background: transparent !important;
  font-size: 0.78rem;
  color: var(--pj-text-muted, #64748b);
}

.judge-activity__sticky {
  position: sticky;
  top: 0;
  z-index: 3;
  display: grid;
  gap: 0.55rem;
  padding-bottom: 0.15rem;
  background: var(--pj-bg-elevated, #fff);
}

.judge-activity--compact {
  gap: 0.55rem;
}

.judge-activity--compact .judge-activity__tabs {
  position: sticky;
  top: 0;
  z-index: 5;
  flex-wrap: nowrap;
  justify-content: center;
  gap: 0.2rem;
  margin: 0 0 0.35rem;
  padding: 0.2rem;
  background: #f8fafc;
  border-color: #e2e8f0;
  box-shadow: none;
  overflow: visible;
}

.judge-activity--compact .judge-activity__sticky {
  top: 2.7rem;
}

.judge-activity--compact .judge-activity__body {
  margin: 0 0 0.2rem;
  padding: 0;
}

.judge-activity--compact .judge-activity__tabs + .judge-activity__body .meta-list {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr));
  gap: 0.28rem 0.85rem;
}

.judge-activity--compact .judge-activity__body h4 {
  margin: 0 0 0.2rem;
}

.judge-activity--compact .judge-activity__tabs > button,
.judge-activity--compact .judge-activity__more > button {
  padding: 0.42rem 0.7rem;
  font-size: 0.8rem;
  color: #5b6b82;
}

.judge-activity--compact .judge-activity__tabs > button.is-active,
.judge-activity--compact .judge-activity__more > button.is-active {
  background: #1e3a8a;
  color: #fff;
  box-shadow: none;
}

.judge-activity__more {
  position: relative;
}

.judge-activity__more-menu {
  position: absolute;
  top: calc(100% + 0.3rem);
  right: 0;
  z-index: 4;
  min-width: 11rem;
  padding: 0.3rem;
  display: grid;
  gap: 0.15rem;
  border-radius: 12px;
  background: #fff;
  border: 1px solid #d5deeb;
  box-shadow: 0 10px 28px rgb(15 23 42 / 0.12);
}

.judge-activity__more-menu > button {
  display: flex;
  align-items: center;
  gap: 0.4rem;
  width: 100%;
  margin: 0;
  padding: 0.45rem 0.6rem;
  border: 0;
  border-radius: 8px;
  background: transparent;
  color: #071e48;
  font: inherit;
  font-size: 0.82rem;
  font-weight: 650;
  text-align: left;
  cursor: pointer;
}

.judge-activity__more-menu > button.is-active,
.judge-activity__more-menu > button:hover {
  background: #eef2ff;
}

@media (max-width: 900px) {
  .judge-activity--compact .judge-activity__tabs > button,
  .judge-activity--compact .judge-activity__more > button {
    flex: 1 1 auto;
    padding: 0.38rem 0.4rem;
    font-size: 0.7rem;
    white-space: nowrap;
    gap: 0.22rem;
  }

  .judge-activity--compact .judge-activity__tabs > button i,
  .judge-activity--compact .judge-activity__more > button i {
    font-size: 0.72rem;
  }
}
</style>
