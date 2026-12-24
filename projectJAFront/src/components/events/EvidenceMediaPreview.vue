<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import Dialog from 'primevue/dialog'
import {
  evidencePreviewIframeSrc,
  evidencePreviewLayout,
  type EvidencePreview,
} from '@/modules/events/evidencePreview'

const props = withDefaults(
  defineProps<{
    preview: EvidencePreview | null
    live?: boolean
    showLabel?: boolean
  }>(),
  {
    live: false,
    showLabel: true,
  },
)

const { t } = useI18n()
const viewerVisible = ref(false)

const layout = computed(() =>
  props.preview ? evidencePreviewLayout(props.preview) : 'landscape',
)
const iframeSrc = computed(() =>
  props.preview ? evidencePreviewIframeSrc(props.preview) : '',
)
const dialogStyle = computed(() =>
  layout.value === 'portrait'
    ? { width: 'min(32rem, 94vw)' }
    : { width: 'min(52rem, 96vw)' },
)

function openViewer(): void {
  if (!props.preview) return
  viewerVisible.value = true
}
</script>

<template>
  <div v-if="preview" class="media-preview" :class="{ 'media-preview--live': live }">
    <p v-if="showLabel" class="media-preview__label">{{ t('events.evidencePreview') }}</p>
    <div
      v-if="preview.embedSrc"
      class="media-preview__embed"
      :class="`is-${layout}`"
    >
      <iframe
        :src="iframeSrc"
        :title="preview.title || t('events.evidencePreview')"
        allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; fullscreen; web-share"
        allowfullscreen
        referrerpolicy="origin"
      />
    </div>
    <button
      v-else-if="preview.kind === 'image'"
      type="button"
      class="media-preview__image-btn"
      :aria-label="t('events.judgeOpenEvidence')"
      @click="openViewer"
    >
      <img
        :src="preview.src"
        :alt="preview.title || t('events.evidencePreview')"
        class="media-preview__image"
      />
      <span class="media-preview__open">
        {{ t('events.judgeOpenEvidence') }}
        <i class="pi pi-window-maximize" />
      </span>
    </button>
    <video
      v-else-if="preview.kind === 'video'"
      :src="preview.src"
      class="media-preview__video"
      controls
      preload="metadata"
    />
    <audio
      v-else-if="preview.kind === 'audio'"
      :src="preview.src"
      class="media-preview__audio"
      controls
      preload="metadata"
    />
    <template v-else-if="preview.kind === 'pdf'">
      <iframe
        :src="preview.src"
        class="media-preview__pdf"
        title="pdf"
      />
      <button
        type="button"
        class="media-preview__open media-preview__open--embed"
        @click="openViewer"
      >
        {{ t('events.judgeOpenEvidence') }}
        <i class="pi pi-window-maximize" />
      </button>
    </template>
    <button
      v-else
      type="button"
      class="media-preview__link"
      @click="openViewer"
    >
      <div class="media-preview__link-icon">
        <i class="pi pi-link" />
      </div>
      <div class="media-preview__link-body">
        <strong>{{ preview.title || preview.host }}</strong>
        <p class="pj-muted truncate">{{ preview.src }}</p>
        <span v-if="preview.host && live" class="media-preview__host">{{ preview.host }}</span>
        <span class="media-preview__open">
          {{ t('events.judgeOpenEvidence') }}
          <i class="pi pi-window-maximize" />
        </span>
      </div>
    </button>
    <button
      v-if="preview.embedSrc"
      type="button"
      class="media-preview__open media-preview__open--embed"
      @click="openViewer"
    >
      {{ t('events.judgeOpenEvidence') }}
      <i class="pi pi-window-maximize" />
    </button>
  </div>

  <Dialog
    v-model:visible="viewerVisible"
    modal
    dismissableMask
    :header="preview?.title || t('events.evidencePreview')"
    class="evidence-viewer-dialog"
    :class="`is-${layout}`"
    :style="dialogStyle"
  >
    <div v-if="preview" class="evidence-viewer" :class="`is-${layout}`">
      <img
        v-if="preview.kind === 'image'"
        :src="preview.src"
        :alt="preview.title || t('events.evidencePreview')"
      />
      <video
        v-else-if="preview.kind === 'video'"
        :src="preview.src"
        controls
        autoplay
        playsinline
      />
      <iframe
        v-else
        :src="iframeSrc"
        :title="preview.title || t('events.evidencePreview')"
        allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; fullscreen; web-share"
        allowfullscreen
        referrerpolicy="origin"
      />
    </div>
    <p class="evidence-viewer__hint">{{ t('events.evidenceViewerHint') }}</p>
    <template #footer>
      <a
        v-if="preview"
        :href="preview.src"
        target="_blank"
        rel="noopener"
        class="evidence-viewer__tab"
      >
        {{ t('events.evidenceOpenInTab') }}
        <i class="pi pi-external-link" />
      </a>
      <Button :label="t('common.close')" text @click="viewerVisible = false" />
    </template>
  </Dialog>
</template>

<style scoped>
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

.pj-muted {
  color: #5b6b82;
}

.truncate {
  margin: 0.15rem 0 0;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  max-width: 28rem;
}

.media-preview__embed {
  position: relative;
  width: 100%;
  aspect-ratio: 16 / 9;
  border-radius: 10px;
  overflow: hidden;
  background: #0f172a;
}

.media-preview__embed.is-landscape {
  aspect-ratio: 16 / 9;
}

.media-preview__embed.is-portrait {
  aspect-ratio: 4 / 5;
  max-height: min(28rem, 70vh);
}

.media-preview__embed iframe {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  border: 0;
}

.media-preview__image-btn {
  display: grid;
  gap: 0.35rem;
  margin: 0;
  padding: 0;
  border: 0;
  background: transparent;
  text-align: left;
  font: inherit;
  color: inherit;
  cursor: pointer;
  width: 100%;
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
  width: 100%;
  margin: 0;
  padding: 0;
  border: 0;
  background: transparent;
  text-align: left;
  font: inherit;
  color: inherit;
  cursor: pointer;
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

.media-preview__open--embed {
  margin: 0;
  padding: 0;
  border: 0;
  background: transparent;
  font: inherit;
  cursor: pointer;
  justify-self: start;
}

.evidence-viewer {
  position: relative;
  width: 100%;
  border-radius: 12px;
  overflow: hidden;
  background: #0f172a;
}

.evidence-viewer.is-landscape {
  aspect-ratio: 16 / 9;
}

.evidence-viewer.is-portrait {
  aspect-ratio: 4 / 5;
  max-height: min(78vh, 42rem);
}

.evidence-viewer iframe,
.evidence-viewer img,
.evidence-viewer video {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  border: 0;
  background: #0f172a;
}

.evidence-viewer img,
.evidence-viewer video {
  object-fit: contain;
}

.evidence-viewer__hint {
  margin: 0.7rem 0 0;
  font-size: 0.82rem;
  color: #5b6b82;
}

.evidence-viewer__tab {
  display: inline-flex;
  align-items: center;
  gap: 0.35rem;
  margin-right: auto;
  font-size: 0.86rem;
  font-weight: 650;
  color: #1d4ed8;
}

:global(.evidence-viewer-dialog .p-dialog-footer) {
  display: flex;
  align-items: center;
  gap: 0.5rem;
}

:global(.evidence-viewer-dialog.is-portrait .p-dialog-content) {
  display: flex;
  flex-direction: column;
}
</style>
