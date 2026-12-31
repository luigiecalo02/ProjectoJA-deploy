<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import EventJudgeActivityCard from '@/components/events/EventJudgeActivityCard.vue'
import DeadlineCountdownBox from '@/components/events/DeadlineCountdownBox.vue'
import { directorCanSee } from '@/modules/events/directorInfoVisibility'
import { iconBoxStyle, resolveEventIconColor } from '@/utils/iconVisual'
import { fastImageUrl } from '@/modules/settings/assetUrl'
import type { ClubEvent, JudgeSubevento, JudgeTreeNode } from '@/modules/events/types'

const props = defineProps<{
  event: ClubEvent
}>()

const { t } = useI18n()
const nowTick = ref(Date.now())
let timer: ReturnType<typeof setInterval> | null = null

onMounted(() => {
  timer = setInterval(() => {
    nowTick.value = Date.now()
  }, 1000)
})

onBeforeUnmount(() => {
  if (timer) clearInterval(timer)
})

function nodeIcon(event: ClubEvent): string {
  const icon =
    event.icono?.trim() ||
    event.categoria_subevento?.icono?.trim() ||
    event.tipo_evento?.icono?.trim() ||
    'pi pi-flag'
  return icon.startsWith('pi ') ? icon : `pi ${icon}`
}

const actividad = computed<JudgeSubevento>(() => {
  const event = props.event
  return {
    id: event.id,
    name: event.name,
    descripcion: event.descripcion,
    reglas: event.reglas,
    estado: event.estado,
    image_url: event.image_url,
    icono: event.icono || event.categoria_subevento?.icono || event.tipo_evento?.icono || 'pi pi-flag',
    color: event.color || event.categoria_subevento?.color || event.tipo_evento?.color || null,
    starts_at: event.starts_at,
    ends_at: event.ends_at,
    puntaje_maximo: event.puntaje_maximo,
    requiere_evidencia: event.requiere_evidencia,
    permite_varias_evidencias: event.permite_varias_evidencias,
    max_evidencias: event.max_evidencias,
    tipos_evidencia: event.tipos_evidencia,
    es_calificable: event.es_calificable,
    puntaje_desde_hijos: event.puntaje_desde_hijos,
    puntaje_por_participar: event.puntaje_por_participar,
    criterios_compartidos: event.criterios_compartidos !== false,
    tiempo_estimado_minutos: event.tiempo_estimado_minutos,
    requiere_puesto_entrega: event.requiere_puesto_entrega,
    requiere_tiempo_entrega: event.requiere_tiempo_entrega,
    criterio_tiempo: event.criterio_tiempo,
    modo_captura_tiempo: event.modo_captura_tiempo,
    resultado_esperado: event.resultado_esperado,
    resultado_esperado_etiqueta: event.resultado_esperado_etiqueta,
    mostrar_resultados_participantes: event.mostrar_resultados_participantes !== false,
    visibilidad_director: event.visibilidad_director,
    participantes_min: event.participantes_min,
    participantes_max: event.participantes_max,
    permite_inscribir_no_participantes: event.permite_inscribir_no_participantes,
    fecha_limite_inscripcion: event.fecha_limite_inscripcion,
    participantes_genero: event.participantes_genero,
    participantes_min_m: event.participantes_min_m,
    participantes_max_m: event.participantes_max_m,
    participantes_min_f: event.participantes_min_f,
    participantes_max_f: event.participantes_max_f,
    es_conjunto: event.es_conjunto,
    nivel_conjunto: event.nivel_conjunto,
    rol_conjunto: event.rol_conjunto,
    maneja_fecha_fin: event.maneja_fecha_fin,
    permite_editar_despues_fin: event.permite_editar_despues_fin,
    maneja_penalizaciones: event.maneja_penalizaciones,
    puntos_penalizacion: event.puntos_penalizacion,
    reglas_penalizacion: event.reglas_penalizacion,
    premia_puestos: event.premia_puestos,
    puntos_puesto_1: event.puntos_puesto_1,
    puntos_puesto_2: event.puntos_puesto_2,
    puntos_puesto_3: event.puntos_puesto_3,
    requiere_pago: event.requiere_pago,
    precio: event.precio,
    tipo_evento: event.tipo_evento,
    categoria_subevento: event.categoria_subevento,
    jueces: event.jueces_heredados ? event.jueces_efectivos : event.jueces,
    jueces_heredados: event.jueces_heredados,
    supervisores: event.supervisores_heredados ? event.supervisores_efectivos : event.supervisores,
    supervisores_heredados: event.supervisores_heredados,
    criterios: event.criterios ?? [],
    archivos: event.archivos,
    hijos: (event.hijos ?? []).map((child) => ({
      id: child.id,
      name: child.name,
      image_url: child.image_url,
      puntaje_maximo: child.puntaje_maximo,
      requiere_evidencia: child.requiere_evidencia,
      es_calificable: child.es_calificable,
      puntaje_desde_hijos: child.puntaje_desde_hijos,
    })),
  }
})

const childNodes = computed<JudgeTreeNode[]>(() =>
  (props.event.hijos ?? []).map((child) => ({
    id: child.id,
    name: child.name,
    image_url: child.image_url,
    puntaje_maximo: child.puntaje_maximo,
    es_calificable: child.es_calificable,
    requiere_evidencia: child.requiere_evidencia,
    icono: child.icono,
    color: child.color,
    icono_tamano: child.icono_tamano,
    categoria: child.categoria_subevento?.nombre,
    tipo: child.tipo_evento?.nombre,
    visibilidad_director: child.visibilidad_director,
    estado: child.estado,
  })),
)

const showDeadline = computed(
  () =>
    Boolean(props.event.maneja_fecha_fin && props.event.ends_at) &&
    directorCanSee(props.event.visibilidad_director, 'fecha_fin'),
)
const showEnrollment = computed(() => Boolean(props.event.fecha_limite_inscripcion))
</script>

<template>
  <section class="director-preview">
    <p class="director-preview__hint">
      <i class="pi pi-mobile" />
      {{ t('events.wizard.subDirectorPreviewLead') }}
    </p>
    <div class="director-preview__phone">
      <header class="detail-head" :class="{ 'has-image': Boolean(event.image_url) }">
        <div class="detail-head__main">
          <div
            class="detail-avatar"
            :style="event.image_url ? undefined : iconBoxStyle(resolveEventIconColor(event))"
          >
            <img
              v-if="fastImageUrl(event.image_url)"
              class="pj-fast-img"
              :src="fastImageUrl(event.image_url) || ''"
              :alt="event.name"
              decoding="async"
            />
            <i v-else :class="nodeIcon(event)" />
          </div>
          <div class="detail-head__copy">
            <h2>{{ event.name }}</h2>
          </div>
        </div>
        <div class="detail-head__stats">
          <DeadlineCountdownBox
            v-if="showDeadline"
            :end-iso="event.ends_at"
            :label="t('events.evidenceDeadlineLabel')"
            :closed-label="t('events.evidenceDeadlineClosed')"
            variant="evidence"
            :now="nowTick"
          />
          <DeadlineCountdownBox
            v-if="showEnrollment"
            :end-iso="event.fecha_limite_inscripcion"
            :label="t('events.enrollmentDeadlineLabel')"
            :closed-label="t('events.enrollmentDeadlineClosed')"
            variant="enroll"
            :now="nowTick"
          />
          <div class="score-box">
            <i class="pi pi-star score-box__icon" />
            <strong>
              —
              /
              {{ event.puntaje_maximo ?? '—' }}
            </strong>
            <span>{{ t('events.maxScoreLabel') }}</span>
            <small v-if="event.puntaje_desde_hijos" class="score-box__from-children">
              {{ t('events.wizard.subScoreFromChildrenBadge') }}
            </small>
          </div>
        </div>
      </header>
      <EventJudgeActivityCard
        :actividad="actividad"
        hide-media
        hide-head
        :hidden-tabs="['descripcion', 'categoria']"
        default-tab="info"
        :show-calificacion="false"
        :show-resultado="false"
        :show-observaciones="false"
        :show-participantes="false"
        observaciones-mode="director"
        :subeventos="childNodes"
        :has-club-selected="true"
        :tip-text="t('events.participateActivityTip')"
      />
    </div>
  </section>
</template>

<style scoped>
.director-preview {
  display: flex;
  flex-direction: column;
  gap: 0.55rem;
  min-width: 0;
}

.director-preview__hint {
  margin: 0;
  display: flex;
  align-items: center;
  gap: 0.4rem;
  font-size: 0.78rem;
  color: #5b6b82;
}

.director-preview__phone {
  border: 1px solid color-mix(in srgb, var(--pj-border) 70%, transparent);
  border-radius: 18px;
  background: #fff;
  padding: 0.85rem 0.8rem 1rem;
  color: #071e48;
  box-shadow: 0 10px 28px color-mix(in srgb, #0f172a 6%, transparent);
}

.detail-head {
  display: grid;
  grid-template-columns: 6.15rem minmax(0, 1fr);
  grid-template-areas:
    'cover copy'
    'cover stats';
  align-items: stretch;
  column-gap: 0.75rem;
  row-gap: 0.55rem;
  padding-bottom: 0.85rem;
  margin-bottom: 0.35rem;
  border-bottom: 1px solid color-mix(in srgb, var(--pj-border) 65%, transparent);
}

.detail-head:not(.has-image) {
  grid-template-columns: 3.1rem minmax(0, 1fr);
}

.detail-head__main {
  display: contents;
}

.detail-avatar {
  grid-area: cover;
  width: 100%;
  min-height: 6.15rem;
  border-radius: 16px;
  display: grid;
  place-items: center;
  overflow: hidden;
  background: color-mix(in srgb, #2563eb 14%, transparent);
  color: #1d4ed8;
  font-size: 1.25rem;
}

.detail-head:not(.has-image) .detail-avatar {
  min-height: 3.1rem;
  border-radius: 14px;
}

.detail-avatar img {
  width: 100%;
  height: 100%;
  object-fit: cover;
  display: block;
}

.detail-head__copy {
  grid-area: copy;
  align-self: center;
  min-width: 0;
}

.detail-head h2 {
  margin: 0;
  font-family: var(--pj-font-sans);
  font-size: 1.02rem;
  font-weight: 700;
  line-height: 1.2;
  text-transform: uppercase;
  color: #071e48;
}

.detail-head__stats {
  grid-area: stats;
  display: flex;
  gap: 0.45rem;
  min-width: 0;
  align-items: stretch;
}

.score-box {
  display: grid;
  flex: 0.85 1 7rem;
  min-width: 7rem;
  grid-template-columns: auto 1fr;
  column-gap: 0.45rem;
  align-content: center;
  min-height: 4.4rem;
  padding: 0.7rem 0.75rem;
  border-radius: 14px;
  text-align: left;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
}

.score-box__icon {
  grid-row: 1 / span 2;
  align-self: center;
  color: #1d4ed8;
  font-size: 0.95rem;
}

.score-box strong,
.score-box span {
  grid-column: 2;
}

.score-box strong {
  display: block;
  font-size: 0.92rem;
  color: #071e48;
  line-height: 1.2;
}

.score-box span {
  font-size: 0.62rem;
  color: #5b6b82;
}

.score-box__from-children {
  grid-column: 2;
  font-size: 0.58rem;
  font-weight: 600;
  color: #5b6b82;
}

.director-preview__phone :deep(.deadline-box) {
  flex: 1.15 1 0;
  min-width: 0;
  min-height: 4.4rem;
  padding: 0.7rem 0.75rem;
  border-radius: 14px;
  display: flex;
  flex-direction: column;
  justify-content: center;
}

.director-preview__phone :deep(.judge-activity__tabs) {
  justify-content: safe center;
  flex-wrap: nowrap;
  overflow-x: auto;
  gap: 0.1rem;
  margin: 0 0 0.75rem;
  padding: 0.28rem;
  border-radius: 14px;
}

.director-preview__phone :deep(.judge-activity__tabs > button) {
  flex: 1 1 auto;
  justify-content: center;
  min-width: max-content;
  padding: 0.48rem 0.32rem;
  font-size: 0.78rem;
  text-align: center;
  white-space: nowrap;
}

.director-preview__phone :deep(.meta-list) {
  gap: 0;
}

.director-preview__phone :deep(.meta-list li) {
  padding: 0.55rem 0;
  border-bottom: 1px solid color-mix(in srgb, var(--pj-border) 70%, transparent);
  color: #071e48;
}

.director-preview__phone :deep(.judge-activity__body h4),
.director-preview__phone :deep(.judge-activity__body p),
.director-preview__phone :deep(.meta-list span),
.director-preview__phone :deep(.meta-list strong) {
  color: #071e48;
}
</style>
