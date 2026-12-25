<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useToast } from 'primevue/usetoast'
import Button from 'primevue/button'
import Checkbox from 'primevue/checkbox'
import Dialog from 'primevue/dialog'
import Select from 'primevue/select'
import PageLoader from '@/components/PageLoader.vue'
import AppSearchField from '@/components/AppSearchField.vue'
import OrgListTree from '@/components/organizaciones/OrgListTree.vue'
import OrganizacionFormDrawer from '@/components/organizaciones/OrganizacionFormDrawer.vue'
import RelocateOrgDialog from '@/components/organizaciones/RelocateOrgDialog.vue'
import type { OrgDrawerMode } from '@/components/organizaciones/OrganizacionFormDrawer.vue'
import { organizacionesService } from '@/services/organizacionesService'
import { getApiErrorMessage } from '@/services/api'
import { usePermission } from '@/composables/usePermission'
import { usePageChrome } from '@/composables/usePageChrome'
import { useOrganizacionesRealtime } from '@/composables/useOrganizacionesRealtime'
import {
  esTipoOrganizacionDeCatalogo,
  ordenarTiposCatalogo,
  type Organizacion,
  type OrganizacionBulkDeletePreview,
  type OrganizacionDeletePreview,
  type OrganizacionTreeNode,
  type TipoOrganizacion,
} from '@/modules/organizaciones/types'

const { t } = useI18n()
const toast = useToast()
const { can } = usePermission()

const tree = ref<OrganizacionTreeNode[]>([])
const tipos = ref<TipoOrganizacion[]>([])
const loading = ref(false)
const deleteTarget = ref<OrganizacionTreeNode | null>(null)
const deleting = ref(false)
const deletePreview = ref<OrganizacionDeletePreview | null>(null)
const deletePreviewLoading = ref(false)
const relocateTarget = ref<OrganizacionTreeNode | null>(null)
const rejectTarget = ref<OrganizacionTreeNode | null>(null)
const reviewing = ref(false)
const selectedIds = ref<number[]>([])
const bulkDeleteVisible = ref(false)
const bulkPreview = ref<OrganizacionBulkDeletePreview | null>(null)
const bulkPreviewLoading = ref(false)
const bulkDeleting = ref(false)

const drawerVisible = ref(false)
const drawerMode = ref<OrgDrawerMode>('create')
const drawerOrgId = ref<number | null>(null)
const drawerParentId = ref<number | null>(null)
const drawerParentTipoId = ref<number | null>(null)
const drawerParentNombre = ref<string | null>(null)
const drawerLockParent = ref(false)

const deleteDialogVisible = computed({
  get: () => deleteTarget.value !== null,
  set: (v: boolean) => {
    if (!v) {
      deleteTarget.value = null
      deletePreview.value = null
    }
  },
})

const deletePreviewBlocked = computed(
  () => deletePreview.value !== null && !deletePreview.value.puede_eliminar,
)

const filters = reactive({
  search: '',
  tipo_organizacion_id: null as number | null,
  estado: null as boolean | null,
  estado_aprobacion: null as string | null,
})

const hasActiveFilters = computed(
  () =>
    !!filters.search.trim() ||
    filters.tipo_organizacion_id !== null ||
    filters.estado !== null ||
    filters.estado_aprobacion !== null,
)

const estadoFilterOptions = computed(() => [
  { label: t('common.all'), value: null },
  { label: t('common.active'), value: true },
  { label: t('common.inactive'), value: false },
])

const aprobacionFilterOptions = computed(() => [
  { label: t('organizaciones.aprobacion.all'), value: null },
  { label: t('organizaciones.aprobacion.pendiente'), value: 'pendiente' },
  { label: t('organizaciones.aprobacion.aprobada'), value: 'aprobada' },
  { label: t('organizaciones.aprobacion.rechazada'), value: 'rechazada' },
])

const tipoFilterOptions = computed(() => [
  { label: t('organizaciones.allTypes'), value: null },
  ...tipos.value.map((tipo) => ({ label: tipo.nombre, value: tipo.id })),
])

function canAddChild(node: OrganizacionTreeNode): boolean {
  return tipos.value.some((tipo) => tipo.tipo_organizacion_padre_id === node.tipo_organizacion_id)
}

function collectIds(nodes: OrganizacionTreeNode[]): number[] {
  const ids: number[] = []
  for (const node of nodes) {
    ids.push(node.id)
    ids.push(...collectIds(node.children ?? []))
  }
  return ids
}

const visibleIds = computed(() => collectIds(tree.value))
const allVisibleSelected = computed(
  () => visibleIds.value.length > 0 && visibleIds.value.every((id) => selectedIds.value.includes(id)),
)

function toggleSelect(id: number): void {
  selectedIds.value = selectedIds.value.includes(id)
    ? selectedIds.value.filter((item) => item !== id)
    : [...selectedIds.value, id]
}

function toggleSelectAll(): void {
  selectedIds.value = allVisibleSelected.value ? [] : [...visibleIds.value]
}

function findNode(
  nodes: OrganizacionTreeNode[],
  id: number,
): OrganizacionTreeNode | null {
  for (const node of nodes) {
    if (node.id === id) return node
    const found = findNode(node.children ?? [], id)
    if (found) return found
  }
  return null
}

function toTreeNode(org: Organizacion, children: OrganizacionTreeNode[] = []): OrganizacionTreeNode {
  return {
    id: org.id,
    nombre: org.nombre,
    codigo: org.codigo,
    tipo_organizacion_id: org.tipo_organizacion_id,
    tipo_nombre:
      org.tipo?.nombre ??
      tipos.value.find((tipo) => tipo.id === org.tipo_organizacion_id)?.nombre ??
      null,
    organizacion_padre_id: org.organizacion_padre_id,
    estado: org.estado,
    estado_aprobacion: org.estado_aprobacion ?? 'aprobada',
    pais_nombre: org.pais?.nombre ?? null,
    departamento_nombre: org.departamento?.nombre ?? null,
    ciudad_nombre: org.ciudad?.nombre ?? null,
    children,
  }
}

function patchNodeInTree(org: Organizacion): boolean {
  const node = findNode(tree.value, org.id)
  if (!node) return false
  node.nombre = org.nombre
  node.codigo = org.codigo
  node.estado = org.estado
  node.estado_aprobacion = org.estado_aprobacion ?? 'aprobada'
  node.tipo_organizacion_id = org.tipo_organizacion_id
  node.organizacion_padre_id = org.organizacion_padre_id
  node.pais_nombre = org.pais?.nombre ?? node.pais_nombre ?? null
  node.departamento_nombre = org.departamento?.nombre ?? node.departamento_nombre ?? null
  node.ciudad_nombre = org.ciudad?.nombre ?? node.ciudad_nombre ?? null
  node.tipo_nombre =
    org.tipo?.nombre ??
    tipos.value.find((tipo) => tipo.id === org.tipo_organizacion_id)?.nombre ??
    node.tipo_nombre
  return true
}

function insertNodeInTree(org: Organizacion): boolean {
  if (findNode(tree.value, org.id)) {
    return patchNodeInTree(org)
  }
  const newNode = toTreeNode(org)
  const parentId = org.organizacion_padre_id
  if (parentId == null) {
    tree.value = [...tree.value, newNode]
    return true
  }
  const parent = findNode(tree.value, parentId)
  if (!parent) return false
  parent.children = [...(parent.children ?? []), newNode]
  return true
}

function upsertNodeInTree(org: Organizacion): boolean {
  const existing = findNode(tree.value, org.id)
  if (existing) {
    if (existing.organizacion_padre_id !== org.organizacion_padre_id) {
      removeNodeFromTree(org.id)
      return insertNodeInTree(org)
    }
    return patchNodeInTree(org)
  }
  return insertNodeInTree(org)
}

function matchesFilters(org: Organizacion): boolean {
  const q = filters.search.trim().toLowerCase()
  if (q) {
    const hay = `${org.nombre} ${org.codigo ?? ''} ${org.correo ?? ''}`.toLowerCase()
    if (!hay.includes(q)) return false
  }
  if (
    filters.tipo_organizacion_id != null &&
    org.tipo_organizacion_id !== filters.tipo_organizacion_id
  ) {
    return false
  }
  if (filters.estado != null && org.estado !== filters.estado) {
    return false
  }
  if (filters.estado_aprobacion != null && (org.estado_aprobacion ?? 'aprobada') !== filters.estado_aprobacion) {
    return false
  }
  return true
}

/**
 * Aplica un cambio remoto sin recargar el árbol completo (preserva drawer / trabajo en curso).
 */
async function applyRemoteOrganizacionChange(payload: {
  action: 'created' | 'updated' | 'deleted'
  organizacion_id: number
}): Promise<void> {
  if (payload.action === 'deleted') {
    removeNodeFromTree(payload.organizacion_id)
    if (
      drawerVisible.value &&
      drawerMode.value === 'edit' &&
      drawerOrgId.value === payload.organizacion_id
    ) {
      drawerVisible.value = false
      toast.add({
        severity: 'warn',
        summary: t('common.warning'),
        detail: t('organizaciones.realtimeDeleted'),
        life: 4000,
      })
    }
    return
  }

  try {
    const org = await organizacionesService.get(payload.organizacion_id)
    if (!matchesFilters(org)) {
      removeNodeFromTree(org.id)
      return
    }
    upsertNodeInTree(org)
  } catch {
    /* org fuera de alcance o eliminada entre tanto */
    if (payload.action === 'updated') {
      removeNodeFromTree(payload.organizacion_id)
    }
  }
}

function removeNodeFromTree(id: number): void {
  const strip = (nodes: OrganizacionTreeNode[]): OrganizacionTreeNode[] =>
    nodes
      .filter((node) => node.id !== id)
      .map((node) => ({
        ...node,
        children: strip(node.children ?? []),
      }))
  tree.value = strip(tree.value)
}

async function loadTipos(): Promise<void> {
  tipos.value = ordenarTiposCatalogo(
    (await organizacionesService.tipos()).filter(esTipoOrganizacionDeCatalogo),
  )
}

async function load(): Promise<void> {
  loading.value = true
  try {
    tree.value = await organizacionesService.tree(undefined, {
      search: filters.search || undefined,
      tipo_organizacion_id: filters.tipo_organizacion_id,
      estado: filters.estado,
      estado_aprobacion: filters.estado_aprobacion,
    })
    const visible = new Set(collectIds(tree.value))
    selectedIds.value = selectedIds.value.filter((id) => visible.has(id))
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

function onSaved(payload: { mode: OrgDrawerMode; organizacion: Organizacion }): void {
  const { mode, organizacion } = payload
  if (mode === 'edit') {
    upsertNodeInTree(organizacion)
    return
  }
  upsertNodeInTree(organizacion)
}

function openCreateRoot(): void {
  drawerMode.value = 'create'
  drawerOrgId.value = null
  drawerParentId.value = null
  drawerParentTipoId.value = null
  drawerParentNombre.value = null
  drawerLockParent.value = false
  drawerVisible.value = true
}

usePageChrome(() => ({
  title: t('organizaciones.title'),
  subtitle: t('organizaciones.subtitle'),
  actions: can('organizaciones.create')
    ? [
        {
          key: 'new',
          label: t('organizaciones.new'),
          icon: 'pi pi-plus',
          onClick: openCreateRoot,
        },
      ]
    : [],
}))

function openEdit(id: number): void {
  drawerMode.value = 'edit'
  drawerOrgId.value = id
  drawerParentId.value = null
  drawerParentTipoId.value = null
  drawerParentNombre.value = null
  drawerLockParent.value = false
  drawerVisible.value = true
}

function openAddChild(node: OrganizacionTreeNode): void {
  if (!canAddChild(node)) {
    toast.add({
      severity: 'warn',
      summary: t('common.warning'),
      detail: t('organizaciones.noChildType'),
      life: 3000,
    })
    return
  }
  drawerMode.value = 'create'
  drawerOrgId.value = null
  drawerParentId.value = node.id
  drawerParentTipoId.value = node.tipo_organizacion_id
  drawerParentNombre.value = node.nombre
  drawerLockParent.value = true
  drawerVisible.value = true
}

async function approveNode(node: OrganizacionTreeNode): Promise<void> {
  reviewing.value = true
  try {
    const org = await organizacionesService.aprobar(node.id)
    upsertNodeInTree(org)
    toast.add({ severity: 'success', summary: t('common.success'), detail: t('organizaciones.approveSuccess'), life: 2500 })
    if (filters.estado_aprobacion === 'pendiente') removeNodeFromTree(node.id)
  } catch (error) {
    toast.add({ severity: 'error', summary: t('common.error'), detail: getApiErrorMessage(error), life: 4000 })
  } finally {
    reviewing.value = false
  }
}

async function confirmReject(): Promise<void> {
  if (!rejectTarget.value) return
  reviewing.value = true
  try {
    const org = await organizacionesService.rechazar(rejectTarget.value.id)
    upsertNodeInTree(org)
    rejectTarget.value = null
    toast.add({ severity: 'success', summary: t('common.success'), detail: t('organizaciones.rejectSuccess'), life: 2500 })
    if (filters.estado_aprobacion === 'pendiente') removeNodeFromTree(org.id)
  } catch (error) {
    toast.add({ severity: 'error', summary: t('common.error'), detail: getApiErrorMessage(error), life: 4000 })
  } finally {
    reviewing.value = false
  }
}

function onRelocated(): void {
  toast.add({ severity: 'success', summary: t('common.success'), detail: t('organizaciones.relocateSuccess'), life: 2500 })
  void load()
}

async function loadDeletePreview(node: OrganizacionTreeNode): Promise<void> {
  deletePreview.value = null
  deletePreviewLoading.value = true
  try {
    deletePreview.value = await organizacionesService.deletePreview(node.id)
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
    deleteTarget.value = null
  } finally {
    deletePreviewLoading.value = false
  }
}

async function openBulkDelete(): Promise<void> {
  if (!selectedIds.value.length) return
  bulkDeleteVisible.value = true
  bulkPreview.value = null
  bulkPreviewLoading.value = true
  try {
    bulkPreview.value = await organizacionesService.deletePreviewMany(selectedIds.value)
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
    bulkDeleteVisible.value = false
  } finally {
    bulkPreviewLoading.value = false
  }
}

async function confirmBulkDelete(): Promise<void> {
  if (!bulkPreview.value?.eliminables.length || bulkPreviewLoading.value) return
  bulkDeleting.value = true
  try {
    const result = await organizacionesService.removeMany(selectedIds.value)
    const deleted = result.eliminadas.length
    const blocked = result.bloqueadas.length
    toast.add({
      severity: blocked ? 'warn' : 'success',
      summary: t('common.success'),
      detail: blocked
        ? t('organizaciones.bulkDeletePartial', { deleted, blocked })
        : t('organizaciones.bulkDeleteSuccess', { deleted }),
      life: 3500,
    })
    bulkDeleteVisible.value = false
    bulkPreview.value = null
    selectedIds.value = result.bloqueadas.map((item) => item.id)
    await load()
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
  } finally {
    bulkDeleting.value = false
  }
}

async function confirmDelete(): Promise<void> {
  if (!deleteTarget.value || deletePreviewBlocked.value || deletePreviewLoading.value) return
  const removedId = deleteTarget.value.id
  deleting.value = true
  try {
    await organizacionesService.remove(removedId)
    toast.add({
      severity: 'success',
      summary: t('common.success'),
      detail: t('organizaciones.deleteSuccess'),
      life: 2500,
    })
    deleteTarget.value = null
    deletePreview.value = null
    removeNodeFromTree(removedId)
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

let timer: ReturnType<typeof setTimeout> | undefined
watch(deleteTarget, (node) => {
  if (!node) {
    deletePreview.value = null
    return
  }
  void loadDeletePreview(node)
})

watch(
  () => [filters.search, filters.tipo_organizacion_id, filters.estado, filters.estado_aprobacion],
  () => {
    clearTimeout(timer)
    timer = setTimeout(() => {
      void load()
    }, 300)
  },
)

onMounted(async () => {
  try {
    await loadTipos()
  } catch {
    /* tipos opcionales */
  }
  await load()
})

/** Sync en tiempo real: solo el registro afectado, sin recargar toda la vista. */
let realtimeTimer: ReturnType<typeof setTimeout> | undefined
useOrganizacionesRealtime((payload) => {
  clearTimeout(realtimeTimer)
  realtimeTimer = setTimeout(() => {
    void applyRemoteOrganizacionChange(payload)
  }, 250)
})
</script>

<template>
  <section class="pj-page">
    <header class="pj-page__header">
      <div>
        <h1 class="pj-page__title">{{ t('organizaciones.title') }}</h1>
        <p class="pj-page__subtitle">{{ t('organizaciones.subtitle') }}</p>
      </div>
      <Button
        v-if="can('organizaciones.create')"
        icon="pi pi-plus"
        :label="t('organizaciones.new')"
        @click="openCreateRoot"
      />
    </header>

    <div class="pj-panel">
      <div class="pj-toolbar toolbar">
        <AppSearchField
          v-model="filters.search"
          :placeholder="t('organizaciones.searchPlaceholder')"
          class="search"
        />
        <Select
          v-model="filters.tipo_organizacion_id"
          :options="tipoFilterOptions"
          option-label="label"
          option-value="value"
          class="filter"
        />
        <Select
          v-model="filters.estado"
          :options="estadoFilterOptions"
          option-label="label"
          option-value="value"
          class="filter"
        />
        <Select
          v-model="filters.estado_aprobacion"
          :options="aprobacionFilterOptions"
          option-label="label"
          option-value="value"
          class="filter"
        />
        <label v-if="can('organizaciones.delete') && tree.length" class="bulk-select">
          <Checkbox :model-value="allVisibleSelected" binary @update:model-value="toggleSelectAll" />
          <span>{{ t('organizaciones.selectAll') }}</span>
        </label>
        <Button
          v-if="can('organizaciones.delete')"
          :label="t('organizaciones.bulkDelete', { count: selectedIds.length })"
          icon="pi pi-trash"
          severity="danger"
          outlined
          :disabled="!selectedIds.length"
          @click="openBulkDelete"
        />
      </div>

      <PageLoader v-if="loading && !tree.length" :label="t('common.loading')" />

      <template v-else>
        <p v-if="!tree.length" class="pj-muted empty">{{ t('organizaciones.empty') }}</p>
        <OrgListTree
          v-else
          :nodes="tree"
          :can-edit="can('organizaciones.update')"
          :can-delete="can('organizaciones.delete')"
          :can-create="can('organizaciones.create')"
          :expand-all="hasActiveFilters"
          :selected-ids="selectedIds"
          @edit="openEdit"
          @add="openAddChild"
          @remove="deleteTarget = $event"
          @toggle-select="toggleSelect"
          @approve="approveNode"
          @reject="rejectTarget = $event"
          @relocate="relocateTarget = $event"
        />
      </template>
    </div>

    <OrganizacionFormDrawer
      v-model:visible="drawerVisible"
      :mode="drawerMode"
      :org-id="drawerOrgId"
      :parent-id="drawerParentId"
      :parent-tipo-id="drawerParentTipoId"
      :parent-nombre="drawerParentNombre"
      :lock-parent-and-tipo="drawerLockParent"
      @saved="onSaved"
    />

    <RelocateOrgDialog
      :visible="relocateTarget !== null"
      :node="relocateTarget"
      @update:visible="(open) => { if (!open) relocateTarget = null }"
      @relocated="onRelocated"
    />

    <Dialog
      :visible="rejectTarget !== null"
      modal
      :header="t('organizaciones.reject')"
      :style="{ width: 'min(92vw, 26rem)' }"
      @update:visible="(open) => { if (!open) rejectTarget = null }"
    >
      <p>{{ t('organizaciones.rejectConfirm') }}</p>
      <strong v-if="rejectTarget">{{ rejectTarget.nombre }}</strong>
      <template #footer>
        <Button :label="t('common.cancel')" text @click="rejectTarget = null" />
        <Button :label="t('organizaciones.reject')" severity="danger" :loading="reviewing" @click="confirmReject" />
      </template>
    </Dialog>

    <Dialog
      v-model:visible="deleteDialogVisible"
      modal
      :header="t('common.confirm')"
      :style="{ width: 'min(92vw, 28rem)' }"
    >
      <p v-if="deletePreviewLoading">{{ t('organizaciones.deletePreviewLoading') }}</p>
      <template v-else>
        <p v-if="deletePreview?.tiene_hijas">{{ t('organizaciones.deleteBlockedHijas') }}</p>
        <p v-else-if="deletePreviewBlocked">{{ t('organizaciones.deleteBlockedClub') }}</p>
        <p v-else-if="deletePreview?.eliminara_club">
          {{ t('organizaciones.deleteConfirmClub', { club: deletePreview.club?.nombre }) }}
        </p>
        <p v-else>{{ t('organizaciones.deleteConfirm') }}</p>
        <strong v-if="deleteTarget">{{ deleteTarget.nombre }}</strong>
        <div v-if="deletePreviewBlocked && deletePreview" class="delete-blockers">
          <div v-if="deletePreview.integrantes.length">
            <p class="delete-blockers__title">{{ t('organizaciones.deleteBlockedIntegrantes') }}</p>
            <ul>
              <li v-for="item in deletePreview.integrantes" :key="`int-${item.id}`">{{ item.nombre }}</li>
            </ul>
          </div>
          <div v-if="deletePreview.usuarios.length">
            <p class="delete-blockers__title">{{ t('organizaciones.deleteBlockedUsuarios') }}</p>
            <ul>
              <li v-for="item in deletePreview.usuarios" :key="`usr-${item.id}`">{{ item.nombre }}</li>
            </ul>
          </div>
          <div v-if="deletePreview.personas.length">
            <p class="delete-blockers__title">{{ t('organizaciones.deleteBlockedPersonas') }}</p>
            <ul>
              <li v-for="item in deletePreview.personas" :key="`per-${item.id}`">{{ item.nombre }}</li>
            </ul>
          </div>
        </div>
      </template>
      <template #footer>
        <Button :label="t('common.cancel')" text @click="deleteTarget = null" />
        <Button
          v-if="!deletePreviewBlocked"
          :label="t('common.delete')"
          severity="danger"
          :loading="deleting || deletePreviewLoading"
          :disabled="deletePreviewLoading"
          @click="confirmDelete"
        />
      </template>
    </Dialog>

    <Dialog
      v-model:visible="bulkDeleteVisible"
      modal
      :header="t('organizaciones.bulkDeleteTitle')"
      :style="{ width: 'min(92vw, 34rem)' }"
    >
      <p v-if="bulkPreviewLoading">{{ t('organizaciones.deletePreviewLoading') }}</p>
      <template v-else-if="bulkPreview">
        <p v-if="bulkPreview.eliminables.length">
          {{ t('organizaciones.bulkDeleteReady', { count: bulkPreview.eliminables.length }) }}
        </p>
        <ul v-if="bulkPreview.eliminables.length" class="bulk-list">
          <li v-for="item in bulkPreview.eliminables" :key="`ok-${item.id}`">{{ item.nombre }}</li>
        </ul>
        <div v-if="bulkPreview.bloqueadas.length" class="delete-blockers">
          <p>{{ t('organizaciones.bulkDeleteBlocked') }}</p>
          <div v-for="item in bulkPreview.bloqueadas" :key="`block-${item.id}`" class="bulk-blocked">
            <strong>{{ item.nombre }}</strong>
            <p v-if="item.mensaje" class="bulk-blocked__msg">{{ item.mensaje }}</p>
            <div v-if="item.integrantes.length">
              <p class="delete-blockers__title">{{ t('organizaciones.deleteBlockedIntegrantes') }}</p>
              <ul>
                <li v-for="persona in item.integrantes" :key="`int-${item.id}-${persona.id}`">{{ persona.nombre }}</li>
              </ul>
            </div>
            <div v-if="item.usuarios.length">
              <p class="delete-blockers__title">{{ t('organizaciones.deleteBlockedUsuarios') }}</p>
              <ul>
                <li v-for="usuario in item.usuarios" :key="`usr-${item.id}-${usuario.id}`">{{ usuario.nombre }}</li>
              </ul>
            </div>
            <div v-if="item.personas.length">
              <p class="delete-blockers__title">{{ t('organizaciones.deleteBlockedPersonas') }}</p>
              <ul>
                <li v-for="persona in item.personas" :key="`per-${item.id}-${persona.id}`">{{ persona.nombre }}</li>
              </ul>
            </div>
            <div v-if="item.hijas.length">
              <p class="delete-blockers__title">{{ t('organizaciones.deleteBlockedHijasList') }}</p>
              <ul>
                <li v-for="hija in item.hijas" :key="`hija-${item.id}-${hija.id}`">{{ hija.nombre }}</li>
              </ul>
            </div>
          </div>
        </div>
        <p v-if="!bulkPreview.eliminables.length">{{ t('organizaciones.bulkDeleteNone') }}</p>
      </template>
      <template #footer>
        <Button :label="t('common.cancel')" text @click="bulkDeleteVisible = false" />
        <Button
          v-if="bulkPreview?.eliminables.length"
          :label="t('organizaciones.bulkDeleteConfirm', { count: bulkPreview.eliminables.length })"
          severity="danger"
          :loading="bulkDeleting || bulkPreviewLoading"
          :disabled="bulkPreviewLoading"
          @click="confirmBulkDelete"
        />
      </template>
    </Dialog>
  </section>
</template>

<style scoped>
.delete-blockers {
  margin-top: 0.75rem;
  color: #071e48;
}

.delete-blockers__title {
  margin: 0.55rem 0 0.2rem;
  font-weight: 600;
  color: #071e48;
}

.delete-blockers ul {
  margin: 0;
  padding-left: 1.1rem;
  color: #5b6b82;
}

.toolbar {
  display: flex;
  flex-wrap: wrap;
  gap: 0.55rem;
  margin-bottom: 0.75rem;
}

.search {
  min-width: 0;
  flex: 1 0 100%;
}

.filter {
  min-width: 10rem;
}

.bulk-select {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  color: #071e48;
  font-size: 0.85rem;
  font-weight: 600;
}

.bulk-list,
.bulk-blocked ul {
  margin: 0.35rem 0 0;
  padding-left: 1.1rem;
  color: #5b6b82;
}

.bulk-blocked {
  margin-top: 0.7rem;
  padding: 0.65rem 0.75rem;
  border-radius: 8px;
  background: #f4f7fb;
}

.bulk-blocked strong {
  color: #071e48;
}

.bulk-blocked__msg {
  margin: 0.25rem 0 0;
  color: #5b6b82;
  font-size: 0.85rem;
}

.empty {
  margin: 0.5rem 0 0;
}
</style>
