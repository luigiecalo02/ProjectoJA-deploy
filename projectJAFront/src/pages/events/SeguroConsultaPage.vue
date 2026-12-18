<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useToast } from 'primevue/usetoast'
import Button from 'primevue/button'
import Column from 'primevue/column'
import DataTable from 'primevue/datatable'
import Message from 'primevue/message'
import Paginator from 'primevue/paginator'
import Tag from 'primevue/tag'
import AppSearchField from '@/components/AppSearchField.vue'
import PageLoader from '@/components/PageLoader.vue'
import { eventsService } from '@/services/eventsService'
import { getApiErrorMessage } from '@/services/api'
import type { SeguroConsultaResultado } from '@/modules/events/types'
import type { PaginationMeta } from '@/types/api'

const { t } = useI18n()
const toast = useToast()

const VIEW_STORAGE_KEY = 'pj.segurosConsulta.view'
const CARDS_PAGE_SIZE = 9
const LIST_PAGE_SIZE = 20

function readViewMode(): 'cards' | 'list' {
  try {
    return localStorage.getItem(VIEW_STORAGE_KEY) === 'list' ? 'list' : 'cards'
  } catch {
    return 'cards'
  }
}

const query = ref('')
const loading = ref(false)
const searched = ref(false)
const results = ref<SeguroConsultaResultado[]>([])
const pagination = ref<PaginationMeta | null>(null)
const viewMode = ref<'cards' | 'list'>(readViewMode())
const perPage = computed(() => (viewMode.value === 'list' ? LIST_PAGE_SIZE : CARDS_PAGE_SIZE))
let debounceTimer: ReturnType<typeof setTimeout> | null = null
let requestSequence = 0

const rangeLabel = computed(() => {
  if (!pagination.value?.total) return ''
  const from = (pagination.value.current_page - 1) * pagination.value.per_page + 1
  const to = Math.min(
    pagination.value.current_page * pagination.value.per_page,
    pagination.value.total,
  )
  return t('segurosConsulta.resultsRange', { from, to, total: pagination.value.total })
})

const emptyMessage = computed(() =>
  viewMode.value === 'list' && !query.value.trim()
    ? t('segurosConsulta.emptyInsured')
    : t('segurosConsulta.empty'),
)

function formatDate(value?: string | null): string {
  if (!value) return '—'
  const [year, month, day] = value.slice(0, 10).split('-').map(Number)
  return new Date(year, month - 1, day).toLocaleDateString('es-CO')
}

function identityOf(item: SeguroConsultaResultado): string {
  return [item.tipo_identificacion, item.identificacion].filter(Boolean).join(' ') || '—'
}

function remainingLabel(item: SeguroConsultaResultado): string {
  if (!item.vigente) return '—'
  return String(item.dias_restantes)
}

function canQuery(term: string): boolean {
  if (viewMode.value === 'list') return term.length === 0 || term.length >= 2
  return term.length >= 2
}

function resetResults(): void {
  results.value = []
  pagination.value = null
  searched.value = false
}

async function search(page = 1, showWarning = false): Promise<void> {
  const term = query.value.trim()
  if (!canQuery(term)) {
    resetResults()
    if (showWarning && viewMode.value === 'cards') {
      toast.add({
        severity: 'warn',
        summary: t('common.warning'),
        detail: t('segurosConsulta.minimumSearch'),
        life: 2500,
      })
    }
    return
  }

  const sequence = ++requestSequence
  loading.value = true
  try {
    const response = await eventsService.consultarSeguros(term, page, perPage.value, {
      soloConSeguro: viewMode.value === 'list',
    })
    if (sequence !== requestSequence) return
    results.value = response.items
    pagination.value = response.pagination
    searched.value = true
  } catch (error) {
    if (sequence !== requestSequence) return
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 3500,
    })
  } finally {
    if (sequence === requestSequence) loading.value = false
  }
}

function scheduleSearch(): void {
  if (debounceTimer) clearTimeout(debounceTimer)
  const term = query.value.trim()
  if (viewMode.value === 'cards' && term.length < 2) {
    requestSequence += 1
    loading.value = false
    resetResults()
    return
  }
  if (viewMode.value === 'list' && term.length === 1) {
    return
  }
  debounceTimer = setTimeout(() => void search(1), 350)
}

function onPage(event: { page: number }): void {
  void search(event.page + 1)
}

watch(query, scheduleSearch)
watch(viewMode, (mode) => {
  try {
    localStorage.setItem(VIEW_STORAGE_KEY, mode)
  } catch {
    /* ignore */
  }
  void search(1)
})

onMounted(() => {
  if (viewMode.value === 'list') void search(1)
})

onBeforeUnmount(() => {
  if (debounceTimer) clearTimeout(debounceTimer)
})
</script>

<template>
  <section class="pj-page insurance-page">
    <header class="pj-page__header">
      <div>
        <h1 class="pj-page__title">{{ t('segurosConsulta.title') }}</h1>
        <p class="pj-page__subtitle">{{ t('segurosConsulta.subtitle') }}</p>
      </div>
    </header>

    <div class="search-panel pj-panel">
      <div class="search-panel__icon"><i class="pi pi-shield" /></div>
      <div class="search-panel__content">
        <label for="insurance-search">{{ t('segurosConsulta.searchLabel') }}</label>
        <div class="search-panel__controls">
          <AppSearchField
            v-model="query"
            input-id="insurance-search"
            :placeholder="t('segurosConsulta.searchPlaceholder')"
            :aria-label="t('segurosConsulta.searchAction')"
            @search="search(1, true)"
          />
          <div class="insurance-views" role="group" :aria-label="t('segurosConsulta.viewMode')">
            <Button
              type="button"
              size="small"
              icon="pi pi-th-large"
              :outlined="viewMode !== 'cards'"
              :label="t('segurosConsulta.viewCards')"
              @click="viewMode = 'cards'"
            />
            <Button
              type="button"
              size="small"
              icon="pi pi-list"
              :outlined="viewMode !== 'list'"
              :label="t('segurosConsulta.viewList')"
              @click="viewMode = 'list'"
            />
          </div>
        </div>
        <small class="search-panel__hint">
          <i class="pi pi-info-circle" />
          {{ viewMode === 'list' ? t('segurosConsulta.listHint') : t('segurosConsulta.liveSearchHint') }}
        </small>
      </div>
    </div>

    <PageLoader v-if="loading && !results.length" :label="t('common.loading')" />

    <Message v-else-if="searched && !results.length" severity="info" :closable="false">
      {{ emptyMessage }}
    </Message>

    <div v-if="results.length && viewMode === 'cards'" class="insurance-grid">
      <article
        v-for="item in results"
        :key="item.persona_id"
        class="insurance-card pj-panel"
        :class="{ 'is-active': item.vigente, 'is-inactive': !item.vigente }"
      >
        <div class="insurance-card__header">
          <div class="person-avatar"><i class="pi pi-user" /></div>
          <div class="person-info">
            <h2>{{ item.nombre }}</h2>
            <span>{{ identityOf(item) }}</span>
          </div>
          <Tag
            :value="item.vigente ? t('segurosConsulta.valid') : t('segurosConsulta.notValid')"
            :severity="item.vigente ? 'success' : 'danger'"
          />
        </div>

        <div v-if="item.vigente" class="days-box">
          <strong>{{ item.dias_restantes }}</strong>
          <span>
            {{
              item.dias_restantes === 1
                ? t('segurosConsulta.dayRemaining')
                : t('segurosConsulta.daysRemaining')
            }}
          </span>
        </div>

        <dl v-if="item.seguro" class="insurance-detail">
          <div>
            <dt>{{ t('segurosConsulta.type') }}</dt>
            <dd>{{ item.seguro.tipo || '—' }}</dd>
          </div>
          <div>
            <dt>{{ t('segurosConsulta.startDate') }}</dt>
            <dd>{{ formatDate(item.seguro.fecha_inicio) }}</dd>
          </div>
          <div>
            <dt>{{ t('segurosConsulta.endDate') }}</dt>
            <dd>{{ formatDate(item.seguro.fecha_fin) }}</dd>
          </div>
          <div v-if="item.seguro.evento">
            <dt>{{ t('segurosConsulta.event') }}</dt>
            <dd>{{ item.seguro.evento }}</dd>
          </div>
        </dl>
        <p v-else class="no-insurance">{{ t('segurosConsulta.neverInsured') }}</p>
      </article>
    </div>

    <div v-if="viewMode === 'list' && (results.length || searched)" class="pj-panel insurance-table">
      <DataTable :value="results" data-key="persona_id" striped-rows>
        <template #empty>
          <p class="pj-muted">{{ emptyMessage }}</p>
        </template>
        <Column :header="t('segurosConsulta.person')" style="min-width: 14rem">
          <template #body="{ data }">
            <div class="table-person">
              <div class="person-avatar person-avatar--sm"><i class="pi pi-user" /></div>
              <strong>{{ data.nombre }}</strong>
            </div>
          </template>
        </Column>
        <Column :header="t('segurosConsulta.identification')" style="min-width: 10rem">
          <template #body="{ data }">{{ identityOf(data) }}</template>
        </Column>
        <Column :header="t('segurosConsulta.valid')" style="min-width: 10rem">
          <template #body="{ data }">
            <Tag
              :value="data.vigente ? t('segurosConsulta.valid') : t('segurosConsulta.notValid')"
              :severity="data.vigente ? 'success' : 'danger'"
            />
          </template>
        </Column>
        <Column :header="t('segurosConsulta.remaining')" style="min-width: 8rem">
          <template #body="{ data }">{{ remainingLabel(data) }}</template>
        </Column>
        <Column :header="t('segurosConsulta.type')" style="min-width: 10rem">
          <template #body="{ data }">{{ data.seguro?.tipo || '—' }}</template>
        </Column>
        <Column :header="t('segurosConsulta.startDate')" style="min-width: 8rem">
          <template #body="{ data }">{{ formatDate(data.seguro?.fecha_inicio) }}</template>
        </Column>
        <Column :header="t('segurosConsulta.endDate')" style="min-width: 8rem">
          <template #body="{ data }">{{ formatDate(data.seguro?.fecha_fin) }}</template>
        </Column>
        <Column :header="t('segurosConsulta.event')" style="min-width: 12rem">
          <template #body="{ data }">{{ data.seguro?.evento || '—' }}</template>
        </Column>
      </DataTable>
    </div>

    <footer v-if="pagination && pagination.total > 0" class="results-footer">
      <span class="pj-muted">{{ rangeLabel }}</span>
      <Paginator
        :rows="pagination.per_page"
        :total-records="pagination.total"
        :first="(pagination.current_page - 1) * pagination.per_page"
        template="PrevPageLink PageLinks NextPageLink"
        @page="onPage"
      />
    </footer>
  </section>
</template>

<style scoped>
.insurance-page {
  max-width: min(100%, 92rem);
  margin: 0 auto;
}

.search-panel {
  display: flex;
  align-items: center;
  gap: 1rem;
  margin-bottom: 1rem;
  padding: 1.15rem;
}

.search-panel__icon,
.person-avatar {
  display: grid;
  place-items: center;
  flex: 0 0 auto;
  width: 3rem;
  height: 3rem;
  border-radius: 12px;
  color: var(--pj-primary);
  background: var(--pj-primary-soft);
  font-size: 1.25rem;
}

.person-avatar--sm {
  width: 2.1rem;
  height: 2.1rem;
  font-size: 0.9rem;
  border-radius: 9px;
}

.search-panel__content,
.search-input {
  width: 100%;
}

.search-panel__content label {
  display: block;
  margin-bottom: 0.45rem;
  font-family: var(--pj-font-sans);
  font-weight: 700;
  letter-spacing: 0;
  color: var(--pj-text);
}

.search-panel__controls {
  display: flex;
  gap: 0.65rem;
  align-items: center;
}

.insurance-views {
  display: flex;
  gap: 0.4rem;
  flex-shrink: 0;
}

.search-panel__hint {
  display: flex;
  align-items: center;
  gap: 0.35rem;
  margin-top: 0.45rem;
  color: var(--pj-text-muted);
}

.insurance-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(19rem, 1fr));
  gap: 1rem;
  margin-top: 1rem;
}

.insurance-table {
  margin-top: 1rem;
  padding: 0.5rem;
}

.table-person {
  display: flex;
  align-items: center;
  gap: 0.65rem;
}

.insurance-card {
  position: relative;
  overflow: hidden;
  padding: 1rem;
  border-left: 4px solid var(--p-red-500);
}

.insurance-card.is-active {
  border-left-color: var(--p-green-500);
}

.insurance-card__header {
  display: flex;
  align-items: center;
  gap: 0.75rem;
}

.person-info {
  min-width: 0;
  flex: 1;
}

.person-info h2 {
  margin: 0;
  font-size: 1rem;
}

.person-info span {
  color: var(--pj-text-muted);
  font-size: 0.82rem;
}

.days-box {
  display: flex;
  align-items: baseline;
  gap: 0.5rem;
  margin: 1rem 0;
  padding: 0.8rem;
  border-radius: 10px;
  color: var(--p-green-700);
  background: color-mix(in srgb, var(--p-green-500) 10%, transparent);
}

.days-box strong {
  font-size: 2rem;
  line-height: 1;
}

.insurance-detail {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0.75rem;
  margin: 1rem 0 0;
}

.insurance-detail div {
  min-width: 0;
}

.insurance-detail dt {
  color: var(--pj-text-muted);
  font-size: 0.72rem;
  text-transform: uppercase;
}

.insurance-detail dd {
  margin: 0.15rem 0 0;
  font-weight: 650;
}

.no-insurance {
  margin: 1rem 0 0;
  color: var(--pj-text-muted);
}

.results-footer {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 1rem;
  margin-top: 1rem;
  padding: 0.5rem 0;
}

@media (max-width: 640px) {
  .search-panel {
    align-items: flex-start;
  }

  .search-panel__controls {
    flex-direction: column;
    align-items: stretch;
  }

  .results-footer {
    flex-direction: column;
  }
}
</style>
