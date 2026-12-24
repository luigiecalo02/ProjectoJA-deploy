<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useToast } from 'primevue/usetoast'
import Button from 'primevue/button'
import ImageCropDialog from '@/components/media/ImageCropDialog.vue'
import MediaUploadShell from '@/components/media/MediaUploadShell.vue'
import { useMediaPicker } from '@/composables/useMediaPicker'
import { MEDIA_UPLOAD_KIND } from '@/modules/media/types'
import { prepareUploadFile } from '@/utils/optimizeImage'

const props = withDefaults(
  defineProps<{
    src?: string | null
    busy?: boolean
    disabled?: boolean
    showRemove?: boolean
    title?: string
    subtitle?: string
    meta?: string
    hint?: string
    compact?: boolean
    dense?: boolean
    aspectRatio?: number
  }>(),
  { showRemove: false, compact: false, dense: false, aspectRatio: 16 / 9 },
)

const emit = defineEmits<{
  select: [file: File]
  remove: []
}>()

const { t } = useI18n()
const toast = useToast()
const { inputRef, openPicker } = useMediaPicker({
  accept: 'image/jpeg,image/png,image/webp',
  maxBytes: 10 * 1024 * 1024,
  optimizeImages: false,
})
const cropVisible = ref(false)
const pendingFile = ref<File | null>(null)
const maxBytes = 10 * 1024 * 1024
const isSquare = computed(() => props.aspectRatio === 1)
const cropHint = computed(() => (isSquare.value ? t('media.cropSquareHint') : t('media.cropCoverHint')))

function onInput(event: Event): void {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (!file || props.disabled || props.busy) return
  if (file.size > maxBytes) {
    toast.add({ severity: 'warn', summary: t('common.error'), detail: t('media.tooLarge'), life: 3000 })
    return
  }
  pendingFile.value = file
  cropVisible.value = true
}

function onCropVisible(value: boolean): void {
  cropVisible.value = value
  if (!value) pendingFile.value = null
}

async function onCropped(file: File): Promise<void> {
  emit('select', await prepareUploadFile(file))
}
</script>

<template>
  <MediaUploadShell
    :kind="MEDIA_UPLOAD_KIND.cover"
    icon="pi pi-image"
    :title="title || t('media.coverTitle')"
    :subtitle="compact || dense ? undefined : subtitle || t('media.coverSubtitle')"
    :meta="compact ? undefined : meta ?? t('media.coverMeta')"
    :hint="compact ? undefined : hint"
    :dense="dense || compact"
  >
    <button
      type="button"
      class="cover"
      :class="{ 'has-image': !!src, 'is-compact': compact, 'is-square': isSquare }"
      :style="{ aspectRatio: String(aspectRatio) }"
      :disabled="disabled || busy"
      :aria-label="t('media.changeCover')"
      @click="openPicker()"
    >
      <img v-if="src" :src="src" alt="" />
      <span class="cover__action">
        <i class="pi pi-camera" />
        <em>{{ src ? t('media.changeCover') : t('media.selectImage') }}</em>
      </span>
    </button>
    <input
      ref="inputRef"
      type="file"
      class="sr-only"
      accept="image/jpeg,image/png,image/webp"
      :disabled="disabled || busy"
      @change="onInput"
    />
    <template v-if="!compact" #actions>
      <div class="actions">
        <Button
          :label="t('media.selectImage')"
          icon="pi pi-upload"
          severity="success"
          :loading="busy"
          :disabled="disabled"
          @click="openPicker()"
        />
        <Button
          v-if="showRemove && src"
          :label="t('media.removeCover')"
          icon="pi pi-trash"
          severity="danger"
          outlined
          :disabled="disabled || busy"
          @click="emit('remove')"
        />
      </div>
    </template>
  </MediaUploadShell>
  <ImageCropDialog
    :visible="cropVisible"
    :file="pendingFile"
    shape="rect"
    :aspect-ratio="aspectRatio"
    :hint="cropHint"
    @update:visible="onCropVisible"
    @confirm="onCropped"
  />
</template>

<style scoped>
.cover {
  position: relative;
  display: block;
  width: 100%;
  aspect-ratio: 16 / 9;
  border: 0;
  border-radius: 16px;
  overflow: hidden;
  padding: 0;
  background:
    linear-gradient(180deg, rgb(15 23 42 / 8%), rgb(15 23 42 / 35%)),
    #dcfce7;
  cursor: pointer;
}
.cover.is-compact {
  max-width: 14rem;
  border-radius: 12px;
}
.cover.is-square {
  aspect-ratio: 1;
}
.cover.is-compact.is-square {
  max-width: 12rem;
}
.cover.is-compact .cover__action i {
  width: 2.1rem;
  height: 2.1rem;
  font-size: 0.85rem;
}
.cover.is-compact .cover__action em {
  font-size: 0.75rem;
}
.cover:disabled { cursor: not-allowed; }
.cover img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}
.cover.has-image .cover__action {
  opacity: 0;
  background: rgb(15 23 42 / 38%);
}
.cover.has-image:hover .cover__action,
.cover.has-image:focus-visible .cover__action {
  opacity: 1;
}
.cover__action {
  position: absolute;
  inset: 0;
  display: grid;
  place-content: center;
  justify-items: center;
  gap: 0.4rem;
  color: #fff;
  transition: opacity 0.16s ease;
}
.cover__action i {
  width: 3rem;
  height: 3rem;
  border-radius: 50%;
  display: grid;
  place-items: center;
  background: #fff;
  color: #16a34a;
  font-size: 1.15rem;
  box-shadow: 0 8px 18px rgb(15 23 42 / 18%);
}
.cover__action em {
  font-style: normal;
  font-weight: 800;
  font-size: 0.92rem;
  text-shadow: 0 1px 8px rgb(15 23 42 / 45%);
}
.actions { display: grid; gap: 0.5rem; }
.sr-only {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip: rect(0 0 0 0);
}
</style>
