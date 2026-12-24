<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { previewFromEvidenceUrl } from '@/modules/events/evidencePreview'
import type { EventoArchivoMaterial } from '@/modules/events/types'

const props = withDefaults(
  defineProps<{
    files?: EventoArchivoMaterial[]
    hideTitle?: boolean
    accordion?: boolean
  }>(),
  { hideTitle: false, accordion: false },
)

const { t } = useI18n()
const openId = ref<number | null>(null)

const items = computed(() => props.files ?? [])

watch(
  () => items.value.map((item) => item.id).join(','),
  () => {
    if (openId.value != null && !items.value.some((item) => item.id === openId.value)) {
      openId.value = null
    }
  },
)

function preview(item: EventoArchivoMaterial) {
  return item.url
    ? previewFromEvidenceUrl(item.url, { preferredTipo: item.tipo, title: item.titulo })
    : null
}

function icon(item: EventoArchivoMaterial): string {
  if (item.tipo === 'youtube') return 'pi pi-youtube'
  if (item.tipo === 'pdf') return 'pi pi-file-pdf'
  if (item.tipo === 'video') return 'pi pi-video'
  if (item.tipo === 'imagen') return 'pi pi-image'
  return 'pi pi-file'
}

function fileName(item: EventoArchivoMaterial): string {
  return item.name || item.titulo || t('events.materials.untitled')
}

function canDownload(item: EventoArchivoMaterial): boolean {
  return Boolean(item.url) && item.tipo !== 'youtube'
}

function isEmbed(item: EventoArchivoMaterial): boolean {
  const kind = preview(item)?.kind
  return kind === 'youtube' || kind === 'vimeo'
}

function isOpen(item: EventoArchivoMaterial): boolean {
  return !props.accordion || openId.value === item.id
}

function toggle(item: EventoArchivoMaterial): void {
  if (!props.accordion) return
  openId.value = openId.value === item.id ? null : item.id
}
</script>

<template>
  <section v-if="items.length" class="materials-view" :class="{ 'is-accordion': accordion }">
    <h3 v-if="!hideTitle">{{ t('events.materials.title') }}</h3>
    <ul>
      <li v-for="item in items" :key="item.id" :class="{ 'is-open': isOpen(item) }">
        <button
          v-if="accordion"
          type="button"
          class="materials-view__toggle"
          :aria-expanded="isOpen(item)"
          @click="toggle(item)"
        >
          <i :class="icon(item)" />
          <strong>{{ item.titulo || item.name || t('events.materials.untitled') }}</strong>
          <i class="pi materials-view__chevron" :class="isOpen(item) ? 'pi-chevron-up' : 'pi-chevron-down'" />
        </button>
        <template v-else>
          <i :class="icon(item)" />
        </template>
        <div v-if="isOpen(item)" class="materials-view__body">
          <strong v-if="!accordion">{{ item.titulo || item.name || t('events.materials.untitled') }}</strong>
          <img
            v-if="item.tipo === 'imagen' && item.url"
            :src="item.url"
            :alt="fileName(item)"
          />
          <video
            v-else-if="item.tipo === 'video' && item.url"
            :src="item.url"
            controls
            preload="metadata"
          />
          <iframe
            v-else-if="isEmbed(item) && preview(item)?.embedSrc"
            :src="preview(item)!.embedSrc"
            :title="fileName(item)"
            allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture"
            allowfullscreen
          />
          <iframe
            v-else-if="item.tipo === 'pdf' && item.url"
            :src="item.url"
            :title="fileName(item)"
          />
          <div v-if="item.url" class="materials-view__actions">
            <a :href="item.url" target="_blank" rel="noopener">
              {{ item.tipo === 'youtube' || item.tipo === 'video' ? t('events.materials.watch') : t('events.materials.open') }}
            </a>
            <a
              v-if="canDownload(item)"
              :href="item.url"
              :download="fileName(item)"
              target="_blank"
              rel="noopener"
            >
              {{ t('events.materials.download') }}
            </a>
          </div>
        </div>
      </li>
    </ul>
  </section>
</template>

<style scoped>
.materials-view { display: grid; gap: 0.6rem; }
.materials-view h3 { margin: 0; font-size: 1rem; }
.materials-view ul { list-style: none; margin: 0; padding: 0; display: grid; gap: 0.55rem; }
.materials-view li {
  display: grid;
  grid-template-columns: auto 1fr;
  gap: 0.55rem;
  align-items: start;
  padding: 0.55rem 0.65rem;
  border: 1px solid var(--pj-border);
  border-radius: 10px;
  background: #fff;
}
.materials-view.is-accordion li {
  grid-template-columns: 1fr;
  padding: 0;
  overflow: hidden;
}
.materials-view__toggle {
  display: grid;
  grid-template-columns: auto 1fr auto;
  gap: 0.55rem;
  align-items: center;
  width: 100%;
  padding: 0.7rem 0.75rem;
  border: 0;
  background: #fff;
  color: #071e48;
  text-align: left;
  cursor: pointer;
}
.materials-view__toggle strong {
  overflow-wrap: anywhere;
  color: #071e48;
}
.materials-view__chevron {
  color: #5b6b82;
  font-size: 0.85rem;
}
.materials-view li > div,
.materials-view__body {
  display: grid;
  gap: 0.35rem;
  min-width: 0;
}
.materials-view.is-accordion .materials-view__body {
  padding: 0 0.75rem 0.75rem;
}
.materials-view strong {
  overflow-wrap: anywhere;
  color: #071e48;
}
.materials-view img,
.materials-view video,
.materials-view iframe {
  width: 100%;
  border: 0;
  border-radius: 8px;
  background: #0f172a;
}
.materials-view img,
.materials-view video,
.materials-view iframe {
  aspect-ratio: 16 / 9;
}
.materials-view iframe {
  min-height: 16rem;
  background: #f8fafc;
}
.materials-view__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.75rem;
}
.materials-view__actions a {
  color: #1d4ed8;
  font-size: 0.82rem;
  font-weight: 600;
}
</style>
