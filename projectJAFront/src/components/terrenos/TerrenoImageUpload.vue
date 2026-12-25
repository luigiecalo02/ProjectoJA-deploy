<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import { resolveFileUrl } from '@/services/api'

const props = withDefaults(
  defineProps<{
    src?: string | null
    title: string
    hint?: string
    disabled?: boolean
    busy?: boolean
    canRemove?: boolean
  }>(),
  {
    src: null,
    hint: '',
    disabled: false,
    busy: false,
    canRemove: true,
  },
)

const emit = defineEmits<{
  select: [file: File]
  remove: []
}>()

const { t } = useI18n()
const inputRef = ref<HTMLInputElement | null>(null)
const dragging = ref(false)
const previewSrc = computed(() => resolveFileUrl(props.src) || props.src || '')

function openPicker(): void {
  if (props.disabled || props.busy) return
  inputRef.value?.click()
}

function takeFile(file: File | undefined): void {
  if (!file || props.disabled || props.busy) return
  if (!file.type.startsWith('image/')) return
  emit('select', file)
}

function onInput(event: Event): void {
  const input = event.target as HTMLInputElement
  takeFile(input.files?.[0])
  input.value = ''
}

function onDrop(event: DragEvent): void {
  event.preventDefault()
  dragging.value = false
  takeFile(event.dataTransfer?.files?.[0])
}
</script>

<template>
  <div
    class="terreno-image-upload"
    :class="{ 'is-dragging': dragging, 'has-image': Boolean(previewSrc), 'is-disabled': disabled || busy }"
    @dragover.prevent="dragging = true"
    @dragleave="dragging = false"
    @drop="onDrop"
  >
    <button
      type="button"
      class="terreno-image-upload__pick"
      :disabled="disabled || busy"
      :aria-label="title"
      @click="openPicker"
    >
      <img v-if="previewSrc" :src="previewSrc" alt="" />
      <span v-else class="terreno-image-upload__empty">
        <i class="pi pi-cloud-upload" aria-hidden="true" />
        <strong>{{ title }}</strong>
        <small>{{ t('terrenos.imageDropHint') }}</small>
      </span>
      <span v-if="previewSrc" class="terreno-image-upload__overlay">
        <i class="pi pi-camera" aria-hidden="true" />
        <em>{{ t('terrenos.imageChange') }}</em>
      </span>
    </button>
    <input
      ref="inputRef"
      type="file"
      class="sr-only"
      accept="image/jpeg,image/png,image/webp,image/gif"
      :disabled="disabled || busy"
      @change="onInput"
    />
    <p v-if="hint" class="hint">{{ hint }}</p>
    <div class="terreno-image-upload__actions">
      <Button
        :label="previewSrc ? t('terrenos.imageChange') : t('media.selectImage')"
        icon="pi pi-upload"
        size="small"
        :loading="busy"
        :disabled="disabled"
        @click="openPicker"
      />
      <Button
        v-if="canRemove && previewSrc"
        :label="t('terrenos.removeImagen')"
        icon="pi pi-trash"
        size="small"
        severity="danger"
        outlined
        :disabled="disabled || busy"
        @click="emit('remove')"
      />
    </div>
  </div>
</template>

<style scoped>
.terreno-image-upload {
  display: grid;
  gap: 0.55rem;
}

.terreno-image-upload__pick {
  position: relative;
  display: block;
  width: 100%;
  min-height: 8.5rem;
  padding: 0;
  overflow: hidden;
  border: 1.5px dashed color-mix(in srgb, var(--pj-navy, #0f172a) 28%, transparent);
  border-radius: 14px;
  background: color-mix(in srgb, #dcfce7 55%, #fff);
  cursor: pointer;
}

.terreno-image-upload.is-dragging .terreno-image-upload__pick {
  border-color: #16a34a;
  background: #dcfce7;
}

.terreno-image-upload__pick:disabled {
  cursor: not-allowed;
}

.terreno-image-upload__pick img {
  display: block;
  width: 100%;
  height: 8.5rem;
  object-fit: cover;
}

.terreno-image-upload__empty {
  display: grid;
  justify-items: center;
  gap: 0.3rem;
  padding: 1.1rem 0.8rem;
  color: #071e48;
}

.terreno-image-upload__empty i {
  width: 2.4rem;
  height: 2.4rem;
  display: grid;
  place-items: center;
  border-radius: 50%;
  background: #fff;
  color: #16a34a;
  font-size: 1.05rem;
  box-shadow: 0 6px 14px rgb(15 23 42 / 12%);
}

.terreno-image-upload__empty strong {
  font-size: 0.88rem;
}

.terreno-image-upload__empty small {
  color: #5b6b82;
  font-size: 0.75rem;
}

.terreno-image-upload__overlay {
  position: absolute;
  inset: 0;
  display: grid;
  place-content: center;
  justify-items: center;
  gap: 0.3rem;
  color: #fff;
  background: rgb(15 23 42 / 38%);
  opacity: 0;
  transition: opacity 0.16s ease;
}

.terreno-image-upload.has-image .terreno-image-upload__pick:hover .terreno-image-upload__overlay,
.terreno-image-upload.has-image .terreno-image-upload__pick:focus-visible .terreno-image-upload__overlay {
  opacity: 1;
}

.terreno-image-upload__overlay i {
  width: 2.2rem;
  height: 2.2rem;
  display: grid;
  place-items: center;
  border-radius: 50%;
  background: #fff;
  color: #16a34a;
}

.terreno-image-upload__overlay em {
  font-style: normal;
  font-weight: 700;
  font-size: 0.82rem;
}

.terreno-image-upload__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.4rem;
}

.hint {
  margin: 0;
  font-size: 0.8rem;
  color: #5b6b82;
  line-height: 1.4;
}

.sr-only {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip: rect(0 0 0 0);
}
</style>
