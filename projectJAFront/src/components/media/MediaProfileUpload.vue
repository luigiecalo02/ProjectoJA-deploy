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
    compact?: boolean
    dense?: boolean
    title?: string
    subtitle?: string
    meta?: string
    hint?: string
    shape?: 'circle' | 'square' | 'rect'
  }>(),
  { showRemove: false, compact: false, dense: false, shape: 'circle' },
)

const emit = defineEmits<{
  select: [file: File]
  remove: []
}>()

const { t } = useI18n()
const toast = useToast()
const { inputRef, openPicker } = useMediaPicker({
  accept: 'image/jpeg,image/png,image/webp',
  maxBytes: 5 * 1024 * 1024,
  optimizeImages: false,
})
const cropVisible = ref(false)
const pendingFile = ref<File | null>(null)
const maxBytes = 5 * 1024 * 1024
const cropShape = computed(() => (props.shape === 'circle' ? 'circle' : 'rect'))
const cropAspect = computed(() => (props.shape === 'rect' ? 16 / 9 : 1))
const emptyIcon = computed(() => (props.shape === 'circle' ? 'pi pi-user' : 'pi pi-image'))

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
    :kind="MEDIA_UPLOAD_KIND.profile"
    icon="pi pi-user"
    :title="title || t('media.profileTitle')"
    :subtitle="dense ? undefined : subtitle || t('media.profileSubtitle')"
    :meta="meta ?? t('media.profileMeta')"
    :hint="dense ? undefined : hint === undefined ? t('media.profileHint') : hint"
    :dense="dense"
  >
    <div class="profile" :class="[shape, { compact }]">
      <button
        type="button"
        class="profile__preview"
        :disabled="disabled || busy"
        :aria-label="t('media.selectImage')"
        @click="openPicker()"
      >
        <img v-if="src" :src="src" alt="" />
        <i v-else :class="emptyIcon" />
        <span class="profile__cam"><i class="pi pi-camera" /></span>
      </button>
      <input
        ref="inputRef"
        type="file"
        class="sr-only"
        accept="image/jpeg,image/png,image/webp"
        :disabled="disabled || busy"
        @change="onInput"
      />
    </div>
    <template v-if="showRemove && src" #actions>
      <div class="actions">
        <Button
          :label="t('media.removePhoto')"
          icon="pi pi-trash"
          severity="danger"
          outlined
          :size="compact || dense ? 'small' : undefined"
          :disabled="disabled || busy"
          @click="emit('remove')"
        />
      </div>
    </template>
  </MediaUploadShell>
  <ImageCropDialog
    :visible="cropVisible"
    :file="pendingFile"
    :shape="cropShape"
    :aspect-ratio="cropAspect"
    @update:visible="onCropVisible"
    @confirm="onCropped"
  />
</template>

<style scoped>
.profile {
  display: grid;
  justify-items: center;
  position: relative;
  z-index: 4;
}
.profile__preview {
  position: relative;
  z-index: 2;
  width: 10.5rem;
  height: 10.5rem;
  border: 3px dashed #93c5fd;
  border-radius: 50%;
  background: #eff6ff;
  overflow: visible;
  padding: 0;
  cursor: pointer;
}
.compact .profile__preview { width: 7.5rem; height: 7.5rem; }
.square .profile__preview,
.square .profile__preview img,
.square .profile__preview > i {
  border-radius: 18px;
}
.rect .profile__preview {
  width: min(18rem, 100%);
  height: auto;
  aspect-ratio: 16 / 9;
  border-radius: 16px;
}
.rect.compact .profile__preview {
  width: min(13rem, 100%);
}
.rect .profile__preview img,
.rect .profile__preview > i {
  border-radius: 16px;
}
.profile__preview:disabled { cursor: not-allowed; opacity: 0.7; }
.profile__preview img,
.profile__preview > i {
  display: block;
  width: 100%;
  height: 100%;
  border-radius: 50%;
  object-fit: cover;
  position: relative;
  z-index: 0;
}
.profile__preview > i {
  display: grid;
  place-items: center;
  font-size: 2.4rem;
  color: #60a5fa;
}
.profile__cam {
  position: absolute;
  right: -0.1rem;
  bottom: -0.1rem;
  z-index: 5;
  width: 2.2rem;
  height: 2.2rem;
  border-radius: 50%;
  background: #4f46e5;
  color: #fff;
  display: grid;
  place-items: center;
  cursor: pointer;
  box-shadow: 0 4px 10px rgb(79 70 229 / 35%);
}
.profile__preview:disabled .profile__cam {
  cursor: not-allowed;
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
