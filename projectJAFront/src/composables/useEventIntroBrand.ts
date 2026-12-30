import { computed, ref, watch, type Ref } from 'vue'
import { resolveAssetUrl } from '@/modules/settings/assetUrl'
import {
  preloadEventIntroLogo,
  readEventIntro,
  rememberEventIntro,
} from '@/modules/events/eventIntroLogo'

export function useEventIntroBrand(eventId: Ref<number>) {
  const cached = ref(readEventIntro(eventId.value))
  const liveName = ref<string | null>(null)
  const liveLogoUrl = ref<string | null>(null)
  const sourceSettled = ref(false)
  const prepared = ref(false)
  let prepareToken = 0

  const name = computed(() => liveName.value || cached.value.name)
  const logoUrl = computed(() => liveLogoUrl.value || cached.value.logoUrl)

  function applyLive(nextName?: string | null, nextLogoUrl?: string | null): void {
    liveName.value = nextName?.trim() || liveName.value
    liveLogoUrl.value = resolveAssetUrl(nextLogoUrl) ?? liveLogoUrl.value
    cached.value = rememberEventIntro(eventId.value, liveName.value, liveLogoUrl.value)
  }

  function markSourceSettled(): void {
    sourceSettled.value = true
  }

  async function prepare(): Promise<void> {
    const token = ++prepareToken
    if (logoUrl.value) {
      await preloadEventIntroLogo(logoUrl.value)
      if (token !== prepareToken) return
      prepared.value = true
      return
    }
    if (sourceSettled.value) prepared.value = true
  }

  watch(eventId, (id) => {
    cached.value = readEventIntro(id)
    liveName.value = null
    liveLogoUrl.value = null
    sourceSettled.value = false
    prepared.value = false
    void prepare()
  })

  watch([logoUrl, sourceSettled], () => {
    void prepare()
  }, { immediate: true })

  return {
    name,
    logoUrl,
    prepared,
    applyLive,
    markSourceSettled,
  }
}
